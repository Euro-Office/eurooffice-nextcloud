<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or an Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Eurooffice\Controller;

use OCA\Eurooffice\AppConfig;
use OCA\Eurooffice\DocumentService;
use OCA\Eurooffice\FileRenamer;
use OCA\Eurooffice\FileUtility;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\ForbiddenException;
use OCP\Files\InvalidPathException;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * Rename of the open file from the editor title (events.onRequestRename)
 * and its path for the other editors
 */
class RenameController extends Controller {

    public function __construct(
        string $appName,
        IRequest $request,
        private readonly IRootFolder $root,
        private readonly IUserSession $userSession,
        private readonly IL10N $trans,
        private readonly LoggerInterface $logger,
        private readonly AppConfig $appConfig,
        private readonly FileUtility $fileUtility,
        private readonly DocumentService $documentService,
        private readonly FileRenamer $renamer,
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * Rename the file and send the editors its name
     *
     * The editor shows the typed name at once and cannot be told to show another,
     * except through the command service, whose "meta" command goes to every editor
     * of the document. So the file's real name is sent to the editors after a
     * failed rename too, which puts the old title back. Nothing is sent for a user
     * who may not rename the file.
     *
     * Logged-in users only, with the CSRF check: no PublicPage or NoCSRFRequired.
     *
     * @param int $fileId - file identifier
     * @param string $name - name typed in the editor, usually without the extension
     * @param string $filePath - path of the file in the user's folder, to choose between several mounts of it
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 20, period: 60)]
    public function rename(int $fileId, string $name, string $filePath = ""): JSONResponse {
        $user = $this->userSession->getUser();
        if ($user === null || !$this->appConfig->isUserAllowedToUse()) {
            return new JSONResponse(["error" => $this->trans->t("Not permitted")], Http::STATUS_FORBIDDEN);
        }

        $userFolder = $this->root->getUserFolder($user->getUID());
        $file = $this->findFile($userFolder, $user->getUID(), $fileId, $filePath);
        if ($file instanceof JSONResponse) {
            return $file;
        }

        // The other editors must not get the name of someone who may not rename the
        // file, such as a read-only user or the recipient of a share whose root it is
        if (!$this->renamer->canRename($file)) {
            return new JSONResponse(["error" => $this->trans->t("You do not have permission to rename this file")], Http::STATUS_FORBIDDEN);
        }

        if ($this->renamer->isLockedByOthers($file, $user->getUID())) {
            return $this->failure($userFolder, $file, $this->trans->t("The file is locked and cannot be renamed"), Http::STATUS_LOCKED);
        }

        try {
            $newName = $this->renamer->buildName($file, $name);
        } catch (InvalidPathException $e) {
            return $this->failure($userFolder, $file, $e->getMessage(), Http::STATUS_BAD_REQUEST);
        }

        try {
            $renamed = $this->renamer->rename($file, $newName);
        } catch (LockedException $e) {
            $this->logger->info("Rename: $fileId is locked", ["exception" => $e]);
            return $this->failure($userFolder, $file, $this->trans->t("The file is locked and cannot be renamed"), Http::STATUS_LOCKED);
        } catch (NotPermittedException | ForbiddenException $e) {
            $this->logger->info("Rename: $fileId not permitted", ["exception" => $e]);
            return $this->failure($userFolder, $file, $this->trans->t("You do not have permission to rename this file"), Http::STATUS_FORBIDDEN);
        } catch (InvalidPathException $e) {
            $message = $e->getMessage() !== "" ? $e->getMessage() : $this->trans->t("Invalid filename");
            return $this->failure($userFolder, $file, $message, Http::STATUS_BAD_REQUEST);
        } catch (NotFoundException $e) {
            $this->logger->info("Rename: $fileId not found", ["exception" => $e]);
            return $this->failure($userFolder, $file, $this->trans->t("File not found"), Http::STATUS_NOT_FOUND);
        } catch (\Exception $e) {
            $this->logger->error("Rename: $fileId failed", ["exception" => $e]);
            return $this->failure($userFolder, $file, $this->trans->t("The file could not be renamed"), Http::STATUS_INTERNAL_SERVER_ERROR);
        }

        $result = [
            "name" => $renamed->getName(),
            "path" => $userFolder->getRelativePath($renamed->getPath()),
            "titleSent" => $this->sendTitle($renamed),
        ];
        if ($renamed->getName() !== $newName) {
            $result["message"] = $this->trans->t("A file with this name already exists. The file was renamed to \"%s\".", [$renamed->getName()]);
        }

        return new JSONResponse($result);
    }

    /**
     * The file's current path and name in the user's folder
     *
     * A co-editor's rename can change the path, and the editor needs it, for the
     * favourite toggle and Save as for example.
     *
     * Logged-in users only, with the CSRF check: no PublicPage or NoCSRFRequired.
     *
     * @param int $fileId - file identifier
     * @param string $filePath - path of the file in the user's folder, to choose between several mounts of it
     */
    #[NoAdminRequired]
    public function path(int $fileId, string $filePath = ""): JSONResponse {
        $user = $this->userSession->getUser();
        if ($user === null || !$this->appConfig->isUserAllowedToUse()) {
            return new JSONResponse(["error" => $this->trans->t("Not permitted")], Http::STATUS_FORBIDDEN);
        }

        $userFolder = $this->root->getUserFolder($user->getUID());
        $file = $this->findFile($userFolder, $user->getUID(), $fileId, $filePath);
        if ($file instanceof JSONResponse) {
            return $file;
        }

        return new JSONResponse([
            "name" => $file->getName(),
            "path" => $userFolder->getRelativePath($file->getPath()),
        ]);
    }

    /**
     * Error response, after sending the editors the file's current name
     *
     * The file is read again: another request may have renamed it since this one
     * found it.
     */
    private function failure(Folder $userFolder, File $file, string $error, int $status): JSONResponse {
        $current = $this->reload($userFolder, $file);
        if ($current === null) {
            return new JSONResponse(["error" => $error, "titleSent" => false], $status);
        }

        return new JSONResponse([
            "error" => $error,
            "name" => $current->getName(),
            "titleSent" => $this->sendTitle($current),
        ], $status);
    }

    /**
     * Send the file's name to every editor of the document (command service "meta")
     *
     * Only when the file has a document key: without one it has no editing session.
     * A failure here does not fail the request: the rename itself is done.
     *
     * @return bool whether the Document Server took the command. It takes it even
     * when no editor is connected.
     */
    private function sendTitle(File $file): bool {
        try {
            $key = $this->fileUtility->findKey($file);
            if ($key === null) {
                $this->logger->debug("Rename: " . $file->getId() . " has no document key, the title is not sent");
                return false;
            }

            $this->documentService->commandRequest("meta", DocumentService::generateRevisionId($key), ["title" => $file->getName()]);
            return true;
        } catch (\Exception $e) {
            $this->logger->warning("Rename: sending the title of " . $file->getId() . " to the editors failed", ["exception" => $e]);
            return false;
        }
    }

    /**
     * The file as it is now, in the same mount of the user's folder
     */
    private function reload(Folder $userFolder, File $file): ?File {
        $mountPoint = $file->getMountPoint()->getMountPoint();
        foreach ($userFolder->getById($file->getId()) as $node) {
            if ($node instanceof File && $node->getMountPoint()->getMountPoint() === $mountPoint) {
                return $node;
            }
        }

        return null;
    }

    /**
     * Find the file by its identifier, as EditorApiController::getFile() does,
     * or the error response
     *
     * Unlike there, a path that matches none of several mounts of the file is
     * refused. It is out of date, for example after a rename in the Files app,
     * and the first mount could be another one than the editor's.
     */
    private function findFile(Folder $userFolder, string $userId, int $fileId, string $filePath): File|JSONResponse {
        $files = $userFolder->getById($fileId);
        if (empty($files)) {
            return new JSONResponse(["error" => $this->trans->t("File not found")], Http::STATUS_NOT_FOUND);
        }

        $file = $files[0];
        if (count($files) > 1 && $filePath !== "") {
            $file = null;
            $fullPath = "/" . $userId . "/files" . $filePath;
            foreach ($files as $candidate) {
                if ($candidate->getPath() === $fullPath) {
                    $file = $candidate;
                    break;
                }
            }

            if ($file === null) {
                return new JSONResponse(["error" => $this->trans->t("The file has been moved or renamed since it was opened")], Http::STATUS_CONFLICT);
            }
        }

        if (!$file instanceof File) {
            return new JSONResponse(["error" => $this->trans->t("File not found")], Http::STATUS_NOT_FOUND);
        }

        return $file;
    }
}
