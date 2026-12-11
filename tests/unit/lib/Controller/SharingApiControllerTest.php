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
use OCA\Eurooffice\Controller\SharingApiController;
use OCA\Eurooffice\ExtraPermissions;
use OCP\AppFramework\Http;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\Storage\IStorage;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Share\IManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use Psr\Log\LoggerInterface;
use Test\TestCase;

#[CoversClass(SharingApiController::class)]
class SharingApiControllerTest extends TestCase {

    private ExtraPermissions&Stub $extraPermissions;
    private IEventDispatcher&MockObject $eventDispatcher;
    private SharingApiController $controller;

    public function setUp(): void {
        parent::setUp();
        $storage = $this->createStub(IStorage::class);
        $storage->method("instanceOfStorage")->willReturn(false);
        $file = $this->createStub(File::class);
        $file->method("getStorage")->willReturn($storage);
        $this->extraPermissions = $this->createStub(ExtraPermissions::class);
        $this->eventDispatcher = $this->createMock(IEventDispatcher::class);
        $this->controller = $this->createController([$file]);
    }

    /**
     * @param File[] $files - files the user folder finds for any id
     */
    private function createController(array $files): SharingApiController {
        $user = $this->createStub(IUser::class);
        $user->method("getUID")->willReturn("alice");
        $userSession = $this->createStub(IUserSession::class);
        $userSession->method("getUser")->willReturn($user);
        $folder = $this->createStub(interface_exists(IUserFolder::class) ? IUserFolder::class : Folder::class);
        $folder->method("getById")->willReturn($files);
        $root = $this->createStub(IRootFolder::class);
        $root->method("getUserFolder")->willReturn($folder);
        $appConfig = $this->createStub(AppConfig::class);
        $appConfig->method("getAdvanced")->willReturn(true);
        return new SharingApiController(
            "eurooffice",
            $this->createStub(IRequest::class),
            $root,
            $this->createStub(LoggerInterface::class),
            $userSession,
            $this->createStub(IManager::class),
            $appConfig,
            $this->extraPermissions,
            $this->eventDispatcher
        );
    }

    /**
     * Setting advanced permissions logs the share, the file and the new permissions.
     */
    public function testSetSharesLogsPermissions(): void {
        $this->extraPermissions->method("setExtra")->willReturn(true);
        $this->eventDispatcher->expects($this->once())->method("dispatchTyped")->willReturnCallback(function (CriticalActionPerformedEvent $event): void {
            $this->assertSame("Euro-Office advanced permissions of share %s on file %s were set to %s", $event->getLogMessage());
            $this->assertSame(["shareId" => "ocinternal:12", "fileId" => 42, "permissions" => 4], $event->getParameters());
            $this->assertOperation(Operation::SharePermissionsUpdated, $event);
        });

        $this->controller->setShares(0, "ocinternal:12", 42, 4);
    }

    /**
     * Nothing is logged when the permissions could not be stored.
     */
    public function testSetSharesFailureLogsNothing(): void {
        $this->extraPermissions->method("setExtra")->willReturn(false);
        $this->eventDispatcher->expects($this->never())->method("dispatchTyped");

        $this->controller->setShares(0, "ocinternal:12", 42, 4);
    }

    /**
     * A file the user cannot see is a bad request, for reading and for setting permissions.
     */
    public function testUnknownFileIsBadRequest(): void {
        $controller = $this->createController([]);
        $this->eventDispatcher->expects($this->never())->method("dispatchTyped");

        $this->assertSame(Http::STATUS_BAD_REQUEST, $controller->getShares(42)->getStatus());
        $this->assertSame(Http::STATUS_BAD_REQUEST, $controller->setShares(0, "12", 42, 4)->getStatus());
    }

    private function assertOperation(Operation $operation, CriticalActionPerformedEvent $event): void {
        if (method_exists($event, "getOperation")) {
            $this->assertSame($operation->value, $event->getOperation());
        }
    }
}
