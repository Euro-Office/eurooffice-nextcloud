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
use OCP\App\IAppManager;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Test\TestCase;

#[CoversClass(AppConfig::class)]
class AppConfigTest extends TestCase {

    protected function tearDown(): void {
        $this->restoreService(IAppManager::class);
        $this->restoreService(IUserSession::class);
        parent::tearDown();
    }

    public static function pdfDefaultProvider(): array {
        return [
            "no stored value, files_pdfviewer enabled" => ["", true, false],
            "no stored value, files_pdfviewer disabled" => ["", false, true],
            "stored pdf off, files_pdfviewer disabled" => ['{"pdf":false}', false, false],
            "stored pdf on, files_pdfviewer enabled" => ['{"pdf":true}', true, true],
            "only other formats stored, files_pdfviewer disabled" => ['{"docx":true}', false, true],
        ];
    }

    #[DataProvider("pdfDefaultProvider")]
    public function testPdfDefault(string $storedDefFormats, bool $pdfViewerEnabled, bool $expected): void {
        $appManager = $this->createMock(IAppManager::class);
        $appManager->method("isEnabledForUser")->with("files_pdfviewer")->willReturn($pdfViewerEnabled);
        $this->overwriteService(IAppManager::class, $appManager);

        $this->assertSame($expected, $this->createAppConfig($storedDefFormats)->formatsSetting()["pdf"]["def"]);
    }

    public static function savePdfDefaultProvider(): array {
        return [
            "unchanged computed off is not stored" => ["", true, ["docx" => true, "pdf" => false], '{"docx":true}'],
            "unchanged computed on is not stored" => ["", false, ["docx" => true, "pdf" => true], '{"docx":true}'],
            "changed from computed off is stored" => ["", true, ["docx" => true, "pdf" => true], '{"docx":true,"pdf":true}'],
            "changed from computed on is stored" => ["", false, ["docx" => true, "pdf" => false], '{"docx":true,"pdf":false}'],
            "explicit choice stays stored" => ['{"pdf":false}', true, ["docx" => true, "pdf" => false], '{"docx":true,"pdf":false}'],
        ];
    }

    #[DataProvider("savePdfDefaultProvider")]
    public function testSaveKeepsPdfDefaultUnsetUntilChanged(string $storedDefFormats, bool $pdfViewerEnabled, array $submitted, string $expectedStored): void {
        $appManager = $this->createMock(IAppManager::class);
        $appManager->method("isEnabledForUser")->with("files_pdfviewer")->willReturn($pdfViewerEnabled);
        $this->overwriteService(IAppManager::class, $appManager);

        $appConfig = $this->createAppConfig($storedDefFormats, $iAppConfig);
        $iAppConfig->expects($this->once())->method("setValueString")->with("eurooffice", "defFormats", $expectedStored);

        $appConfig->setDefaultFormats($submitted);
    }

    public static function newFileFormatProvider(): array {
        return [
            "not set keeps OOXML" => [null, "ooxml", ["document" => "docx", "spreadsheet" => "xlsx", "presentation" => "pptx"]],
            "odf" => ["odf", "odf", ["document" => "odt", "spreadsheet" => "ods", "presentation" => "odp"]],
            "unknown value falls back to OOXML" => ["pdf", "ooxml", ["document" => "docx", "spreadsheet" => "xlsx", "presentation" => "pptx"]],
        ];
    }

    #[DataProvider("newFileFormatProvider")]
    public function testNewFileFormat(?string $stored, string $expectedFormat, array $expectedExtensions): void {
        $iAppConfig = $this->createMock(IAppConfig::class);
        $iAppConfig->method("getValueString")->willReturnCallback(
            static fn (string $app, string $key, string $default = "") => $key === "newFileFormat" && $stored !== null ? $stored : $default
        );
        $appConfig = new AppConfig("eurooffice", $iAppConfig, $this->createMock(IConfig::class), $this->createMock(LoggerInterface::class), $this->createMock(ICacheFactory::class));

        $this->assertSame($expectedFormat, $appConfig->getNewFileFormat());
        $this->assertSame($expectedExtensions, $appConfig->getNewFileExtensions());
    }

    public static function odfFormatsProvider(): array {
        return [
            "odf forces open and edit" => ["odf", true],
            "ooxml keeps the stored checkboxes" => ["ooxml", false],
        ];
    }

