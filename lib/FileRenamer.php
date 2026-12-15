<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or an Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Eurooffice;

use OCA\Eurooffice\AppInfo\Application;
use OCP\Files\DavUtil;
use OCP\Files\File;
use OCP\Files\FileInfo;
use OCP\Files\FileNameTooLongException;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\Files\InvalidPathException;
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\ILockManager;
use OCP\Files\Lock\LockContext;
use OCP\Files\Lock\NoLockProviderException;
use OCP\Files\Mount\IMovableMount;
use OCP\Files\NotFoundException;
use OCP\IL10N;
use OCP\PreConditionNotMetException;

/**
 * Renames the file that is open in the editor, when the user edits the title
 */
class FileRenamer {

    public function __construct(
        private readonly IFilenameValidator $filenameValidator,
        private readonly ILockManager $lockManager,
        private readonly IL10N $trans,
    ) {}

    /**
     * Whether the user may rename the file from the editor: the rule of a rename
     * in the Files app, plus the precondition of Node::move()
     *
     * Not the root of a movable mount, such as a received or federated share.
     * Renaming it renames only this user's mount point of it, but RenameController
     * sends the new name to every editor of the document.
     *
     * Node::move() needs create permission on the folder, where a rename in the
     * Files app (WebDAV) needs only update permission. So in a folder with update
     * but no create permission the Files app can rename the file and the editor
     * cannot.
     */
    public function canRename(File $file): bool {
        if (self::isMovableMountRoot($file)) {
            return false;
        }

        try {
            $parent = $file->getParent();
        } catch (NotFoundException) {
            return false;
        }

        if (!$parent->isCreatable() && !self::isMovableMountRoot($parent)) {
            return false;
        }

        if ($this->hasDavCanRename()) {
            return DavUtil::canRename($file, $parent);
        }

        // Nextcloud 33.0.0 to 33.0.3, the rule of the WebDAV rename there
        return $file->isDeletable();
    }

    /**
     * Whether another user or app holds a lock on the file (files_lock).
     * EditorApiController::config() opens the editor read-only by the same rule.
     *
     * Checked before the move, because files_lock does not always report
     * a lock as such when it refuses a rename.
     */
    public function isLockedByOthers(File $file, string $userId): bool {
        if (!$this->lockManager->isLockProviderAvailable()) {
            return false;
        }

        try {
            $lock = $this->lockManager->getLocks($file->getId())[0] ?? null;
        } catch (PreConditionNotMetException | NoLockProviderException) {
            return false;
        }

        return match ($lock?->getType()) {
            ILock::TYPE_APP => $lock->getOwner() !== Application::APP_ID,
            ILock::TYPE_USER, ILock::TYPE_TOKEN => $lock->getOwner() !== $userId,
            default => false,
        };
    }

    /**
     * Build the new file name from the name typed in the editor
     *
     * The editor sends the name without the extension, but strips the extension
     * only when its case matches. The file's own extension is kept: a new one
     * would change the format under the open editor.
     *
     * @throws InvalidPathException with a message for the user
     */
    public function buildName(File $file, string $requested): string {
        $extension = $file->getExtension();
        $suffix = $extension === "" ? "" : "." . $extension;

        $base = trim($requested);
        $suffixLength = mb_strlen($suffix);
        if ($suffixLength > 0
            && mb_strtolower(mb_substr($base, -$suffixLength)) === mb_strtolower($suffix)) {
            $base = trim(mb_substr($base, 0, -$suffixLength));
        }

        if ($base === "") {
            throw new InvalidPathException($this->trans->t("Invalid filename"));
        }

        $name = $base . $suffix;

        try {
            $this->filenameValidator->validateFilename($name);
        } catch (InvalidPathException $e) {
            // Some of these exceptions carry no message
            $message = $e->getMessage();
            if ($message === "") {
                $message = $e instanceof FileNameTooLongException
                    ? $this->trans->t("Filename is too long")
                    : $this->trans->t("Invalid filename");
            }
            throw new InvalidPathException($message, 0, $e);
        }

        return $name;
    }

    /**
     * Rename the file in its folder and return it with the name it got
     *
     * Node::move() replaces a file that already has the new name, so the file gets
     * a free name instead, such as "Report (2).docx".
     *
     * @throws InvalidPathException with a message for the user, when the free name is not valid
     * @throws \Exception the exceptions of Node::move(), such as NotPermittedException or LockedException
     */
    public function rename(File $file, string $name): File {
        if ($name === $file->getName()) {
            return $file;
        }

        $parent = $file->getParent();

        if (mb_strtolower($name) === mb_strtolower($file->getName())) {
            // Only the case changes. On a case-insensitive storage the file itself
            // has the new name already, and the storage would report it as taken.
            // Only another file with exactly that name is in the way.
            $freeName = $this->isNameTakenByOtherNode($parent, $file, $name)
                ? $parent->getNonExistingName($name)
                : $name;
        } else {
            $freeName = $parent->getNonExistingName($name);
        }

        if ($freeName !== $name) {
            try {
                $this->filenameValidator->validateFilename($freeName);
            } catch (InvalidPathException $e) {
                // Mostly a name that " (2)" makes too long. Node::move() would
                // fail with NotPermittedException, which reads as no permission.
                throw new InvalidPathException($this->trans->t("A file with this name already exists. Choose another name."), 0, $e);
            }
        }

        $target = $parent->getPath() . "/" . $freeName;

        // During editing this app holds a lock on the file (files_lock), which would
        // block the move. A lock that someone else holds still does.
        $renamed = $file;
        $this->lockManager->runInScope(
            new LockContext($file, ILock::TYPE_APP, Application::APP_ID),
            function () use ($file, $target, &$renamed): void {
                $renamed = $file->move($target);
            }
        );

        return $renamed;
    }

    /**
     * Whether Nextcloud has DavUtil::canRename(), since 33.0.4
     */
    protected function hasDavCanRename(): bool {
        return method_exists(DavUtil::class, "canRename");
    }

    private static function isMovableMountRoot(FileInfo $node): bool {
        return $node->getInternalPath() === "" && $node->getMountPoint() instanceof IMovableMount;
    }

    /**
     * Whether a file or folder other than $file has exactly this name. Reads the
     * folder listing, because asking the storage for the name could find $file
     * itself on a case-insensitive storage.
     */
    private function isNameTakenByOtherNode(Folder $parent, File $file, string $name): bool {
        foreach ($parent->getDirectoryListing() as $node) {
            if ($node->getName() === $name && $node->getId() !== $file->getId()) {
                return true;
            }
        }

        return false;
    }
}
