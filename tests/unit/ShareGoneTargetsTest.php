<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\BackgroundJob\CleanupStaleRoomsJob;
use OCA\Pulse\Service\PollImageService;
use OCA\Pulse\Service\RoomService;
use OCA\Pulse\Service\ShareService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Shares to a user or group were only removed by the deletion listeners,
 * which do not run while Pulse is disabled; a new account or group with the
 * same ID then inherited "use" or "edit" on a colleague's decks (security
 * audit 2026-12, L9). The daily job now removes them: an account by the rule
 * that keeps a gone owner's rooms safe (ownerGone), a group once it has been
 * missing for GROUP_GONE_DAYS, so a directory that is only unavailable for a
 * while (the LDAP app disabled for an upgrade) costs nothing.
 */
#[CoversClass(CleanupStaleRoomsJob::class)]
class ShareGoneTargetsTest extends TestCase {
    private const NOW = 1_800_000_000;
    private const DAY = 86400;

    /** @var list<array{0: int, 1: string}> */
    private array $targets = [];
    /** @var list<string> accounts a user backend knows */
    private array $users = ['alice'];
    /** @var array<string, string> uid => lastLogin */
    private array $lastLogin = ['alice' => '1700000000', 'ldapuser' => '1700000000'];
    /** @var list<string> */
    private array $groups = ['staff'];
    private int $now = self::NOW;
    private string $stored = '{}';
    /** @var list<array{0: string, 1: string}> */
    private array $deleted = [];

    public function testSharesToAGoneAccountGoAtOnce(): void {
        $this->targets = [[ShareService::TYPE_USER, 'alice'], [ShareService::TYPE_USER, 'jdoe']];

        $this->assertSame(1, $this->job()->sharesOfGoneTargets());

        $this->assertSame([['user', 'jdoe']], $this->deleted);
    }

    public function testAnAccountWhoseBackendIsAwayKeepsItsShares(): void {
        // unknown to every backend right now, but it has logged in: not deleted
        $this->targets = [[ShareService::TYPE_USER, 'ldapuser']];

        $this->assertSame(0, $this->job()->sharesOfGoneTargets());
        $this->assertSame([], $this->deleted);
    }

    public function testAMissingGroupLosesItsSharesOnlyAfterAWeek(): void {
        $this->targets = [[ShareService::TYPE_GROUP, 'staff'], [ShareService::TYPE_GROUP, 'ghosts']];

        $this->job()->sharesOfGoneTargets();
        $this->assertSame([], $this->deleted);
        $this->assertSame(['ghosts' => self::NOW], json_decode($this->stored, true));

        $this->now = self::NOW + (CleanupStaleRoomsJob::GROUP_GONE_DAYS * self::DAY) - 1;
        $this->job()->sharesOfGoneTargets();
        $this->assertSame([], $this->deleted, 'still within the week');

        $this->now = self::NOW + CleanupStaleRoomsJob::GROUP_GONE_DAYS * self::DAY;
        $this->assertSame(1, $this->job()->sharesOfGoneTargets());
        $this->assertSame([['group', 'ghosts']], $this->deleted);
        $this->assertSame([], json_decode($this->stored, true));
    }

    public function testAGroupThatComesBackStartsFromZero(): void {
        $this->targets = [[ShareService::TYPE_GROUP, 'ldapgroup']];
        $this->job()->sharesOfGoneTargets();

        $this->groups[] = 'ldapgroup';
        $this->now += self::DAY;
        $this->job()->sharesOfGoneTargets();
        $this->assertSame([], json_decode($this->stored, true));

        // missing again later: a new week
        $this->groups = ['staff'];
        $this->now += 30 * self::DAY;
        $this->job()->sharesOfGoneTargets();
        $this->assertSame([], $this->deleted);
    }

    private function job(): CleanupStaleRoomsJob {
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturnCallback(fn (): int => $this->now);
        $users = $this->createMock(IUserManager::class);
        $users->method('userExists')->willReturnCallback(fn (string $uid): bool => in_array($uid, $this->users, true));
        $config = $this->createMock(IConfig::class);
        $config->method('getUserValue')->willReturnCallback(
            fn (string $uid, string $app, string $key, mixed $default = ''): mixed => $this->lastLogin[$uid] ?? $default
        );
        $shares = $this->createMock(ShareService::class);
        $shares->method('targets')->willReturnCallback(fn (): array => $this->targets);
        $shares->method('deleteForUser')->willReturnCallback(function (string $uid): void {
            $this->deleted[] = ['user', $uid];
        });
        $shares->method('deleteForGroup')->willReturnCallback(function (string $gid): void {
            $this->deleted[] = ['group', $gid];
        });
        $groups = $this->createMock(IGroupManager::class);
        $groups->method('groupExists')->willReturnCallback(fn (string $gid): bool => in_array($gid, $this->groups, true));
        $appConfig = $this->createMock(IAppConfig::class);
        $appConfig->method('getValueString')->willReturnCallback(fn (): string => $this->stored);
        $appConfig->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value): bool {
            $this->stored = $value;
            return true;
        });
        return new CleanupStaleRoomsJob(
            $time,
            $this->createMock(RoomService::class),
            $this->createMock(PollImageService::class),
            $users,
            $config,
            $this->createMock(LoggerInterface::class),
            $shares,
            $groups,
            $appConfig,
        );
    }
}
