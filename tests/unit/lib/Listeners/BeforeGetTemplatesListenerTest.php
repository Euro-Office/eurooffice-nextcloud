<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Eurooffice\Tests\Unit\Listeners;

use OCA\Eurooffice\Listeners\BeforeGetTemplatesListener;
use OCA\Eurooffice\TemplateManager;
use OCA\Eurooffice\TemplateProvider;
use OCP\Files\Template\BeforeGetTemplatesEvent;
use OCP\Files\Template\Template;
use OCP\Server;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Test\TestCase;

#[CoversClass(BeforeGetTemplatesListener::class)]
#[Group("DB")]
class BeforeGetTemplatesListenerTest extends TestCase {
    private static function textTemplate(): string {
        $path = tempnam(sys_get_temp_dir(), "test");
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        $zip->addFromString("word/document.xml", '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p>'
            . '<w:sdt><w:sdtPr><w:alias w:val="Name"/><w:tag w:val="name"/><w:text/></w:sdtPr><w:sdtContent><w:r><w:t>Name</w:t></w:r></w:sdtContent></w:sdt></w:p></w:body></w:document>');
        $zip->close();
        $content = file_get_contents($path);
        unlink($path);
        return $content;
    }

    #[TestWith(["docx"])]
    #[TestWith(["dotx"])]
    public function testFieldsOfACommonTemplate(string $extension): void {
        $file = TemplateManager::getGlobalTemplateDir()->newFile("fields-test." . $extension, self::textTemplate());
        try {
            $template = new Template(TemplateProvider::class, (string)$file->getId(), $file);
            Server::get(BeforeGetTemplatesListener::class)->handle(new BeforeGetTemplatesEvent([$template], true));
            $this->assertSame(["name"], array_column($template->jsonSerialize()["fields"], "tag"));
        } finally {
            $file->delete();
        }
    }
}
