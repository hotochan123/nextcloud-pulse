<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Db\Poll;
use OCA\Pulse\Db\PollMapper;
use OCA\Pulse\Db\Room;
use OCA\Pulse\Db\VoteMapper;
use OCA\Pulse\Service\DeckFile;
use OCA\Pulse\Service\DeckService;
use OCA\Pulse\Service\ModerationService;
use OCA\Pulse\Service\PaceService;
use OCA\Pulse\Service\QuizService;
use OCA\Pulse\Service\ShareService;
use OCA\Pulse\Service\VoteService;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * A participant's free-text answer graded correct joins the solution, so
 * that equal answers are accepted at once. It used to go along unmarked into
 * copies for colleagues and into deck files (security audit 2026-12, I5).
 * Now it is marked (`graded`) and everything that leaves the owner's room
 * carries only the author's answers (DeckService::authoredKey).
 */
#[CoversClass(VoteService::class)]
#[CoversClass(DeckService::class)]
class GradedAnswersTest extends TestCase {
    private Poll $poll;

    protected function setUp(): void {
        $this->poll = new Poll();
        $this->poll->setId(13);
        $this->poll->setRoomId(5);
        $this->poll->setType('text');
        $this->poll->setStatus('locked');
        $this->poll->setAnswerKey(json_encode(['accepted' => ['Paris'], 'rejected' => []]));
    }

    public function testAGradedAnswerIsMarkedTheAuthorsIsNot(): void {
        $this->grade('Paname', true);
        $this->grade('paris', true);   // the author's answer graded again stays the author's
        $this->grade('Lyon', false);

        $key = $this->poll->getAnswerKeyArray();
        $this->assertSame(['Paname', 'paris'], $key['accepted']);
        $this->assertSame(['Paname'], $key['graded']);
        $this->assertSame(['Lyon'], $key['rejected']);
    }

    public function testRegradingWrongTakesTheMarkAway(): void {
        $this->grade('Paname', true);
        $this->grade('PANAME', false);

        $key = $this->poll->getAnswerKeyArray();
        $this->assertArrayNotHasKey('graded', $key);
        $this->assertSame(['Paris'], $key['accepted']);
    }

    public function testWhatLeavesTheRoomCarriesOnlyTheAuthorsAnswers(): void {
        $this->grade('Paname', true);
        $this->grade('Lyon', false);
        $key = $this->poll->getAnswerKeyArray();

        $this->assertSame(['accepted' => ['Paris'], 'rejected' => []], DeckService::authoredKey($key));
        $this->assertSame(['Paris'], DeckFile::questionOf($this->poll, true)['answers'], 'deck files and Moodle XML');
        $this->assertSame(['accepted' => ['Paris']], ShareService::sharedPoll(['answerKey' => $key])['answerKey'], 'a colleague\'s view');
        $this->assertArrayNotHasKey('graded', ModerationService::filterAnswerKey($this->poll, 0), 'the phones');
        // the owner's room keeps accepting the graded answer
        $this->assertContains('Paname', $key['accepted']);
    }

    public function testOtherSolutionsPassUnchanged(): void {
        $key = ['target' => 42, 'tolerance' => 1];
        $this->assertSame($key, DeckService::authoredKey($key));
    }

    private function grade(string $answer, bool $correct): void {
        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnArgument(0);
        $deck = $this->createMock(DeckService::class);
        $deck->method('requirePollInRoom')->willReturnCallback(fn (): Poll => $this->poll);
        $polls = $this->createMock(PollMapper::class);
        $polls->method('update')->willReturnCallback(fn (Poll $p): Poll => $this->poll = $p);
        $votes = $this->createMock(VoteMapper::class);
        $votes->method('findByPoll')->willReturn([]);
        $pace = $this->createMock(PaceService::class);
        $pace->method('locked')->willReturnCallback(fn (Room $r, callable $fn): mixed => $fn($r));

        $service = (new \ReflectionClass(VoteService::class))->newInstanceWithoutConstructor();
        foreach (['deckService' => $deck, 'pollMapper' => $polls, 'voteMapper' => $votes, 'paceService' => $pace,
            'quizService' => new QuizService(), 'l10n' => $l10n] as $name => $value) {
            (new ReflectionProperty(VoteService::class, $name))->setValue($service, $value);
        }
        $room = new Room();
        $room->setId(5);
        $room->setMode('quiz');
        $service->gradeTextAnswer($room, 13, $answer, $correct);
    }
}
