<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Service\AiDraftException;
use OCA\Pulse\Service\AiPolicy;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Config\IUserConfig;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IMemcache;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The daily AI limit used to be read before scheduling and written after:
 * parallel starts all read the same count and all passed (security audit
 * 2026-12, L15). claimDaily checks and counts in one step under a lock in
 * the locking cache, reading the count fresh; refundDaily gives back a
 * start that never reached the provider.
 */
#[CoversClass(AiPolicy::class)]
class AiDailyClaimTest extends TestCase {
    private const NOW = 1_800_000_000;

    /** What the database holds. */
    private ?string $stored = null;
    /** What this request's user config read earlier and still holds. */
    private ?string $cached = null;
    /** @var list<string> */
    private array $events = [];
    private bool $lockTaken = false;
    private int $limit = 2;

    public function testClaimsCountUpToTheLimit(): void {
        $policy = $this->policy();
        $policy->claimDaily('alice');
        $policy->claimDaily('alice');

        try {
            $policy->claimDaily('alice');
            $this->fail('a third start passed');
        } catch (AiDraftException $e) {
            $this->assertSame(429, $e->status());
        }
        $this->assertSame(date('Y-m-d', self::NOW) . ':2', $this->stored);
    }

    public function testTheCountIsReadFreshUnderTheLock(): void {
        // Another request counted after this one read the user config:
        // without the fresh read, both would pass on the old count.
        $this->stored = date('Y-m-d', self::NOW) . ':2';
        $this->cached = date('Y-m-d', self::NOW) . ':1';

        $this->expectException(AiDraftException::class);
        $this->policy()->claimDaily('alice');
    }

    public function testCheckAndCountRunInsideTheLock(): void {
        $this->policy()->claimDaily('alice');

        $this->assertSame(['lock', 'fresh', 'read', 'write', 'unlock'], array_values(array_unique($this->events)));
    }

    public function testATakenLockIsWaitedForAndThenRefused(): void {
        $this->lockTaken = true;

        try {
            $this->policy()->claimDaily('alice');
            $this->fail('passed a taken lock');
        } catch (AiDraftException $e) {
            $this->assertSame(429, $e->status());
        }
        $this->assertNull($this->stored, 'nothing counted');
    }

    public function testARefundGivesTheStartBack(): void {
        $policy = $this->policy();
        $policy->claimDaily('alice');
        $policy->claimDaily('alice');

        $policy->refundDaily('alice');
        $this->assertSame(date('Y-m-d', self::NOW) . ':1', $this->stored);
        $policy->refundDaily('alice');
        $this->assertNull($this->stored, 'back to no count at all');
        $policy->refundDaily('alice');
        $this->assertNull($this->stored, 'never below zero');
    }

    private function policy(): AiPolicy {
        $app = $this->createMock(IAppConfig::class);
        $app->method('getValueString')->willReturnCallback(
            fn (string $a, string $key, string $default = ''): string => $key === AiPolicy::KEY_DAILY ? (string)$this->limit : $default
        );
        $config = $this->createMock(IConfig::class);
        $config->method('getUserValue')->willReturnCallback(function (): string {
            $this->events[] = 'read';
            return $this->cached ?? $this->stored ?? '';
        });
        $config->method('setUserValue')->willReturnCallback(function (string $u, string $a, string $k, mixed $v): void {
            $this->events[] = 'write';
            $this->stored = $this->cached = (string)$v;
        });
        $config->method('deleteUserValue')->willReturnCallback(function (): void {
            $this->stored = $this->cached = null;
        });
        $userConfig = $this->createMock(IUserConfig::class);
        $userConfig->method('clearCache')->willReturnCallback(function (): void {
            $this->events[] = 'fresh';
            $this->cached = null;
        });
        $lock = $this->createMock(IMemcache::class);
        $lock->method('add')->willReturnCallback(function (): bool {
            if ($this->lockTaken) {
                return false;
            }
            $this->events[] = 'lock';
            return true;
        });
        $lock->method('remove')->willReturnCallback(function (): bool {
            $this->events[] = 'unlock';
            return true;
        });
        $caches = $this->createMock(ICacheFactory::class);
        $caches->method('createLocking')->willReturn($lock);
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(self::NOW);
        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnArgument(0);
        $l10n->method('n')->willReturnArgument(1);
        return new AiPolicy($app, $config, $time, $l10n, $caches, $userConfig);
    }
}
