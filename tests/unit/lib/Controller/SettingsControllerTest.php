<?php

declare(strict_types=1);

/**
 *
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 */

namespace OCA\Eurooffice\Tests\Unit\Controller;

use OCA\Eurooffice\AppConfig;
use OCA\Eurooffice\AuditLog\Operation;
use OCA\Eurooffice\Controller\SettingsController;
use OCA\Eurooffice\DocumentService;
use OCP\AppFramework\Http\DataResponse;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Preview\IMimeIconProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use Test\TestCase;

#[CoversClass(SettingsController::class)]
class SettingsControllerTest extends TestCase {

    private AppConfig&Stub $appConfig;
    private SettingsController $controller;
    /** @var list<CriticalActionPerformedEvent> */
    private array $events = [];

    public function setUp(): void {
        parent::setUp();
        $this->appConfig = $this->createStub(AppConfig::class);
        $eventDispatcher = $this->createStub(IEventDispatcher::class);
        $eventDispatcher->method("dispatchTyped")->willReturnCallback(function (CriticalActionPerformedEvent $event): void {
            $this->events[] = $event;
        });
        $documentService = $this->createStub(DocumentService::class);
        $documentService->method("checkDocServiceUrl")->willReturn(["", "9.0.0"]);
        $this->controller = new SettingsController(
            "eurooffice",
            $this->createStub(IRequest::class),
            $this->createStub(IURLGenerator::class),
            $this->createStub(IL10N::class),
            $this->appConfig,
            $this->createStub(IMimeIconProvider::class),
            $documentService,
            $eventDispatcher
        );
    }

    /**
     * Saving the address logs the stored addresses and whether the secret changed, never the secret.
     */
    public function testSaveAddressLogsServerSettings(): void {
        $this->appConfig->method("selectDemo")->willReturn(true);
        $this->appConfig->method("getDocumentServerSecret")->willReturnOnConsecutiveCalls("old-secret", "new-secret", "new-secret");
        $this->appConfig->method("getDocumentServerUrl")->willReturn("https://docs.example.com/");
        $this->appConfig->method("getDocumentServerInternalUrl")->willReturn("");
        $this->appConfig->method("getStorageUrl")->willReturn("https://cloud.example.com/");
        $this->appConfig->method("getVerifyPeerOff")->willReturn(true);

        $this->controller->saveAddress("https://docs.example.com/", "", "https://cloud.example.com/", true, "new-secret", "Authorization", false);

        $this->assertCount(1, $this->events);
        $this->assertSame([
            "documentServerUrl" => "https://docs.example.com/",
            "documentServerInternalUrl" => "",
            "storageUrl" => "https://cloud.example.com/",
            "verifyPeerOff" => "yes",
            "demo" => "no",
            "secretChanged" => "yes",
        ], $this->events[0]->getParameters());
        $this->assertNotContains("new-secret", $this->events[0]->getParameters());
        $this->assertOperation(Operation::ServerSettingsUpdated, $this->events[0]);
    }

    /**
     * Saving common settings logs the editor groups and the sharing setting.
     */
    public function testSaveCommonLogsAccessSettings(): void {
        $this->controller->saveCommon([], [], true, false, false, true, false, false, false, true, true, false, true, false, false, "markup", "default-dark", "", ["admin", "editors"]);

        $this->assertCount(1, $this->events);
        $this->assertSame([
            "limitGroups" => "admin, editors",
            "enableSharing" => "no",
        ], $this->events[0]->getParameters());
        $this->assertOperation(Operation::CommonSettingsUpdated, $this->events[0]);
    }

