<?php

declare(strict_types=1);

/**
 *
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 */

namespace OCA\Eurooffice\Tests\Unit\Controller;

use OCA\DAV\CalDAV\TimezoneService;
use OCA\Eurooffice\AppConfig;
use OCA\Eurooffice\AuditLog\Operation;
use OCA\Eurooffice\Controller\EditorApiController;
use OCA\Eurooffice\Crypt;
use OCA\Eurooffice\ExtraPermissions;
use OCA\Eurooffice\FileRenamer;
use OCA\Eurooffice\FileUtility;
use OCP\Constants;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\ILockManager;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Mount\IMovableMount;
use OCP\Files\Storage\IStorage;
use OCP\IAvatarManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\ITagManager;
use OCP\ITags;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Test\TestCase;

#[CoversClass(EditorApiController::class)]
#[Group("DB")]
class EditorApiControllerTest extends TestCase {

    /**
     * Loading the editor logs the file, whether it came through a share link and whether the user can edit.
     */
    public function testConfigLogsDocumentOpened(): void {
        $user = $this->createStub(IUser::class);
        $user->method("getUID")->willReturn("alice");
        $userSession = $this->createStub(IUserSession::class);
        $userSession->method("getUser")->willReturn($user);
        $file = $this->createStub(File::class);
        $file->method("getId")->willReturn(42);
        $file->method("getName")->willReturn("report.docx");
        $file->method("getPath")->willReturn("/alice/files/report.docx");
        $file->method("isReadable")->willReturn(true);
        $file->method("isUpdateable")->willReturn(true);
        $file->method("getParent")->willReturn($this->createStub(Folder::class));
        $file->method("getStorage")->willReturn($this->createStub(IStorage::class));
        $folder = $this->createStub(interface_exists(IUserFolder::class) ? IUserFolder::class : Folder::class);
        $folder->method("getById")->willReturn([$file]);
        $root = $this->createStub(IRootFolder::class);
        $root->method("getUserFolder")->willReturn($folder);
        $appConfig = $this->createStub(AppConfig::class);
        $appConfig->method("isUserAllowedToUse")->willReturn(true);
        $appConfig->method("getWatermarkSettings")->willReturn(["enabled" => false]);
        $appConfig->method("getNewFileExtensions")->willReturn(["document" => "odt", "spreadsheet" => "ods", "presentation" => "odp"]);
        $appConfig->method("formatsSetting")->willReturn(["docx" => ["type" => "word", "edit" => true, "mime" => ["application/vnd.openxmlformats-officedocument.wordprocessingml.document"]]]);

        $tagManager = $this->createStub(ITagManager::class);
        $tagManager->method("load")->willReturn($this->createStub(ITags::class));

        $eventDispatcher = $this->createMock(IEventDispatcher::class);
        $eventDispatcher->expects($this->once())->method("dispatchTyped")->willReturnCallback(function (CriticalActionPerformedEvent $event): void {
            $this->assertSame([
                "fileId" => 42,
                "path" => "/alice/files/report.docx",
                "shareLink" => "no",
                "canEdit" => "yes",
            ], $event->getParameters());
            if (method_exists($event, "getOperation")) {
                $this->assertSame(Operation::DocumentOpened->value, $event->getOperation());
            }
        });

        $createNewParams = null;
        $urlGenerator = $this->createStub(IURLGenerator::class);
        $urlGenerator->method("linkToRouteAbsolute")->willReturnCallback(function (string $route, array $params = []) use (&$createNewParams): string {
            if ($route === "eurooffice.editor.create_new") {
                $createNewParams = $params;
            }
            return "https://cloud.example.com/";
        });

        $controller = new EditorApiController(
            "eurooffice",
            $this->createStub(IRequest::class),
            $root,
            $userSession,
            $this->createStub(IUserManager::class),
            $urlGenerator,
            $this->createStub(IL10N::class),
            $this->createStub(LoggerInterface::class),
            $appConfig,
            $this->createStub(Crypt::class),
            $tagManager,
            $this->createStub(ILockManager::class),
            $this->createStub(TimezoneService::class),
            $this->createStub(FileUtility::class),
            $this->createStub(IAvatarManager::class),
            $this->createStub(ExtraPermissions::class),
            $this->createStub(IFactory::class),
            $eventDispatcher,
            $this->createStub(FileRenamer::class)
        );

        $controller->config(42);

        // "Create new" from inside the editor uses the configured format for new files
        $this->assertStringEndsWith(".odt", $createNewParams["name"] ?? "");
    }

