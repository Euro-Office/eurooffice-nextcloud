<?php

declare(strict_types=1);

/**
 *
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 */

namespace OCA\Eurooffice\Tests\Unit;

use OCA\Eurooffice\OoxmlTemplate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Test\TestCase;
use ZipArchive;

#[CoversClass(OoxmlTemplate::class)]
class OoxmlTemplateTest extends TestCase {

    private const PREFIX = "application/vnd.openxmlformats-officedocument.";

    private static function types(string $contentType): string {
        return '<Types><Override PartName="/main.xml" ContentType="' . self::PREFIX . $contentType . '.main+xml"/></Types>';
    }

    private static function archive(string $contentType): string {
        return self::archiveWithTypes(self::types($contentType));
    }

    private static function archiveWithTypes(string $types): string {
        $path = tempnam(sys_get_temp_dir(), "test");
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString("[Content_Types].xml", $types);
        $zip->addFromString("main.xml", "<main>æøå</main>");
        $zip->close();
        $content = file_get_contents($path);
        unlink($path);
        return $content;
    }

    private static function convert(string $content): string {
        $input = fopen("php://temp", "r+b");
        fwrite($input, $content);
        rewind($input);
        return stream_get_contents(OoxmlTemplate::convert($input));
    }

    private static function part(string $content, string $name): string {
        $path = tempnam(sys_get_temp_dir(), "test");
        file_put_contents($path, $content);
        $zip = new ZipArchive();
        $zip->open($path);
        $part = $zip->getFromName($name);
        $zip->close();
        unlink($path);
        return $part;
    }

    #[TestWith(["wordprocessingml.template", "wordprocessingml.document"])]
    #[TestWith(["spreadsheetml.template", "spreadsheetml.sheet"])]
    #[TestWith(["presentationml.template", "presentationml.presentation"])]
    public function testConvertOnlyChangesTheContentTypeOfTheMainPart(string $template, string $document): void {
        $converted = self::convert(self::archive($template));

        $this->assertXmlStringEqualsXmlString(self::types($document), self::part($converted, "[Content_Types].xml"));
        $this->assertSame("<main>æøå</main>", self::part($converted, "main.xml"));
        $this->assertSame(self::PREFIX . $document, OoxmlTemplate::documentMimetype(self::PREFIX . $template));
        $this->assertSame(self::PREFIX . $template, OoxmlTemplate::templateMimetype(self::PREFIX . $document));
    }

    public function testRegularDocumentsAreLeftUnchanged(): void {
        $document = self::archive("wordprocessingml.document");

        $this->assertSame($document, self::convert($document));
        $this->assertSame("text/plain", OoxmlTemplate::documentMimetype("text/plain"));
        $this->assertNull(OoxmlTemplate::templateMimetype("application/vnd.oasis.opendocument.text"));
    }

    public function testConvertReadsOtherEncodings(): void {
        $types = '<?xml version="1.0" encoding="UTF-16"?>' . self::types("wordprocessingml.template");
        $converted = self::convert(self::archiveWithTypes(mb_convert_encoding("\u{FEFF}" . $types, "UTF-16LE", "UTF-8")));

        $this->assertXmlStringEqualsXmlString(self::types("wordprocessingml.document"), self::part($converted, "[Content_Types].xml"));
    }

    public static function invalidFiles(): array {
        return [
            "not a zip file" => ["not a zip file"],
            "empty content types" => [self::archiveWithTypes("")],
            "broken content types" => [self::archiveWithTypes("<Types>")],
            "no main part" => [self::archiveWithTypes("<Types/>")],
            "other main part" => [self::archiveWithTypes(self::types("drawingml.chart"))],
        ];
    }

    #[DataProvider("invalidFiles")]
    public function testInvalidFilesThrowAndLeaveNoTemporaryFile(string $content): void {
        $before = glob(sys_get_temp_dir() . "/eotf*");
        $error = null;
        try {
            self::convert($content);
        } catch (\RuntimeException $e) {
            $error = $e;
        }

        $this->assertNotNull($error, "An invalid file was accepted");
        $this->assertSame($before, glob(sys_get_temp_dir() . "/eotf*"));
    }

    #[TestWith(["Letter.dotx", "Letter.docx"])]
    #[TestWith(["Budget.XLTX", "Budget.xlsx"])]
    #[TestWith(["my.potx.potx", "my.potx.pptx"])]
    #[TestWith(["Letter.docx", "Letter.docx"])]
    #[TestWith(["Letter.odt", "Letter.odt"])]
    public function testDocumentName(string $template, string $document): void {
        $this->assertSame($document, OoxmlTemplate::documentName($template));
    }
}
