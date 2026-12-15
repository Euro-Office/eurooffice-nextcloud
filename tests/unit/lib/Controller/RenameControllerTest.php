<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or an Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Eurooffice\Tests\Unit\Controller;

use Exception;
use OCA\Eurooffice\AppConfig;
use OCA\Eurooffice\Controller\RenameController;
use OCA\Eurooffice\DocumentService;
use OCA\Eurooffice\FileRenamer;
use OCA\Eurooffice\FileUtility;
use OCP\AppFramework\Http;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\InvalidPathException;
use OCP\Files\IRootFolder;
use OCP\Files\IFilenameValidator;
use OCP\Files\IUserFolder;
use OCP\Files\Lock\ILockManager;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Mount\IMovableMount;
use OCP\Files\NotPermittedException;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Lock\LockedException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[CoversClass(RenameController::class)]
class RenameControllerTest extends TestCase {

    private const KEY = "instance_0A1B2C3D-4E5F-4A6B-8C7D-9E0F1A2B3C4D";

    private AppConfig&MockObject $appConfig;
    private IUserSession&MockObject $userSession;
    private Folder&MockObject $userFolder;
    private FileRenamer&MockObject $renamer;
    private FileUtility&MockObject $fileUtility;
    private DocumentService&MockObject $documentService;
    private IMountPoint $mount;
    private File&MockObject $file;

    protected function setUp(): void {
        parent::setUp();

        $this->appConfig = $this->createMock(AppConfig::class);
        $this->appConfig->method("isUserAllowedToUse")->willReturn(true);

        $user = $this->createStub(IUser::class);
        $user->method("getUID")->willReturn("alice");
        $this->userSession = $this->createMock(IUserSession::class);
        $this->userSession->method("getUser")->willReturn($user);

        $this->mount = $this->createStub(IMountPoint::class);
        $this->mount->method("getMountPoint")->willReturn("/alice/files/");

        $this->file = $this->file("Report.docx");
        $this->userFolder = $this->userFolderMock();
        $this->userFolder->method("getById")->willReturnCallback(fn (int $id) => $id === 42 ? [$this->file] : []);
        $this->userFolder->method("getRelativePath")->willReturnCallback(
            fn (string $path) => substr($path, strlen("/alice/files"))
        );

        $this->renamer = $this->createMock(FileRenamer::class);
        $this->fileUtility = $this->createMock(FileUtility::class);
        $this->fileUtility->method("findKey")->willReturn(self::KEY);
        $this->documentService = $this->createMock(DocumentService::class);
    }

    /**
     * Nextcloud 36 declares IRootFolder::getUserFolder(): IUserFolder
     */
    private function userFolderMock(): Folder&MockObject {
        return $this->createMock(interface_exists(IUserFolder::class) ? IUserFolder::class : Folder::class);
    }

    private function file(string $name): File&MockObject {
        $file = $this->createMock(File::class);
        $file->method("getId")->willReturn(42);
        $file->method("getName")->willReturn($name);
        $file->method("getPath")->willReturn("/alice/files/Documents/" . $name);
        $file->method("getMountPoint")->willReturn($this->mount);

        return $file;
    }

    private function trans(): IL10N {
        $trans = $this->createStub(IL10N::class);
        $trans->method("t")->willReturnCallback(fn (string $text, array $parameters = []) => vsprintf($text, $parameters));

        return $trans;
    }

    private function controller(?FileRenamer $renamer = null): RenameController {
        $root = $this->createStub(IRootFolder::class);
        $root->method("getUserFolder")->willReturn($this->userFolder);

        return new RenameController(
            "eurooffice",
            $this->createStub(IRequest::class),
            $root,
            $this->userSession,
            $this->trans(),
            $this->createStub(LoggerInterface::class),
            $this->appConfig,
            $this->fileUtility,
            $this->documentService,
            $renamer ?? $this->renamer,
        );
    }

    /**
     * The command service gets the key that the editor config uses
     */
    private function expectTitleSent(string $title): void {
        $this->documentService->expects($this->once())
            ->method("commandRequest")
            ->with("meta", DocumentService::generateRevisionId(self::KEY), ["title" => $title])
            ->willReturn(["error" => 0]);
    }