    /**
     * alice's report.docx, which she may rename unless it is the root of a share
     */
    private function file(bool $shareRoot = false): File {
        $parent = $this->createStub(Folder::class);
        $parent->method("isCreatable")->willReturn(true);
        $mount = $shareRoot
            ? $this->createStubForIntersectionOfInterfaces([IMountPoint::class, IMovableMount::class])
            : $this->createStub(IMountPoint::class);

        $file = $this->createStub(File::class);
        $file->method("getId")->willReturn(42);
        $file->method("getName")->willReturn("report.docx");
        $file->method("getPath")->willReturn("/alice/files/report.docx");
        $file->method("getInternalPath")->willReturn($shareRoot ? "" : "files/report.docx");
        $file->method("getMountPoint")->willReturn($mount);
        $file->method("isReadable")->willReturn(true);
        $file->method("isUpdateable")->willReturn(true);
        $file->method("isDeletable")->willReturn(true);
        $file->method("getParent")->willReturn($parent);
        $file->method("getStorage")->willReturn($this->createStub(IStorage::class));

        return $file;
    }

    private function renamer(): FileRenamer {
        return new FileRenamer($this->createStub(IFilenameValidator::class), $this->createStub(ILockManager::class), $this->createStub(IL10N::class));
    }

    /**
     * A renamer that allows the rename, so that only the config decides
     */
    private function renamerThatAllows(): FileRenamer {
        $renamer = $this->createStub(FileRenamer::class);
        $renamer->method("canRename")->willReturn(true);

        return $renamer;
    }

    /**
     * The controller, with alice logged in and $file in her folder and in the
     * template folder
     *
     * @param array $services the stubs to use instead of the default ones, by class
     */
    private function controller(FileRenamer $renamer, File $file, array $services = []): EditorApiController {
        $user = $this->createStub(IUser::class);
        $user->method("getUID")->willReturn("alice");
        $userSession = $this->createStub(IUserSession::class);
        $userSession->method("getUser")->willReturn($user);
        $userManager = $this->createStub(IUserManager::class);
        $userManager->method("get")->willReturn($user);

        $userFolder = $this->createStub(interface_exists(IUserFolder::class) ? IUserFolder::class : Folder::class);
        $userFolder->method("getById")->willReturn([$file]);
        $root = $this->createStub(IRootFolder::class);
        $root->method("getUserFolder")->willReturn($userFolder);

        // TemplateManager finds the template folder through the server container
        $templateFolder = $this->createStub(Folder::class);
        $templateFolder->method("getById")->willReturn([$file]);
        $templateFolder->method("getDirectoryListing")->willReturn([]);
        $serverRoot = $this->createStub(IRootFolder::class);
        $serverRoot->method("get")->willReturn($templateFolder);
        $this->overwriteService(IRootFolder::class, $serverRoot);

        $appConfig = $this->createStub(AppConfig::class);
        $appConfig->method("isUserAllowedToUse")->willReturn(true);
        $appConfig->method("getWatermarkSettings")->willReturn(["enabled" => false]);
        $appConfig->method("formatsSetting")->willReturn(["docx" => ["type" => "word", "edit" => true, "mime" => ["application/vnd.openxmlformats-officedocument.wordprocessingml.document"]]]);

        $tagManager = $this->createStub(ITagManager::class);
        $tagManager->method("load")->willReturn($this->createStub(ITags::class));

        return new EditorApiController(
            "eurooffice",
            $this->createStub(IRequest::class),
            $root,
            $services[IUserSession::class] ?? $userSession,
            $userManager,
            $this->createStub(IURLGenerator::class),
            $this->createStub(IL10N::class),
            $this->createStub(LoggerInterface::class),
            $appConfig,
            $services[Crypt::class] ?? $this->createStub(Crypt::class),
            $tagManager,
            $services[ILockManager::class] ?? $this->createStub(ILockManager::class),
            $this->createStub(TimezoneService::class),
            $services[FileUtility::class] ?? $this->createStub(FileUtility::class),
            $this->createStub(IAvatarManager::class),
            $this->createStub(ExtraPermissions::class),
            $this->createStub(IFactory::class),
            $this->createStub(IEventDispatcher::class),
            $renamer
        );
    }

