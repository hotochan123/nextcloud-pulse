<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Db\Poll;
use OCA\Pulse\Db\PollMapper;
use OCA\Pulse\Db\Room;
use OCA\Pulse\Db\VoteMapper;
use OCA\Pulse\Service\CodeGenerator;
use OCA\Pulse\Service\DeckService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Editing a question (DeckService::updatePoll) and its run state.
 *
 * New content, votes gone — then the old state no longer applies either. A
 * question that is not running counts as "never shown" afterwards ('active', start time 0),
 * otherwise the changed question, solution included, would immediately show up as revealed in the
 * overall results. Exceptions, so that a typo fix in the room does not upset anything:
 * 'ended' always stays (the quiz is over), and the running question stays
 * as it is — only an open quiz timer restarts. Locked stays
 * locked, in both modes.
 */
#[CoversClass(DeckService::class)]
class DeckUpdatePollTest extends TestCase {

    private PollMapper&MockObject $polls;
    private VoteMapper&MockObject $votes;
    private DeckService $service;
    private Poll $poll;

    protected function setUp(): void {
        $this->poll = new Poll();
        $this->poll->setId(7);
        $this->poll->setRoomId(1);
        $this->poll->setType('choice');

        $this->polls = $this->createMock(PollMapper::class);
        $this->polls->method('find')->willReturnCallback(fn (): Poll => $this->poll);
        $this->polls->method('update')->willReturnArgument(0);

        $this->votes = $this->createMock(VoteMapper::class);

        $ids = ['OPT1', 'OPT2', 'OPT3', 'OPT4'];
        $codes = $this->createMock(CodeGenerator::class);
        $codes->method('optionId')->willReturnCallback(static function () use (&$ids): string {
            return array_shift($ids) ?? 'OPTX';
        });

        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(5000);

        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnArgument(0);

        $this->service = (new \ReflectionClass(DeckService::class))->newInstanceWithoutConstructor();
        foreach ([
            'pollMapper' => $this->polls,
            'voteMapper' => $this->votes,
            'codeGenerator' => $codes,
            'timeFactory' => $time,
            'l10n' => $l10n,
            'limits' => new \OCA\Pulse\Service\Limits($this->createMock(\OCP\IAppConfig::class)),
        ] as $name => $value) {
            (new ReflectionProperty(DeckService::class, $name))->setValue($this->service, $value);
        }
    }

    public function testNonRunningQuizQuestionCountsAsNeverShownAfterwards(): void {
        $this->given('locked', 1234);
        $this->votes->expects($this->once())->method('deleteByPoll')->with(7);

        $this->service->updatePoll($this->room('quiz', active: 3), 7, $this->quizData());

        $this->assertSame('active', $this->poll->getStatus());
        $this->assertSame(0, $this->poll->getStartedAt());
    }

    public function testNonRunningEndedQuestionKeepsTheEnd(): void {
        // After /end and "Back to the deck": a typo fix on the ended
        // question must not reopen the quiz. The votes go
        // anyway — the content is new.
        $this->given('ended', 1234);
        $this->votes->expects($this->once())->method('deleteByPoll')->with(7);

        $this->service->updatePoll($this->room('quiz', active: 0), 7, $this->quizData());

        $this->assertSame('ended', $this->poll->getStatus());
        $this->assertSame(1234, $this->poll->getStartedAt());
    }

    public function testNonRunningPollQuestionCountsAsNeverShownAfterwards(): void {
        $this->given('locked', 1234);

        $this->service->updatePoll($this->room('poll', active: 3), 7, $this->pollData());

        $this->assertSame('active', $this->poll->getStatus());
        $this->assertSame(0, $this->poll->getStartedAt());
    }

    public function testRunningOpenQuizQuestionRestarts(): void {
        // The votes are gone — whoever had already answered gets the
        // full time once more.
        $this->given('active', 1234);

        $this->service->updatePoll($this->room('quiz', active: 7), 7, $this->quizData());

        $this->assertSame('active', $this->poll->getStatus());
        $this->assertSame(5000, $this->poll->getStartedAt(), 'timer restarted');
    }

    public function testRunningLockedQuizQuestionRunsAgain(): void {
        // In a quiz, locked means: answers closed, possibly already revealed.
        // Editing wipes every vote, so it runs again for everybody on the same
        // footing — quiz questions have no "Open again" (setCurrent keeps a
        // revealed one revealed), so without this an edited question could
        // never be asked again.
        $this->given('locked', 1234);

        $this->service->updatePoll($this->room('quiz', active: 7), 7, $this->quizData());

        $this->assertSame('active', $this->poll->getStatus());
        $this->assertSame(5000, $this->poll->getStartedAt(), 'timer restarted');
    }

    public function testRunningEndedQuizQuestionStaysEnded(): void {
        // /end sits on the running question — the final standings stay.
        $this->given('ended', 1234);

        $this->service->updatePoll($this->room('quiz', active: 7), 7, $this->quizData());

        $this->assertSame('ended', $this->poll->getStatus());
        $this->assertSame(1234, $this->poll->getStartedAt(), 'start time unchanged');
    }

    public function testRunningPollQuestionKeepsItsStatus(): void {
        // Paused stays paused; the first time it was shown stays as well.
        $this->given('locked', 1234);

        $this->service->updatePoll($this->room('poll', active: 7), 7, $this->pollData());

        $this->assertSame('locked', $this->poll->getStatus());
        $this->assertSame(1234, $this->poll->getStartedAt());
    }

