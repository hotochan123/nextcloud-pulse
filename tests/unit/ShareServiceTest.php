<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Db\Poll;
use OCA\Pulse\Db\PollMapper;
use OCA\Pulse\Db\Room;
use OCA\Pulse\Db\RoomMapper;
use OCA\Pulse\Db\Share;
use OCA\Pulse\Db\ShareMapper;
use OCA\Pulse\Service\Limits;
use OCA\Pulse\Service\SharingDisabledException;
use OCA\Pulse\Service\ShareService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Collaboration\Collaborators\ISearch;
use OCP\IAppConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Sharing a deck with colleagues: who may share with whom (Nextcloud's
 * sharing settings), the right of each share, what a colleague may do, and
 * that a colleague's view of the deck carries nothing of the owner's rounds.
 */
#[CoversClass(ShareService::class)]
class ShareServiceTest extends TestCase {
    /** @var array<int, Share> id => share (the fake table) */
    private array $rows = [];
    private int $nextId = 1;
    /** uid => group ids */
    private array $groups = [
        'alice' => ['staff'],
        'bob' => ['staff', 'math'],
        'carol' => ['math'],
        'dave' => [],
    ];
    private bool $sharingDisabled = false;
    private bool $groupSharing = true;
    private bool $membersOnly = false;
    private int $maxShares = 100;
    /** @var array<int, Room> */
    private array $rooms = [];
    /** @var list<array{int, string}> deleteTarget calls */
    private array $deletedTargets = [];

    protected function setUp(): void {
        $this->rooms[5] = $this->room(5, 'alice', 'Biology');
        $this->rooms[6] = $this->room(6, 'bob', 'Bob\'s own');
    }

    // ── Adding and changing shares ─────────────────────────────────────────

    public function testOwnerSharesWithUserAndGroupAndChangesTheRight(): void {
        $svc = $this->service();
        [$user, $new] = $svc->add($this->rooms[5], 'user', 'bob', 'edit');
        $this->assertTrue($new);
        $this->assertSame(['type' => 'user', 'with' => 'bob', 'displayName' => 'Bob B', 'permission' => 'edit'], array_diff_key($user, ['id' => 1]));
        [$group, $new] = $svc->add($this->rooms[5], 'group', 'staff', 'use');
        $this->assertTrue($new);
        $this->assertSame('Staff room', $group['displayName']);

        // the same target again: only the right changes, no second row
        [$again, $new] = $svc->add($this->rooms[5], 'user', 'bob', 'use');
        $this->assertFalse($new);
        $this->assertSame($user['id'], $again['id']);
        $this->assertSame('use', $again['permission']);
        $this->assertCount(2, $this->rows);

        $this->assertSame('edit', $svc->setPermission($this->rooms[5], $group['id'], 'edit')['permission']);
        $svc->remove($this->rooms[5], $user['id']);
        $this->assertSame([$group['id']], array_column($svc->listForRoom($this->rooms[5]), 'id'));
    }

    public function testAShareOfAnotherRoomCannotBeChangedOrRemoved(): void {
        $svc = $this->service();
        [$share] = $svc->add($this->rooms[5], 'user', 'bob', 'use');
        $this->expectException(DoesNotExistException::class);
        $svc->remove($this->rooms[6], $share['id']);
    }

