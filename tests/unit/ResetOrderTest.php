<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Db\PlayerMapper;
use OCA\Pulse\Db\Poll;
use OCA\Pulse\Db\PollMapper;
use OCA\Pulse\Db\PresenceMapper;
use OCA\Pulse\Db\ProgressMapper;
use OCA\Pulse\Db\Room;
use OCA\Pulse\Db\RoomMapper;
use OCA\Pulse\Db\VoteMapper;
use OCA\Pulse\Service\DeckService;
use OCA\Pulse\Service\PollImageService;
use OCA\Pulse\Service\RoomService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * A vote in flight checks after writing that its question is still in the
 * same run (VoteService::assertSameRun). That only closes the race if a
 * reset or a delete changes the question BEFORE it deletes the votes: a vote
 * that lands after the delete then finds the question changed or gone
 * (security audit 2026-12, L11).
 */
#[CoversClass(RoomService::class)]
#[CoversClass(DeckService::class)]
class ResetOrderTest extends TestCase {
    /** @var list<string> */
    private array $calls = [];

    public function testResetChangesTheQuestionBeforeItDeletesTheVotes(): void {
        $service = (new \ReflectionClass(RoomService::class))->newInstanceWithoutConstructor();
        foreach ([
            'pollMapper' => $this->polls(),
            'voteMapper' => $this->votes(),
            'roomMapper' => $this->createMock(RoomMapper::class),
            'presenceMapper' => $this->createMock(PresenceMapper::class),
            'playerMapper' => $this->createMock(PlayerMapper::class),
            'progressMapper' => $this->createMock(ProgressMapper::class),
        ] as $name => $value) {
            (new ReflectionProperty(RoomService::class, $name))->setValue($service, $value);
        }

        $service->resetRoom($this->room());

        $this->assertSame(['update:7', 'deleteVotes:7'], $this->calls);
    }

    public function testDeletingAQuestionRemovesItBeforeItsVotes(): void {
        $service = (new \ReflectionClass(DeckService::class))->newInstanceWithoutConstructor();
        foreach ([
            'pollMapper' => $this->polls(),
            'voteMapper' => $this->votes(),
            'roomMapper' => $this->createMock(RoomMapper::class),
            'imageService' => $this->createMock(PollImageService::class),
        ] as $name => $value) {
            (new ReflectionProperty(DeckService::class, $name))->setValue($service, $value);
        }

        $service->deletePoll($this->room(), 7);

        $this->assertSame(['delete:7', 'deleteVotes:7'], $this->calls);
    }

    private function polls(): PollMapper {
        $poll = new Poll();
        $poll->setId(7);
        $poll->setRoomId(1);
        $poll->setStatus('active');
        $poll->setStartedAt(500);
        $polls = $this->createMock(PollMapper::class);
        $polls->method('find')->willReturn($poll);
        $polls->method('findByRoom')->willReturn([$poll]);
        $polls->method('findQaByRoom')->willReturn([]);
        $polls->method('findRx')->willReturn([]);
        $polls->method('update')->willReturnCallback(function (Poll $p): Poll {
            $this->calls[] = 'update:' . $p->getId();
            return $p;
        });
        $polls->method('delete')->willReturnCallback(function (Poll $p): Poll {
            $this->calls[] = 'delete:' . $p->getId();
            return $p;
        });
        return $polls;
    }

    private function votes(): VoteMapper {
        $votes = $this->createMock(VoteMapper::class);
        $votes->method('deleteByPoll')->willReturnCallback(function (int $id): void {
            $this->calls[] = 'deleteVotes:' . $id;
        });
        return $votes;
    }

    private function room(): Room {
        $room = new Room();
        $room->setId(1);
        $room->setMode('poll');
        $room->setActivePollId(7);
        return $room;
    }
}
