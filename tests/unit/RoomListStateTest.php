<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Db\Player;
use OCA\Pulse\Db\PlayerMapper;
use OCA\Pulse\Db\PollMapper;
use OCA\Pulse\Db\PresenceMapper;
use OCA\Pulse\Db\Progress;
use OCA\Pulse\Db\ProgressMapper;
use OCA\Pulse\Db\Room;
use OCA\Pulse\Db\RoomMapper;
use OCA\Pulse\Db\Vote;
use OCA\Pulse\Db\VoteMapper;
use OCA\Pulse\Service\RoomService;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The room list says honestly what a room is doing: "live" only with a
 * question on the projector AND a phone seen within ten minutes, "open" for an
 * open self-paced window (with "x of y finished"), "practice" for a practice
 * run, else "idle"; plus the last round and "last used", all from grouped
 * queries over all rooms instead of one per room.
 */
#[CoversClass(RoomService::class)]
class RoomListStateTest extends TestCase {

    private const NOW = 1_765_000_000;

    /** @return array<string, array{bool, bool, int, string, int, string}> */
    public static function states(): array {
        $now = self::NOW;
        return [
            'cursor + phone 600 s ago -> live' => [false, false, 12, '', $now - 600, 'live'],
            'cursor + phone just now -> live' => [false, false, 12, '', $now, 'live'],
            'cursor + phone 601 s ago -> idle' => [false, false, 12, '', $now - 601, 'idle'],
            'cursor, never a phone -> idle' => [false, false, 12, '', 0, 'idle'],
            'phone but no cursor -> idle' => [false, false, 0, '', $now, 'idle'],
            'practice run with phones -> practice' => [false, true, 12, '', $now, 'practice'],
            'practice run in the lobby -> practice' => [false, true, 0, '', 0, 'practice'],
            'self-paced open -> open' => [true, false, 0, 'open', 0, 'open'],
            'self-paced open with presence -> open, never live' => [true, false, 0, 'open', $now, 'open'],
            'self-paced draft -> idle' => [true, false, 0, 'draft', 0, 'idle'],
            'self-paced closed -> idle' => [true, false, 0, 'closed', $now, 'idle'],
            'self-paced released -> idle' => [true, false, 0, 'released', 0, 'idle'],
        ];
    }

    #[DataProvider('states')]
    public function testListState(bool $self, bool $practice, int $active, string $window, int $lastSeen, string $expected): void {
        $this->assertSame($expected, RoomService::listState($self, $practice, $active, $window, $lastSeen, self::NOW));
    }

    /** @return array<string, array{bool, int, int, bool}> */
    public static function running(): array {
        $now = self::NOW;
        return [
            'cursor + phone 600 s ago -> running' => [false, 12, $now - 600, true],
            'cursor + phone 601 s ago -> not running' => [false, 12, $now - 601, false],
            'cursor, never a phone -> not running' => [false, 12, 0, false],
            'phone but no cursor -> not running' => [false, 0, $now, false],
            'self-paced with presence -> never running' => [true, 12, $now, false],
        ];
    }

    #[DataProvider('running')]
    public function testIsRunning(bool $self, int $active, int $lastSeen, bool $expected): void {
        $this->assertSame($expected, RoomService::isRunning($self, $active, $lastSeen, self::NOW));
    }

    public function testPracticeRunSaysWhetherItIsRunning(): void {
        $busy = $this->room(5, 'live', 31);
        $busy->setPractice(true);
        $quiet = $this->room(6, 'live', 41);
        $quiet->setPractice(true);
        $live = $this->room(7, 'live', 51);
        $paced = $this->room(8, 'self');
        $paced->setPractice(true);
        $votes = $this->createMock(VoteMapper::class);
        $votes->method('lastRoundsByRooms')->willReturn([]);
        $presence = $this->createMock(PresenceMapper::class);
        $presence->method('lastSeenByRooms')->willReturn([5 => self::NOW - 20, 7 => self::NOW - 20, 8 => self::NOW]);

        $list = $this->service([$busy, $quiet, $live, $paced], $votes, $presence)->listRooms('alice');

        $this->assertSame(['practice', true], [$list[0]['state'], $list[0]['running']], 'practice run with a phone: running');
        $this->assertSame(['practice', false], [$list[1]['state'], $list[1]['running']], 'practice run without phones: not running');
        $this->assertSame(['live', true], [$list[2]['state'], $list[2]['running']]);
        $this->assertSame(['practice', false], [$list[3]['state'], $list[3]['running']], 'a self-paced practice run never runs');
    }

    private function room(int $id, string $pace = 'live', int $active = 0, int $created = 1000, int $touched = 0): Room {
        $room = new Room();
        $room->setId($id);
        $room->setCode('ROOM0' . $id);
        $room->setTitle('Room ' . $id);
        $room->setOwnerUid('alice');
        $room->setMode('quiz');
        $room->setPace($pace);
        $room->setActivePollId($active);
        $room->setCreatedAt($created);
        $room->setTouchedAt($touched);
        return $room;
    }

