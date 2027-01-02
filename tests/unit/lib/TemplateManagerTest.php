<?php

declare(strict_types=1);

/**
 *
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 */

namespace OCA\Eurooffice\Tests\Unit;

use OCA\Eurooffice\TemplateManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Test\TestCase;

/**
 * Covers the paths TemplateManager builds into the document-templates submodule.
 *
 * These assert that the files exist on disk, not just that the path string looks
 * plausible. A path-shape assertion passes even when the submodule layout and the
 * code disagree, and that mismatch is silent in production: getEmptyTemplate()
 * returns false and FileCreator / CreateFromTemplateListener write a 0-byte file
 * without raising anything.
 */
#[CoversClass(TemplateManager::class)]
class TemplateManagerTest extends TestCase {

    private const EXTENSIONS = [".docx", ".xlsx", ".pptx", ".odt", ".ods", ".odp"];

    /**
     * @return array<string, string> the language code to locale directory map the
     *                               production code resolves against
     */
    private static function localePathMap(): array {
        $property = (new ReflectionClass(TemplateManager::class))->getProperty("localPath");
        $property->setAccessible(true);

        return $property->getValue();
    }

    public static function extensionProvider(): array {
        return array_combine(self::EXTENSIONS, array_map(static fn ($ext) => [$ext], self::EXTENSIONS));
    }

    /**
     * The submodule has to be checked out before any of the path assertions mean
     * anything, so fail once with a usable message instead of once per language.
     */
    public function testTemplateSubmoduleIsCheckedOut(): void {
        $localeDir = dirname(TemplateManager::getEmptyTemplatePath("default", ".docx"));
        $templateDir = dirname($localeDir);
        $submoduleDir = dirname($templateDir);

        $this->assertDirectoryExists(
            $submoduleDir,
            "document-templates submodule is not checked out; run: git submodule update --init --recursive"
        );
        $this->assertDirectoryExists(
            $templateDir,
            "the submodule is checked out but has no new/ directory; the pinned commit has the wrong layout"
        );
        $this->assertDirectoryExists($localeDir, "no default locale directory under new/");
    }

    /**
     * Guards the layout contract with the document-templates repository: the
     * per-locale templates live under new/, and dropping that segment is exactly
     * the regression that produces empty documents.
     */
    public function testEmptyTemplatePathIncludesTheNewDirectorySegment(): void {
        $path = TemplateManager::getEmptyTemplatePath("default", ".docx");

        $this->assertStringContainsString(
            DIRECTORY_SEPARATOR . "document-templates" . DIRECTORY_SEPARATOR . "new" . DIRECTORY_SEPARATOR,
            $path
        );
    }

    /**
     * Every language code the app can receive must resolve, through the production
     * function, to a template that is actually on disk.
     */
    #[DataProvider("extensionProvider")]
    public function testEveryLanguageResolvesToAnExistingTemplate(string $ext): void {
        $missing = [];

        foreach (array_keys(self::localePathMap()) as $lang) {
            if (!file_exists(TemplateManager::getEmptyTemplatePath($lang, $ext))) {
                $missing[] = $lang;
            }
        }

        $this->assertSame([], $missing, "no template{$ext} for language(s): " . implode(", ", $missing));
    }

    /**
     * An unknown language falls back to the default locale, and that fallback has
     * to resolve too, since it is the path every unmapped language ends up on.
     */
    public function testUnknownLanguageFallsBackToAnExistingDefaultTemplate(): void {
        $path = TemplateManager::getEmptyTemplatePath("zz-ZZ", ".docx");

        $this->assertStringContainsString(DIRECTORY_SEPARATOR . "default" . DIRECTORY_SEPARATOR, $path);
        $this->assertFileExists($path);
    }

    /**
     * A mapped language whose locale directory lacks the format falls back to the
     * default locale. The ODF blanks are locale-neutral and only ship in default/;
     * without this fallback every mapped language created 0-byte ODF files.
     */
    public function testMappedLanguageFallsBackToDefaultForMissingFormat(): void {
        $localePath = TemplateManager::getEmptyTemplatePath("de", ".docx");
        $this->assertStringContainsString(DIRECTORY_SEPARATOR . "de-DE" . DIRECTORY_SEPARATOR, $localePath);

        $path = TemplateManager::getEmptyTemplatePath("de", ".odt");

        $this->assertStringContainsString(DIRECTORY_SEPARATOR . "default" . DIRECTORY_SEPARATOR, $path);
        $this->assertFileExists($path);
    }

    #[DataProvider("extensionProvider")]
    public function testUploadAcceptsOoxmlAndOdfTemplates(string $ext): void {
        $this->assertTrue(TemplateManager::isTemplateType("template" . strtoupper($ext)));
    }

    public function testOoxmlTemplateFormatsAreAcceptedAndMapToTheirDocumentType(): void {
        $prefix = "application/vnd.openxmlformats-officedocument.";
        foreach (["dotx" => ["wordprocessingml", "document"], "xltx" => ["spreadsheetml", "spreadsheet"], "potx" => ["presentationml", "presentation"]] as $ext => [$format, $type]) {
            $this->assertTrue(TemplateManager::isTemplateType("template." . $ext));
            $this->assertSame($type, TemplateManager::getTypeTemplate($prefix . $format . ".template"));
        }
    }

    public function testOdfTemplatesMapToTheirDocumentType(): void {
        $this->assertSame("document", TemplateManager::getTypeTemplate("application/vnd.oasis.opendocument.text"));
        $this->assertSame("spreadsheet", TemplateManager::getTypeTemplate("application/vnd.oasis.opendocument.spreadsheet"));
        $this->assertSame("presentation", TemplateManager::getTypeTemplate("application/vnd.oasis.opendocument.presentation"));
    }

    /**
     * getEmptyTemplate() is what the callers actually use; it must return real
     * file contents rather than false.
     */
    #[DataProvider("extensionProvider")]
    public function testGetEmptyTemplateReturnsNonEmptyContent(string $ext): void {
        $content = TemplateManager::getEmptyTemplate("whatever" . $ext);

        $this->assertIsString($content, "getEmptyTemplate() returned false; the template path does not resolve");
        $this->assertNotSame("", $content);
    }
}
