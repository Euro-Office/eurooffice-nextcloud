<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Eurooffice\Tests\Unit;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use OCA\Eurooffice\RemoteInstance;
use OCA\Files_Sharing\External\Storage as SharingExternalStorage;
use OCP\Files\File;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Test\TestCase;

#[CoversClass(RemoteInstance::class)]
class RemoteInstanceTest extends TestCase {

    protected function tearDown(): void {
        $this->restoreService(IClientService::class);
        parent::tearDown();
    }

    /**
     * Each case: exception of the key request, which has no response
     */
    public static function noResponseProvider(): array {
        return [
            "connection error" => [ConnectException::class],
            "request error without response" => [RequestException::class],
        ];
    }

    /**
     * The key request fails without a response when the remote instance cannot be reached
     */
    #[DataProvider("noResponseProvider")]
    public function testGetRemoteKeyWithoutResponse(string $exceptionClass): void {
        $exception = new $exceptionClass("Could not connect", $this->createStub(RequestInterface::class));

        $client = $this->createStub(IClient::class);
        $client->method("post")->willThrowException($exception);
        $clientService = $this->createStub(IClientService::class);
        $clientService->method("newClient")->willReturn($client);
        $this->overwriteService(IClientService::class, $clientService);

        $storage = $this->createStub(SharingExternalStorage::class);
        $storage->method("getRemote")->willReturn("https://remote.example");
        $storage->method("getToken")->willReturn("shareToken");
        $file = $this->createStub(File::class);
        $file->method("getId")->willReturn(42);
        $file->method("getStorage")->willReturn($storage);
        $file->method("getInternalPath")->willReturn("");

        $this->assertNull(RemoteInstance::getRemoteKey($file));
    }
}
