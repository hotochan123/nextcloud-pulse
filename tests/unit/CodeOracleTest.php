<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Controller\PublicController;
use OCA\Pulse\Controller\PublicVoteController;
use OCP\AppFramework\Http;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * An address blocked for unknown room codes got 429 for those, but an
 * existing room still opened: the difference told a script which codes
 * exist, limited only by its request rate (security audit 2026-12, I2).
 * Now existing rooms count towards BLOCKED_HIT_LIMIT for such an address and
 * answer like unknown codes beyond it. Phones already active in the room
 * never count, and an address that is not blocked is not touched at all.
 */
#[CoversClass(PublicVoteController::class)]
#[CoversClass(PublicController::class)]
class CodeOracleTest extends PublicControllerTestCase {
    private const HIT_ID = 'pulse-blocked-hit';

    public function testAnAddressThatIsNotBlockedCountsNothing(): void {
        $this->presenceRow = true;
        $this->sendCookies('__Host-pulse_vt=' . self::ANNA);

        $this->voteController()->state('ABCDEF');

        $this->assertNotContains(self::HIT_ID, array_column($this->callsTo('registerAnonRequest'), 0));
    }

    public function testABlockedAddressCountsAnExistingRoom(): void {
        $this->blocked = true;

        $response = $this->voteController()->state('ABCDEF');

        $this->assertSame(Http::STATUS_OK, $response->getStatus());
        $this->assertSame(
            [[self::HIT_ID, PublicVoteController::BLOCKED_HIT_LIMIT, PublicVoteController::NEW_TOKEN_PERIOD, self::IP]],
            array_values(array_filter($this->callsTo('registerAnonRequest'), static fn (array $c): bool => $c[0] === self::HIT_ID)),
        );
    }

    public function testBeyondTheLimitAnExistingRoomLooksLikeAnUnknownCode(): void {
        $this->blocked = true;
        $this->exhausted = [self::HIT_ID];

        $existing = $this->voteController()->state('ABCDEF');
        $this->room = null;
        $unknown = $this->voteController()->state('ZZZZZZ');

        $this->assertSame(Http::STATUS_TOO_MANY_REQUESTS, $existing->getStatus());
        $this->assertSame($unknown->getStatus(), $existing->getStatus());
        $this->assertEquals($unknown->getData(), $existing->getData());
        $this->assertSame([], $this->callsTo('publicState'));
    }

    public function testAPhoneAlreadyInTheRoomKeepsGoing(): void {
        // A hall in which someone mistyped the code ten times: those playing stay in.
        $this->blocked = true;
        $this->exhausted = [self::HIT_ID];
        $this->presenceRow = true;
        $this->sendCookies('__Host-pulse_vt=' . self::ANNA);

        $response = $this->voteController()->state('ABCDEF');

        $this->assertSame(Http::STATUS_OK, $response->getStatus());
        $this->assertNotContains(self::HIT_ID, array_column($this->callsTo('registerAnonRequest'), 0));
    }

    public function testAMadeUpCookieIsNoWayAround(): void {
        // Tokens are not signed: only a presence row in this room counts.
        $this->blocked = true;
        $this->exhausted = [self::HIT_ID];
        $this->sendCookies('__Host-pulse_vt=' . self::EVE);

        $this->assertSame(Http::STATUS_TOO_MANY_REQUESTS, $this->voteController()->state('ABCDEF')->getStatus());
    }

    public function testThePagesFollowTheSameRule(): void {
        $this->blocked = true;
        $this->exhausted = [self::HIT_ID];

        $this->assertSame(Http::STATUS_TOO_MANY_REQUESTS, $this->pageController()->show('ABCDEF')->getStatus());
        $this->assertSame(Http::STATUS_TOO_MANY_REQUESTS, $this->pageController()->screen('ABCDEF')->getStatus());

        $this->exhausted = [];
        $this->assertSame(Http::STATUS_OK, $this->pageController()->show('ABCDEF')->getStatus());
    }
}