    public static function refusedTargets(): array {
        return [
            'yourself' => ['user', 'alice', 'use', 'You cannot share a room with yourself.'],
            'unknown account' => ['user', 'nobody', 'use', 'This account does not exist.'],
            'empty account' => ['user', '', 'use', 'This account does not exist.'],
            'unknown group' => ['group', 'ghosts', 'use', 'This group does not exist.'],
            'unknown type' => ['circle', 'bob', 'use', 'Invalid request.'],
            'unknown right' => ['user', 'bob', 'admin', 'Invalid request.'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedTargets')]
    public function testRefusedTargets(string $type, string $with, string $perm, string $message): void {
        try {
            $this->service()->add($this->rooms[5], $type, $with, $perm);
            $this->fail('accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame($message, $e->getMessage());
        }
        $this->assertSame([], $this->rows);
    }

    public function testTheHundredAndFirstShareIsRefused(): void {
        $this->maxShares = 2;
        $svc = $this->service();
        $svc->add($this->rooms[5], 'user', 'bob', 'use');
        $svc->add($this->rooms[5], 'user', 'carol', 'use');
        try {
            $svc->add($this->rooms[5], 'user', 'dave', 'use');
            $this->fail('third share accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('A room can be shared at most 2 times.', $e->getMessage());
        }
        // changing the right of an existing share still works at the cap
        $this->assertSame('edit', $svc->add($this->rooms[5], 'user', 'bob', 'edit')[0]['permission']);
        $this->assertSame(100, (new Limits($this->createMock(IAppConfig::class)))->get(Limits::SHARES_PER_ROOM));
    }

    public function testGroupSharingSwitchedOff(): void {
        $this->groupSharing = false;
        $this->expectExceptionMessage('Sharing with groups is switched off.');
        $this->service()->add($this->rooms[5], 'group', 'staff', 'use');
    }

    public function testOnlyMembersOfOwnGroups(): void {
        $this->membersOnly = true;
        $svc = $this->service();
        $svc->add($this->rooms[5], 'user', 'bob', 'use');   // shares "staff"
        $svc->add($this->rooms[5], 'group', 'staff', 'use'); // alice is in it
        foreach ([['user', 'carol'], ['group', 'math']] as [$type, $with]) {
            try {
                $svc->add($this->rooms[5], $type, $with, 'use');
                $this->fail($with . ' accepted');
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('You can only share with members of your groups.', $e->getMessage());
            }
        }
    }

    public function testSharingSwitchedOffForTheOwner(): void {
        $this->sharingDisabled = true;
        $this->expectException(SharingDisabledException::class);
        $this->service()->add($this->rooms[5], 'user', 'bob', 'use');
    }

    // ── Access ─────────────────────────────────────────────────────────────

    public function testAccess(): void {
        $svc = $this->service();
        $room = $this->rooms[5];
        $this->assertSame('owner', $svc->access($room, 'alice'));
        $this->assertNull($svc->access($room, 'bob'), 'nothing shared yet');

        $svc->add($room, 'user', 'carol', 'use');
        $svc->add($room, 'group', 'math', 'edit');   // carol and bob
        $svc->add($room, 'group', 'staff', 'use');   // bob
        $this->assertSame('edit', $svc->access($room, 'carol'), 'edit through a group wins over use');
        $this->assertSame('edit', $svc->access($room, 'bob'));
        $this->assertNull($svc->access($room, 'dave'));
        $this->assertNull($svc->access($room, ''));

        // bob leaves the group "math": only "use" through "staff" is left, at once
        $this->groups['bob'] = ['staff'];
        $this->assertSame('use', $svc->access($room, 'bob'));

        // sharing switched off for the owner: no colleague has access any more
        $this->sharingDisabled = true;
        $this->assertNull($svc->access($room, 'carol'));
        $this->assertSame('owner', $svc->access($room, 'alice'));
    }

    // ── Settings changed after sharing (security audit 2026-12, L8) ────────

    public function testGroupSharingSwitchedOffLaterCutsTheGroupShares(): void {
        // They were only checked when made: members kept reading the answer keys.
        $svc = $this->service();
        $svc->add($this->rooms[5], 'group', 'math', 'edit');
        $svc->add($this->rooms[5], 'user', 'carol', 'use');

        $this->groupSharing = false;

        $this->assertNull($svc->access($this->rooms[5], 'bob'));
        $this->assertSame('use', $svc->access($this->rooms[5], 'carol'), 'a user share stays');
        $this->assertSame([], $svc->sharedWithMe('bob'));
        $this->assertSame('use', $svc->sharedWithMe('carol')[0]['permission']);

        $this->groupSharing = true;
        $this->assertSame('edit', $svc->access($this->rooms[5], 'bob'), 'switched on again, the share is back');
    }

    public function testOnlyMembersOfOwnGroupsSwitchedOnLaterCutsTheOthers(): void {
        $svc = $this->service();
        $svc->add($this->rooms[5], 'user', 'bob', 'use');    // shares "staff" with alice
        $svc->add($this->rooms[5], 'user', 'carol', 'use');  // shares no group with alice
        $svc->add($this->rooms[5], 'group', 'math', 'edit'); // alice is not in it

        $this->membersOnly = true;

        $this->assertSame('use', $svc->access($this->rooms[5], 'bob'), 'not "edit" through "math" any more');
        $this->assertNull($svc->access($this->rooms[5], 'carol'));
        $this->assertSame([], $svc->sharedWithMe('carol'));

        // the owner and the colleague no longer share a group
        $this->groups['bob'] = ['math'];
        $this->assertNull($svc->access($this->rooms[5], 'bob'));
    }

    public function testSharedRoomIsNotFoundForStrangersAndTheOwner(): void {
        $svc = $this->service();
        $svc->add($this->rooms[5], 'user', 'bob', 'use');
        [$room, $access] = $svc->sharedRoom(5, 'bob');
        $this->assertSame(5, $room->getId());
        $this->assertSame('use', $access);
        foreach ([[5, 'dave'], [5, 'alice'], [99, 'bob']] as [$id, $uid]) {
            try {
                $svc->sharedRoom($id, $uid);
                $this->fail("$uid got room $id");
            } catch (DoesNotExistException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testSharedWithMeListsEachRoomOnceWithTheBestRight(): void {
        $svc = $this->service();
        $svc->add($this->rooms[5], 'user', 'bob', 'use');
        $svc->add($this->rooms[5], 'group', 'math', 'edit');
        $svc->add($this->rooms[6], 'group', 'staff', 'use'); // bob's own room, shared with his group
        $list = $svc->sharedWithMe('bob');
        $this->assertCount(1, $list);
        $this->assertSame(5, $list[0]['id']);
        $this->assertSame('edit', $list[0]['permission']);
        $this->assertSame('Alice A', $list[0]['ownerName']);
        $this->assertArrayNotHasKey('code', $list[0]);
        $this->assertSame([], $svc->sharedWithMe('dave'));
    }

    // ── What a colleague sees ──────────────────────────────────────────────

    public function testSharedViewCarriesNothingOfTheOwnersRounds(): void {
        $room = $this->rooms[5];
        $room->setActivePollId(9);
        $room->setPractice(true);
        $poll = new Poll();
        $poll->setId(9);
        $poll->setType('text');
        $poll->setQuestion('Capital of France?');
        $poll->setStatus('locked');
        $poll->setStartedAt(1000);
        $poll->setAnswerKey(json_encode(['accepted' => ['Paris'], 'rejected' => ['Lyon from a participant'], 'mod' => ['hidden' => ['x']]]));
        $ownerPoll = static fn (Poll $p): array => $p->jsonSerialize() + ['answerKey' => $p->getAnswerKeyArray(), 'correctOption' => null];

        $view = $this->service()->sharedView($room, 'edit', [$poll], $ownerPoll);

        $json = (string)json_encode($view);
        $this->assertStringNotContainsString('ABCDEF', $json, 'the room code');
        $this->assertStringNotContainsString('Lyon', $json);
        foreach (['code', 'activePollId', 'window', 'practice', 'aiHelp', 'reactionsOnScreen', 'generatedNames', 'lastRound'] as $key) {
            $this->assertArrayNotHasKey($key, $view);
        }
        $this->assertSame(['accepted' => ['Paris']], $view['polls'][0]['answerKey']);
        $this->assertSame('active', $view['polls'][0]['status']);
        $this->assertSame(0, $view['polls'][0]['startedAt']);
        $this->assertSame('edit', $view['access']);
        $this->assertSame('Alice A', $view['ownerName']);
    }

    public function testOnlyColleaguesWhoEditLearnWhoEditedAQuestion(): void {
        $poll = new Poll();
        $poll->setId(9);
        $poll->setType('choice');
        $poll->setQuestion('Colour?');
        $ownerPoll = static fn (Poll $p): array => $p->jsonSerialize() + ['answerKey' => [], 'version' => 4, 'updatedBy' => 'Carol Krause', 'updatedAt' => 4000];

        $edit = $this->service()->sharedView($this->rooms[5], 'edit', [$poll], $ownerPoll);
        $this->assertSame('Carol Krause', $edit['polls'][0]['updatedBy']);

        // "Use and copy": no other colleague's name, the rest of the stamp stays
        $use = $this->service()->sharedView($this->rooms[5], 'use', [$poll], $ownerPoll);
        $this->assertArrayNotHasKey('updatedBy', $use['polls'][0]);
        $this->assertStringNotContainsString('Carol', (string)json_encode($use));
        $this->assertSame(4, $use['polls'][0]['version']);
        $this->assertSame(4000, $use['polls'][0]['updatedAt']);
    }

    // ── Search and cleanup ─────────────────────────────────────────────────

    public function testSearchNeverOffersTheOwnerAndRespectsGroupSharing(): void {
        $search = $this->createMock(ISearch::class);
        $types = null;
        $search->method('search')->willReturnCallback(function ($term, array $shareTypes) use (&$types): array {
            $types = $shareTypes;
            return [[
                'exact' => ['users' => [['label' => 'Alice A', 'value' => ['shareType' => IShare::TYPE_USER, 'shareWith' => 'alice']]], 'groups' => []],
                'users' => [['label' => 'Bob B', 'value' => ['shareType' => IShare::TYPE_USER, 'shareWith' => 'bob']]],
                'groups' => [['label' => 'Staff room', 'value' => ['shareType' => IShare::TYPE_GROUP, 'shareWith' => 'staff']]],
            ], false];
        });
        $svc = $this->service($search);
        $this->assertSame([
            ['type' => 'user', 'with' => 'bob', 'displayName' => 'Bob B'],
            ['type' => 'group', 'with' => 'staff', 'displayName' => 'Staff room'],
        ], $svc->searchSharees('alice', 'b'));
        $this->assertSame([IShare::TYPE_USER, IShare::TYPE_GROUP], $types);

        $this->groupSharing = false;
        $svc->searchSharees('alice', 'b');
        $this->assertSame([IShare::TYPE_USER], $types);

        $this->assertSame([], $svc->searchSharees('alice', '  '));
        $this->sharingDisabled = true;
        $this->assertSame([], $svc->searchSharees('alice', 'b'));
    }

    public function testDeletedAccountsAndGroupsTakeTheirShares(): void {
        $svc = $this->service();
        $svc->deleteForUser('bob');
        $svc->deleteForGroup('math');
        $this->assertSame([[0, 'bob'], [1, 'math']], $this->deletedTargets);
    }

    // ── Helpers ────────────────────────────────────────────────────────────

    private function room(int $id, string $owner, string $title): Room {
        $room = new Room();
        $room->setId($id);
        $room->setCode('ABCDEF');
        $room->setOwnerUid($owner);
        $room->setTitle($title);
        return $room;
    }

    private function service(?ISearch $search = null): ShareService {
        $shares = $this->createMock(ShareMapper::class);
        $shares->method('findByRoom')->willReturnCallback(fn (int $roomId): array => array_values(array_filter($this->rows, static fn (Share $s): bool => $s->getRoomId() === $roomId)));
        $shares->method('findInRoom')->willReturnCallback(function (int $roomId, int $id): Share {
            $s = $this->rows[$id] ?? null;
            if ($s === null || $s->getRoomId() !== $roomId) {
                throw new DoesNotExistException('none');
            }
            return $s;
        });
        $shares->method('findTarget')->willReturnCallback(function (int $roomId, int $type, string $with): Share {
            foreach ($this->rows as $s) {
                if ($s->getRoomId() === $roomId && $s->getShareType() === $type && $s->getShareWith() === $with) {
                    return $s;
                }
            }
            throw new DoesNotExistException('none');
        });
        $shares->method('findForUser')->willReturnCallback(fn (string $uid, array $groups): array => array_values(array_filter(
            $this->rows,
            static fn (Share $s): bool => ($s->getShareType() === 0 && $s->getShareWith() === $uid)
                || ($s->getShareType() === 1 && in_array($s->getShareWith(), $groups, true)),
        )));
        $shares->method('insert')->willReturnCallback(function (Share $s): Share {
            $s->setId($this->nextId++);
            $this->rows[$s->getId()] = $s;
            return $s;
        });
        $shares->method('update')->willReturnCallback(fn (Share $s): Share => $s);
        $shares->method('delete')->willReturnCallback(function (Share $s): Share {
            unset($this->rows[$s->getId()]);
            return $s;
        });
        $shares->method('deleteTarget')->willReturnCallback(function (int $type, string $with): void {
            $this->deletedTargets[] = [$type, $with];
        });

        $rooms = $this->createMock(RoomMapper::class);
        $rooms->method('findById')->willReturnCallback(fn (int $id): Room => $this->rooms[$id] ?? throw new DoesNotExistException('none'));

        $users = $this->createMock(IUserManager::class);
        $users->method('get')->willReturnCallback(function (string $uid): ?IUser {
            if (!array_key_exists($uid, $this->groups)) {
                return null;
            }
            $user = $this->createMock(IUser::class);
            $user->method('getUID')->willReturn($uid);
            return $user;
        });
        $users->method('getDisplayName')->willReturnCallback(fn (string $uid): ?string => array_key_exists($uid, $this->groups) ? ucfirst($uid) . ' ' . strtoupper($uid[0]) : null);

        $groups = $this->createMock(IGroupManager::class);
        $groups->method('getUserGroupIds')->willReturnCallback(fn (IUser $u): array => $this->groups[$u->getUID()] ?? []);
        $groups->method('isInGroup')->willReturnCallback(fn (string $uid, string $gid): bool => in_array($gid, $this->groups[$uid] ?? [], true));
        $groups->method('groupExists')->willReturnCallback(static fn (string $gid): bool => in_array($gid, ['staff', 'math'], true));
        $groups->method('get')->willReturnCallback(function (string $gid): ?IGroup {
            $group = $this->createMock(IGroup::class);
            $group->method('getDisplayName')->willReturn($gid === 'staff' ? 'Staff room' : ucfirst($gid));
            return $group;
        });

        $manager = $this->createMock(IShareManager::class);
        $manager->method('sharingDisabledForUser')->willReturnCallback(fn (): bool => $this->sharingDisabled);
        $manager->method('allowGroupSharing')->willReturnCallback(fn (): bool => $this->groupSharing);
        $manager->method('shareWithGroupMembersOnly')->willReturnCallback(fn (): bool => $this->membersOnly);

        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnCallback(static fn (string $text, array $p = []): string => vsprintf($text, $p));
        $clock = $this->createMock(ITimeFactory::class);
        $clock->method('getTime')->willReturn(1_800_000_000);
        $appConfig = $this->createMock(IAppConfig::class);
        $appConfig->method('getValueInt')->willReturnCallback(fn (string $app, string $key, int $default): int => $key === Limits::SHARES_PER_ROOM ? $this->maxShares : $default);

        return new ShareService(
            $shares,
            $rooms,
            $this->createMock(PollMapper::class),
            $users,
            $groups,
            $manager,
            $search ?? $this->createMock(ISearch::class),
            $l10n,
            $clock,
            new Limits($appConfig),
        );
    }
}
