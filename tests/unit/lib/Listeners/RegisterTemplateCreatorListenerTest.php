<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Eurooffice\Tests\Unit\Listeners;

use OCA\Eurooffice\AppConfig;
use OCA\Eurooffice\Listeners\RegisterTemplateCreatorListener;
use OCP\Files\Template\ITemplateManager;
use OCP\Files\Template\RegisterTemplateCreatorEvent;
use OCP\Files\Template\TemplateFileCreator;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

#[CoversClass(RegisterTemplateCreatorListener::class)]
class RegisterTemplateCreatorListenerTest extends TestCase {

    public static function formatProvider(): array {
        return [
            "ooxml" => [
                ["document" => "docx", "spreadsheet" => "xlsx", "presentation" => "pptx"],
                [
                    ".docx" => [
                        "application/vnd.openxmlformats-officedocument.wordprocessingml.document",
                        "application/vnd.openxmlformats-officedocument.wordprocessingml.template",
                    ],
                    ".xlsx" => [
                        "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
                        "application/vnd.openxmlformats-officedocument.spreadsheetml.template",
                    ],
                    ".pptx" => [
                        "application/vnd.openxmlformats-officedocument.presentationml.presentation",
                        "application/vnd.openxmlformats-officedocument.presentationml.template",
                    ],
                ],
            ],
            "odf" => [
                ["document" => "odt", "spreadsheet" => "ods", "presentation" => "odp"],
                [
                    ".odt" => ["application/vnd.oasis.opendocument.text"],
                    ".ods" => ["application/vnd.oasis.opendocument.spreadsheet"],
                    ".odp" => ["application/vnd.oasis.opendocument.presentation"],
                ],
            ],
        ];
    }

    #[DataProvider("formatProvider")]
    public function testRegistersCreatorsForTheConfiguredFormat(array $extensions, array $expected): void {
        $mimes = array_combine(array_map(static fn (string $ext) => ltrim($ext, "."), array_keys($expected)), $expected);
        $appConfig = $this->createStub(AppConfig::class);
        $appConfig->method("getDocumentServerUrl")->willReturn("https://docs.example.com/");
        $appConfig->method("settingsAreSuccessful")->willReturn(true);
        $appConfig->method("isUserAllowedToUse")->willReturn(true);
        $appConfig->method("getNewFileExtensions")->willReturn($extensions);
        $appConfig->method("getMimeType")->willReturnCallback(static fn (string $ext) => $mimes[$ext][0]);
        $l10n = $this->createStub(IL10N::class);
        $l10n->method("t")->willReturnArgument(0);

        $factories = [];
        $templateManager = $this->createStub(ITemplateManager::class);
        $templateManager->method("registerTemplateFileCreator")->willReturnCallback(function (callable $factory) use (&$factories): void {
            $factories[] = $factory;
        });

        (new RegisterTemplateCreatorListener($appConfig, $l10n))->handle(new RegisterTemplateCreatorEvent($templateManager));

        $registered = [];
        foreach ($factories as $factory) {
            $creator = $factory();
            $this->assertInstanceOf(TemplateFileCreator::class, $creator);
            $data = $creator->jsonSerialize();
            $registered[$data["extension"]] = $data["mimetypes"];
        }
        $this->assertSame($expected, $registered);
    }
}
