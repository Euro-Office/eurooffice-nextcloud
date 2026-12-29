<?php
/**
 *
 * (c) Copyright Ascensio System SIA 2026
 *
 * This program is a free software product.
 * You can redistribute it and/or modify it under the terms of the GNU Affero General Public License
 * (AGPL) version 3 as published by the Free Software Foundation.
 * In accordance with Section 7(a) of the GNU AGPL its Section 15 shall be amended to the effect
 * that Ascensio System SIA expressly excludes the warranty of non-infringement of any third-party rights.
 *
 * This program is distributed WITHOUT ANY WARRANTY;
 * without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 * For details, see the GNU AGPL at: http://www.gnu.org/licenses/agpl-3.0.html
 *
 * The interactive user interfaces in modified source and object code versions of the Program
 * must display Appropriate Legal Notices, as required under Section 5 of the GNU AGPL version 3.
 *
 *
 * All the Product's GUI elements, including illustrations and icon sets, as well as technical
 * writing content are licensed under the terms of the Creative Commons Attribution-ShareAlike 4.0 International.
 * See the License terms at http://creativecommons.org/licenses/by-sa/4.0/legalcode
 *
 */

namespace OCA\Eurooffice;

use GuzzleHttp\Exception\ConnectException;
use OCA\Eurooffice\Vendor\Firebase\JWT\JWT;
use OCP\Http\Client\IClientService;
use OCP\IL10N;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

/**
 * Class service connector to Document Service
 *
 * @package OCA\Eurooffice
 */
class DocumentService {

    /**
     * Application name
     */
    private static string $appName = "eurooffice";

    /**
     * Delay (seconds) between /converter polls once a conversion has been
     * running for CONVERT_POLL_FAST_FOR seconds.
     */
    private const CONVERT_POLL_INTERVAL = 2;

    /**
     * Delays (seconds) before the first poll and between the polls of the
     * first CONVERT_POLL_FAST_FOR seconds. Previews and small documents are often
     * ready in under a second, so polling every CONVERT_POLL_INTERVAL from the
     * start made each of them wait for a full interval.
     */
    private const CONVERT_POLL_FIRST = 0.25;
    private const CONVERT_POLL_FAST = 0.5;
    private const CONVERT_POLL_FAST_FOR = 10;

    /**
     * Timeout (seconds) for a single /converter HTTP request. An async
     * request returns immediately (converted or not), so this only needs
     * to cover one quick round trip - keeping it well under typical
     * reverse-proxy read timeouts means a slow conversion no longer holds
     * one long connection open that a gateway can kill with a 504.
     */
    private const CONVERT_REQUEST_TIMEOUT = 30;

    public function __construct(
        private readonly IL10N $trans,
        private readonly AppConfig $appConfig,
        private readonly IURLGenerator $urlGenerator,
        private readonly Crypt $crypt,
        private readonly LoggerInterface $logger
    ) {}

    /**
     * Translation key to a supported form.
     *
     * @param string $expected_key - Expected key
     */
    public static function generateRevisionId(string $expected_key): string {
        if (strlen($expected_key) > 20) {
            $expected_key = crc32($expected_key);
        }
        $key = preg_replace("[^0-9-.a-zA-Z_=]", "_", (string) $expected_key);
        return substr((string) $key, 0, min([strlen((string) $key), 20]));
    }

    /**
     * The method is to convert the file to the required format and return the result url
     *
     * @param string $document_uri - Uri for the document to convert
     * @param string $from_extension - Document extension
     * @param string $to_extension - Extension to which to convert
     * @param string $document_revision_id - Key for caching on service
     * @param string $region - Region
     * @param bool $toForm - Convert to form
     */
    public function getConvertedUri(
        string $document_uri,
        string $from_extension,
        string $to_extension,
        string $document_revision_id,
        string $region = "",
        bool $toForm = false
    ): string {
        $response = $this->sendRequestToConvertService($document_uri, $from_extension, $to_extension, $document_revision_id, $region, $toForm);
        $error = $response["error"] ?? null;

        if ($error !== null) {
            $this->processConvServResponceError((int)$error);
        }

        return $response["fileUrl"] ?? "";
    }

