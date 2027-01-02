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
use PHPUnit\Framework\Attributes\TestWith;
use Test\TestCase;
use ZipArchive;

#[CoversClass(OoxmlTemplate::class)]
class OoxmlTemplateTest extends TestCase {

    private const PREFIX = "application/vnd.openxmlformats-officedocument.";

    private static function archive(string $contentType): string {
        $path = tempnam(sys_get_temp_dir(), "test");
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString("[Content_Types].xml", '<Types><Override PartName="/main.xml" ContentType="' . self::PREFIX . $contentType . '.main+xml"/></Types>');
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

        $this->assertSame(self::part(self::archive($document), "[Content_Types].xml"), self::part($converted, "[Content_Types].xml"));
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

    public function testInvalidFilesThrowAndLeaveNoTemporaryFile(): void {
        $before = glob(sys_get_temp_dir() . "/eotf*");
        try {
            self::convert("not a zip file");
            $this->fail("An invalid file was accepted");
        } catch (\RuntimeException) {
            $this->assertSame($before, glob(sys_get_temp_dir() . "/eotf*"));
        }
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
