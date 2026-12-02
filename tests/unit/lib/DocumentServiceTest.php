<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Eurooffice\Tests\Unit;

use Exception;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use OCA\Eurooffice\AppConfig;
use OCA\Eurooffice\Crypt;
use OCA\Eurooffice\DocumentService;
use OCA\Eurooffice\Vendor\Firebase\JWT\JWT;
use OCP\Http\Client\LocalServerException;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use Test\TestCase;

#[CoversClass(DocumentService::class)]
class DocumentServiceTest extends TestCase {

    private const SECRET_TOO_SHORT = "The secret key must be at least 32 characters long. Generate a new one, for example with \"openssl rand -hex 32\", and set the same key in the Euro-Office DocumentServer and in the Nextcloud Office settings.";
    private const NOT_CONFIGURED = "Nextcloud Office app is not configured. Please contact admin";

    private static function convertRequest(): Request {
        return new Request("POST", "https://documentserver.example/converter");
    }

    public static function transientClassificationProvider(): array {
        $request = self::convertRequest();
        $cases = [];

        foreach ([400, 401, 403, 404, 408, 429, 500, 501, 502, 503, 504, 505] as $status) {
            $cases["HTTP " . $status] = [
                new RequestException("HTTP failure", $request, new Response($status)),
                in_array($status, [502, 503, 504], true),
            ];
        }

        $cases["connection failure"] = [new ConnectException("Connection failed", $request), true];
        $cases["request without response"] = [new RequestException("Request failed", $request), false];
        $cases["invalid configuration"] = [new InvalidArgumentException("Invalid URI"), false];
        $cases["blocked local address"] = [new LocalServerException("Local address blocked"), false];
        $cases["generic exception with gateway code"] = [new Exception("Configuration failed", 504), false];

        return $cases;
    }