    /**
     * Request for conversion to a service
     *
     * DocumentServer's /converter is always called with async:true on the
     * wire, so a single HTTP request never blocks for the full conversion
     * time - DocumentServer responds immediately (converted or not) and this
     * method polls the same endpoint itself until the conversion completes
     * or fails. This avoids holding one long connection open that a reverse
     * proxy in front of DocumentServer can kill with a 502/503/504 while the
     * conversion is still running fine server-side.
     *
     * @param string $document_uri - Uri for the document to convert
     * @param string $from_extension - Document extension
     * @param string $to_extension - Extension to which to convert
     * @param string $document_revision_id - Key for caching on service
     * @param string $region - Region
     * @param bool $toForm - Convert to form
     * @param array $thumbnail - Settings for the thumbnail
     *
     * @return array
     */
    public function sendRequestToConvertService(
        string $document_uri,
        string $from_extension,
        string $to_extension,
        string $document_revision_id,
        string $region = "",
        bool $toForm = false,
        array $thumbnail = [],
    ): array {
        $documentServerUrl = $this->appConfig->getDocumentServerInternalUrl();

        if (empty($documentServerUrl)) {
            throw new \Exception($this->trans->t("Nextcloud Office app is not configured. Please contact admin"));
        }

        $urlToConverter = $documentServerUrl . "converter";

        if (empty($document_revision_id)) {
            $document_revision_id = $document_uri;
        }

        $document_revision_id = self::generateRevisionId($document_revision_id);
        $urlToConverter = $urlToConverter . "?shardKey=" . $document_revision_id;

        $from_extension = empty($from_extension) ? pathinfo($document_uri)["extension"] : trim($from_extension, ".");

        $data = [
            "async" => true,
            "url" => $document_uri,
            "outputtype" => trim($to_extension, "."),
            "filetype" => $from_extension,
            "title" => $document_revision_id . "." . $from_extension,
            "key" => $document_revision_id
        ];

        if ($region !== "") {
            $data["region"] = $region;
        }

        if ($this->appConfig->useDemo()) {
            $data["tenant"] = $this->appConfig->getSystemValue("instanceid", true);
        }

        if ($toForm) {
            $data["pdf"] = [
                "form" => true
            ];
        }

        if (!empty($thumbnail)) {
            $data['thumbnail'] = $thumbnail;
        }

        $opts = [
            "timeout" => self::CONVERT_REQUEST_TIMEOUT,
            "headers" => [
                "Content-type" => "application/json"
            ],
            "body" => json_encode($data)
        ];

        if (!empty($this->appConfig->getDocumentServerSecret())) {
            $now = time();
            $iat = $now;
            $exp = $now + $this->appConfig->getJwtExpiration() * 60;
            $params = [
                "payload" => $data,
                "iat" => $iat,
                "exp" => $exp
            ];
            $token = JWT::encode($params, $this->appConfig->getDocumentServerSecret(), "HS256");
            $opts["headers"][$this->appConfig->jwtHeader()] = "Bearer " . $token;

            $data["iat"] = $iat;
            $data["exp"] = $exp;
            $token = JWT::encode($data, $this->appConfig->getDocumentServerSecret(), "HS256");
            $data["token"] = $token;
            $opts["body"] = json_encode($data);
        }

        // Established before the first request so the overall budget is a
        // true end-to-end deadline, rather than starting only once the first
        // request (which can itself take up to CONVERT_REQUEST_TIMEOUT) has
        // already returned. Every request's own timeout is then capped to
        // whatever is left of this budget (see below), so a slow request
        // can't by itself push the method past the configured deadline -
        // without that cap, a request starting even one second before the
        // deadline could still run for its full CONVERT_REQUEST_TIMEOUT.
        $deadline = microtime(true) + $this->appConfig->getConverterPollTimeout();

        // Set by pollConvertStatus() to the exception behind the most recent
        // transient failure, and cleared on any successful response. If the
        // deadline is reached without DocumentServer ever answering, this is
        // rethrown instead of reporting a generic timeout - see below.
        $lastException = null;

        $opts["timeout"] = min(self::CONVERT_REQUEST_TIMEOUT, max(1, $deadline - microtime(true)));
        $startedAt = microtime(true);
        $responseData = $this->pollConvertStatus($urlToConverter, $opts, $lastException);
        // Always picked from the result just received, so a failure backs off
        // on the very next wait.
        $pollDelay = $lastException === null ? self::CONVERT_POLL_FIRST : self::CONVERT_POLL_INTERVAL;

        while (empty($responseData["endConvert"]) && empty($responseData["error"])) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                break;
            }

