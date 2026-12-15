<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or an Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Eurooffice\Tests\Unit;

use OCA\Eurooffice\FileRenamer;
use OCP\Files\DavUtil;
use OCP\Files\File;
use OCP\Files\FileNameTooLongException;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\Files\InvalidPathException;
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\ILockManager;
use OCP\Files\Lock\LockContext;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Mount\IMovableMount;
use OCP\Files\Node;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[CoversClass(FileRenamer::class)]
class FileRenamerTest extends TestCase {

    private IFilenameValidator&MockObject $validator;
    private ILockManager&MockObject $lockManager;
    private IL10N $trans;

    protected function setUp(): void {
        parent::setUp();

        $this->validator = $this->createMock(IFilenameValidator::class);
        $this->lockManager = $this->createMock(ILockManager::class);
        $this->trans = $this->createStub(IL10N::class);
        $this->trans->method("t")->willReturnArgument(0);
    }

    private function renamer(bool $hasDavCanRename = true): FileRenamer {
        $renamer = $this->getMockBuilder(FileRenamer::class)
            ->setConstructorArgs([$this->validator, $this->lockManager, $this->trans])
            ->onlyMethods(["hasDavCanRename"])
            ->getMock();
        $renamer->method("hasDavCanRename")->willReturn($hasDavCanRename);

        return $renamer;
    }

    /**
     * The mount of a received or federated share. Nextcloud 33 checks the
     * private interface, which later versions removed.
     */
    private function movableMount(): IMountPoint {
        $movable = interface_exists("OC\\Files\\Mount\\MoveableMount")
            ? "OC\\Files\\Mount\\MoveableMount"
            : IMovableMount::class;

        return $this->createMockForIntersectionOfInterfaces([IMountPoint::class, $movable]);
    }

    private function folder(bool $creatable, bool $movableRoot = false): Folder&MockObject {
        $folder = $this->createMock(Folder::class);
        $folder->method("isCreatable")->willReturn($creatable);
        $folder->method("getInternalPath")->willReturn($movableRoot ? "" : "Documents");
        $folder->method("getMountPoint")->willReturn($movableRoot ? $this->movableMount() : $this->createStub(IMountPoint::class));
        $folder->method("getPath")->willReturn("/alice/files/Documents");

        return $folder;
    }

    private function file(string $name = "Report.docx", ?Folder $parent = null, bool $updatable = true, bool $deletable = true, bool $movableRoot = false): File&MockObject {
        $file = $this->createMock(File::class);
        $file->method("getName")->willReturn($name);
        $file->method("getId")->willReturn(42);
        $file->method("getExtension")->willReturn(pathinfo($name, PATHINFO_EXTENSION));
        $file->method("getParent")->willReturn($parent ?? $this->folder(true));
        $file->method("isUpdateable")->willReturn($updatable);
        $file->method("isDeletable")->willReturn($deletable);
        $file->method("getInternalPath")->willReturn($movableRoot ? "" : "files/Documents/" . $name);
        $file->method("getMountPoint")->willReturn($movableRoot ? $this->movableMount() : $this->createStub(IMountPoint::class));

        return $file;
    }

    /**
     * Each case: parent creatable, parent is a movable mount root, file updatable,
     * file deletable, file is a movable mount root, result with
     * DavUtil::canRename(), result on Nextcloud 33.0.0 to 33.0.3.
     */
    public static function permissionProvider(): array {
        return [
            "owner" => [true, false, true, true, false, true, true],
            "read-only share" => [true, false, false, false, false, false, false],
            "updatable, not deletable" => [true, false, true, false, false, true, false],
            "deletable, not updatable" => [true, false, false, true, false, true, true],
            "folder does not accept new files" => [false, false, true, true, false, false, false],
            "root of a received share" => [true, false, false, false, true, false, false],
            "root of a received share with edit permission" => [true, false, true, true, true, false, false],
            "in the root of a received folder share without create permission" => [false, true, true, false, false, true, false],
            "read-only, in the root of a received folder share" => [false, true, false, false, false, false, false],
        ];
    }

    #[DataProvider("permissionProvider")]
    public function testCanRename(
        bool $parentCreatable,
        bool $parentMovableRoot,
        bool $updatable,
        bool $deletable,
        bool $movableRoot,
        bool $expectedWithDavUtil,
        bool $expectedOnNc33,
    ): void {
        $file = $this->file("Report.docx", $this->folder($parentCreatable, $parentMovableRoot), $updatable, $deletable, $movableRoot);

        $this->assertSame($expectedOnNc33, $this->renamer(false)->canRename($file), "Nextcloud 33.0.0 to 33.0.3");

        if (!method_exists(DavUtil::class, "canRename")) {
            $this->markTestSkipped("This Nextcloud has no DavUtil::canRename()");
        }
        $this->assertSame($expectedWithDavUtil, $this->renamer(true)->canRename($file), "with DavUtil::canRename()");
    }