    public function testRunningOpenPollQuestionStaysOpen(): void {
        $this->given('active', 1234);

        $this->service->updatePoll($this->room('poll', active: 7), 7, $this->pollData());

        $this->assertSame('active', $this->poll->getStatus());
        $this->assertSame(1234, $this->poll->getStartedAt());
    }

    public function testStateIsSavedWithTheUpdate(): void {
        // The reset has to happen BEFORE update(), otherwise it never reaches the DB.
        $this->given('locked', 1234);
        $this->polls = $this->createMock(PollMapper::class);
        $this->polls->method('find')->willReturnCallback(fn (): Poll => $this->poll);
        $this->polls->expects($this->once())->method('update')
            ->with($this->callback(static fn (Poll $p): bool => $p->getStatus() === 'active' && $p->getStartedAt() === 0))
            ->willReturnArgument(0);
        (new ReflectionProperty(DeckService::class, 'pollMapper'))->setValue($this->service, $this->polls);

        $this->service->updatePoll($this->room('quiz', active: 3), 7, $this->quizData());
    }

    public function testInvalidInputChangesNothing(): void {
        $this->given('locked', 1234);
        $this->polls = $this->createMock(PollMapper::class);
        $this->polls->method('find')->willReturnCallback(fn (): Poll => $this->poll);
        $this->polls->expects($this->never())->method('update');
        (new ReflectionProperty(DeckService::class, 'pollMapper'))->setValue($this->service, $this->polls);
        $this->votes->expects($this->never())->method('deleteByPoll');

        try {
            $this->service->updatePoll($this->room('quiz', active: 3), 7, ['type' => 'choice', 'question' => '']);
            $this->fail('an empty question must be rejected');
        } catch (\InvalidArgumentException) {
        }

        $this->assertSame('locked', $this->poll->getStatus());
        $this->assertSame(1234, $this->poll->getStartedAt());
    }

    public function testPartialCreditSwitchIsStoredInTheKeyOnlyWhenOn(): void {
        $this->given('locked', 0);
        $room = $this->room('quiz', active: 0);

        $this->service->updatePoll($room, 7, ['type' => 'multi', 'question' => 'Q', 'options' => ['a', 'b'], 'correctIndexes' => [0], 'partialCredit' => true]);
        $this->assertSame(['correct' => ['OPT1'], 'partial' => true], json_decode((string)$this->poll->getAnswerKey(), true));

        $this->service->updatePoll($room, 7, ['type' => 'rank', 'question' => 'Q', 'options' => ['a', 'b'], 'partialCredit' => 'true']);
        $this->assertTrue($this->poll->hasPartialCredit());

        $this->service->updatePoll($room, 7, ['type' => 'match', 'question' => 'Q', 'pairs' => [['left' => 'a', 'right' => 'b'], ['left' => 'c', 'right' => 'd']], 'partialCredit' => true]);
        $this->assertTrue($this->poll->hasPartialCredit());

        foreach ([false, null, ['x'], 'maybe', 2] as $off) {
            $this->service->updatePoll($room, 7, ['type' => 'multi', 'question' => 'Q', 'options' => ['a', 'b'], 'correctIndexes' => [0], 'partialCredit' => $off]);
            $this->assertArrayNotHasKey('partial', json_decode((string)$this->poll->getAnswerKey(), true), var_export($off, true));
        }

        $this->service->updatePoll($room, 7, ['type' => 'choice', 'question' => 'Q', 'options' => ['a', 'b'], 'correctIndex' => 0, 'partialCredit' => true]);
        $this->assertNull($this->poll->getAnswerKey(), 'choice has no partial credit');

        $this->service->updatePoll($this->room('poll', active: 0), 7, ['type' => 'rank', 'question' => 'Q', 'options' => ['a', 'b'], 'partialCredit' => true]);
        $this->assertNull($this->poll->getAnswerKey(), 'a poll has no solution and no switch');
    }

    public function testAnEditKeepsWhichAcceptedAnswersParticipantsGave(): void {
        // otherwise saving the question once would make them the author's (security audit 2026-12, I5)
        $this->poll->setType('text');
        $this->poll->setAnswerKey(json_encode(['accepted' => ['Paris', 'Paname', 'Lutetia'], 'rejected' => ['Lyon'], 'graded' => ['Paname', 'Lutetia']]));

        $this->service->updatePoll($this->room('quiz', active: 0), 7,
            ['type' => 'text', 'question' => 'Capital of France?', 'answers' => ['Paris', 'paname', 'Ville lumière']]);

        $key = $this->poll->getAnswerKeyArray();
        $this->assertSame(['paname'], $key['graded']);
        $this->assertSame(['accepted' => ['Paris', 'Ville lumière'], 'rejected' => []], DeckService::authoredKey($key));
    }

    private function given(string $status, int $startedAt): void {
        $this->poll->setStatus($status);
        $this->poll->setStartedAt($startedAt);
    }

    private function quizData(): array {
        return ['type' => 'choice', 'question' => 'Hauptstadt?', 'options' => ['Berlin', 'Bonn'], 'correctIndex' => 0, 'timeLimit' => 20];
    }

    private function pollData(): array {
        return ['type' => 'choice', 'question' => 'Kaffee oder Tee?', 'options' => ['Kaffee', 'Tee']];
    }

    private function room(string $mode, int $active): Room {
        $room = new Room();
        $room->setId(1);
        $room->setMode($mode);
        $room->setActivePollId($active);
        return $room;
    }
}
