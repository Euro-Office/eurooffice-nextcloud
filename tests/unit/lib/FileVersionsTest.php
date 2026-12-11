<?php

declare(strict_types=1);

/**
 *
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 */

namespace OCA\Eurooffice\Tests\Unit;

use OC\Files\View;
use OCA\Eurooffice\FileVersions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[CoversClass(FileVersions::class)]
#[Group("DB")]
class FileVersionsTest extends TestCase {

    /**
     * History of files in group folders is stored once under __groupfolders/eurooffice, not per user.
     */
    public function testClearHistoryRemovesGroupFolderHistory(): void {
        $view = new View("/");
        foreach (["__groupfolders", "__groupfolders/eurooffice", "__groupfolders/eurooffice/42"] as $folder) {
            if (!$view->file_exists($folder)) {
                $view->mkdir($folder);
            }
        }
        $view->file_put_contents("__groupfolders/eurooffice/42/1700000000.json", "{}");

        $this->assertTrue(FileVersions::clearHistory());

        $this->assertFalse($view->file_exists("__groupfolders/eurooffice"));
    }
}
