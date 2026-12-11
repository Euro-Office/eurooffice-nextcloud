<?php

/**
 * SPDX-FileCopyrightText: 2026 Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Eurooffice;

use OCP\FilesMetadata\Exceptions\FilesMetadataNotFoundException;
use OCP\FilesMetadata\IFilesMetadataManager;
use Psr\Log\LoggerInterface;

/**
 * Where tasks created from a document go: a Deck board and a list on it.
 *
 * The choice belongs to the document, not to a user. It is kept in Nextcloud's
 * file metadata, which is tied to the file id, so everyone who edits the file
 * finds the same board and the choice survives a rename or a move.
 *
 * Nothing here decides whether somebody may use that board. Deck checks that on
 * every request the browser sends it.
 */
class TaskTarget {

    /**
     * Metadata key for the Deck board identifier
     */
    private const BOARD_KEY = "eurooffice-task-board";

    /**
     * Metadata key for the identifier of the list (Deck calls it a stack)
     */
    private const STACK_KEY = "eurooffice-task-stack";

    public function __construct(
        private readonly IFilesMetadataManager $filesMetadataManager,
        private readonly AppConfig $appConfig,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Get the board and list for a document
     *
     * Falls back to the instance-wide default while nobody has chosen a board
     * for the document.
     *
     * @param int $fileId - file identifier
     *
     * @return array{boardId: int, stackId: int}|null null when there is neither
     */
    public function forFile(int $fileId): ?array {
        return $this->chosenForFile($fileId)
            ?? self::target($this->appConfig->getTaskBoardId(), $this->appConfig->getTaskStackId());
    }

    /**
     * Remember the board and list for a document
     *
     * @param int $fileId - file identifier
     * @param int $boardId - Deck board identifier
     * @param int $stackId - identifier of the list on that board
     *
     * @return bool false when the two do not name a board and a list
     */
    public function remember(int $fileId, int $boardId, int $stackId): bool {
        if (self::target($boardId, $stackId) === null) {
            return false;
        }

        $metadata = $this->filesMetadataManager->getMetadata($fileId, true);
        $metadata->setInt(self::BOARD_KEY, $boardId);
        $metadata->setInt(self::STACK_KEY, $stackId);
        $this->filesMetadataManager->saveMetadata($metadata);

        return true;
    }

    /**
     * Get what was chosen for a document
     *
     * @param int $fileId - file identifier
     *
     * @return array{boardId: int, stackId: int}|null null when nothing was chosen
     */
    private function chosenForFile(int $fileId): ?array {
        try {
            $metadata = $this->filesMetadataManager->getMetadata($fileId);

            return self::target($metadata->getInt(self::BOARD_KEY), $metadata->getInt(self::STACK_KEY));
        } catch (FilesMetadataNotFoundException) {
            // No metadata for the file, or none under our keys.
            return null;
        } catch (\Exception $e) {
            // A value of another type under our key; treat it as not chosen.
            $this->logger->warning("Task target of file $fileId is unreadable", ["exception" => $e]);
            return null;
        }
    }

    /**
     * The one rule for what counts as a target: both identifiers are set
     *
     * @return array{boardId: int, stackId: int}|null null when either is missing
     */
    private static function target(int $boardId, int $stackId): ?array {
        if ($boardId <= 0 || $stackId <= 0) {
            return null;
        }

        return ["boardId" => $boardId, "stackId" => $stackId];
    }
}