    /**
     * A federated share is a movable mount as well
     */
    public function testCannotRenameRootOfFederatedShare(): void {
        $mount = $this->createMockForIntersectionOfInterfaces([IMountPoint::class, IMovableMount::class]);
        $file = $this->createMock(File::class);
        $file->method("getParent")->willReturn($this->folder(true));
        $file->method("getInternalPath")->willReturn("");
        $file->method("getMountPoint")->willReturn($mount);
        $file->method("isUpdateable")->willReturn(true);
        $file->method("isDeletable")->willReturn(true);

        $this->assertFalse($this->renamer(false)->canRename($file), "Nextcloud 33.0.0 to 33.0.3");
        $this->assertFalse($this->renamer(true)->canRename($file), "with DavUtil::canRename()");
    }

    /**
     * Each case: lock type, lock owner, whether alice is locked out
     */
    public static function lockProvider(): array {
        return [
            "no lock" => [null, null, false],
            "this app, during editing" => [ILock::TYPE_APP, "eurooffice", false],
            "another app" => [ILock::TYPE_APP, "richdocuments", true],
            "the user" => [ILock::TYPE_USER, "alice", false],
            "another user" => [ILock::TYPE_USER, "bob", true],
            "WebDAV lock of another user" => [ILock::TYPE_TOKEN, "bob", true],
        ];
    }

    #[DataProvider("lockProvider")]
    public function testIsLockedByOthers(?int $type, ?string $owner, bool $expected): void {
        $locks = [];
        if ($type !== null) {
            $lock = $this->createStub(ILock::class);
            $lock->method("getType")->willReturn($type);
            $lock->method("getOwner")->willReturn($owner);
            $locks[] = $lock;
        }
        $this->lockManager->method("isLockProviderAvailable")->willReturn(true);
        $this->lockManager->method("getLocks")->with(42)->willReturn($locks);

        $this->assertSame($expected, $this->renamer()->isLockedByOthers($this->file(), "alice"));
    }

    public function testIsLockedByOthersWithoutLockProvider(): void {
        $this->lockManager->method("isLockProviderAvailable")->willReturn(false);
        $this->lockManager->expects($this->never())->method("getLocks");

        $this->assertFalse($this->renamer()->isLockedByOthers($this->file(), "alice"));
    }

    public static function nameProvider(): array {
        return [
            "name without extension" => ["Report.docx", "Plan", "Plan.docx"],
            "spaces trimmed" => ["Report.docx", "  Plan  ", "Plan.docx"],
            "typed extension" => ["Report.docx", "Plan.docx", "Plan.docx"],
            "typed extension in other case" => ["Report.docx", "Plan.DOCX", "Plan.docx"],
            "space before the typed extension" => ["Report.docx", "Plan .docx", "Plan.docx"],
            "file extension in upper case" => ["Report.DOCX", "Plan.docx", "Plan.DOCX"],
            "other extension is part of the name" => ["a.docx", "a.pdf", "a.pdf.docx"],
            "dots in the name" => ["Report.xlsx", "Q1.2026 report", "Q1.2026 report.xlsx"],
        ];
    }

    #[DataProvider("nameProvider")]
    public function testBuildName(string $current, string $typed, string $expected): void {
        $this->validator->expects($this->once())->method("validateFilename")->with($expected);

        $this->assertSame($expected, $this->renamer()->buildName($this->file($current), $typed));
    }

    public static function emptyNameProvider(): array {
        return [
            "empty" => [""],
            "spaces" => ["   "],
            "only the extension" => [".docx"],
            "only the extension, other case" => [" .Docx "],
        ];
    }

    #[DataProvider("emptyNameProvider")]
    public function testBuildNameRefusesEmptyName(string $typed): void {
        $this->validator->expects($this->never())->method("validateFilename");

        $this->expectException(InvalidPathException::class);
        $this->expectExceptionMessage("Invalid filename");

        $this->renamer()->buildName($this->file(), $typed);
    }

    public function testBuildNamePassesTheValidatorMessage(): void {
        $this->validator->method("validateFilename")
            ->willThrowException(new InvalidPathException("\"Plan:\" contains \":\", which is not allowed"));

        $this->expectException(InvalidPathException::class);
        $this->expectExceptionMessage("\"Plan:\" contains \":\", which is not allowed");

        $this->renamer()->buildName($this->file(), "Plan:");
    }

    /**
     * Some validator exceptions have no message of their own
     */
    public function testBuildNameAddsMessageWhenTheValidatorGivesNone(): void {
        $this->validator->method("validateFilename")->willThrowException(new FileNameTooLongException());

        $this->expectException(InvalidPathException::class);
        $this->expectExceptionMessage("Filename is too long");

        $this->renamer()->buildName($this->file(), str_repeat("a", 300));
    }

    public function testBuildNameAddsGenericMessage(): void {
        $this->validator->method("validateFilename")->willThrowException(new InvalidPathException());

        $this->expectException(InvalidPathException::class);
        $this->expectExceptionMessage("Invalid filename");

        $this->renamer()->buildName($this->file(), "Plan");
    }