    /**
     * Setting newFileFormat to odf alone (for example with occ) must make new ODF files open editable.
     */
    #[DataProvider("odfFormatsProvider")]
    public function testNewFileFormatOdfOpensOdfEditable(string $newFileFormat, bool $expected): void {
        $stored = [
            "newFileFormat" => $newFileFormat,
            "defFormats" => '{"odt":false,"ods":false,"odp":false,"docx":false,"xlsx":false,"pptx":false}',
            "editFormats" => '{"odt":false,"ods":false,"odp":false}',
        ];
        $iAppConfig = $this->createMock(IAppConfig::class);
        $iAppConfig->method("getValueString")->willReturnCallback(
            static fn (string $app, string $key, string $default = "") => $stored[$key] ?? $default
        );
        $cache = $this->createMock(ICache::class);
        $cache->method("get")->with("document_formats")->willReturn(json_encode(array_map(
            static fn (array $format) => ["name" => $format[0], "mime" => [$format[1]], "type" => $format[2], "actions" => ["view", "lossy-edit"], "convert" => ["pdf"]],
            [
                ["odt", "application/vnd.oasis.opendocument.text", "word"],
                ["ods", "application/vnd.oasis.opendocument.spreadsheet", "cell"],
                ["odp", "application/vnd.oasis.opendocument.presentation", "slide"],
                ["docx", "application/vnd.openxmlformats-officedocument.wordprocessingml.document", "word"],
                ["xlsx", "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet", "cell"],
                ["pptx", "application/vnd.openxmlformats-officedocument.presentationml.presentation", "slide"],
            ]
        )));
        $cacheFactory = $this->createMock(ICacheFactory::class);
        $cacheFactory->method("createLocal")->willReturn($cache);
        $appConfig = new AppConfig("eurooffice", $iAppConfig, $this->createMock(IConfig::class), $this->createMock(LoggerInterface::class), $cacheFactory);

        $formats = $appConfig->formatsSetting();
        foreach (["odt", "ods", "odp"] as $format) {
            $this->assertSame($expected, $formats[$format]["def"], "$format def");
            $this->assertSame($expected, $formats[$format]["edit"], "$format edit");
        }
        // an OOXML format the admin did not open by default stays that way with either setting
        foreach (["docx", "xlsx", "pptx"] as $format) {
            $this->assertFalse($formats[$format]["def"], "$format def");
        }
    }

    public static function customizationThemeProvider(): array {
        return [
            "nothing stored" => ["theme-system", [], "theme-system"],
            "dark in enabled themes" => ["theme-system", ["enabled-themes" => '["dark"]'], "default-dark"],
            "font theme before the color theme" => ["theme-system", ["enabled-themes" => '["opendyslexic","dark"]'], "default-dark"],
            "dark high contrast in enabled themes" => ["theme-system", ["enabled-themes" => '["dark-highcontrast"]'], "default-dark"],
            "invalid enabled themes" => ["theme-system", ["enabled-themes" => "dark"], "theme-system"],
            "color schema dark" => ["theme-system", ["color_schema" => "dark", "enabled-themes" => '["default"]'], "default-dark"],
            "color schema light" => ["theme-system", ["color_schema" => "light", "enabled-themes" => '["default"]'], "default-light"],
            "color schema wins over enabled themes" => ["theme-system", ["color_schema" => "default", "enabled-themes" => '["dark"]'], "theme-system"],
            "theme set by the administrator" => ["default-light", ["color_schema" => "dark"], "default-light"],
        ];
    }

    #[DataProvider("customizationThemeProvider")]
    public function testCustomizationTheme(string $adminTheme, array $userValues, string $expected): void {
        $user = $this->createMock(IUser::class);
        $user->method("getUID")->willReturn("admin");
        $userSession = $this->createMock(IUserSession::class);
        $userSession->method("getUser")->willReturn($user);
        $this->overwriteService(IUserSession::class, $userSession);

        $iAppConfig = $this->createMock(IAppConfig::class);
        $iAppConfig->method("getValueString")->willReturn($adminTheme);
        $config = $this->createMock(IConfig::class);
        $config->method("getUserValue")->willReturnCallback(
            static fn (string $userId, string $app, string $key, string $default = "") => $userValues[$key] ?? $default
        );
        $appConfig = new AppConfig("eurooffice", $iAppConfig, $config, $this->createMock(LoggerInterface::class), $this->createMock(ICacheFactory::class));

        $this->assertSame($expected, $appConfig->getCustomizationTheme());
    }

    private function createAppConfig(string $storedDefFormats, ?IAppConfig &$appConfig = null): AppConfig {
        $appConfig = $this->createMock(IAppConfig::class);
        $appConfig->method("getValueString")->willReturnCallback(
            static fn (string $app, string $key, string $default = "") => $key === "defFormats" ? $storedDefFormats : $default
        );

        $cache = $this->createMock(ICache::class);
        $cache->method("get")->with("document_formats")->willReturn(json_encode([
            ["name" => "pdf", "mime" => ["application/pdf"], "type" => "pdf", "actions" => ["view"], "convert" => ["pdf"]],
            ["name" => "docx", "mime" => ["application/vnd.openxmlformats-officedocument.wordprocessingml.document"], "type" => "word", "actions" => ["view", "edit"], "convert" => ["pdf"]],
        ]));
        $cacheFactory = $this->createMock(ICacheFactory::class);
        $cacheFactory->method("createLocal")->willReturn($cache);

        return new AppConfig("eurooffice", $appConfig, $this->createMock(IConfig::class), $this->createMock(LoggerInterface::class), $cacheFactory);
    }
}
