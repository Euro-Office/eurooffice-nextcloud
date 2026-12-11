<?php

declare(strict_types=1);

/**
 *
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 */

namespace OCA\Eurooffice\AuditLog;

use OCP\Log\Audit\CriticalActionPerformedEvent;

/**
 * Admin audit log operations of the Euro-Office app
 */
enum Operation: string {
    case ServerSettingsUpdated = "eurooffice.server_settings.updated";
    case CommonSettingsUpdated = "eurooffice.common_settings.updated";
    case SecuritySettingsUpdated = "eurooffice.security_settings.updated";
    case VersionHistoryCleared = "eurooffice.version_history.cleared";
    case SharePermissionsUpdated = "eurooffice.share_permissions.updated";
    case DocumentOpened = "eurooffice.document.opened";

    /**
     * Builds the audit event; the operation is attached on servers whose event supports it (Nextcloud 36+).
     * Null parameters are logged as empty strings.
     *
     * @param array<string, string|int|null> $parameters named scalar parameters
     */
    public function event(string $message, array $parameters = []): CriticalActionPerformedEvent {
        $parameters = array_map(static fn (string|int|null $value): string|int => $value ?? "", $parameters);
        $arguments = [$message, $parameters, false];
        if (method_exists(CriticalActionPerformedEvent::class, "getOperation")) {
            $arguments[] = $this->value;
        }
        return new CriticalActionPerformedEvent(...$arguments);
    }
}
