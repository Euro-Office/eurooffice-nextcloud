<?php

declare(strict_types=1);

/**
 *
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 */

namespace OCA\Eurooffice\Tests\Unit\AuditLog;

use OCA\Eurooffice\AuditLog\Operation;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use Test\TestCase;

#[CoversClass(Operation::class)]
class OperationTest extends TestCase {

    /**
     * Every operation id has the app.entity.action format required by the server.
     */
    public function testOperationIdsMatchFormat(): void {
        foreach (Operation::cases() as $operation) {
            $this->assertMatchesRegularExpression("/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/", $operation->value);
            $this->assertStringStartsWith("eurooffice.", $operation->value);
        }
    }

    /**
     * The event carries the message, the named parameters and the operation.
     */
    public function testEventCarriesMessageAndParameters(): void {
        $event = Operation::SharePermissionsUpdated->event("Share %s on file %s set to %s", [
            "shareId" => "ocinternal:12",
            "fileId" => 42,
            "permissions" => 4,
        ]);

        $this->assertSame("Share %s on file %s set to %s", $event->getLogMessage());
        $this->assertSame(["shareId" => "ocinternal:12", "fileId" => 42, "permissions" => 4], $event->getParameters());
        $this->assertFalse($event->getObfuscateParameters());
        $this->assertOperation(Operation::SharePermissionsUpdated, $event);
    }

    /**
     * A null parameter is logged as an empty string.
     */
    public function testNullParameterBecomesEmptyString(): void {
        $event = Operation::CommonSettingsUpdated->event("Groups %s", ["limitGroups" => null]);

        $this->assertSame(["limitGroups" => ""], $event->getParameters());
    }

    private function assertOperation(Operation $operation, CriticalActionPerformedEvent $event): void {
        if (method_exists($event, "getOperation")) {
            $this->assertSame($operation->value, $event->getOperation());
        }
    }
}
