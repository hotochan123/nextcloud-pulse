<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Db\Poll;
use OCA\Pulse\Db\Progress;
use OCA\Pulse\Db\ProgressMapper;
use OCA\Pulse\Db\Room;
use OCA\Pulse\Db\Vote;
use OCA\Pulse\Db\VoteMapper;
use OCA\Pulse\Service\AnswerRules;
use OCA\Pulse\Service\DeckService;
use OCA\Pulse\Service\PaceService;
use OCA\Pulse\Service\PaceStateService;
use OCA\Pulse\Service\QuizService;
use OCA\Pulse\Service\StateService;
use OCA\Pulse\Service\TallyService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The summary's overview: `fullyCorrect` per question (only full marks count,
 * self-paced only final answers, null in a poll room) and the overview numbers
 * (participants without demo votes, slides).
 */
#[CoversClass(StateService::class)]
#[CoversClass(PaceStateService::class)]
class SummaryOverviewTest extends TestCase {

    private const NOW = 1_800_000_000;

    private AnswerRules $rules;
    /** @var Poll[] */
    private array $deck = [];
    /** @var array<int, Vote[]> */
    private array $votes = [];
    /** @var list<int> poll ids lastRound() was asked for */
    private array $roundIds = [];
    private ?array $round = null;
    /** @var Progress[] */
    private array $progress = [];

    protected function setUp(): void {
        $this->rules = new AnswerRules($this->createMock(IL10N::class), new QuizService());
    }

    public function testChoiceCountsOnlyTheRightAnswer(): void {
        $poll = $this->poll(1, 'choice', [], [['id' => 'a', 'label' => 'A'], ['id' => 'b', 'label' => 'B']]);
        $poll->setCorrectOption('b');
        $this->votes[1] = [$this->vote(1, 't1', $poll, 'b'), $this->vote(1, 't2', $poll, 'a'), $this->vote(1, 't3', $poll, 'b')];

        $this->assertSame(2, $this->summary('quiz')[0]['results']['fullyCorrect']);
    }

    public function testPartialCreditCountsOnlyFullMarks(): void {
        $poll = $this->poll(2, 'multi', ['correct' => ['A', 'B'], 'partial' => true], [['id' => 'A', 'label' => 'A'], ['id' => 'B', 'label' => 'B'], ['id' => 'C', 'label' => 'C']]);
        $this->votes[2] = [
            $this->vote(2, 't1', $poll, ['A']),        // half the marks
            $this->vote(2, 't2', $poll, ['A', 'B']),   // full marks
            $this->vote(2, 't3', $poll, ['A', 'C']),   // nothing
        ];

        $this->assertSame(1, $this->summary('quiz')[0]['results']['fullyCorrect']);
    }

    public function testFreeTextCountsOnlyAcceptedAnswers(): void {
        $poll = $this->poll(3, 'text', ['accepted' => ['paris'], 'rejected' => ['rome']], []);
        $this->votes[3] = [
            $this->vote(3, 't1', $poll, 'Paris'),
            $this->vote(3, 't2', $poll, 'Rome'),   // rejected
            $this->vote(3, 't3', $poll, 'Lyon'),   // open
        ];

        $item = $this->summary('quiz')[0];
        $this->assertSame(1, $item['results']['fullyCorrect']);
        $this->assertSame(3, $item['results']['total']);
    }

    public function testPollRoomHasNoValue(): void {
        $poll = $this->poll(4, 'choice', [], [['id' => 'a', 'label' => 'A']]);
        $this->votes[4] = [$this->rawVote(4, 't1', ['value' => 'a'])];

        $this->assertNull($this->summary('poll')[0]['results']['fullyCorrect']);
    }

    public function testSelfPacedCountsOnlyFinalAnswers(): void {
        $poll = $this->poll(5, 'choice', [], [['id' => 'a', 'label' => 'A']]);
        $poll->setCorrectOption('a');
        $fresh = $this->vote(5, 'fresh', $poll, 'a', self::NOW - 1);           // still correctable
        $old = $this->vote(5, 'old', $poll, 'a', self::NOW - 60);              // window over
        $fixed = $this->vote(5, 'fixed', $poll, 'a', self::NOW - 1, ['fixed' => true]);
        $this->votes[5] = [$fresh, $old, $fixed];
        foreach (['fresh', 'old', 'fixed'] as $token) {
            $row = new Progress();
            $row->setPollId(5);
            $row->setVoterToken($token);
            $row->setLeftAt(0);
            $this->progress[] = $row;
        }

        $this->assertSame(2, $this->summary('quiz', true)[0]['results']['fullyCorrect']);
    }

