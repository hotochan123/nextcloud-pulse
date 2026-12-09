<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Db\Poll;
use OCA\Pulse\Db\PollMapper;
use OCA\Pulse\Db\Room;
use OCA\Pulse\Db\RoomMapper;
use OCA\Pulse\Service\DeckService;
use OCA\Pulse\Service\PollNotFoundException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Setting the cursor (DeckService::setCurrent) and the start time.
 *
 * Quiz: a jump to a question restarts the timer and opens it — unless the
 * audience has had its solution; then it stays revealed.
 * Poll: no timer — but the FIRST jump records "was shown", so that
 * the public overall results can leave out questions that were never shown
 * (StateService::wasShown). Later jumps leave the timestamp alone.
 *
 * A missing question and one from another room are refused before anything
 * is written, with PollNotFoundException (the moderator API's 404).
 */
#[CoversClass(DeckService::class)]
class DeckSetCurrentTest extends TestCase {

    private PollMapper&MockObject $polls;
    private RoomMapper&MockObject $rooms;
    private DeckService $service;
    private Poll $poll;
    /** find() answers DoesNotExistException, as for a deleted question */
    private bool $gone = false;

    protected function setUp(): void {
        $this->poll = new Poll();
        $this->poll->setId(7);
        $this->poll->setRoomId(1);
        $this->poll->setType('choice');

        $this->polls = $this->createMock(PollMapper::class);
        $this->polls->method('find')->willReturnCallback(fn (): Poll => $this->gone ? throw new DoesNotExistException('gone') : $this->poll);
        $this->rooms = $this->createMock(RoomMapper::class);
        $this->rooms->method('update')->willReturnArgument(0);

        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(5000);

        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnArgument(0);

        $this->service = (new \ReflectionClass(DeckService::class))->newInstanceWithoutConstructor();
        foreach ([
            'pollMapper' => $this->polls,
            'roomMapper' => $this->rooms,
            'timeFactory' => $time,
            'l10n' => $l10n,
        ] as $name => $value) {
            (new ReflectionProperty(DeckService::class, $name))->setValue($this->service, $value);
        }
    }

    public function testPollFirstJumpSetsStartTime(): void {
        $this->given('active', 0);
        $this->polls->expects($this->once())->method('update')->willReturnArgument(0);

        $room = $this->room('poll');
        $this->service->setCurrent($room, 7);

        $this->assertSame(5000, $this->poll->getStartedAt());
        $this->assertSame('active', $this->poll->getStatus());
        $this->assertSame(7, $room->getActivePollId());
    }

    public function testPollLaterJumpLeavesStartTimeAlone(): void {
        $this->given('locked', 1234);
        $this->polls->expects($this->never())->method('update');

        $this->service->setCurrent($this->room('poll'), 7);

        $this->assertSame(1234, $this->poll->getStartedAt(), 'the first time shown stays');
        $this->assertSame('locked', $this->poll->getStatus(), 'a poll does not open a locked question');
    }

    public function testQuizRestartsTimerAndOpensAQuestionNotYetRevealed(): void {
        $this->given('active', 1234);
        $this->polls->expects($this->once())->method('update')->willReturnArgument(0);

        $this->service->setCurrent($this->room('quiz'), 7);

        $this->assertSame(5000, $this->poll->getStartedAt());
        $this->assertSame('active', $this->poll->getStatus());
    }

    // ── A revealed question stays revealed (security audit 2026-12, L5) ────

    public function testQuizKeepsARevealedQuestionRevealed(): void {
        // "Open again" or a step back used to restart it: whoever had not
        // answered got full points for the solution every phone had seen.
        $this->given('locked', 1234);
        $this->polls->method('findByRoom')->willReturn([$this->poll, $this->other('locked')]);
        $this->polls->expects($this->never())->method('update');
        $this->polls->expects($this->never())->method('unmarkEnded');

        $room = $this->room('quiz');
        $this->service->setCurrent($room, 7);

        $this->assertSame('locked', $this->poll->getStatus());
        $this->assertSame(1234, $this->poll->getStartedAt());
        $this->assertSame(7, $room->getActivePollId(), 'the cursor still moves: it is shown');
    }

    public static function revealAtEnd(): array {
        return ['reveal after each question' => [false], 'reveal at the end' => [true]];
    }

    #[DataProvider('revealAtEnd')]
    public function testAJumpAfterTheEndStartsANewRun(bool $revealAtEnd): void {
        // Final standings shown (a question 'ended'): the moderator runs the
        // quiz again on purpose. The question opens, the old end is over.
        $this->given('locked', 1234);
        $this->polls->method('findByRoom')->willReturn([$this->poll, $this->other('ended')]);
        $this->polls->expects($this->once())->method('update')->willReturnArgument(0);
        $this->polls->expects($this->once())->method('unmarkEnded')->with(1, 7);

        $this->service->setCurrent($this->room('quiz', revealAtEnd: $revealAtEnd), 7);

        $this->assertSame('active', $this->poll->getStatus());
        $this->assertSame(5000, $this->poll->getStartedAt());
    }

    public function testAJumpToTheFinalQuestionAfterTheEndStartsANewRun(): void {
        $this->given('ended', 1234);
        $this->polls->method('findByRoom')->willReturn([$this->poll, $this->other('locked')]);
        $this->polls->expects($this->once())->method('update')->willReturnArgument(0);

        $this->service->setCurrent($this->room('quiz'), 7);

        $this->assertSame('active', $this->poll->getStatus());
    }

    public function testPracticeRunAlwaysOpensTheQuestion(): void {
        // No points, no leaderboard; the practice run ends in the lobby, so a
        // new practice run starts from there with revealed questions.
        $this->given('locked', 1234);
        $this->polls->method('findByRoom')->willReturn([$this->poll, $this->other('locked')]);
        $this->polls->expects($this->once())->method('update')->willReturnArgument(0);

        $room = $this->room('quiz');
        $room->setPractice(true);
        $this->service->setCurrent($room, 7);

        $this->assertSame('active', $this->poll->getStatus());
    }

    public function testRevealAtEndRestartsAQuestionBeforeTheEnd(): void {
        // 'locked' only means "time is up" there; nobody has seen a solution yet.
        $this->given('locked', 1234);
        $this->polls->method('findByRoom')->willReturn([$this->poll, $this->other('locked')]);
        $this->polls->expects($this->once())->method('update')->willReturnArgument(0);

        $this->service->setCurrent($this->room('quiz', revealAtEnd: true), 7);

        $this->assertSame('active', $this->poll->getStatus());
        $this->assertSame(5000, $this->poll->getStartedAt());
    }

    public function testPollUnlockIsUntouched(): void {
        // "Open again" in a poll unlocks: no solution, nothing to copy.
        $this->given('locked', 1234);
        $this->polls->expects($this->once())->method('setStatus')->with(7, 'active');

        $this->service->unlockPoll($this->room('poll'), 7);
    }

    public function testQuizFirstJumpAlsoSetsStartTime(): void {
        $this->given('active', 0);
        $this->polls->expects($this->once())->method('update')->willReturnArgument(0);

        $this->service->setCurrent($this->room('quiz'), 7);

        $this->assertSame(5000, $this->poll->getStartedAt());
    }

    public function testCursorToZeroTouchesNoQuestion(): void {
        $this->polls->expects($this->never())->method('find');
        $this->polls->expects($this->never())->method('update');
        $this->rooms->expects($this->once())->method('update');

        $room = $this->room('poll');
        $room->setActivePollId(7);
        $this->service->setCurrent($room, 0);

        $this->assertSame(0, $room->getActivePollId());
    }

    // ── A new run clears the old end ───────────────────────────────────────

    public function testQuizJumpRevertsOldEnd(): void {
        // Opening a question skipped before the final standings: every
        // OTHER 'ended' question becomes 'locked' again — otherwise the quiz
        // would still count as over.
        $this->given('active', 0);
        $this->polls->method('update')->willReturnArgument(0);
        $this->polls->expects($this->once())->method('unmarkEnded')->with(1, 7);

        $this->service->setCurrent($this->room('quiz'), 7);

        $this->assertSame('active', $this->poll->getStatus(), 'the target question itself runs');
    }

    public function testQuizRevertsEndOnlyAfterOpening(): void {
        // Order: open the target question first, then reset the others —
        // the target question is excluded from that and is already 'active'.
        $this->given('active', 0);
        $calls = [];
        $this->polls->method('update')->willReturnCallback(function (Poll $p) use (&$calls): Poll {
            $calls[] = 'update:' . $p->getStatus();
            return $p;
        });
        $this->polls->method('unmarkEnded')->willReturnCallback(function () use (&$calls): void {
            $calls[] = 'unmarkEnded';
        });

        $this->service->setCurrent($this->room('quiz'), 7);

        $this->assertSame(['update:active', 'unmarkEnded'], $calls);
    }

    public function testPollDoesNotTouchTheEnd(): void {
        $this->given('active', 0);
        $this->polls->method('update')->willReturnArgument(0);
        $this->polls->expects($this->never())->method('unmarkEnded');

        $this->service->setCurrent($this->room('poll'), 7);
    }

    public function testQuizCursorToZeroKeepsTheEnd(): void {
        // "Back to the deck" after /end: the final standings should stay.
        $this->polls->expects($this->never())->method('unmarkEnded');

        $room = $this->room('quiz');
        $room->setActivePollId(7);
        $this->service->setCurrent($room, 0);

        $this->assertSame(0, $room->getActivePollId());
    }

    // ── Missing or foreign question: PollNotFoundException (404 in the API) ──

    public function testQuestionFromAnotherRoomIsRejected(): void {
        $this->poll->setRoomId(99);
        $this->polls->expects($this->never())->method('update');
        $this->rooms->expects($this->never())->method('update');

        $this->expectException(PollNotFoundException::class);
        $this->expectExceptionMessage('This question does not belong to this room.');
        $this->service->setCurrent($this->room('poll'), 7);
    }

    public function testMissingQuestionIsRejected(): void {
        $this->gone = true;
        $this->polls->expects($this->never())->method('update');
        $this->rooms->expects($this->never())->method('update');

        $this->expectException(PollNotFoundException::class);
        $this->expectExceptionMessage('Question not found.');
        $this->service->setCurrent($this->room('quiz'), 7);
    }

    private function given(string $status, int $startedAt): void {
        $this->poll->setStatus($status);
        $this->poll->setStartedAt($startedAt);
    }

    private function room(string $mode, bool $revealAtEnd = false): Room {
        $room = new Room();
        $room->setId(1);
        $room->setMode($mode);
        $room->setRevealAtEnd($revealAtEnd);
        return $room;
    }

    private function other(string $status): Poll {
        $poll = new Poll();
        $poll->setId(8);
        $poll->setRoomId(1);
        $poll->setStatus($status);
        return $poll;
    }
}