    public function testRenameSendsTheNewName(): void {
        $renamed = $this->file("Plan.docx");
        $this->renamer->method("canRename")->willReturn(true);
        $this->renamer->expects($this->once())->method("isLockedByOthers")->with($this->file, "alice")->willReturn(false);
        $this->renamer->method("buildName")->with($this->file, "Plan")->willReturn("Plan.docx");
        $this->renamer->expects($this->once())->method("rename")->with($this->file, "Plan.docx")->willReturn($renamed);
        $this->expectTitleSent("Plan.docx");

        $response = $this->controller()->rename(42, "Plan");

        $this->assertSame(Http::STATUS_OK, $response->getStatus());
        $this->assertSame([
            "name" => "Plan.docx",
            "path" => "/Documents/Plan.docx",
            "titleSent" => true,
        ], $response->getData());
    }

    /**
     * The editors get the name the file got, not the typed one
     */
    public function testRenameToAFreeNameSendsThatName(): void {
        $renamed = $this->file("Plan (2).docx");
        $this->renamer->method("canRename")->willReturn(true);
        $this->renamer->method("buildName")->willReturn("Plan.docx");
        $this->renamer->method("rename")->willReturn($renamed);
        $this->expectTitleSent("Plan (2).docx");

        $response = $this->controller()->rename(42, "Plan");

        $this->assertSame(Http::STATUS_OK, $response->getStatus());
        $this->assertSame("Plan (2).docx", $response->getData()["name"]);
        $this->assertSame("A file with this name already exists. The file was renamed to \"Plan (2).docx\".", $response->getData()["message"]);
    }

    public function testFailingTitleDoesNotFailTheRename(): void {
        $this->renamer->method("canRename")->willReturn(true);
        $this->renamer->method("buildName")->willReturn("Plan.docx");
        $this->renamer->expects($this->once())->method("rename")->willReturn($this->file("Plan.docx"));
        $this->documentService->expects($this->once())
            ->method("commandRequest")
            ->willThrowException(new Exception("Document Server unreachable"));

        $response = $this->controller()->rename(42, "Plan");

        $this->assertSame(Http::STATUS_OK, $response->getStatus());
        $this->assertSame("Plan.docx", $response->getData()["name"]);
        $this->assertFalse($response->getData()["titleSent"]);
    }

    /**
     * Without a document key no editor has the file open. None is created just to
     * send the title, and the editor is told that it was not sent.
     */
    public function testNoTitleWithoutDocumentKey(): void {
        $this->fileUtility = $this->createMock(FileUtility::class);
        $this->fileUtility->expects($this->once())->method("findKey")->willReturn(null);
        $this->fileUtility->expects($this->never())->method("getKey");
        $this->renamer->method("canRename")->willReturn(true);
        $this->renamer->method("buildName")->willReturn("Plan.docx");
        $this->renamer->method("rename")->willReturn($this->file("Plan.docx"));
        $this->documentService->expects($this->never())->method("commandRequest");

        $response = $this->controller()->rename(42, "Plan");

        $this->assertSame(Http::STATUS_OK, $response->getStatus());
        $this->assertSame("Plan.docx", $response->getData()["name"]);
        $this->assertFalse($response->getData()["titleSent"]);
    }

    /**
     * Each case: how the renamer fails, expected status, expected message
     */
    public static function failureProvider(): array {
        return [
            "locked by someone else" => ["isLockedByOthers", null, Http::STATUS_LOCKED, "The file is locked and cannot be renamed"],
            "invalid name" => ["buildName", new InvalidPathException("\"Plan:\" contains \":\", which is not allowed"), Http::STATUS_BAD_REQUEST, "\"Plan:\" contains \":\", which is not allowed"],
            "locked" => ["rename", new LockedException("/alice/files/Documents/Report.docx"), Http::STATUS_LOCKED, "The file is locked and cannot be renamed"],
            "refused by the storage" => ["rename", new NotPermittedException("Could not move"), Http::STATUS_FORBIDDEN, "You do not have permission to rename this file"],
            "invalid path" => ["rename", new InvalidPathException(), Http::STATUS_BAD_REQUEST, "Invalid filename"],
            "free name not valid" => ["rename", new InvalidPathException("A file with this name already exists. Choose another name."), Http::STATUS_BAD_REQUEST, "A file with this name already exists. Choose another name."],
            "unexpected error" => ["rename", new Exception("Storage not available"), Http::STATUS_INTERNAL_SERVER_ERROR, "The file could not be renamed"],
        ];
    }

