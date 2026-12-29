<?php

declare(strict_types=1);

/**
 *
 * SPDX-FileCopyrightText: 2026 Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 */

namespace OCA\Eurooffice\Tests\Unit\Controller;

use OCA\Eurooffice\AppConfig;
use OCA\Eurooffice\Controller\EditorController;
use OCA\Eurooffice\Crypt;
use OCA\Eurooffice\DocumentService;
use OCA\Eurooffice\EmailManager;
use OCA\Eurooffice\FileUtility;
use OCA\Eurooffice\KeyManager;
use OCP\App\IAppManager;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\IAvatarManager;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Share\IManager;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\LoggerInterface;
use Test\TestCase;

#[CoversClass(EditorController::class)]
class EditorControllerTest extends TestCase {

    /**
     * Choosing a data source for a linked object posts only the file path
     * (OCA.Eurooffice.editorReferenceSource), so the controller must find the file without referenceData.
     */
    public function testReferenceFindsTheSourceByPathAlone(): void {
        $user = $this->createStub(IUser::class);
        $user->method("getUID")->willReturn("alice");
        $userSession = $this->createStub(IUserSession::class);
        $userSession->method("getUser")->willReturn($user);

        $file = $this->createStub(File::class);
        $file->method("getId")->willReturn(42);
        $file->method("getName")->willReturn("source.xlsx");
        $file->method("getPath")->willReturn("/alice/files/Documents/source.xlsx");
        $file->method("isReadable")->willReturn(true);
        $folder = $this->createStub(interface_exists(IUserFolder::class) ? IUserFolder::class : Folder::class);
        $folder->method("nodeExists")->willReturnMap([["Documents/source.xlsx", true]]);
        $folder->method("get")->willReturnMap([["Documents/source.xlsx", $file]]);
        $folder->method("getRelativePath")
            ->willReturnMap([["/alice/files/Documents/source.xlsx", "/Documents/source.xlsx"]]);
        $root = $this->createStub(IRootFolder::class);
        $root->method("getUserFolder")->willReturn($folder);

        $appConfig = $this->createStub(AppConfig::class);
        $appConfig->method("isUserAllowedToUse")->willReturn(true);
        $appConfig->method("getSystemValue")->willReturnMap([["instanceid", true, "oc1234"]]);
        $appConfig->method("getDocumentServerSecret")->willReturn("");
        $fileUtility = $this->createStub(FileUtility::class);
        $fileUtility->method("getKey")->willReturn("key42");
        $crypt = $this->createStub(Crypt::class);
        $crypt->method("getHash")->willReturn("hash42");
        $urlGenerator = $this->createStub(IURLGenerator::class);
        $urlGenerator->method("linkToRouteAbsolute")->willReturn("https://cloud.example/download?doc=hash42");
        $trans = $this->createStub(IL10N::class);
        $trans->method("t")->willReturnArgument(0);

        $controller = new EditorController(
            "eurooffice",
            $this->createStub(IRequest::class),
            $root,
            $userSession,
            $this->createStub(IUserManager::class),
            $urlGenerator,
            $trans,
            $this->createStub(LoggerInterface::class),
            $appConfig,
            $crypt,
            $this->createStub(IManager::class),
            $this->createStub(IGroupManager::class),
            $fileUtility,
            $this->createStub(IAvatarManager::class),
            $this->createStub(EmailManager::class),
            $this->createStub(DocumentService::class),
            $this->createStub(KeyManager::class),
            null,
            null,
            $this->createStub(IInitialState::class),
            $this->createStub(IAppManager::class),
            $this->createStub(IEventDispatcher::class),
        );

        $data = $controller->reference(path: "Documents/source.xlsx")->getData();

        $this->assertSame([
            "fileType" => "xlsx",
            "path" => "/Documents/source.xlsx",
            "key" => "key42",
            "referenceData" => [
                "fileKey" => "42",
                "instanceId" => "oc1234",
            ],
            "url" => "https://cloud.example/download?doc=hash42",
        ], $data);
    }
}