    /**
     * runInScope() runs the callback, like the real lock manager
     */
    private function expectAppLockScope(File $file): void {
        $this->lockManager->expects($this->once())
            ->method("runInScope")
            ->willReturnCallback(function (LockContext $context, callable $callback) use ($file): void {
                $this->assertSame($file, $context->getNode());
                $this->assertSame(ILock::TYPE_APP, $context->getType());
                $this->assertSame("eurooffice", $context->getOwner());
                $callback();
            });
    }

    public function testRenameMovesInsideTheAppLockScope(): void {
        $parent = $this->folder(true);
        $parent->method("getNonExistingName")->with("Plan.docx")->willReturn("Plan.docx");
        $file = $this->file("Report.docx", $parent);
        $renamed = $this->file("Plan.docx", $parent);

        $inScope = false;
        $this->lockManager->expects($this->once())
            ->method("runInScope")
            ->willReturnCallback(function (LockContext $context, callable $callback) use ($file, &$inScope): void {
                $this->assertSame($file, $context->getNode());
                $this->assertSame(ILock::TYPE_APP, $context->getType());
                $this->assertSame("eurooffice", $context->getOwner());
                $inScope = true;
                $callback();
                $inScope = false;
            });
        $file->expects($this->once())
            ->method("move")
            ->with("/alice/files/Documents/Plan.docx")
            ->willReturnCallback(function () use (&$inScope, $renamed) {
                $this->assertTrue($inScope, "move() must run inside the lock scope");
                return $renamed;
            });

        $this->assertSame($renamed, $this->renamer()->rename($file, "Plan.docx"));
    }

    public function testRenameUsesAFreeNameWhenTheNameIsTaken(): void {
        $parent = $this->folder(true);
        $parent->expects($this->once())->method("getNonExistingName")->with("Plan.docx")->willReturn("Plan (2).docx");
        $file = $this->file("Report.docx", $parent);
        $renamed = $this->file("Plan (2).docx", $parent);
        $this->validator->expects($this->once())->method("validateFilename")->with("Plan (2).docx");

        $this->expectAppLockScope($file);
        // Never onto the existing name: Node::move() would replace that file
        $file->expects($this->once())
            ->method("move")
            ->with("/alice/files/Documents/Plan (2).docx")
            ->willReturn($renamed);

        $this->assertSame("Plan (2).docx", $this->renamer()->rename($file, "Plan.docx")->getName());
    }

    /**
     * A name that is just short enough, and taken, gets too long with " (2)"
     */
    public function testRenameRefusesAFreeNameThatIsNotValid(): void {
        $taken = str_repeat("a", 245) . ".docx";
        $parent = $this->folder(true);
        $parent->method("getNonExistingName")->with($taken)->willReturn(str_repeat("a", 245) . " (2).docx");
        $file = $this->file("Report.docx", $parent);
        $file->expects($this->never())->method("move");
        $this->validator->method("validateFilename")->willThrowException(new FileNameTooLongException());
        $this->lockManager->expects($this->never())->method("runInScope");

        $this->expectException(InvalidPathException::class);
        $this->expectExceptionMessage("A file with this name already exists. Choose another name.");

        $this->renamer()->rename($file, $taken);
    }

    /**
     * On a case-insensitive storage the file itself has the new name already.
     * That must not give "report (2).docx".
     */
    public function testRenameChangesOnlyTheCase(): void {
        $parent = $this->folder(true);
        $file = $this->file("Report.docx", $parent);
        $parent->method("getDirectoryListing")->willReturn([$file]);
        $parent->expects($this->never())->method("getNonExistingName");
        $renamed = $this->file("report.docx", $parent);

        $this->expectAppLockScope($file);
        $file->expects($this->once())->method("move")->with("/alice/files/Documents/report.docx")->willReturn($renamed);

        $this->assertSame("report.docx", $this->renamer()->rename($file, "report.docx")->getName());
    }

    /**
     * On a case-sensitive storage another file can have the new name
     */
    public function testRenameChangesOnlyTheCaseButAnotherFileHasTheName(): void {
        $parent = $this->folder(true);
        $file = $this->file("Report.docx", $parent);
        $other = $this->createStub(Node::class);
        $other->method("getName")->willReturn("report.docx");
        $other->method("getId")->willReturn(7);
        $parent->method("getDirectoryListing")->willReturn([$file, $other]);
        $parent->expects($this->once())->method("getNonExistingName")->with("report.docx")->willReturn("report (2).docx");
        $renamed = $this->file("report (2).docx", $parent);

        $this->expectAppLockScope($file);
        $file->expects($this->once())->method("move")->with("/alice/files/Documents/report (2).docx")->willReturn($renamed);

        $this->assertSame("report (2).docx", $this->renamer()->rename($file, "report.docx")->getName());
    }

    public function testRenameToTheSameNameDoesNothing(): void {
        $file = $this->file();
        $file->expects($this->never())->method("move");
        $this->lockManager->expects($this->never())->method("runInScope");

        $this->assertSame($file, $this->renamer()->rename($file, "Report.docx"));
    }
}
