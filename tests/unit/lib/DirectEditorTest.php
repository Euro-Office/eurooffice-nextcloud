<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Eurooffice\Tests\Unit;

use OCA\Eurooffice\AppConfig;
use OCA\Eurooffice\Crypt;
use OCA\Eurooffice\DirectEditor;
use OCA\Eurooffice\FileCreator;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\LoggerInterface;
use Test\TestCase;

#[CoversClass(DirectEditor::class)]
#[CoversClass(FileCreator::class)]
class DirectEditorTest extends TestCase {

    public function testCreatorsUseTheConfiguredFormat(): void {
        $appConfig = $this->createStub(AppConfig::class);
        $appConfig->method("isUserAllowedToUse")->willReturn(true);
        $appConfig->method("getNewFileExtensions")->willReturn(["document" => "odt", "spreadsheet" => "ods", "presentation" => "odp"]);

        $editor = new DirectEditor("eurooffice", $this->createStub(IL10N::class), $this->createStub(LoggerInterface::class), $appConfig, $this->createStub(Crypt::class));

        $this->assertSame([
            "odt" => "application/vnd.oasis.opendocument.text",
            "ods" => "application/vnd.oasis.opendocument.spreadsheet",
            "odp" => "application/vnd.oasis.opendocument.presentation",
        ], array_merge(...array_map(
            static fn (FileCreator $creator) => [$creator->getExtension() => $creator->getMimetype()],
            $editor->getCreators()
        )));
    }
}