    /**
     * _canRename makes editor.js set events.onRequestRename, which makes the title editable
     */
    public function testConfigAllowsTheRename(): void {
        $params = $this->controller($this->renamer(), $this->file())->config(42)->getData();

        $this->assertTrue($params["_canRename"]);
    }

    /**
     * The root of a received share keeps its own name for each user, but the
     * editors of the document share one title
     */
    public function testConfigRefusesTheRenameOfAShareRoot(): void {
        $params = $this->controller($this->renamer(), $this->file(shareRoot: true))->config(42)->getData();

        $this->assertFalse($params["_canRename"]);
    }

    public function testConfigRefusesTheRenameOfATemplate(): void {
        $params = $this->controller($this->renamerThatAllows(), $this->file())->config(42, template: true)->getData();

        $this->assertFalse($params["_canRename"]);
    }

    /**
     * Direct editing, from the mobile and desktop apps
     */
    public function testConfigRefusesTheRenameWithADirectToken(): void {
        $crypt = $this->createStub(Crypt::class);
        $crypt->method("readHash")->willReturn([(object) ["action" => "direct", "fileId" => 42, "userId" => "alice"], null]);

        $params = $this->controller($this->renamerThatAllows(), $this->file(), [
            Crypt::class => $crypt,
            // The request of a direct editor has no session
            IUserSession::class => $this->createStub(IUserSession::class),
        ])->config(0, directToken: "direct")->getData();

        $this->assertArrayNotHasKey("error", $params);
        $this->assertFalse($params["_canRename"]);
    }

    /**
     * The lock that opens the editor read-only
     */
    public function testConfigRefusesTheRenameOfAFileThatSomeoneElseLocked(): void {
        $lock = $this->createStub(ILock::class);
        $lock->method("getType")->willReturn(ILock::TYPE_USER);
        $lock->method("getOwner")->willReturn("bob");
        $lockManager = $this->createStub(ILockManager::class);
        $lockManager->method("isLockProviderAvailable")->willReturn(true);
        $lockManager->method("getLocks")->willReturn([$lock]);

        $params = $this->controller($this->renamerThatAllows(), $this->file(), [ILockManager::class => $lockManager])->config(42)->getData();

        $this->assertFalse($params["_canRename"]);
    }

    /**
     * A share link renames nothing, even when a logged-in user opens it
     */
    public function testConfigHasNoRenameForAShareLink(): void {
        $file = $this->file();
        $share = $this->createStub(IShare::class);
        $share->method("getSharedBy")->willReturn("bob");
        $share->method("getPermissions")->willReturn(Constants::PERMISSION_ALL);
        $share->method("getNode")->willReturn($file);
        $fileUtility = $this->createStub(FileUtility::class);
        $fileUtility->method("getFileByToken")->willReturn([$file, null, $share]);
        $renamer = $this->createMock(FileRenamer::class);
        $renamer->expects($this->never())->method("canRename");

        $params = $this->controller($renamer, $file, [FileUtility::class => $fileUtility])->config(42, shareToken: "link")->getData();

        $this->assertArrayNotHasKey("error", $params);
        $this->assertArrayNotHasKey("_canRename", $params);
    }
}