            usleep((int)(min($pollDelay, $remaining) * 1000000));

            // Each request is capped to what is left of the budget, so a slow
            // one can't push the method past the deadline. With less than a
            // second left no other request is started: a shorter timeout
            // would end as a connection error instead of the -2 timeout.
            $remaining = $deadline - microtime(true);
            if ($remaining < 1) {
                break;
            }

            $opts["timeout"] = min(self::CONVERT_REQUEST_TIMEOUT, $remaining);
            $responseData = $this->pollConvertStatus($urlToConverter, $opts, $lastException);
            // While DocumentServer is failing (502/503/504, connection errors)
            // keep the original cadence instead of hammering it.
            $pollDelay = $lastException === null && microtime(true) - $startedAt < self::CONVERT_POLL_FAST_FOR
                ? self::CONVERT_POLL_FAST
                : self::CONVERT_POLL_INTERVAL;
        }

        if (empty($responseData["endConvert"]) && empty($responseData["error"])) {
            if ($lastException !== null) {
                // The deadline elapsed while every poll since the last
                // success (or since the start) failed transiently - most
                // commonly a wrong or unreachable DocumentServerInternalUrl,
                // which also surfaces as a connection exception (see
                // isTransientConvertError()). Reporting the generic -2
                // timeout here would read as "DocumentServer is slow" and
                // hide that the real cause is a connection failure, so the
                // underlying exception is rethrown instead.
                throw $lastException;
            }

            // Polling window elapsed with DocumentServer answering normally
            // but never reporting completion or failure - reuse its own "-2
            // Timeout conversion error" code (see processConvServResponceError)
            // so existing callers handle this the same way as a
            // DocumentServer-side timeout.
            $responseData["error"] = -2;
        }

        return $responseData;
    }

    /**
     * Send one /converter request and return its current conversion status.
     * A transient failure (a 502/503/504 response or a connection exception)
     * is treated the same as "not finished yet" rather than aborting the
     * whole conversion - the next poll shortly after just tries again,
     * including for the very first request. Any other error (bad
     * configuration, bad JWT, malformed response, ...) is not transient and
     * is thrown immediately - see isTransientConvertError().
     *
     * @param string $url - /converter URL
     * @param array $opts - request options (body, headers, timeout)
     * @param ?\Exception $lastException - set to the triggering exception on
     *                                     a transient failure, cleared to
     *                                     null on any successful response, so
     *                                     the caller can surface the real
     *                                     cause if DocumentServer never
     *                                     answers before the poll deadline
     *
     * @return array decoded JSON response, or empty array after a transient failure
     */
    private function pollConvertStatus(string $url, array $opts, ?\Exception &$lastException): array {
        try {
            $responseJsonData = $this->request($url, "post", $opts);
        } catch (\Exception $e) {
            if ($this->isTransientConvertError($e)) {
                $this->logger->debug("Converter poll failed transiently, will retry", ["exception" => $e]);
                $lastException = $e;
                return [];
            }
            throw $e;
        }

        $responseData = json_decode($responseJsonData, true);
        if (json_last_error() !== 0) {
            $exc = $this->trans->t("Bad Response. JSON error: " . json_last_error_msg());
            throw new \Exception($exc);
        }

        $lastException = null;
        return $responseData;
    }

    /**
     * Whether an exception from the HTTP client represents a transient
     * failure worth retrying: a 502/503/504 response, or Guzzle's
     * ConnectException (DNS/connect failure, connection timeout) - every
     * supported Nextcloud version's OCP\Http\Client\IClient implementation
     * is Guzzle-backed and throws this for a connection-level failure. That
     * class isn't a guaranteed part of the IClient contract, but the
     * `instanceof` check below degrades safely to false (not transient) if
     * it's ever unavailable or a different exception type is thrown, rather
     * than erroring - so a future implementation change narrows retry
     * coverage instead of breaking. Other exceptions without an HTTP
     * response are not assumed transient, so permanent failures (bad
     * config, DNS failure surfaced as some other exception type, ...)
     * retain their original error instead of becoming a generic timeout.
     *
     * @param \Exception $e - exception thrown by DocumentService::request()
     */
    private function isTransientConvertError(\Exception $e): bool {
        if ($e instanceof ConnectException) {
            return true;
        }

        if (!method_exists($e, 'getResponse') || $e->getResponse() === null) {
            return false;
        }

        return in_array($e->getResponse()->getStatusCode(), [502, 503, 504], true);
    }

    /**
     * Generate an error code table of convertion
     */
    public function processConvServResponceError(int $errorCode): void {
        $errorMessageTemplate = $this->trans->t("Error occurred in the document service");
        $errorMessage = "";

        switch ($errorCode) {
            case -20:
                $errorMessage = $errorMessageTemplate . ": Error encrypt signature";
                break;
            case -8:
                $errorMessage = $errorMessageTemplate . ": Invalid token";
                break;
            case -7:
                $errorMessage = $errorMessageTemplate . ": Error document request";
                break;
            case -6:
                $errorMessage = $errorMessageTemplate . ": Error while accessing the conversion result database";
                break;
            case -5:
                $errorMessage = $errorMessageTemplate . ": Incorrect password";
                break;
            case -4:
                $errorMessage = $errorMessageTemplate . ": Error while downloading the document file to be converted.";
                break;
            case -3:
                $errorMessage = $errorMessageTemplate . ": Conversion error";
                break;
            case -2:
                $errorMessage = $errorMessageTemplate . ": Timeout conversion error";
                break;
            case -1:
                $errorMessage = $errorMessageTemplate . ": Unknown error";
                break;
            case 0:
                break;
            default:
                $errorMessage = $errorMessageTemplate . ": ErrorCode = " . $errorCode;
                break;
        }

        throw new \Exception($errorMessage);
    }

    /**
     * Request health status
     */
    public function healthcheckRequest(): bool {

        $documentServerUrl = $this->appConfig->getDocumentServerInternalUrl();

        if (empty($documentServerUrl)) {
            throw new \Exception($this->trans->t("Nextcloud Office app is not configured. Please contact admin"));
        }

        $urlHealthcheck = $documentServerUrl . "healthcheck";

        $response = $this->request($urlHealthcheck);

        return $response === "true";
    }

    /**
     * Send command
     *
     * @param string $method - type of command
     */
    public function commandRequest(string $method): array {

        $documentServerUrl = $this->appConfig->getDocumentServerInternalUrl();

        if (empty($documentServerUrl)) {
            throw new \Exception($this->trans->t("Nextcloud Office app is not configured. Please contact admin"));
        }

        $urlCommand = $documentServerUrl . "coauthoring/CommandService.ashx";

        $data = [
            "c" => $method
        ];

        $opts = [
            "headers" => [
                "Content-type" => "application/json"
            ],
            "body" => json_encode($data)
        ];

        if (!empty($this->appConfig->getDocumentServerSecret())) {
            $now = time();
            $iat = $now;
            $exp = $now + $this->appConfig->getJwtExpiration() * 60;
            $params = [
                "payload" => $data,
                "iat" => $iat,
                "exp" => $exp
            ];

            $token = JWT::encode($params, $this->appConfig->getDocumentServerSecret(), "HS256");
            $opts["headers"][$this->appConfig->jwtHeader()] = "Bearer " . $token;

            $data["iat"] = $iat;
            $data["exp"] = $exp;
            $token = JWT::encode($data, $this->appConfig->getDocumentServerSecret(), "HS256");
            $data["token"] = $token;
            $opts["body"] = json_encode($data);
        }

        $response = $this->request($urlCommand, "post", $opts);

        $data = json_decode($response, true);

        $this->processCommandServResponceError((int)$data["error"]);

        return $data;
    }

    /**
     * Generate an error code table of command
     *
     * @param string $errorCode - Error code
     */
    public function processCommandServResponceError(int $errorCode): void {
        $errorMessageTemplate = $this->trans->t("Error occurred in the document service");
        $errorMessage = "";

        switch ($errorCode) {
            case 6:
                $errorMessage = $errorMessageTemplate . ": Invalid token";
                break;
            case 5:
                $errorMessage = $errorMessageTemplate . ": Command not correсt";
                break;
            case 3:
                $errorMessage = $errorMessageTemplate . ": Internal server error";
                break;
            case 0:
                return;
            default:
                $errorMessage = $errorMessageTemplate . ": ErrorCode = " . $errorCode;
                break;
        }

        throw new \Exception($errorMessage);
    }

    /**
     * Request to Document Server with turn off verification
     *
     * @param string $url - request address
     * @param string $method - request method
     * @param array $opts - request options
     *
     * @return string
     */
    public function request(string $url, string $method = "get", array $opts = []) {
        $httpClientService = \OCP\Server::get(IClientService::class);
        $client = $httpClientService->newClient();

        if (str_starts_with($url, "https") && $this->appConfig->getVerifyPeerOff()) {
            $opts["verify"] = false;
        }
        if (!array_key_exists("timeout", $opts)) {
            $opts["timeout"] = 60;
        }

        $opts['nextcloud'] = [
            'allow_local_address' => true,
        ];

        $response = match ($method) {
            "post"   => $client->post($url, $opts),
            "delete" => $client->delete($url, $opts),
            "get"    => $client->get($url, $opts),
            default  => throw new \InvalidArgumentException("Unsupported HTTP method: $method"),
        };

        return $response->getBody();
    }

    /**
     * Checking document service location
     */
    public function checkDocServiceUrl(): array {
        $version = null;

        try {
            if (preg_match("/^https:\/\//i", (string) $this->urlGenerator->getAbsoluteURL("/"))
                && preg_match("/^http:\/\//i", $this->appConfig->getDocumentServerUrl())) {
                throw new \Exception($this->trans->t("Mixed Active Content is not allowed. HTTPS address for Nextcloud Office is required."));
            }
        } catch (\Exception $e) {
            $this->logger->error("Protocol on check error", ['exception' => $e]);
            return [$e->getMessage(), $version];
        }

        $secret = $this->appConfig->getDocumentServerSecret();
        if ($secret !== "" && mb_strlen($secret, "UTF-8") < 32) {
            return [$this->trans->t("The secret key must be at least 32 characters long. Generate a new one, for example with \"openssl rand -hex 32\", and set the same key in the Euro-Office DocumentServer and in the Nextcloud Office settings."), $version];
        }

        try {
            $healthcheckResponse = $this->healthcheckRequest();
            if (!$healthcheckResponse) {
                throw new \Exception($this->trans->t("Bad healthcheck status"));
            }
        } catch (\Exception $e) {
            $this->logger->error("healthcheckRequest on check error", ['exception' => $e]);
            return [$e->getMessage(), $version];
        }

        try {
            $commandResponse = $this->commandRequest("version");
            $this->logger->debug("commandRequest on check: " . json_encode($commandResponse), ["app" => self::$appName]);
            if (empty($commandResponse) || !array_key_exists("version", $commandResponse)) {
                throw new \Exception($this->trans->t("Error occurred in the document service"));
            }
            $version = $commandResponse["version"];
            $versionF = floatval($version);
            if ($versionF > 0.0 && $versionF <= 6.0) {
                throw new \Exception($this->trans->t("Not supported version"));
            }
        } catch (\Exception $e) {
            $this->logger->error("commandRequest on check error", ['exception' => $e]);
            return [$e->getMessage(), $version];
        }

        $convertedFileUri = null;
        try {
            $hashUrl = $this->crypt->getHash(["action" => "empty"]);
            $fileUrl = $this->urlGenerator->linkToRouteAbsolute(self::$appName . ".callback.emptyfile", ["doc" => $hashUrl]);
            if (!$this->appConfig->useDemo() && !empty($this->appConfig->getStorageUrl())) {
                $fileUrl = str_replace($this->urlGenerator->getAbsoluteURL("/"), $this->appConfig->getStorageUrl(), $fileUrl);
            }

            $convertedFileUri = $this->getConvertedUri($fileUrl, "docx", "docx", "check_" . random_int(0, mt_getrandmax()));

            if (strcmp($convertedFileUri, (string) $fileUrl) === 0) {
                $this->logger->debug("getConvertedUri skipped", ["app" => self::$appName]);
            }
        } catch (\Exception $e) {
            $this->logger->error("getConvertedUri on check error", ['exception' => $e]);
            return [$e->getMessage(), $version];
        }

        try {
            $this->request($convertedFileUri);
        } catch (\Exception $e) {
            $this->logger->error("Request converted file on check error", ['exception' => $e]);
            return [$e->getMessage(), $version];
        }

        return ["", $version];
    }
}