    public function testSaveCommonStoresNewFileFormat(): void {
        $appConfig = $this->createMock(AppConfig::class);
        $appConfig->expects($this->once())->method("setNewFileFormat")->with("odf");
        $controller = new SettingsController(
            "eurooffice",
            $this->createStub(IRequest::class),
            $this->createStub(IURLGenerator::class),
            $this->createStub(IL10N::class),
            $appConfig,
            $this->createStub(IMimeIconProvider::class),
            $this->createStub(DocumentService::class),
            $this->createStub(IEventDispatcher::class)
        );

        $controller->saveCommon([], [], true, false, false, true, false, false, false, true, true, false, true, false, false, "markup", "default-dark", "", [], "odf");
    }

    public function testSaveCommonKeepsNewFileFormatWhenNotSent(): void {
        $appConfig = $this->createMock(AppConfig::class);
        $appConfig->expects($this->never())->method("setNewFileFormat");
        $controller = new SettingsController(
            "eurooffice",
            $this->createStub(IRequest::class),
            $this->createStub(IURLGenerator::class),
            $this->createStub(IL10N::class),
            $appConfig,
            $this->createStub(IMimeIconProvider::class),
            $this->createStub(DocumentService::class),
            $this->createStub(IEventDispatcher::class)
        );

        $controller->saveCommon([], [], true, false, false, true, false, false, false, true, true, false, true, false, false, "markup", "default-dark", "", []);
    }

    /**
     * Saving security settings logs the switches, never the watermark text.
     */
    public function testSaveSecurityLogsSwitchesWithoutWatermarkText(): void {
        $this->controller->saveSecurity(["enabled" => "true", "text" => "Confidential"], false, true, "all");

        $this->assertCount(1, $this->events);
        $this->assertSame([
            "watermarkEnabled" => "yes",
            "plugins" => "no",
            "macros" => "yes",
            "protection" => "all",
        ], $this->events[0]->getParameters());
        $this->assertNotContains("Confidential", $this->events[0]->getParameters());
        $this->assertOperation(Operation::SecuritySettingsUpdated, $this->events[0]);
    }

    public function testSaveCommonStoresLocalSessionSettings(): void {
        $appConfig = $this->createMock(AppConfig::class);
        $appConfig->expects($this->once())->method("setLocalSessionEnabled")->with(false);
        $appConfig->expects($this->once())->method("setLocalSessionMaxSize")->with(10485760);
        $appConfig->expects($this->once())->method("setLocalSessionForceE2ee")->with(false);

        $response = $this->saveCommon($this->makeController($appConfig), [false, 10485760, false]);

        $this->assertInstanceOf(DataResponse::class, $response);
    }

    public function testSaveCommonKeepsLocalSessionDefaultsForOldClients(): void {
        $appConfig = $this->createMock(AppConfig::class);
        $appConfig->expects($this->once())->method("setLocalSessionEnabled")->with(true);
        $appConfig->expects($this->once())->method("setLocalSessionMaxSize")->with(AppConfig::LOCAL_SESSION_DEFAULT_MAX_SIZE);
        $appConfig->expects($this->once())->method("setLocalSessionForceE2ee")->with(true);

        $this->saveCommon($this->makeController($appConfig));
    }

    private function makeController(AppConfig&MockObject $appConfig): SettingsController {
        return new SettingsController(
            "eurooffice",
            $this->createStub(IRequest::class),
            $this->createStub(IURLGenerator::class),
            $this->createStub(IL10N::class),
            $appConfig,
            $this->createStub(IMimeIconProvider::class),
            $this->createStub(DocumentService::class),
            $this->createStub(IEventDispatcher::class)
        );
    }

    private function saveCommon(SettingsController $controller, array $localSession = []): DataResponse {
        return $controller->saveCommon(
            ["docx" => true],
            ["docx" => true],
            true,
            false,
            false,
            false,
            true,
            false,
            true,
            true,
            false,
            false,
            false,
            false,
            true,
            "original",
            "theme-light",
            "",
            [],
            null,
            ...$localSession
        );
    }

    private function assertOperation(Operation $operation, CriticalActionPerformedEvent $event): void {
        if (method_exists($event, "getOperation")) {
            $this->assertSame($operation->value, $event->getOperation());
        }
    }
}
