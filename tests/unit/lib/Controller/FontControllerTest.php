<?php

declare(strict_types=1);

/**
 *
 * SPDX-FileCopyrightText: 2026 Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 *
 */

namespace OCA\Eurooffice\Tests\Unit\Controller;

use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use OCA\Eurooffice\AppConfig;
use OCA\Eurooffice\Controller\FontController;
use OCA\Eurooffice\DocumentService;
use OCP\AppFramework\Http;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Test\TestCase;

#[CoversClass(FontController::class)]
class FontControllerTest extends TestCase {

    /** @var list<array{string, string, array}> */
    private array $requests = [];

    /**
     * @param string|\Exception $answer  What the document server answers
     */
    private function controller(string|\Exception $answer, bool $admin = true, bool $demo = false): FontController {
        $appConfig = $this->createStub(AppConfig::class);
        $appConfig->method("useDemo")->willReturn($demo);
        $appConfig->method("getDocumentServerInternalUrl")->willReturn("http://docs/");
        $appConfig->method("getDocumentServerSecret")->willReturn(str_repeat("s", 32));
        $documentService = $this->createStub(DocumentService::class);
        $documentService->method("request")->willReturnCallback(function (string $url, string $method, array $opts) use ($answer): string {
            $this->requests[] = [$method, $url, $opts];
            return $answer instanceof \Exception ? throw $answer : $answer;
        });
        $groupManager = $this->createStub(IGroupManager::class);
        $groupManager->method("isAdmin")->willReturn($admin);
        $userSession = $this->createStub(IUserSession::class);
        $userSession->method("getUser")->willReturn($this->createStub(IUser::class));
        return new FontController(
            "eurooffice",
            $this->createStub(IRequest::class),
            $appConfig,
            $documentService,
            $this->createStub(LoggerInterface::class),
            $groupManager,
            $userSession
        );
    }

    private function httpError(int $status, string $body = ""): \Exception {
        return new BadResponseException("HTTP $status", new Request("GET", "http://docs/"), new Response($status, [], $body));
    }

    /**
     * The list is passed on as JSON with its revision, and the answer comes back unchanged.
     */
    public function testSaveReplacementsPassesTheListOn(): void {
        $list = [["font" => "Garamond", "replacement" => "EB Garamond"]];
        $answer = ["revision" => "r2", "needsRegeneration" => true, "replacements" => []];
        $response = $this->controller(json_encode($answer))->saveReplacements("r1", $list);

        $this->assertSame(Http::STATUS_OK, $response->getStatus());
        $this->assertSame($answer, $response->getData());
        [$method, $url, $opts] = $this->requests[0];
        $this->assertSame(["put", "http://docs/admin/api/v1/fonts/replacements"], [$method, $url]);
        $this->assertSame(["revision" => "r1", "replacements" => $list], $opts["json"]);
        $this->assertStringStartsWith("Bearer ", $opts["headers"]["Authorization"]);
    }

    /**
     * Status, message and code of an error reach the settings page.
     */
    public function testSaveReplacementsPassesErrorsOn(): void {
        $response = $this->controller($this->httpError(409, '{"error":"changed"}'))->saveReplacements("r1", []);
        $this->assertSame([409, ["error" => "changed"]], [$response->getStatus(), $response->getData()]);

        $response = $this->controller($this->httpError(500, '{"error":"x","code":"not-writable"}'))->saveReplacements("r1", []);
        $this->assertSame([500, ["error" => "x", "code" => "not-writable"]], [$response->getStatus(), $response->getData()]);

        // a list that was not saved must not look like a saved one
        $response = $this->controller($this->httpError(502, "<html>"))->saveReplacements("r1", []);
        $this->assertSame(502, $response->getStatus());
    }

    public static function dataUnavailable(): array {
        return ["older document server" => [404], "admin panel not running" => [502]];
    }

    /**
     * Without the endpoint the settings page hides the section instead of showing an error.
     */
    #[DataProvider("dataUnavailable")]
    public function testGetReplacementsUnavailable(int $status): void {
        $response = $this->controller($this->httpError($status, "Not Found"))->getReplacements();
        $this->assertSame([Http::STATUS_OK, ["available" => false]], [$response->getStatus(), $response->getData()]);
    }

    public function testGetFamilies(): void {
        $response = $this->controller('{"families":["Carlito"]}')->getFamilies();
        $this->assertSame(["families" => ["Carlito"]], $response->getData());
        $this->assertSame("http://docs/admin/api/v1/fonts/families", $this->requests[0][1]);
    }

    /**
     * Only admins, and never on the demo server.
     */
    public function testIsRefusedForOthersAndInDemoMode(): void {
        foreach ([[false, false], [true, true]] as [$admin, $demo]) {
            $controller = $this->controller("{}", $admin, $demo);
            $this->assertSame(403, $controller->getFamilies()->getStatus());
            $this->assertSame(403, $controller->getReplacements()->getStatus());
            $this->assertSame(403, $controller->saveReplacements("r1", [])->getStatus());
        }
        $this->assertSame([], $this->requests);
    }
}
