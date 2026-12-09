<?php

declare(strict_types=1);

/**
 *
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 */

namespace OCA\Eurooffice\Tests\Unit;

use OCA\Eurooffice\AppConfig;
use OCA\Eurooffice\Crypt;
use OCA\Eurooffice\Vendor\Firebase\JWT\JWT;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Crypt::class)]
class CryptTest extends TestCase {

    private const KEY = "0123456789abcdef0123456789abcdef";

    private Crypt $crypt;

    protected function setUp(): void {
        parent::setUp();
        $appConfig = $this->createMock(AppConfig::class);
        $appConfig->method("getSKey")->willReturn(self::KEY);
        $this->crypt = new Crypt($appConfig);
    }

    public function testFreshHashIsAcceptedAndExpiresAfterLinkLifetime(): void {
        [$data, $error] = $this->crypt->readHash($this->crypt->getHash(["action" => "download", "fileId" => 1]));

        $this->assertNull($error);
        $this->assertSame("download", $data->action);
        $this->assertEqualsWithDelta(time() + Crypt::LINK_LIFETIME, $data->exp, 5);
    }

    public function testEditorHashExpiresAfterEditorLifetime(): void {
        [$data, $error] = $this->crypt->readHash($this->crypt->getHash(["action" => "track"], Crypt::EDITOR_LINK_LIFETIME));

        $this->assertNull($error);
        $this->assertEqualsWithDelta(time() + Crypt::EDITOR_LINK_LIFETIME, $data->exp, 5);
    }

    public function testExplicitExpiryIsKept(): void {
        $exp = time() + 30;
        [$data] = $this->crypt->readHash($this->crypt->getHash(["action" => "direct", "exp" => $exp]));

        $this->assertSame($exp, $data->exp);
    }

    public function testExpiredHashIsRejected(): void {
        [$data, $error] = $this->crypt->readHash($this->crypt->getHash(["action" => "download"], -1));

        $this->assertNull($data);
        $this->assertSame("Expired token", $error);
    }

    public function testHashWithoutExpiryIsRejected(): void {
        [$data, $error] = $this->crypt->readHash(JWT::encode(["action" => "download", "fileId" => 1], self::KEY, "HS256"));

        $this->assertNull($data);
        $this->assertSame("token has no expiry", $error);
    }
}
