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
     * except through the command service. So the file's real name is sent to the
     * editors after a failure too, which puts the old title back.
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
        $file = $this->getFile($userFolder, $user->getUID(), $fileId, $filePath);
        if ($file === null) {
            return new JSONResponse(["error" => $this->trans->t("File not found")], Http::STATUS_NOT_FOUND);
        }

        if (!$this->renamer->canRename($file)) {
            return $this->failure($file, $this->trans->t("You do not have permission to rename this file"), Http::STATUS_FORBIDDEN);
        }

        if ($this->renamer->isLockedByOthers($file, $user->getUID())) {
            return $this->failure($file, $this->trans->t("The file is locked and cannot be renamed"), Http::STATUS_LOCKED);
        }

        try {
            $newName = $this->renamer->buildName($file, $name);
        } catch (InvalidPathException $e) {
            return $this->failure($file, $e->getMessage(), Http::STATUS_BAD_REQUEST);
        }

        try {
            $renamed = $this->renamer->rename($file, $newName);
        } catch (LockedException $e) {
            $this->logger->info("Rename: $fileId is locked", ["exception" => $e]);
            return $this->failure($file, $this->trans->t("The file is locked and cannot be renamed"), Http::STATUS_LOCKED);
        } catch (NotPermittedException | ForbiddenException $e) {
            $this->logger->info("Rename: $fileId not permitted", ["exception" => $e]);
            return $this->failure($file, $this->trans->t("You do not have permission to rename this file"), Http::STATUS_FORBIDDEN);
        } catch (InvalidPathException $e) {
            $message = $e->getMessage() !== "" ? $e->getMessage() : $this->trans->t("Invalid filename");
            return $this->failure($file, $message, Http::STATUS_BAD_REQUEST);
        } catch (NotFoundException $e) {
            $this->logger->info("Rename: $fileId not found", ["exception" => $e]);
            return $this->failure($file, $this->trans->t("File not found"), Http::STATUS_NOT_FOUND);
        } catch (\Exception $e) {
            $this->logger->error("Rename: $fileId failed", ["exception" => $e]);
            return $this->failure($file, $this->trans->t("The file could not be renamed"), Http::STATUS_INTERNAL_SERVER_ERROR);
        }

        $result = [
            "name" => $renamed->getName(),
            "path" => $userFolder->getRelativePath($renamed->getPath()),
            "titleUpdated" => $this->sendTitle($renamed),
        ];
        if ($renamed->getName() !== $newName) {
            $result["message"] = $this->trans->t("A file with this name already exists. The file was renamed to \"%s\".", [$renamed->getName()]);
        }

        return new JSONResponse($result);
    }

    /**
     * Error response, after sending the editors the file's current name
     */
    private function failure(File $file, string $error, int $status): JSONResponse {
        return new JSONResponse([
            "error" => $error,
            "name" => $file->getName(),
            "titleUpdated" => $this->sendTitle($file),
        ], $status);
    }

    /**
     * Send the file's name to every editor of the document (command service "meta")
     *
     * A failure here does not fail the request: the rename itself is done.
     */
    private function sendTitle(File $file): bool {
        try {
            $key = DocumentService::generateRevisionId($this->fileUtility->getKey($file, true));
            $this->documentService->commandRequest("meta", $key, ["title" => $file->getName()]);
            return true;
        } catch (\Exception $e) {
            $this->logger->warning("Rename: sending the title of " . $file->getId() . " to the editors failed", ["exception" => $e]);
            return false;
        }
    }

    /**
     * Find the file by its identifier, as EditorApiController::getFile() does
     */
    private function getFile(Folder $userFolder, string $userId, int $fileId, string $filePath): ?File {
        $files = $userFolder->getById($fileId);
        if (empty($files)) {
            return null;
        }

        $file = $files[0];
        if (count($files) > 1 && $filePath !== "") {
            $fullPath = "/" . $userId . "/files" . $filePath;
            foreach ($files as $candidate) {
                if ($candidate->getPath() === $fullPath) {
                    $file = $candidate;
                    break;
                }
            }
        }

        return $file instanceof File ? $file : null;
    }
}