    /**
     * After a failure the editors get the current name, which replaces the typed one
     */
    #[DataProvider("failureProvider")]
    public function testFailureSendsTheCurrentName(string $failingStep, ?Exception $exception, int $status, string $error): void {
        $this->renamer->method("canRename")->willReturn(true);
        $this->renamer->method("isLockedByOthers")->willReturn($failingStep === "isLockedByOthers");
        if ($failingStep === "buildName") {
            $this->renamer->method("buildName")->willThrowException($exception);
        } else {
            $this->renamer->method("buildName")->willReturn("Plan.docx");
        }
        if ($failingStep === "rename") {
            $this->renamer->method("rename")->willThrowException($exception);
        } else {
            $this->renamer->expects($this->never())->method("rename");
        }
        $this->expectTitleSent("Report.docx");

        $response = $this->controller()->rename(42, "Plan");

        $this->assertSame($status, $response->getStatus());
        $this->assertSame([
            "error" => $error,
            "name" => "Report.docx",
            "titleSent" => true,
        ], $response->getData());
    }

    public function testFailureWithFailingTitle(): void {
        $this->renamer->method("canRename")->willReturn(true);
        $this->renamer->method("isLockedByOthers")->willReturn(true);
        $this->documentService->method("commandRequest")->willThrowException(new Exception("Document Server unreachable"));

        $response = $this->controller()->rename(42, "Plan");

        $this->assertSame(Http::STATUS_LOCKED, $response->getStatus());
        $this->assertFalse($response->getData()["titleSent"]);
    }

    /**
     * Another request renamed the file after this one found it. The editors get
     * the name it has now, not the one it had then.
     */
    public function testFailureSendsTheNameTheFileHasNow(): void {
        $renamedMeanwhile = $this->file("Budget.docx");
        $this->userFolder = $this->userFolderMock();
        $this->userFolder->method("getById")->willReturnOnConsecutiveCalls([$this->file], [$renamedMeanwhile]);
        $this->renamer->method("canRename")->willReturn(true);
        $this->renamer->method("buildName")->willReturn("Plan.docx");
        $this->renamer->method("rename")->willThrowException(new NotPermittedException("Could not move"));
        $this->expectTitleSent("Budget.docx");

        $response = $this->controller()->rename(42, "Plan");

        $this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
        $this->assertSame("Budget.docx", $response->getData()["name"]);
    }

    /**
     * The file is gone, or no longer in the same place: there is no name to send
     */
    public function testFailureWhenTheFileIsGone(): void {
        $this->userFolder = $this->userFolderMock();
        $this->userFolder->method("getById")->willReturnOnConsecutiveCalls([$this->file], []);
        $this->renamer->method("canRename")->willReturn(true);
        $this->renamer->method("buildName")->willReturn("Plan.docx");
        $this->renamer->method("rename")->willThrowException(new NotPermittedException("Could not move"));
        $this->documentService->expects($this->never())->method("commandRequest");

        $response = $this->controller()->rename(42, "Plan");

        $this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
        $this->assertSame([
            "error" => "You do not have permission to rename this file",
            "titleSent" => false,
        ], $response->getData());
    }

    /**
     * Someone who may not rename the file, for example with a direct request from
     * a read-only user, must not change the title in the other editors
     */
    public function testNoPermissionSendsNothing(): void {
        $this->renamer->method("canRename")->willReturn(false);
        $this->renamer->expects($this->never())->method("isLockedByOthers");
        $this->renamer->expects($this->never())->method("rename");
        $this->fileUtility->expects($this->never())->method("findKey");
        $this->documentService->expects($this->never())->method("commandRequest");

        $response = $this->controller()->rename(42, "Plan");

        $this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
        $this->assertSame(["error" => "You do not have permission to rename this file"], $response->getData());
    }

