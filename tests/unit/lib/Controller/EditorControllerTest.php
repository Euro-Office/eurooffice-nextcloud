<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Eurooffice\Tests\Unit\Controller;

use OC\Files\FileInfo;
use OC\Files\Node\File;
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
use OCP\Files\Folder;
use OCP\Files\GenericFileException;
use OCP\Files\IFilenameValidator;
use OCP\Files\InvalidCharacterInPathException;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMountPoint;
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
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[CoversClass(EditorController::class)]
class EditorControllerTest extends TestCase {

    private const URL = "https://office.example.com/cache/report.pdf";

    private Folder&MockObject $folder;
    private DocumentService&MockObject $documentService;
    private IFilenameValidator&Stub $filenameValidator;
    private EditorController $controller;

    protected function setUp(): void {
        $this->folder = $this->createMock(Folder::class);
        $this->documentService = $this->createMock(DocumentService::class);
        $this->filenameValidator = $this->createStub(IFilenameValidator::class);

        $user = $this->createStub(IUser::class);
        $user->method("getUID")->willReturn("alice");
        $userSession = $this->createStub(IUserSession::class);
        $userSession->method("getUser")->willReturn($user);

        $userFolder = $this->createStub(Folder::class);
        $userFolder->method("get")->willReturn($this->folder);
        $root = $this->createStub(IRootFolder::class);
        $root->method("getUserFolder")->willReturn($userFolder);

        $appConfig = $this->createStub(AppConfig::class);
        $appConfig->method("isUserAllowedToUse")->willReturn(true);
        $appConfig->method("getDocumentServerUrl")->willReturn("https://office.example.com/");
        $appConfig->method("replaceDocumentServerUrlToInternal")->willReturnArgument(0);

        $trans = $this->createStub(IL10N::class);
        $trans->method("t")->willReturnArgument(0);

        $this->controller = new EditorController(
            "eurooffice",
            $this->createStub(IRequest::class),
            $root,
            $userSession,
            $this->createStub(IUserManager::class),
            $this->createStub(IURLGenerator::class),
            $trans,
            $this->createStub(LoggerInterface::class),
            $appConfig,
            $this->createStub(Crypt::class),
            $this->createStub(IManager::class),
            $this->createStub(IGroupManager::class),
            $this->createStub(FileUtility::class),
            $this->createStub(IAvatarManager::class),
            $this->createStub(EmailManager::class),
            $this->documentService,
            $this->createStub(KeyManager::class),
            null,
            null,
            $this->createStub(IInitialState::class),
            $this->createStub(IAppManager::class),
            $this->createStub(IEventDispatcher::class),
            $this->filenameValidator,
        );
    }

    public function testSaveCreatesTheCopyUnderAFreeNameInOneStep(): void {
        $this->allowCreating();
        $this->documentService->method("request")->with(self::URL)->willReturn("content");
        $this->folder->method("getNonExistingName")->with("report.pdf")->willReturn("report (2).pdf");
        $this->folder->expects($this->once())->method("newFile")
            ->with("report (2).pdf", "content")
            ->willReturn($this->file(77, "report (2).pdf"));

        $data = $this->controller->save("report.pdf", "/Letters", self::URL)->getData();

        $this->assertSame("report (2).pdf", $data["name"]);
    }

    public function testSaveRefusesAnInvalidNameBeforeTheDownload(): void {
        $this->allowCreating();
        $this->filenameValidator->method("validateFilename")
            ->willThrowException(new InvalidCharacterInPathException('"/" is not allowed'));
        $this->documentService->expects($this->never())->method("request");
        $this->folder->expects($this->never())->method("newFile");

        $data = $this->controller->save("../report.pdf", "/Letters", self::URL)->getData();

        $this->assertSame(["error" => '"/" is not allowed'], $data);
    }

    public function testSaveReportsWhenTheContentCannotBeWritten(): void {
        $this->allowCreating();
        $this->documentService->method("request")->willReturn("content");
        $this->folder->method("getNonExistingName")->willReturnArgument(0);
        // What a full quota gives
        $this->folder->method("newFile")->willThrowException(new GenericFileException("file_put_contents failed"));

        $data = $this->controller->save("report.pdf", "/Letters", self::URL)->getData();

        $this->assertSame(["error" => "Can't create file"], $data);
    }

    private function allowCreating(): void {
        $this->folder->method("isCreatable")->willReturn(true);
        $this->folder->method("isUpdateable")->willReturn(true);
    }

    private function file(int $id, string $name): File&MockObject {
        $info = $this->createStub(FileInfo::class);
        $info->method("getId")->willReturn($id);
        $info->method("getName")->willReturn($name);
        $info->method("getMountPoint")->willReturn($this->createStub(IMountPoint::class));

        $file = $this->createMock(File::class);
        $file->method("getId")->willReturn($id);
        $file->method("getFileInfo")->willReturn($info);

        return $file;
    }
}
