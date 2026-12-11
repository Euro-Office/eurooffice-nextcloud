<?php

declare(strict_types=1);

/**
 *
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 */

namespace OCA\Eurooffice\Tests\Unit;

use OCA\Eurooffice\AppConfig;
use OCA\Eurooffice\ExtraPermissions;
use OCP\Constants;
use OCP\DB\IPreparedStatement;
use OCP\Files\File;
use OCP\IDBConnection;
use OCP\Share\IManager;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

#[CoversClass(ExtraPermissions::class)]
class ExtraPermissionsTest extends TestCase {

    private IDBConnection&MockObject $connection;
    private ExtraPermissions $extraPermissions;

    public function setUp(): void {
        parent::setUp();
        $share = $this->createStub(IShare::class);
        $share->method("getId")->willReturn("12");
        $share->method("getNodeId")->willReturn(42);
        $share->method("getSharedBy")->willReturn("alice");
        $share->method("getShareOwner")->willReturn("bob");
        $share->method("getNode")->willReturn($this->createStub(File::class));
        $share->method("getId")->willReturn("12");
        $share->method("getShareType")->willReturn(IShare::TYPE_USER);
        $share->method("getPermissions")->willReturn(Constants::PERMISSION_READ);
        $shareManager = $this->createStub(IManager::class);
        $shareManager->method("getShareById")->willReturn($share);
        $this->connection = $this->createMock(IDBConnection::class);
        $this->extraPermissions = new ExtraPermissions(
            $this->createStub(LoggerInterface::class),
            $shareManager,
            $this->createStub(AppConfig::class),
            $this->connection,
            null
        );
    }

    public static function foreignShareProvider(): array {
        return [
            "share of another file" => [43, "alice"],
            "share of another user" => [42, "mallory"],
        ];
    }

    /**
     * Permissions are only stored for a share of the given file that the user created or owns.
     */
    #[DataProvider("foreignShareProvider")]
    public function testSetExtraRejectsForeignShare(int $fileId, string $userId): void {
        $this->connection->expects($this->never())->method("prepare");

        $this->assertFalse($this->extraPermissions->setExtra("12", 0, 0, $fileId, $userId));
    }

    public static function ownShareProvider(): array {
        return [
            "share creator" => ["alice"],
            "file owner" => ["bob"],
        ];
    }

    /**
     * The share creator and the file owner may both store permissions.
     */
    #[DataProvider("ownShareProvider")]
    public function testSetExtraStoresOwnShare(string $userId): void {
        $statement = $this->createMock(IPreparedStatement::class);
        $statement->expects($this->once())->method("execute")->with(["12", 0]);
        $this->connection->expects($this->once())->method("prepare")->willReturn($statement);

        $this->extraPermissions->setExtra("12", 0, 0, 42, $userId);
    }
}