    /**
     * Renaming the root of a received share renames only this user's mount of it,
     * so its name must not go to the editors of the owner and the other recipients
     */
    public function testRootOfAShareIsNotRenamed(): void {
        $parent = $this->createStub(Folder::class);
        $parent->method("isCreatable")->willReturn(true);
        $parent->method("getNonExistingName")->willReturnArgument(0);
        $this->file = $this->createMock(File::class);
        $this->file->method("getId")->willReturn(42);
        $this->file->method("getName")->willReturn("Report.docx");
        $this->file->method("getExtension")->willReturn("docx");
        $this->file->method("getParent")->willReturn($parent);
        $this->file->method("getInternalPath")->willReturn("");
        $this->file->method("getMountPoint")->willReturn($this->createMockForIntersectionOfInterfaces([IMountPoint::class, IMovableMount::class]));
        $this->file->method("isUpdateable")->willReturn(true);
        $this->file->method("isDeletable")->willReturn(true);
        $this->file->expects($this->never())->method("move");
        $this->fileUtility->expects($this->never())->method("findKey");
        $this->documentService->expects($this->never())->method("commandRequest");
        $lockManager = $this->createStub(ILockManager::class);
        $lockManager->method("runInScope")->willReturnCallback(fn ($context, callable $callback) => $callback());
        $renamer = new FileRenamer($this->createStub(IFilenameValidator::class), $lockManager, $this->trans());

        $response = $this->controller($renamer)->rename(42, "Plan");

        $this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
        $this->assertSame(["error" => "You do not have permission to rename this file"], $response->getData());
    }

    public function testUnknownFile(): void {
        $this->renamer->expects($this->never())->method("rename");
        $this->documentService->expects($this->never())->method("commandRequest");

        $response = $this->controller()->rename(7, "Plan");

        $this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
        $this->assertSame(["error" => "File not found"], $response->getData());
    }

    public function testFolderIsNotRenamed(): void {
        $this->userFolder = $this->userFolderMock();
        $this->userFolder->method("getById")->willReturn([$this->createStub(Folder::class)]);
        $this->renamer->expects($this->never())->method("rename");

        $this->assertSame(Http::STATUS_NOT_FOUND, $this->controller()->rename(42, "Plan")->getStatus());
    }

    public function testUserNotAllowedToUseTheApp(): void {
        $this->appConfig = $this->createMock(AppConfig::class);
        $this->appConfig->method("isUserAllowedToUse")->willReturn(false);
        $this->renamer->expects($this->never())->method("rename");
        $this->documentService->expects($this->never())->method("commandRequest");

        $response = $this->controller()->rename(42, "Plan");

        $this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
        $this->assertSame(["error" => "Not permitted"], $response->getData());
    }

    public function testNoUser(): void {
        $this->userSession = $this->createMock(IUserSession::class);
        $this->userSession->method("getUser")->willReturn(null);
        $this->renamer->expects($this->never())->method("rename");

        $this->assertSame(Http::STATUS_FORBIDDEN, $this->controller()->rename(42, "Plan")->getStatus());
    }

    /**
     * With several mounts of the file, the one at the editor's path is renamed
     */
    public function testFilePathChoosesTheMount(): void {
        $first = $this->createMock(File::class);
        $first->method("getPath")->willReturn("/alice/files/Other/Report.docx");
        $this->userFolder = $this->userFolderMock();
        $this->userFolder->method("getById")->willReturn([$first, $this->file]);
        $this->userFolder->method("getRelativePath")->willReturnCallback(
            fn (string $path) => substr($path, strlen("/alice/files"))
        );
        $this->renamer->method("canRename")->willReturn(true);
        $this->renamer->method("buildName")->willReturn("Plan.docx");
        $this->renamer->expects($this->once())->method("rename")->with($this->file, "Plan.docx")->willReturn($this->file("Plan.docx"));
        $this->expectTitleSent("Plan.docx");

        $response = $this->controller()->rename(42, "Plan", "/Documents/Report.docx");

        $this->assertSame("/Documents/Plan.docx", $response->getData()["path"]);
    }

