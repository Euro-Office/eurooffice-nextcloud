<?php
/**
 *
 * (c) Copyright Ascensio System SIA 2026
 *
 * This program is a free software product.
 * You can redistribute it and/or modify it under the terms of the GNU Affero General Public License
 * (AGPL) version 3 as published by the Free Software Foundation.
 * In accordance with Section 7(a) of the GNU AGPL its Section 15 shall be amended to the effect
 * that Ascensio System SIA expressly excludes the warranty of non-infringement of any third-party rights.
 *
 * This program is distributed WITHOUT ANY WARRANTY;
 * without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 * For details, see the GNU AGPL at: http://www.gnu.org/licenses/agpl-3.0.html
 *
 * The interactive user interfaces in modified source and object code versions of the Program
 * must display Appropriate Legal Notices, as required under Section 5 of the GNU AGPL version 3.
 *
 *
 * All the Product's GUI elements, including illustrations and icon sets, as well as technical
 * writing content are licensed under the terms of the Creative Commons Attribution-ShareAlike 4.0 International.
 * See the License terms at http://creativecommons.org/licenses/by-sa/4.0/legalcode
 *
 */

namespace OCA\Eurooffice\Listeners;

use OCP\App\IAppManager;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Template\FileCreatedFromTemplateEvent;

use OCA\Eurooffice\TemplateFields;
use OCA\Eurooffice\TemplateManager;
use Psr\Log\LoggerInterface;

/**
 * CreateFromTemplate listener
 */
class CreateFromTemplateListener implements IEventListener {

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly IAppManager $appManager,
    ) {}

    /**
     * Write the empty template for a new blank file, or fill a .docx template
     * with the values from Nextcloud's template dialog.
     */
    public function handle(Event $event): void {
        if (!$event instanceof FileCreatedFromTemplateEvent) {
            return;
        }

        $template = $event->getTemplate();
        $targetFile = $event->getTarget();
        if ($template === null) {
            $name = $targetFile->getName();
            $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (!in_array($extension, ["docx", "xlsx", "pptx", "odt", "ods", "odp", "pdf"], true)) {
                return;
            }
            $templateEmpty = TemplateManager::getEmptyTemplate($name);
            if ($templateEmpty) {
                $targetFile->putContent($templateEmpty);
            }
            return;
        }

        // Values from Nextcloud's template dialog; see BeforeGetTemplatesListener
        $fields = $event->getTemplateFields();
        if (!empty($fields) && $template->getMimeType() === TemplateFields::MIMETYPE
            && !$this->appManager->isEnabledForUser("richdocuments")) {
            try {
                $path = tempnam(sys_get_temp_dir(), "eotf");
                if ($path === false) {
                    throw new \RuntimeException("Could not create a temporary file");
                }
                try {
                    $input = $template->fopen("rb");
                    if (!is_resource($input)) {
                        throw new \RuntimeException("Could not open the template");
                    }
                    try {
                        if (file_put_contents($path, $input) === false) {
                            throw new \RuntimeException("Could not copy the template");
                        }
                    } finally {
                        fclose($input);
                    }
                    TemplateFields::fill($path, $fields);
                    $output = fopen($path, "rb");
                    if ($output === false) {
                        throw new \RuntimeException("Could not open the filled template");
                    }
                    try {
                        $targetFile->putContent($output);
                    } finally {
                        // putContent() may have closed the stream, which psalm cannot know
                        /** @psalm-suppress RedundantCondition */
                        if (is_resource($output)) {
                            fclose($output);
                        }
                    }
                } finally {
                    unlink($path);
                }
            } catch (\Throwable $e) {
                // Remove the unfilled copy; Nextcloud then reports that the file could not be created
                $this->logger->error("Could not fill the template fields of " . $targetFile->getName(), ["exception" => $e]);
                $targetFile->delete();
                throw new \RuntimeException("Could not fill the template fields", 0, $e);
            }
        }
    }
}
