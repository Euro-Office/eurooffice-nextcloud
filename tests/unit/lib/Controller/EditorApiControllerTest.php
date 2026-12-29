<?php

declare(strict_types=1);

/**
 *
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 */

namespace OCA\Eurooffice\Tests\Unit\Controller;

use NCU\Governance\ILabelManager;
use NCU\Governance\LabelModification;
use NCU\Governance\LabelType;
use NCU\Governance\ResourceLabel;
use NCU\Resource\ResourceReference;
use OCA\DAV\CalDAV\TimezoneService;
use OCA\Eurooffice\AppConfig;
use OCA\Eurooffice\AuditLog\Operation;
use OCA\Eurooffice\Controller\EditorApiController;
use OCA\Eurooffice\Crypt;
use OCA\Eurooffice\ExtraPermissions;
use OCA\Eurooffice\FileUtility;
use OCP\Actor\Actor;
use OCP\AppFramework\Http\JSONResponse;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\Lock\ILockManager;
use OCP\Files\Storage\IStorage;
use OCP\IAvatarManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\ITagManager;
use OCP\ITags;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\LoggerInterface;
use Test\TestCase;

#[CoversClass(EditorApiController::class)]
#[Group("DB")]
class EditorApiControllerTest extends TestCase {

    /**
     * Loading the editor logs the file, whether it came through a share link and whether the user can edit.
     */
    public function testConfigLogsDocumentOpened(): void {
        $eventDispatcher = $this->createMock(IEventDispatcher::class);
        $eventDispatcher->expects($this->once())->method("dispatchTyped")->willReturnCallback(function (CriticalActionPerformedEvent $event): void {
            $this->assertSame([
                "fileId" => 42,
                "path" => "/alice/files/report.docx",
                "shareLink" => "no",
                "canEdit" => "yes",
            ], $event->getParameters());
            if (method_exists($event, "getOperation")) {
                $this->assertSame(Operation::DocumentOpened->value, $event->getOperation());
            }
        });

        $createNewParams = null;
        $urlGenerator = $this->createStub(IURLGenerator::class);
        $urlGenerator->method("linkToRouteAbsolute")->willReturnCallback(function (string $route, array $params = []) use (&$createNewParams): string {
            if ($route === "eurooffice.editor.create_new") {
                $createNewParams = $params;
            }
            return "https://cloud.example.com/";
        });

        $this->createController(["enabled" => false], $eventDispatcher, $urlGenerator)->config(42);

        // "Create new" from inside the editor uses the configured format for new files
        $this->assertStringEndsWith(".odt", $createNewParams["name"] ?? "");
    }

    public function testWatermarkKeepsUnknownPlaceholders(): void {
        $this->assertSame("alice {unknown}", $this->watermarkText("{userId} {unknown}"));
    }

    public function testWatermarkLeavesMissingEmailEmpty(): void {
        $this->assertSame("|alice", $this->watermarkText("{email}|{userId}"));
    }

    public function testWatermarkClassificationIsEmptyWithoutGovernance(): void {
        if (interface_exists(ILabelManager::class)) {
            $labelManager = $this->createMock(ILabelManager::class);
            $labelManager->method("isAvailable")->willReturn(false);
            $labelManager->expects($this->never())->method("getAssignedLabels");
            $this->overwriteService(ILabelManager::class, $labelManager);
        }

        $this->assertSame("|alice", $this->watermarkText("{classification}|{userId}"));
    }

    /**
     * Alice is signed in and views a file of bob. A share link reads the labels as bob, even with alice signed in.
     */
    #[TestWith(["", "alice"])]
    #[TestWith(["share-token", "bob"])]
    public function testWatermarkShowsSensitivityLabels(string $shareToken, string $labelReader): void {
        if (!interface_exists(ILabelManager::class)) {
            $this->markTestSkipped("The label API needs Nextcloud 36");
        }
        $label = fn(LabelType $type, string $name, int $priority) => new ResourceLabel(
            "id-" . $name,
            $type,
            $name,
            null,
            null,
            $priority,
            true,
            LabelModification::No,
            LabelModification::No
        );
        $labelManager = $this->createMock(ILabelManager::class);
        $labelManager->method("isAvailable")->willReturn(true);
        $labelManager->expects($this->once())->method("getAssignedLabels")
            ->willReturnCallback(function (Actor $actor, ResourceReference $resource) use ($label, $labelReader): array {
                $this->assertSame($labelReader, $actor->principal->id);
                $this->assertSame("files:node/42", $resource->key());
                return [
                    $label(LabelType::Sensitivity, "Confidential", 2),
                    $label(LabelType::Retention, "Keep 10 years", 0),
                    $label(LabelType::Sensitivity, "Internal", 1),
                ];
            });
        $this->overwriteService(ILabelManager::class, $labelManager);

        $this->assertSame("Internal, Confidential", $this->watermarkText("{classification}", $shareToken));
    }

