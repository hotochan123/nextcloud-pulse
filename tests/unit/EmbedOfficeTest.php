<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Controller\PublicController;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * /embed loads Microsoft's office.js into the Nextcloud origin. Opened in a
 * normal tab by someone signed in to Nextcloud, that third-party script had
 * the reach of their session (security audit 2026-12, M3). A signed-in
 * visitor now gets the shell without office.js and a CSP without Microsoft's
 * hosts; the script hosts are the CDN only, never all of *.microsoft.com.
 */
#[CoversClass(PublicController::class)]
class EmbedOfficeTest extends PublicControllerTestCase {

    public function testAnonymousVisitorGetsOfficeJsFromTheCdnOnly(): void {
        $response = $this->pageController()->embed();

        $this->assertTrue($response->getParams()['office']);
        $policy = $response->getContentSecurityPolicy()->buildPolicy();
        $this->assertMatchesRegularExpression('~script-src [^;]*https://appsjs\.microsoft\.com~', $policy);
        $this->assertDoesNotMatchRegularExpression('~script-src [^;]*\*\.microsoft\.com~', $policy);
        $this->assertStringContainsString("frame-ancestors 'self' *", $policy);
    }

    public function testSignedInVisitorGetsNoOfficeJs(): void {
        $this->loggedIn = true;

        $response = $this->pageController()->embed();

        $this->assertFalse($response->getParams()['office']);
        $policy = $response->getContentSecurityPolicy()->buildPolicy();
        $this->assertStringNotContainsString('microsoft.com', $policy);
        $this->assertStringNotContainsString('office.com', $policy);
    }
}
