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
}
