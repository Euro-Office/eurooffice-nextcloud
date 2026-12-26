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
use OCP\Lock\LockedException;
use OCP\Share\IManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function testSaveReplacesTheChosenFileAlsoWhereCreatingIsNotAllowed(): void {
        $this->documentService->method("request")->willReturn("content");
        $file = $this->file(77, "report.pdf");
        $file->expects($this->once())->method("putContent")->with("content");
        $this->folder->method("nodeExists")->willReturn(true);
        $this->folder->method("get")->with("report.pdf")->willReturn($file);
        $this->folder->expects($this->never())->method("newFile");

        $data = $this->controller->save("report.pdf", "/Letters", self::URL, 77, 42)->getData();

        $this->assertSame(77, $data["id"]);
    }

    #[DataProvider("notReplacedProvider")]
    public function testSaveLeavesAnyOtherFileAlone(?int $replaceId, ?int $openFileId): void {
        $this->allowCreating();
        $this->documentService->method("request")->willReturn("content");
        $file = $this->file(77, "report.pdf");
        $file->expects($this->never())->method("putContent");
        $this->folder->method("nodeExists")->willReturn(true);
        $this->folder->method("get")->willReturn($file);
        $this->expectNumberedCopy();

        $data = $this->controller->save("report.pdf", "/Letters", self::URL, $replaceId, $openFileId)->getData();

        $this->assertSame("report (2).pdf", $data["name"]);
    }

    public static function notReplacedProvider(): array {
        return [
            "nothing chosen" => [null, 42],
            "another file got the name" => [76, 42],
            "the open document" => [77, 77],
            "the open document is unknown" => [77, null],
            "the open document has no id" => [77, 0],
        ];
    }

    public function testSaveLeavesAFileAloneThatGotTheNameDuringTheDownload(): void {
        $this->allowCreating();
        $chosen = $this->file(77, "report.pdf");
        $other = $this->file(78, "report.pdf");
        $chosen->expects($this->never())->method("putContent");
        $other->expects($this->never())->method("putContent");
        $current = $chosen;
        $this->folder->method("nodeExists")->willReturn(true);
        $this->folder->method("get")->willReturnCallback(function () use (&$current): File {
            return $current;
        });
        $this->documentService->method("request")->willReturnCallback(function () use (&$current, $other): string {
            $current = $other;
            return "content";
        });
        $this->expectNumberedCopy();

        $data = $this->controller->save("report.pdf", "/Letters", self::URL, 77, 42)->getData();

        $this->assertSame("report (2).pdf", $data["name"]);
    }

    public function testSaveNeverReplacesAFileWithNothing(): void {
        $this->documentService->method("request")->willReturn("");
        $file = $this->file(77, "report.pdf");
        $file->expects($this->never())->method("putContent");
        $this->folder->method("nodeExists")->willReturn(true);
        $this->folder->method("get")->willReturn($file);

        $data = $this->controller->save("report.pdf", "/Letters", self::URL, 77, 42)->getData();

        $this->assertSame(["error" => "Download failed"], $data);
    }

    public function testSaveReportsWhenTheChosenFileIsLocked(): void {
        $this->documentService->method("request")->willReturn("content");
        $file = $this->file(77, "report.pdf");
        $file->method("putContent")->willThrowException(new LockedException("report.pdf"));
        $this->folder->method("nodeExists")->willReturn(true);
        $this->folder->method("get")->willReturn($file);

        $data = $this->controller->save("report.pdf", "/Letters", self::URL, 77, 42)->getData();

        $this->assertSame(["error" => "The file is locked and cannot be replaced"], $data);
    }

    public function testSaveRefusesToReplaceAFileTheUserCannotChange(): void {
        $file = $this->file(77, "report.pdf", false);
        $file->expects($this->never())->method("putContent");
        $this->folder->method("nodeExists")->willReturn(true);
        $this->folder->method("get")->willReturn($file);
        $this->documentService->expects($this->never())->method("request");

        $data = $this->controller->save("report.pdf", "/Letters", self::URL, 77, 42)->getData();

        $this->assertSame(["error" => "Not permitted"], $data);
    }

    private function expectNumberedCopy(): void {
        $this->folder->method("getNonExistingName")->willReturn("report (2).pdf");
        $this->folder->expects($this->once())->method("newFile")
            ->with("report (2).pdf", "content")
            ->willReturn($this->file(90, "report (2).pdf"));
    }

    private function allowCreating(): void {
        $this->folder->method("isCreatable")->willReturn(true);
        $this->folder->method("isUpdateable")->willReturn(true);
    }

    private function file(int $id, string $name, bool $updateable = true): File&MockObject {
        $info = $this->createStub(FileInfo::class);
        $info->method("getId")->willReturn($id);
        $info->method("getName")->willReturn($name);
        $info->method("getMountPoint")->willReturn($this->createStub(IMountPoint::class));

        $file = $this->createMock(File::class);
        $file->method("getId")->willReturn($id);
        $file->method("isUpdateable")->willReturn($updateable);
        $file->method("getFileInfo")->willReturn($info);

        return $file;
    }
}