    /**
     * isTransientConvertError() is private - classification is tested
     * directly via reflection rather than by driving the whole poll loop
     * (and its real sleep()s) for every exception type.
     */
    #[DataProvider("transientClassificationProvider")]
    public function testIsTransientConvertErrorClassification(Exception $exception, bool $expectedTransient): void {
        $service = $this->getMockBuilder(DocumentService::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();

        $method = new ReflectionMethod(DocumentService::class, "isTransientConvertError");
        $method->setAccessible(true);

        $this->assertSame($expectedTransient, $method->invoke($service, $exception));
    }

    public static function nonTransientExceptionProvider(): array {
        $request = self::convertRequest();

        return [
            "HTTP 500" => [new RequestException("HTTP failure", $request, new Response(500))],
            "request without response" => [new RequestException("Request failed", $request)],
            "invalid configuration" => [new InvalidArgumentException("Invalid URI")],
            "blocked local address" => [new LocalServerException("Local address blocked")],
        ];
    }

    /**
     * A non-transient failure (bad config, a non-gateway HTTP error, ...)
     * must propagate immediately - no retry, no polling, and importantly no
     * generic "-2 Timeout conversion error" replacing the real cause.
     */
    #[DataProvider("nonTransientExceptionProvider")]
    public function testNonTransientFailurePropagatesImmediately(Exception $exception): void {
        $appConfig = $this->createStub(AppConfig::class);
        $appConfig->method("getDocumentServerInternalUrl")->willReturn("https://documentserver.example/");
        $appConfig->method("getConverterPollTimeout")->willReturn(120);
        $appConfig->method("getDocumentServerSecret")->willReturn("");
        $appConfig->method("useDemo")->willReturn(false);

        $service = $this->getMockBuilder(DocumentService::class)
            ->setConstructorArgs([
                $this->createStub(IL10N::class),
                $appConfig,
                $this->createStub(IURLGenerator::class),
                $this->createStub(Crypt::class),
                $this->createStub(LoggerInterface::class),
            ])
            ->onlyMethods(["request"])
            ->getMock();
        $service->expects($this->once())->method("request")->willThrowException($exception);

        $this->expectExceptionObject($exception);

        $service->sendRequestToConvertService(
            "https://nextcloud.example/document.docx",
            "docx",
            "pdf",
            "revision"
        );
    }

    /**
     * When every poll fails transiently and the deadline is reached before
     * DocumentServer ever answers, the real exception behind those failures
     * (most commonly a wrong or unreachable DocumentServerInternalUrl, which
     * surfaces as a connection exception) must be rethrown - not masked
     * behind the generic "-2 Timeout conversion error", which would read as
     * "DocumentServer is slow" rather than "DocumentServer is unreachable".
     *
     * getConverterPollTimeout() returns 0 so the deadline is already in the
     * past once the first (and only) request fails, keeping this test fast
     * and deterministic - no real sleep() is reached.
     */
    public function testRethrowsLastTransientExceptionWhenDeadlineExpiresWithoutAnyResponse(): void {
        $exception = new ConnectException("Connection failed", self::convertRequest());

        $appConfig = $this->createStub(AppConfig::class);
        $appConfig->method("getDocumentServerInternalUrl")->willReturn("https://documentserver.example/");
        $appConfig->method("getConverterPollTimeout")->willReturn(0);
        $appConfig->method("getDocumentServerSecret")->willReturn("");
        $appConfig->method("useDemo")->willReturn(false);

        $service = $this->getMockBuilder(DocumentService::class)
            ->setConstructorArgs([
                $this->createStub(IL10N::class),
                $appConfig,
                $this->createStub(IURLGenerator::class),
                $this->createStub(Crypt::class),
                $this->createStub(LoggerInterface::class),
            ])
            ->onlyMethods(["request"])
            ->getMock();
        $service->expects($this->once())->method("request")->willThrowException($exception);

        $this->expectExceptionObject($exception);

        $service->sendRequestToConvertService(
            "https://nextcloud.example/document.docx",
            "docx",
            "pdf",
            "revision"
        );
    }

    /**
     * A transient failure followed by a successful response must return
     * that response normally - the earlier failure must not leak into the
     * result, and a later timeout in the same call (not exercised here)
     * must still report the generic -2 rather than re-surfacing this
     * already-recovered-from exception.
     */
    public function testRecoversAfterTransientFailureAndClearsLastException(): void {
        $exception = new ConnectException("Connection failed", self::convertRequest());
        $successBody = json_encode(["endConvert" => true, "fileUrl" => "https://documentserver.example/converted.pdf"]);

        $appConfig = $this->createStub(AppConfig::class);
        $appConfig->method("getDocumentServerInternalUrl")->willReturn("https://documentserver.example/");
        $appConfig->method("getConverterPollTimeout")->willReturn(30);
        $appConfig->method("getDocumentServerSecret")->willReturn("");
        $appConfig->method("useDemo")->willReturn(false);

        $service = $this->getMockBuilder(DocumentService::class)
            ->setConstructorArgs([
                $this->createStub(IL10N::class),
                $appConfig,
                $this->createStub(IURLGenerator::class),
                $this->createStub(Crypt::class),
                $this->createStub(LoggerInterface::class),
            ])
            ->onlyMethods(["request"])
            ->getMock();

        $callCount = 0;
        $service->expects($this->exactly(2))
            ->method("request")
            ->willReturnCallback(function () use (&$callCount, $exception, $successBody) {
                $callCount++;
                if ($callCount === 1) {
                    throw $exception;
                }
                return $successBody;
            });

        $response = $service->sendRequestToConvertService(
            "https://nextcloud.example/document.docx",
            "docx",
            "pdf",
            "revision"
        );

        $this->assertSame(true, $response["endConvert"]);
        $this->assertSame("https://documentserver.example/converted.pdf", $response["fileUrl"]);
    }

    public static function secretProvider(): array {
        return [
            "short secret" => ["secret", self::SECRET_TOO_SHORT],
            "31 characters" => [str_repeat("a", 31), self::SECRET_TOO_SHORT],
            "32 characters" => [str_repeat("a", 32), self::NOT_CONFIGURED],
            "16 multibyte characters, 32 bytes" => [str_repeat("é", 16), self::SECRET_TOO_SHORT],
            "32 multibyte characters" => [str_repeat("é", 32), self::NOT_CONFIGURED],
            "no secret" => ["", self::NOT_CONFIGURED],
        ];
    }

    #[DataProvider("secretProvider")]
    public function testCheckDocServiceUrlValidatesSecretLength(string $secret, string $expectedError): void {
        $trans = $this->createStub(IL10N::class);
        $trans->method("t")->willReturnArgument(0);

        $urlGenerator = $this->createStub(IURLGenerator::class);
        $urlGenerator->method("getAbsoluteURL")->willReturn("https://cloud.example.com/");

        $appConfig = $this->createStub(AppConfig::class);
        $appConfig->method("getDocumentServerUrl")->willReturn("https://docs.example.com/");
        $appConfig->method("getDocumentServerSecret")->willReturn($secret);
        $appConfig->method("getDocumentServerInternalUrl")->willReturn("");

        $documentService = new DocumentService(
            $trans,
            $appConfig,
            $urlGenerator,
            $this->createStub(Crypt::class),
            $this->createStub(LoggerInterface::class),
        );

        $this->assertSame([$expectedError, null], $documentService->checkDocServiceUrl());
    }

    /**
     * A DocumentService that records the request to the command service
     */
    private function commandService(string $secret, ?array &$sent): DocumentService {
        $appConfig = $this->createStub(AppConfig::class);
        $appConfig->method("getDocumentServerInternalUrl")->willReturn("https://documentserver.example/");
        $appConfig->method("getDocumentServerSecret")->willReturn($secret);
        $appConfig->method("getJwtExpiration")->willReturn(5);
        $appConfig->method("jwtHeader")->willReturn("Authorization");

        $service = $this->getMockBuilder(DocumentService::class)
            ->setConstructorArgs([
                $this->createStub(IL10N::class),
                $appConfig,
                $this->createStub(IURLGenerator::class),
                $this->createStub(Crypt::class),
                $this->createStub(LoggerInterface::class),
            ])
            ->onlyMethods(["request"])
            ->getMock();
        $service->expects($this->once())
            ->method("request")
            ->willReturnCallback(function (string $url, string $method, array $opts) use (&$sent): string {
                $sent = ["url" => $url, "method" => $method, "opts" => $opts];
                return json_encode(["error" => 0]);
            });

        return $service;
    }

    /**
     * Decode a token, checking its HS256 signature
     */
    private static function decodeJwt(string $jwt, string $secret): array {
        [$header, $payload, $signature] = explode(".", $jwt);
        $expected = rtrim(strtr(base64_encode(hash_hmac("sha256", $header . "." . $payload, $secret, true)), "+/", "-_"), "=");
        self::assertSame($expected, $signature, "HS256 signature");

        return json_decode(base64_decode(strtr($payload, "-_", "+/")), true);
    }

    public function testCommandRequestWithoutKeyIsUnchanged(): void {
        $sent = null;
        $this->commandService("", $sent)->commandRequest("version");

        $this->assertSame("https://documentserver.example/coauthoring/CommandService.ashx", $sent["url"]);
        $this->assertSame("post", $sent["method"]);
        $this->assertSame(["c" => "version"], json_decode($sent["opts"]["body"], true));
    }

    public function testCommandRequestSendsKeyMetaAndShardKey(): void {
        $sent = null;
        $this->commandService("", $sent)->commandRequest("meta", "1234-abc", ["title" => "Plan & Budget.docx"]);

        $this->assertSame("https://documentserver.example/coauthoring/CommandService.ashx?shardkey=1234-abc", $sent["url"]);
        $this->assertSame([
            "c" => "meta",
            "key" => "1234-abc",
            "meta" => ["title" => "Plan & Budget.docx"],
        ], json_decode($sent["opts"]["body"], true));
    }

    public function testCommandRequestSignsKeyAndMeta(): void {
        self::requireJwt();

        $secret = str_repeat("s", 32);
        $sent = null;
        $this->commandService($secret, $sent)->commandRequest("meta", "1234-abc", ["title" => "Plan.docx"]);

        $this->assertSame("https://documentserver.example/coauthoring/CommandService.ashx?shardkey=1234-abc", $sent["url"]);
        $expected = ["c" => "meta", "key" => "1234-abc", "meta" => ["title" => "Plan.docx"]];

        // In the body, as the token in it
        $body = json_decode($sent["opts"]["body"], true);
        $token = self::decodeJwt($body["token"], $secret);
        foreach ($expected as $name => $value) {
            $this->assertSame($value, $body[$name]);
            $this->assertSame($value, $token[$name]);
        }

        // In the header, as the payload of its token
        $header = $sent["opts"]["headers"]["Authorization"];
        $this->assertStringStartsWith("Bearer ", $header);
        $this->assertSame($expected, self::decodeJwt(substr($header, strlen("Bearer ")), $secret)["payload"]);
    }

    /**
     * CI runs the suite without composer install, so the scoped copy of
     * firebase/php-jwt in lib/Vendor can be missing. Nextcloud 35 and later
     * bundle the same library.
     */
    private static function requireJwt(): void {
        if (class_exists(JWT::class)) {
            return;
        }
        if (!class_exists(\Firebase\JWT\JWT::class)) {
            self::markTestSkipped("firebase/php-jwt is not installed");
        }
        class_alias(\Firebase\JWT\JWT::class, JWT::class);
    }
}
