<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Db\Poll;
use OCA\Pulse\Db\PollMapper;
use OCA\Pulse\Db\Room;
use OCA\Pulse\Db\VoteMapper;
use OCA\Pulse\Service\ConflictException;
use OCA\Pulse\Service\DeckService;
use OCA\Pulse\Service\PollNotFoundException;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * A colleague with "edit" changes the owner's deck, never the owner's
 * results or run (security audit 2026-12, L10): no edit or delete of the
 * running question, nor of one that has answers in the owner's room.
 */
#[CoversClass(DeckService::class)]
class ColleagueChangeTest extends TestCase {
    private int $answers = 0;
    private DeckService $service;

    protected function setUp(): void {
        $poll = new Poll();
        $poll->setId(9);
        $poll->setRoomId(5);
        $polls = $this->createMock(PollMapper::class);
        $polls->method('find')->willReturn($poll);
        $votes = $this->createMock(VoteMapper::class);
        $votes->method('countByPoll')->willReturnCallback(fn (): int => $this->answers);
        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnArgument(0);

        $this->service = (new \ReflectionClass(DeckService::class))->newInstanceWithoutConstructor();
        foreach (['pollMapper' => $polls, 'voteMapper' => $votes, 'l10n' => $l10n] as $name => $value) {
            (new ReflectionProperty(DeckService::class, $name))->setValue($this->service, $value);
        }
    }

    public function testAQuestionWithoutAnswersThatIsNotRunningMayChange(): void {
        $this->service->assertColleagueMayChange($this->room(active: 8), 9);
        $this->addToAssertionCount(1);
    }

    public function testTheRunningQuestionIsRefused(): void {
        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('The owner is presenting this question right now.');
        $this->service->assertColleagueMayChange($this->room(active: 9), 9);
    }

    public function testAQuestionWithAnswersIsRefused(): void {
        $this->answers = 1;
        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('This question already has answers in the owner\'s room. Copy the deck to change it.');
        $this->service->assertColleagueMayChange($this->room(active: 0), 9);
    }

    public function testAQuestionOfAnotherRoomIsNotFound(): void {
        $room = $this->room(active: 0);
        $room->setId(6);
        $this->expectException(PollNotFoundException::class);
        $this->service->assertColleagueMayChange($room, 9);
    }

    private function room(int $active): Room {
        $room = new Room();
        $room->setId(5);
        $room->setActivePollId($active);
        return $room;
    }
}