    /**
     * @param list<Room> $rooms
     * @param array<string, object> $extra mappers to replace
     */
    private function service(array $rooms, VoteMapper $votes, PresenceMapper $presence, array $extra = []): RoomService {
        $service = (new \ReflectionClass(RoomService::class))->newInstanceWithoutConstructor();
        $roomMapper = $this->createMock(RoomMapper::class);
        $roomMapper->method('findByOwner')->willReturn($rooms);
        $polls = $this->createMock(PollMapper::class);
        $polls->method('countByRoom')->willReturn(2);
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(self::NOW);
        $props = ['roomMapper' => $roomMapper, 'pollMapper' => $polls, 'voteMapper' => $votes, 'presenceMapper' => $presence,
            'playerMapper' => $this->createMock(PlayerMapper::class), 'progressMapper' => $this->createMock(ProgressMapper::class),
            'timeFactory' => $time, 'shareMapper' => null] + [];
        foreach ($extra + $props as $name => $value) {
            (new ReflectionProperty(RoomService::class, $name))->setValue($service, $value);
        }
        return $service;
    }

    public function testListCarriesStateLastRoundAndLastUsedFromOneQueryEach(): void {
        $rooms = [
            $this->room(1, 'live', 7, 1000, 5000),   // presenting now
            $this->room(2, 'live', 9, 1000, 2000),   // cursor left behind after a talk
            $this->room(3, 'live', 0, 3000, 0),      // never used
        ];
        $votes = $this->createMock(VoteMapper::class);
        $votes->expects($this->once())->method('lastRoundsByRooms')->with([1, 2, 3])
            ->willReturn([1 => ['at' => self::NOW - 30, 'participants' => 12], 2 => ['at' => 4000, 'participants' => 3]]);
        $votes->expects($this->never())->method('lastRound');
        $presence = $this->createMock(PresenceMapper::class);
        $presence->expects($this->once())->method('lastSeenByRooms')->with([1, 2, 3])
            ->willReturn([1 => self::NOW - 5, 2 => 4100]);
        $presence->expects($this->never())->method('countActive');

        $list = $this->service($rooms, $votes, $presence)->listRooms('alice');

        $this->assertSame('live', $list[0]['state']);
        $this->assertSame(self::NOW - 5, $list[0]['lastPresentedAt']);
        $this->assertSame(self::NOW - 30, $list[0]['lastRoundAt']);
        $this->assertSame(12, $list[0]['lastRoundParticipants']);
        $this->assertTrue($list[0]['hasResults']);
        $this->assertSame(self::NOW - 5, $list[0]['lastUsedAt']);

        $this->assertSame('idle', $list[1]['state'], 'a cursor without phones for ten minutes is no longer "Running"');
        $this->assertSame(4100, $list[1]['lastPresentedAt']);
        $this->assertSame(4100, $list[1]['lastUsedAt']);
        $this->assertTrue($list[1]['hasResults']);

        $this->assertSame('idle', $list[2]['state']);
        $this->assertNull($list[2]['lastPresentedAt']);
        $this->assertNull($list[2]['lastRoundAt']);
        $this->assertNull($list[2]['lastRoundParticipants']);
        $this->assertFalse($list[2]['hasResults']);
        $this->assertSame(3000, $list[2]['lastUsedAt'], 'without activity: the creation time');
        $this->assertArrayNotHasKey('players', $list[2]);
    }

    public function testNoRoomsAsksNothing(): void {
        $votes = $this->createMock(VoteMapper::class);
        $votes->expects($this->never())->method('lastRoundsByRooms');
        $presence = $this->createMock(PresenceMapper::class);
        $presence->expects($this->never())->method('lastSeenByRooms');
        $this->assertSame([], $this->service([], $votes, $presence)->listRooms('alice'));
    }

    public function testOpenSelfPacedRoomCountsFinishedPlayers(): void {
        $room = $this->room(4, 'self');
        $room->setOpenedAt(self::NOW - 3600);
        $room->setDeckOrder('[21,22]');
        $votes = $this->createMock(VoteMapper::class);
        $votes->method('lastRoundsByRooms')->willReturn([]);
        $votes->expects($this->once())->method('findByPolls')->with([22])->willReturn([$this->vote(22, 'tB')]);
        $presence = $this->createMock(PresenceMapper::class);
        $presence->method('lastSeenByRooms')->willReturn([4 => self::NOW]);
        $players = $this->createMock(PlayerMapper::class);
        $players->method('findByRoom')->willReturn([$this->player('tA'), $this->player('tB'), $this->player('tC'), $this->player('tD')]);
        $progress = $this->createMock(ProgressMapper::class);
        $progress->method('findByRoom')->willReturn([
            $this->row('tA', 21, 0), $this->row('tA', 22, self::NOW - 10), // left the last question: done
            $this->row('tB', 21, 0), $this->row('tB', 22, 0),              // answered the last one: done
            $this->row('tC', 21, 0), $this->row('tC', 22, 0),              // on the last one, no answer yet
        ]);
        $list = $this->service([$room], $votes, $presence, ['playerMapper' => $players, 'progressMapper' => $progress])->listRooms('alice');
        $this->assertSame('open', $list[0]['state']);
        $this->assertSame(4, $list[0]['players']);
        $this->assertSame(2, $list[0]['finished']);
        $this->assertNull($list[0]['lastPresentedAt'], 'a self-paced room is not presented');
    }

    private function vote(int $pollId, string $token): Vote {
        $v = new Vote();
        $v->setPollId($pollId);
        $v->setVoterToken($token);
        return $v;
    }

    private function player(string $token): Player {
        $p = new Player();
        $p->setVoterToken($token);
        return $p;
    }

    private function row(string $token, int $pollId, int $leftAt): Progress {
        $r = new Progress();
        $r->setVoterToken($token);
        $r->setPollId($pollId);
        $r->setLeftAt($leftAt);
        return $r;
    }
}
