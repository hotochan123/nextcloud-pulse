<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Db\Poll;
use OCA\Pulse\Db\PollMapper;
use OCA\Pulse\Db\PresenceMapper;
use OCA\Pulse\Db\Room;
use OCA\Pulse\Db\RoomMapper;
use OCA\Pulse\Db\VoteMapper;
use OCA\Pulse\Service\DeckService;
use OCA\Pulse\Service\RoomService;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The deck's card "Last round": the owner's room view carries when the last
 * vote came in and how many took part, over the deck's questions only; the
 * room list carries the same facts as flat fields, from one grouped query
 * over all rooms (the colleague's shared view: ShareServiceTest).
 */
#[CoversClass(DeckService::class)]
#[CoversClass(RoomService::class)]
class LastRoundTest extends TestCase {

    private function room(): Room {
        $room = new Room();
        $room->setId(5);
        $room->setCode('ABCDEF');
        $room->setTitle('');
        $room->setOwnerUid('alice');
        $room->setMode('poll');
        $room->setPace('live');
        return $room;
    }

    private function poll(int $id): Poll {
        $poll = new Poll();
        $poll->setId($id);
        $poll->setRoomId(5);
        $poll->setType('choice');
        $poll->setQuestion('Q' . $id);
        return $poll;
    }

    /** @param list<Poll> $polls */
    private function deck(array $polls, VoteMapper $votes): DeckService {
        $deck = (new \ReflectionClass(DeckService::class))->newInstanceWithoutConstructor();
        $pollMapper = $this->createMock(PollMapper::class);
        $pollMapper->method('findByRoom')->willReturn($polls);
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(1000);
        foreach (['pollMapper' => $pollMapper, 'voteMapper' => $votes, 'timeFactory' => $time] as $name => $value) {
            (new ReflectionProperty(DeckService::class, $name))->setValue($deck, $value);
        }
        return $deck;
    }

    public function testRoomViewCarriesTheLastRoundOfTheDecksQuestions(): void {
        $votes = $this->createMock(VoteMapper::class);
        $votes->expects($this->once())->method('lastRound')->with([11, 12])
            ->willReturn(['at' => 1_765_000_000, 'participants' => 6]);
        $view = $this->deck([$this->poll(11), $this->poll(12)], $votes)->roomView($this->room());
        $this->assertSame(['at' => 1_765_000_000, 'participants' => 6], $view['lastRound']);
    }

    public function testNoVoteIsNoRound(): void {
        $votes = $this->createMock(VoteMapper::class);
        $votes->method('lastRound')->willReturn(null);
        $view = $this->deck([$this->poll(11)], $votes)->roomView($this->room());
        $this->assertArrayHasKey('lastRound', $view);
        $this->assertNull($view['lastRound']);
    }

    public function testAnEmptyDeckAsksNothing(): void {
        $votes = $this->createMock(VoteMapper::class);
        $votes->expects($this->never())->method('lastRound');
        $this->assertNull($this->deck([], $votes)->roomView($this->room())['lastRound']);
    }

    public function testEachQuestionCarriesItsVoteCount(): void {
        $votes = $this->createMock(VoteMapper::class);
        $votes->expects($this->once())->method('countByPolls')->with([11, 12])->willReturn([12 => 2]);
        $view = $this->deck([$this->poll(11), $this->poll(12)], $votes)->roomView($this->room());
        $this->assertSame([0, 2], array_map(static fn (array $p): int => $p['votes'], $view['polls']));
    }

    public function testAnEmptyDeckCountsNoVotes(): void {
        $votes = $this->createMock(VoteMapper::class);
        $votes->expects($this->never())->method('countByPolls');
        $this->assertSame([], $this->deck([], $votes)->roomView($this->room())['polls']);
    }

    public function testTheRoomListAsksForAllRoomsAtOnceNotPerRoom(): void {
        $rooms = (new \ReflectionClass(RoomService::class))->newInstanceWithoutConstructor();
        $roomMapper = $this->createMock(RoomMapper::class);
        $roomMapper->method('findByOwner')->willReturn([$this->room()]);
        $pollMapper = $this->createMock(PollMapper::class);
        $pollMapper->method('countByRoom')->willReturn(2);
        $votes = $this->createMock(VoteMapper::class);
        $votes->expects($this->never())->method('lastRound');
        $votes->expects($this->once())->method('lastRoundsByRooms')->with([5])->willReturn([5 => ['at' => 900, 'participants' => 4]]);
        $presence = $this->createMock(PresenceMapper::class);
        $presence->method('lastSeenByRooms')->willReturn([]);
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(1000);
        foreach (['roomMapper' => $roomMapper, 'pollMapper' => $pollMapper, 'voteMapper' => $votes, 'presenceMapper' => $presence, 'timeFactory' => $time] as $name => $value) {
            (new ReflectionProperty(RoomService::class, $name))->setValue($rooms, $value);
        }
        $list = $rooms->listRooms('alice');
        $this->assertCount(1, $list);
        // The list has its own flat fields (RoomListStateTest), not the deck card's object.
        $this->assertArrayNotHasKey('lastRound', $list[0]);
        $this->assertSame(900, $list[0]['lastRoundAt']);
        $this->assertSame(4, $list[0]['lastRoundParticipants']);
    }
}