    /**
     * With several mounts of the file, a path that matches none of them is out of
     * date. Renaming the first mount could rename another one than the editor's.
     */
    public function testUnmatchedFilePathWithSeveralMounts(): void {
        $first = $this->createMock(File::class);
        $first->method("getPath")->willReturn("/alice/files/Other/Report.docx");
        $first->method("getMountPoint")->willReturn($this->mount);
        $first->expects($this->never())->method("move");
        $this->userFolder = $this->userFolderMock();
        $this->userFolder->method("getById")->willReturn([$first, $this->file]);
        $this->renamer->method("canRename")->willReturn(true);
        $this->renamer->expects($this->never())->method("rename");
        $this->fileUtility->expects($this->never())->method("findKey");
        $this->documentService->expects($this->never())->method("commandRequest");

        $response = $this->controller()->rename(42, "Plan", "/Documents/Old name.docx");

        $this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
        $this->assertSame(["error" => "The file has been moved or renamed since it was opened"], $response->getData());
    }

    /**
     * A co-editor's rename gave the file a new path. With one mount of the file,
     * the editor's path does not have to match.
     */
    public function testPathAfterARename(): void {
        $this->file = $this->file("Plan.docx");
        $this->documentService->expects($this->never())->method("commandRequest");

        $response = $this->controller()->path(42, "/Documents/Report.docx");

        $this->assertSame(Http::STATUS_OK, $response->getStatus());
        $this->assertSame(["name" => "Plan.docx", "path" => "/Documents/Plan.docx"], $response->getData());
    }

    public function testPathChoosesTheMount(): void {
        $first = $this->createMock(File::class);
        $first->method("getPath")->willReturn("/alice/files/Other/Report.docx");
        $this->userFolder = $this->userFolderMock();
        $this->userFolder->method("getById")->willReturn([$first, $this->file]);
        $this->userFolder->method("getRelativePath")->willReturnCallback(
            fn (string $path) => substr($path, strlen("/alice/files"))
        );

        $response = $this->controller()->path(42, "/Documents/Report.docx");

        $this->assertSame(["name" => "Report.docx", "path" => "/Documents/Report.docx"], $response->getData());
    }

    public function testPathUnmatchedWithSeveralMounts(): void {
        $first = $this->createMock(File::class);
        $first->method("getPath")->willReturn("/alice/files/Other/Report.docx");
        $this->userFolder = $this->userFolderMock();
        $this->userFolder->method("getById")->willReturn([$first, $this->file]);

        $response = $this->controller()->path(42, "/Documents/Old name.docx");

        $this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
        $this->assertSame(["error" => "The file has been moved or renamed since it was opened"], $response->getData());
    }

    /**
     * Only files in the user's own folder, as for the rename
     */
    public function testPathOfUnknownFile(): void {
        $response = $this->controller()->path(7);

        $this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
        $this->assertSame(["error" => "File not found"], $response->getData());
    }

    public function testPathOfAFolder(): void {
        $this->userFolder = $this->userFolderMock();
        $this->userFolder->method("getById")->willReturn([$this->createStub(Folder::class)]);

        $this->assertSame(Http::STATUS_NOT_FOUND, $this->controller()->path(42)->getStatus());
    }

    public function testPathForUserNotAllowedToUseTheApp(): void {
        $this->appConfig = $this->createMock(AppConfig::class);
        $this->appConfig->method("isUserAllowedToUse")->willReturn(false);
        $this->userFolder->expects($this->never())->method("getById");

        $response = $this->controller()->path(42);

        $this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
        $this->assertSame(["error" => "Not permitted"], $response->getData());
    }

    public function testPathWithoutUser(): void {
        $this->userSession = $this->createMock(IUserSession::class);
        $this->userSession->method("getUser")->willReturn(null);

        $this->assertSame(Http::STATUS_FORBIDDEN, $this->controller()->path(42)->getStatus());
    }
}