    private function watermarkText(string $template, string $shareToken = ""): string {
        $controller = $this->createController([
            "enabled" => true,
            "text" => $template,
            "linkAll" => true,
            "shareAll" => true,
            "shareRead" => false,
            "allGroups" => false,
            "allTags" => false,
        ], $this->createStub(IEventDispatcher::class));

        $response = $controller->config(42, shareToken: $shareToken);

        $this->assertInstanceOf(JSONResponse::class, $response);
        return $response->getData()["document"]["options"]["watermark_on_draw"]["paragraphs"][0]["runs"][0]["text"];
    }

    private function createController(array $watermarkSettings, IEventDispatcher $eventDispatcher, ?IURLGenerator $urlGenerator = null): EditorApiController {
        $user = $this->createStub(IUser::class);
        $user->method("getUID")->willReturn("alice");
        $userSession = $this->createStub(IUserSession::class);
        $userSession->method("getUser")->willReturn($user);
        $owner = $this->createStub(IUser::class);
        $owner->method("getUID")->willReturn("bob");
        $file = $this->createStub(File::class);
        $file->method("getOwner")->willReturn($owner);
        $file->method("getId")->willReturn(42);
        $file->method("getName")->willReturn("report.docx");
        $file->method("getPath")->willReturn("/alice/files/report.docx");
        $file->method("isReadable")->willReturn(true);
        $file->method("isUpdateable")->willReturn(true);
        $file->method("getParent")->willReturn($this->createStub(Folder::class));
        $file->method("getStorage")->willReturn($this->createStub(IStorage::class));
        $folder = $this->createStub(interface_exists(IUserFolder::class) ? IUserFolder::class : Folder::class);
        $folder->method("getById")->willReturn([$file]);
        $root = $this->createStub(IRootFolder::class);
        $root->method("getUserFolder")->willReturn($folder);
        $fileUtility = $this->createStub(FileUtility::class);
        $fileUtility->method("getFileByToken")->willReturn([$file, null, $this->createStub(IShare::class)]);
        $appConfig = $this->createStub(AppConfig::class);
        $appConfig->method("isUserAllowedToUse")->willReturn(true);
        $appConfig->method("getWatermarkSettings")->willReturn($watermarkSettings);
        $appConfig->method("getNewFileExtensions")->willReturn(["document" => "odt", "spreadsheet" => "ods", "presentation" => "odp"]);
        $appConfig->method("formatsSetting")->willReturn(["docx" => ["type" => "word", "edit" => true, "mime" => ["application/vnd.openxmlformats-officedocument.wordprocessingml.document"]]]);
        $timezoneService = $this->createStub(TimezoneService::class);
        $timezoneService->method("getDefaultTimezone")->willReturn("UTC");

        $tagManager = $this->createStub(ITagManager::class);
        $tagManager->method("load")->willReturn($this->createStub(ITags::class));

        return new EditorApiController(
            "eurooffice",
            $this->createStub(IRequest::class),
            $root,
            $userSession,
            $this->createStub(IUserManager::class),
            $urlGenerator ?? $this->createStub(IURLGenerator::class),
            $this->createStub(IL10N::class),
            $this->createStub(LoggerInterface::class),
            $appConfig,
            $this->createStub(Crypt::class),
            $tagManager,
            $this->createStub(ILockManager::class),
            $timezoneService,
            $fileUtility,
            $this->createStub(IAvatarManager::class),
            $this->createStub(ExtraPermissions::class),
            $this->createStub(IFactory::class),
            $eventDispatcher
        );
    }

    public static function editorLinkProvider(): array {
        return [
            "track link" => ["getCallbackUrl"],
            "document link" => ["getUrl"],
        ];
    }

    #[DataProvider("editorLinkProvider")]
    public function testEditorLinksUseEditorLifetime(string $method): void {
        $crypt = $this->createMock(Crypt::class);
        $crypt->expects($this->once())
            ->method("getHash")
            ->with($this->anything(), Crypt::EDITOR_LINK_LIFETIME)
            ->willReturn("hash");

        $constructorArgs = [];
        foreach ((new \ReflectionMethod(EditorApiController::class, "__construct"))->getParameters() as $parameter) {
            $constructorArgs[] = match ($parameter->getName()) {
                "appName" => "eurooffice",
                "crypt" => $crypt,
                default => $this->createStub($parameter->getType()->getName()),
            };
        }
        $controller = new EditorApiController(...$constructorArgs);

        (new \ReflectionMethod($controller, $method))->invoke($controller, $method === "getUrl"
            ? $this->createConfiguredStub(File::class, ["getId" => 1])
            : ["action" => "track"]);
    }
}