    public function testOverviewCountsParticipantsOfDeckQuestionsAndSlides(): void {
        $this->poll(1, 'choice', [], []);
        $slide = $this->poll(2, 'slide', [], []);
        $this->poll(3, 'text', [], []);
        $this->round = ['at' => self::NOW, 'participants' => 7];

        $out = $this->service()->summaryOverview($this->room('quiz'));

        $this->assertSame(['participants' => 7, 'slides' => 1], $out);
        $this->assertSame([1, 3], $this->roundIds, 'only the questions count, not the slide');
        $this->assertTrue($slide->isSlide());
    }

    public function testOverviewWithoutVotesSaysZero(): void {
        $this->poll(1, 'choice', [], []);

        $this->assertSame(['participants' => 0, 'slides' => 0], $this->service()->summaryOverview($this->room('poll')));
    }

    public function testOverviewOfAnEmptyDeckAsksNothing(): void {
        $this->assertSame(['participants' => 0, 'slides' => 0], $this->service()->summaryOverview($this->room('quiz')));
        $this->assertSame([], $this->roundIds);
    }

    // ── helpers ────────────────────────────────────────────────────────────

    private function summary(string $mode, bool $self = false): array {
        return $this->service()->summary($this->room($mode, $self));
    }

    private function room(string $mode, bool $self = false): Room {
        $room = new Room();
        $room->setId(1);
        $room->setMode($mode);
        if ($self) {
            $room->setPace(PaceService::PACE_SELF);
            $room->setOpenedAt(self::NOW - 3600);
        }
        return $room;
    }

    private function service(): StateService {
        $deck = $this->createMock(DeckService::class);
        $deck->method('deck')->willReturnCallback(fn (): array => $this->deck);
        $deck->method('ownerPoll')->willReturnCallback(static fn (Poll $p): array => ['id' => $p->getId()]);

        $voteMapper = $this->createMock(VoteMapper::class);
        $voteMapper->method('findByPoll')->willReturnCallback(fn (int $id): array => $this->votes[$id] ?? []);
        $voteMapper->method('lastRound')->willReturnCallback(function (array $ids): ?array {
            $this->roundIds = $ids;
            return $this->round;
        });

        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(self::NOW);
        $progress = $this->createMock(ProgressMapper::class);
        $progress->method('findByRoom')->willReturnCallback(fn (): array => $this->progress);
        $pace = (new \ReflectionClass(PaceStateService::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(PaceStateService::class, 'timeFactory'))->setValue($pace, $time);
        (new ReflectionProperty(PaceStateService::class, 'progressMapper'))->setValue($pace, $progress);

        $service = (new \ReflectionClass(StateService::class))->newInstanceWithoutConstructor();
        foreach ([
            'deckService' => $deck,
            'voteMapper' => $voteMapper,
            'tallyService' => new TallyService(),
            'paceState' => $pace,
        ] as $name => $value) {
            (new ReflectionProperty(StateService::class, $name))->setValue($service, $value);
        }
        return $service;
    }

    private function poll(int $id, string $type, array $key, array $options): Poll {
        $poll = new Poll();
        $poll->setId($id);
        $poll->setRoomId(1);
        $poll->setType($type);
        $poll->setQuestion('Q' . $id);
        $poll->setOptions(json_encode($options));
        $poll->setAnswerKey(json_encode($key));
        $this->deck[] = $poll;
        return $poll;
    }

    /** A quiz vote with the payload the server stores (AnswerRules::quizPayload). */
    private function vote(int $pollId, string $token, Poll $poll, mixed $value, int $at = self::NOW - 600, array $extra = []): Vote {
        return $this->rawVote($pollId, $token, $extra + $this->rules->quizPayload($poll, $value, 0), $at);
    }

    private function rawVote(int $pollId, string $token, array $payload, int $at = self::NOW - 600): Vote {
        $vote = new Vote();
        $vote->setPollId($pollId);
        $vote->setVoterToken($token);
        $vote->setPayload(json_encode($payload));
        $vote->setCreatedAt($at);
        return $vote;
    }
}
