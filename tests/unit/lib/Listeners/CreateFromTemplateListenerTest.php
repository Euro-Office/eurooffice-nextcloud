<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Eurooffice\Tests\Unit\Listeners;

use OCA\Eurooffice\Listeners\CreateFromTemplateListener;
use OCA\Eurooffice\TemplateManager;
use OCP\Server;
use OCP\Files\File;
use OCP\Files\Template\FileCreatedFromTemplateEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\LoggerInterface;
use Test\TestCase;

#[CoversClass(CreateFromTemplateListener::class)]
class CreateFromTemplateListenerTest extends TestCase {
    public function testCreatingMarkdownSkipsEmptyTemplateLookup(): void {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method("error");
        $this->overwriteService(LoggerInterface::class, $logger);

        $target = $this->createMock(File::class);
        $target->method("getName")->willReturn("notes.md");
        $target->expects($this->never())->method("putContent");

        Server::get(CreateFromTemplateListener::class)->handle(new FileCreatedFromTemplateEvent(null, $target, []));
    }

    #[TestWith(["form.PDF"])]
    #[TestWith(["New document.odt"])]
    #[TestWith(["New spreadsheet.ods"])]
    #[TestWith(["New presentation.odp"])]
    public function testCreatingWritesTheBundledTemplate(string $name): void {
        $content = TemplateManager::getEmptyTemplate($name);
        $this->assertIsString($content);
        $target = $this->createMock(File::class);
        $target->method("getName")->willReturn($name);
        $target->expects($this->once())->method("putContent")->with($content);

        Server::get(CreateFromTemplateListener::class)->handle(new FileCreatedFromTemplateEvent(null, $target, []));
    }

    private static function textTemplate(string $mainType): string {
        $path = tempnam(sys_get_temp_dir(), "test");
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        $zip->addFromString("[Content_Types].xml", '<Types><Override PartName="/word/document.xml" ContentType="' . $mainType . '.main+xml"/></Types>');
        $zip->addFromString("word/document.xml", '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p>'
            . '<w:sdt><w:sdtPr><w:tag w:val="name"/><w:text/></w:sdtPr><w:sdtContent><w:r><w:t>Name</w:t></w:r></w:sdtContent></w:sdt></w:p></w:body></w:document>');
        $zip->close();
        $content = file_get_contents($path);
        unlink($path);
        return $content;
    }

    /**
     * @return array{string, string} the content types and the document part
     */
    private function createFrom(string $templateMimetype, array $fields): array {
        $content = self::textTemplate($templateMimetype);
        $template = $this->createMock(File::class);
        $template->method("getMimeType")->willReturn($templateMimetype);
        $target = $this->createMock(File::class);
        $target->method("getName")->willReturn("letter.docx");
        $target->method("getMimeType")->willReturn("application/vnd.openxmlformats-officedocument.wordprocessingml.document");
        $target->method("fopen")->willReturnCallback(static function () use ($content) {
            $stream = fopen("php://temp", "r+b");
            fwrite($stream, $content);
            rewind($stream);
            return $stream;
        });
        $written = null;
        $target->method("putContent")->willReturnCallback(static function ($data) use (&$written): void {
            $written = stream_get_contents($data);
        });
        $target->expects($this->never())->method("delete");

        Server::get(CreateFromTemplateListener::class)->handle(new FileCreatedFromTemplateEvent($template, $target, $fields));

        $path = tempnam(sys_get_temp_dir(), "test");
        file_put_contents($path, $written ?? $content);
        $zip = new \ZipArchive();
        $zip->open($path);
        $parts = [$zip->getFromName("[Content_Types].xml"), $zip->getFromName("word/document.xml")];
        $zip->close();
        unlink($path);
        return $parts;
    }

    #[TestWith(["application/vnd.openxmlformats-officedocument.wordprocessingml.document"])]
    #[TestWith(["application/vnd.openxmlformats-officedocument.wordprocessingml.template"])]
    public function testFillsTextTemplatesAndWritesARegularDocument(string $templateMimetype): void {
        [$types, $document] = $this->createFrom($templateMimetype, ["ContentControls.ByIndex.0" => ["content" => "Søren"]]);

        $this->assertStringContainsString("wordprocessingml.document.main+xml", $types);
        $this->assertStringNotContainsString("wordprocessingml.template", $types);
        $this->assertStringContainsString("Søren", $document);
    }

    public function testTemplateFormatIsConvertedWithoutFieldsToo(): void {
        [$types, $document] = $this->createFrom("application/vnd.openxmlformats-officedocument.wordprocessingml.template", []);

        $this->assertStringContainsString("wordprocessingml.document.main+xml", $types);
        $this->assertStringContainsString("<w:t>Name</w:t>", $document);
    }
}
