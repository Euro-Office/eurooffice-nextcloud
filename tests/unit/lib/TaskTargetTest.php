<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Eurooffice\Tests\Unit;

use OCA\Eurooffice\AppConfig;
use OCA\Eurooffice\TaskTarget;
use OCP\FilesMetadata\Exceptions\FilesMetadataNotFoundException;
use OCP\FilesMetadata\Exceptions\FilesMetadataTypeException;
use OCP\FilesMetadata\IFilesMetadataManager;
use OCP\FilesMetadata\Model\IFilesMetadata;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[CoversClass(TaskTarget::class)]
class TaskTargetTest extends TestCase {

    private const FILE_ID = 477;
    private const BOARD_KEY = "eurooffice-task-board";
    private const STACK_KEY = "eurooffice-task-stack";

    private IFilesMetadataManager&MockObject $filesMetadataManager;
    private AppConfig&Stub $appConfig;
    private LoggerInterface&MockObject $logger;
    private TaskTarget $taskTarget;

    protected function setUp(): void {
        $this->filesMetadataManager = $this->createMock(IFilesMetadataManager::class);
        $this->appConfig = $this->createStub(AppConfig::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->taskTarget = new TaskTarget($this->filesMetadataManager, $this->appConfig, $this->logger);
    }

    public function testForFileReturnsTheBoardChosenForTheDocument(): void {
        $this->fileHasMetadata([self::BOARD_KEY => 6, self::STACK_KEY => 20]);
        $this->instanceDefaultIs(3, 9);

        $this->assertSame(["boardId" => 6, "stackId" => 20], $this->taskTarget->forFile(self::FILE_ID));
    }

    public function testForFileFallsBackToTheDefaultForAFileWithoutMetadata(): void {
        $this->filesMetadataManager->method("getMetadata")->with(self::FILE_ID)
            ->willThrowException(new FilesMetadataNotFoundException());
        $this->instanceDefaultIs(3, 9);

        $this->assertSame(["boardId" => 3, "stackId" => 9], $this->taskTarget->forFile(self::FILE_ID));
    }

    public function testForFileFallsBackToTheDefaultWhileNothingIsChosen(): void {
        $this->fileHasMetadata([]);
        $this->instanceDefaultIs(3, 9);

        $this->assertSame(["boardId" => 3, "stackId" => 9], $this->taskTarget->forFile(self::FILE_ID));
    }

    public static function incompleteDefaultProvider(): array {
        return [
            "no default" => [0, 0],
            "board without list" => [3, 0],
            "list without board" => [0, 9],
        ];
    }

    #[DataProvider("incompleteDefaultProvider")]
    public function testForFileIsNullWithoutAChoiceAndACompleteDefault(int $boardId, int $stackId): void {
        $this->fileHasMetadata([]);
        $this->instanceDefaultIs($boardId, $stackId);

        $this->assertNull($this->taskTarget->forFile(self::FILE_ID));
    }

    public function testForFileLogsAnUnreadableChoiceAndFallsBackToTheDefault(): void {
        $metadata = $this->createStub(IFilesMetadata::class);
        $metadata->method("getInt")->willThrowException(new FilesMetadataTypeException());
        $this->filesMetadataManager->method("getMetadata")->with(self::FILE_ID)->willReturn($metadata);
        $this->instanceDefaultIs(3, 9);

        $this->logger->expects($this->once())->method("warning");

        $this->assertSame(["boardId" => 3, "stackId" => 9], $this->taskTarget->forFile(self::FILE_ID));
    }

    public function testRememberStoresBoardAndListWithTheFile(): void {
        $stored = [];
        $metadata = $this->createStub(IFilesMetadata::class);
        $metadata->method("setInt")->willReturnCallback(
            static function (string $key, int $value) use (&$stored, $metadata): IFilesMetadata {
                $stored[$key] = $value;
                return $metadata;
            }
        );
        // true: the file may have no metadata yet.
        $this->filesMetadataManager->method("getMetadata")->with(self::FILE_ID, true)->willReturn($metadata);
        $this->filesMetadataManager->expects($this->once())->method("saveMetadata")->with($metadata);

        $this->assertTrue($this->taskTarget->remember(self::FILE_ID, 6, 20));
        $this->assertSame([self::BOARD_KEY => 6, self::STACK_KEY => 20], $stored);
    }

    public static function noTargetProvider(): array {
        return [
            "no board" => [0, 20],
            "no list" => [6, 0],
            "neither" => [0, 0],
            "negative board" => [-1, 20],
            "negative list" => [6, -1],
        ];
    }

    #[DataProvider("noTargetProvider")]
    public function testRememberStoresNothingWithoutBoardAndList(int $boardId, int $stackId): void {
        $this->filesMetadataManager->expects($this->never())->method("getMetadata");
        $this->filesMetadataManager->expects($this->never())->method("saveMetadata");

        $this->assertFalse($this->taskTarget->remember(self::FILE_ID, $boardId, $stackId));
    }

    /**
     * The file's metadata holds these values. Reading any other key fails the
     * way Nextcloud's own metadata does.
     *
     * @param array<string, int> $values
     */
    private function fileHasMetadata(array $values): void {
        $metadata = $this->createStub(IFilesMetadata::class);
        $metadata->method("getInt")->willReturnCallback(
            static function (string $key) use ($values): int {
                if (!isset($values[$key])) {
                    throw new FilesMetadataNotFoundException();
                }
                return $values[$key];
            }
        );
        $this->filesMetadataManager->method("getMetadata")->with(self::FILE_ID)->willReturn($metadata);
    }

    private function instanceDefaultIs(int $boardId, int $stackId): void {
        $this->appConfig->method("getTaskBoardId")->willReturn($boardId);
        $this->appConfig->method("getTaskStackId")->willReturn($stackId);
    }
}
