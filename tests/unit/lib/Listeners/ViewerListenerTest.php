<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Eurooffice\Tests\Unit\Listeners;

use OCA\Eurooffice\AppConfig;
use OCA\Eurooffice\FileUtility;
use OCA\Eurooffice\Listeners\ViewerListener;
use OCA\Viewer\Event\LoadViewer;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

// The Viewer app is not installed in the unit test job.
if (!class_exists(LoadViewer::class)) {
    class_alias(get_class(new class extends \OCP\EventDispatcher\Event {}), LoadViewer::class);
}

#[CoversClass(ViewerListener::class)]
class ViewerListenerTest extends TestCase {
    private function handle(bool $loggedIn, string $pathInfo, bool $sharerAllowed, bool $expectLoaded): void {
        $appConfig = $this->createMock(AppConfig::class);
        $appConfig->method("getDocumentServerUrl")->willReturn("https://ds.example");
        $appConfig->method("settingsAreSuccessful")->willReturn(true);
        $appConfig->method("isUserAllowedToUse")->willReturnCallback(
            fn(?string $userId = null) => $userId === "sharer" && $sharerAllowed
        );

        $request = $this->createMock(IRequest::class);
        $request->method("getParam")->with("token")->willReturn("abc");
        $request->method("getPathInfo")->willReturn($pathInfo);

        $userSession = $this->createMock(IUserSession::class);
        $userSession->method("isLoggedIn")->willReturn($loggedIn);

        $share = $this->createMock(IShare::class);
        $share->method("getSharedBy")->willReturn("sharer");
        $fileUtility = $this->createMock(FileUtility::class);
        $fileUtility->method("getShare")->willReturn([$share, null]);

        $initialState = $this->createMock(IInitialState::class);
        $initialState->expects($expectLoaded ? $this->once() : $this->never())->method("provideLazyInitialState");

        (new ViewerListener(
            $appConfig,
            $initialState,
            $this->createMock(IEventDispatcher::class),
            $request,
            $fileUtility,
            $userSession
        ))->handle(new LoadViewer());
    }

    public function testAnonymousVisitorUsesTheSharersPermission(): void {
        $this->handle(false, "/s/abc", true, true);
    }

    public function testAnonymousVisitorIsDeniedWhenTheSharerIsNotAllowed(): void {
        $this->handle(false, "/s/abc", false, false);
    }

    public function testLoggedInVisitorOutsideTheAllowedGroupsDoesNotFallBackToTheSharer(): void {
        $this->handle(true, "/s/abc", true, false);
    }

    public function testTokenOutsideAPublicSharePageIsNotLookedUp(): void {
        $this->handle(false, "/call/abc", true, false);
    }
}
