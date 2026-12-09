<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Controller\PublicVoteController;
use OCP\AppFramework\Http;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The phone's live reactions over HTTP: a tap answers with the phone's own
 * pressed kinds, GET /react reads them back after a reload. Only the phone's
 * own token ever reaches the service, nothing holds counts or a token, and a
 * phone without a cookie gets none and no new cookie.
 */
#[CoversClass(PublicVoteController::class)]
class PublicReactionTest extends PublicControllerTestCase {

    public function testTapAnswersWithThePhonesPressedKinds(): void {
        $this->sendCookies('__Host-pulse_vt=' . self::ANNA);
        $this->params = ['kind' => 'heart'];

        $response = $this->voteController()->react('ABCDEF');

        $this->assertSame(Http::STATUS_OK, $response->getStatus());
        $this->assertSame(['ok' => true, 'pressed' => ['heart']], $response->getData());
        $this->assertSame([[self::ANNA, 'heart']], $this->callsTo('react'));
    }

    public function testTapCarriesItsTargetState(): void {
        $this->sendCookies('__Host-pulse_vt=' . self::ANNA);
        foreach ([[true, true], ['false', false], [0, false], ['1', true]] as [$sent, $want]) {
            $this->calls = [];
            $this->params = ['kind' => 'clap', 'on' => $sent];
            $this->assertSame(Http::STATUS_OK, $this->voteController()->react('ABCDEF')->getStatus());
            $this->assertSame([[self::ANNA, 'clap', $want]], $this->callsTo('react'));
        }
    }

    public function testBrokenTargetStateIs400(): void {
        $this->sendCookies('__Host-pulse_vt=' . self::ANNA);
        foreach (['maybe', ['x'], 2] as $bad) {
            $this->calls = [];
            $this->params = ['kind' => 'clap', 'on' => $bad];
            $this->assertSame(Http::STATUS_BAD_REQUEST, $this->voteController()->react('ABCDEF')->getStatus());
            $this->assertSame([], $this->callsTo('react'));
        }
    }

    public function testReadsOnlyTheOwnReactions(): void {
        $this->sendCookies('__Host-pulse_vt=' . self::ANNA);

        $response = $this->voteController()->myReactions('ABCDEF');

        $this->assertSame(Http::STATUS_OK, $response->getStatus());
        $this->assertSame(['pressed' => ['like']], $response->getData());
        $this->assertSame([[self::ANNA]], $this->callsTo('myReactions'));
        $this->assertStringNotContainsString(self::ANNA, (string)json_encode($response->getData()));
        $this->assertNoCookies($response);
    }

    public function testWithoutCookieNoneAndNoNewCookie(): void {
        $response = $this->voteController()->myReactions('ABCDEF');

        $this->assertSame(Http::STATUS_OK, $response->getStatus());
        $this->assertSame(['pressed' => []], $response->getData());
        $this->assertSame([], $this->callsTo('myReactions'));
        $this->assertNoCookies($response);
        $this->assertSame(0, $this->issued, 'no new token');
    }

    public function testCrossSiteReadIs403(): void {
        $this->headers = ['Sec-Fetch-Site' => 'cross-site'];
        $this->sendCookies('__Host-pulse_vt=' . self::ANNA);

        $response = $this->voteController()->myReactions('ABCDEF');

        $this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
        $this->assertSame([], $this->calls, 'not even the code was looked up');
    }

    public function testUnknownRoomIs404(): void {
        $this->room = null;
        $this->sendCookies('__Host-pulse_vt=' . self::ANNA);

        $response = $this->voteController()->myReactions('ABCDEF');

        $this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
        $this->assertSame([], $this->callsTo('myReactions'));
    }
}
