<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Db\Poll;
use OCA\Pulse\Db\PollMapper;
use OCA\Pulse\Db\Room;
use OCA\Pulse\Db\Vote;
use OCA\Pulse\Db\VoteMapper;
use OCA\Pulse\Service\AnswerRules;
use OCA\Pulse\Service\QuizService;
use OCA\Pulse\Service\VoteService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Poll vote (VoteService::recordVote, moderated, no quiz): upsert on
 * (poll_id, voter_token). Two first votes of the same token at the same time
 * (double tap, retry after a network error) both find no vote, and
 * the second insert fails on the UNIQUE index. That used to be a 500; now it
 * becomes an update of the vote that was just inserted (last-write-wins as usual).
 */
#[CoversClass(VoteService::class)]
class PollVoteRaceTest extends TestCase {

    private VoteMapper $votes;
    private VoteService $service;

    protected function setUp(): void {
        $this->votes = $this->createMock(VoteMapper::class);

        $polls = $this->createMock(PollMapper::class);
        $polls->method('find')->willReturnCallback(function (): Poll {
            $poll = new Poll();
            $poll->setId(7);
            $poll->setType('choice');
            $poll->setStatus('active');
            $poll->setOptions(json_encode([['id' => 'AA', 'label' => 'A'], ['id' => 'BB', 'label' => 'B']]));
            return $poll;
        });

        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(1000);

        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnArgument(0);

        $this->service = (new \ReflectionClass(VoteService::class))->newInstanceWithoutConstructor();
        foreach ([
            'voteMapper' => $this->votes,
            'pollMapper' => $polls,
            'answers' => new AnswerRules($l10n, new QuizService()),
            'timeFactory' => $time,
            'l10n' => $l10n,
        ] as $name => $value) {
            (new ReflectionProperty(VoteService::class, $name))->setValue($this->service, $value);
        }
    }

    public function testSimultaneousFirstVoteBecomesAnUpdate(): void {
        $other = new Vote();
        $other->setPollId(7);
        $other->setVoterToken('tok');
        $other->setPayload(json_encode(['value' => 'AA']));
        $other->setCreatedAt(999);
        // No vote at first; after the failed insert, the one from the other request.
        $this->votes->method('findByPollAndToken')->willReturnOnConsecutiveCalls(
            $this->throwException(new DoesNotExistException('no vote')),
            $other,
        );
        $this->votes->expects($this->once())->method('insert')->willThrowException($this->dbError(Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION));
        $saved = null;
        $this->votes->expects($this->once())->method('update')->willReturnCallback(function (Vote $vote) use (&$saved): Vote {
            $saved = $vote;
            return $vote;
        });

        $this->service->recordVote($this->room(), 'tok', 'BB');

        $this->assertSame($other, $saved);
        $this->assertSame(['value' => 'BB'], json_decode($saved->getPayload(), true));
        $this->assertSame(1000, $saved->getCreatedAt());
    }

    public function testOtherDatabaseErrorStaysAnError(): void {
        $this->votes->method('findByPollAndToken')->willThrowException(new DoesNotExistException('no vote'));
        $this->votes->method('insert')->willThrowException($this->dbError(Exception::REASON_CONNECTION_LOST));
        $this->votes->expects($this->never())->method('update');

        $this->expectException(Exception::class);
        $this->service->recordVote($this->room(), 'tok', 'BB');
    }

    // ── A reset while the vote is in flight (security audit 2026-12, L11) ──

    public static function runs(): array {
        return ['reset (startedAt back to 0)' => [0, false], 'question deleted' => [null, false], 'same run' => [500, true]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('runs')]
    public function testAVoteWrittenDuringAResetTakesItselfBack(?int $startedAfter, bool $kept): void {
        // The vote reads its question (startedAt 500), the reset changes the
        // question and deletes its votes, then the vote lands: without the
        // check it survived into the next run — a test vote in the real results.
        $reads = 0;
        $polls = $this->createMock(PollMapper::class);
        $polls->method('find')->willReturnCallback(function () use (&$reads, $startedAfter): Poll {
            if (++$reads > 1 && $startedAfter === null) {
                throw new DoesNotExistException('deleted');
            }
            $poll = new Poll();
            $poll->setId(7);
            $poll->setType('choice');
            $poll->setStatus('active');
            $poll->setStartedAt($reads === 1 ? 500 : $startedAfter);
            $poll->setOptions(json_encode([['id' => 'AA', 'label' => 'A'], ['id' => 'BB', 'label' => 'B']]));
            return $poll;
        });
        (new ReflectionProperty(VoteService::class, 'pollMapper'))->setValue($this->service, $polls);
        $this->votes->method('findByPollAndToken')->willThrowException(new DoesNotExistException('no vote'));
        $this->votes->expects($this->once())->method('insert')->willReturnArgument(0);
        $this->votes->expects($kept ? $this->never() : $this->once())->method('deleteByPollsAndToken')->with([7], 'tok');

        if (!$kept) {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('This question is closed.');
        }
        $this->service->recordVote($this->room(), 'tok', 'BB');
    }

    private function room(): Room {
        $room = new Room();
        $room->setId(1);
        $room->setMode('poll');
        $room->setActivePollId(7);
        return $room;
    }

    private function dbError(int $reason): Exception {
        $e = $this->createMock(Exception::class);
        $e->method('getReason')->willReturn($reason);
        return $e;
    }
}
