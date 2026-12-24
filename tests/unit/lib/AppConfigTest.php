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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Test\TestCase;

#[CoversClass(AppConfig::class)]
class AppConfigTest extends TestCase {

    protected function tearDown(): void {
        $this->restoreService(IAppManager::class);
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

    /**
     * The Plugins tab belongs to the standard editor layout: an admin who never
     * touched the setting must keep seeing it.
     */
    public function testGetShowPluginsTabDefaultsToTrueWhenUnset(): void {
        $this->assertTrue($this->createAppConfig("")->getShowPluginsTab());
    }

    public function testGetShowPluginsTabIsFalseWhenStoredFalse(): void {
        $appConfig = $this->createAppConfig("", $iAppConfig, ["showPluginsTab" => "false"]);
        $iAppConfig->expects($this->never())->method("setValueString");

        $this->assertFalse($appConfig->getShowPluginsTab());
    }

    /**
     * The value is stored as a JSON-encoded boolean string, like the other
     * boolean editor settings of this class (e.g. customizationPlugins).
     */
    public function testSetShowPluginsTabPersistsJsonBoolean(): void {
        $appConfig = $this->createAppConfig("", $iAppConfig);
        $iAppConfig->expects($this->once())->method("setValueString")->with("eurooffice", "showPluginsTab", "false");

        $appConfig->setShowPluginsTab(false);
    }

    private function createAppConfig(string $storedDefFormats, ?IAppConfig &$appConfig = null, array $storedValues = []): AppConfig {
        $appConfig = $this->createMock(IAppConfig::class);
        $appConfig->method("getValueString")->willReturnCallback(
            static fn (string $app, string $key, string $default = "") => match (true) {
                array_key_exists($key, $storedValues) => $storedValues[$key],
                $key === "defFormats" => $storedDefFormats,
                default => $default,
            }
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
