<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Db\Player;
use OCA\Pulse\Db\PlayerMapper;
use OCA\Pulse\Db\Poll;
use OCA\Pulse\Db\PollMapper;
use OCA\Pulse\Db\Room;
use OCA\Pulse\Db\Vote;
use OCA\Pulse\Db\VoteMapper;
use OCA\Pulse\Service\AnswerRules;
use OCA\Pulse\Service\DeckFile;
use OCA\Pulse\Service\QuizService;
use OCA\Pulse\Service\StateService;
use OCA\Pulse\Service\TallyService;
use OCA\Pulse\Service\VoteService;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * The quiz switch "Partial credit" (answer key "partial": true) for multiple
 * answers, ordering and matching: the share of a partly right answer, its
 * points, and what the tally, the leaderboard, the exports and the deck file
 * make of it. Without the switch everything stays all-or-nothing.
 */
#[CoversClass(AnswerRules::class)]
#[CoversClass(Poll::class)]
#[CoversClass(TallyService::class)]
#[CoversClass(StateService::class)]
#[CoversClass(DeckFile::class)]
class PartialCreditTest extends TestCase {

    private AnswerRules $rules;

    protected function setUp(): void {
        $this->rules = new AnswerRules($this->createMock(IL10N::class), new QuizService());
    }

    // ── Share and points ───────────────────────────────────────────────────

    public function testMultiAddsAShareForEveryRightTick(): void {
        $poll = $this->multi(true);

        $two = $this->rules->quizPayload($poll, ['A', 'B'], 0);
        $this->assertFalse($two['correct']);
        $this->assertSame(0.6667, $two['share']);
        $this->assertSame((int)round(QuizService::BASE_POINTS * 2 / 3), $two['points']);

        $all = $this->rules->quizPayload($poll, ['A', 'B', 'C'], 0);
        $this->assertTrue($all['correct']);
        $this->assertSame(1.0, $all['share']);
        $this->assertSame(QuizService::BASE_POINTS, $all['points']);
    }

    public function testMultiTakesAShareForEveryWrongTickNeverBelowZero(): void {
        $poll = $this->multi(true);

        $oneWrong = $this->rules->quizPayload($poll, ['A', 'B', 'D'], 0);
        $this->assertSame(0.3333, $oneWrong['share']);
        $this->assertSame(333, $oneWrong['points']);
        $this->assertFalse($oneWrong['correct']);

        $belowZero = $this->rules->quizPayload($poll, ['A', 'D', 'E'], 0);
        $this->assertSame(0.0, $belowZero['share']);
        $this->assertSame(0, $belowZero['points']);

        $everything = $this->rules->quizPayload($poll, ['A', 'B', 'C', 'D'], 0);
        $this->assertFalse($everything['correct'], 'ticking every option is not full marks');
        $this->assertSame(0.6667, $everything['share']);
    }

    public function testShareScalesTheSpeedPoints(): void {
        // Half the time limit gone: 750 speed points, two thirds of them.
        $payload = $this->rules->quizPayload($this->multi(true), ['A', 'B'], 10, 20);

        $this->assertSame((int)round(750 * 2 / 3), $payload['points']);
    }

    public function testRankCountsTheOptionsInTheirRightPlace(): void {
        $poll = $this->poll('rank', ['order' => ['A', 'B', 'C', 'D', 'E'], 'partial' => true], self::options('A', 'B', 'C', 'D', 'E'));

        $payload = $this->rules->quizPayload($poll, ['A', 'B', 'C', 'E', 'D'], 0);

        $this->assertSame(0.6, $payload['share']);
        $this->assertSame(600, $payload['points']);
        $this->assertFalse($payload['correct']);
        $this->assertTrue($this->rules->quizPayload($poll, ['A', 'B', 'C', 'D', 'E'], 0)['correct']);
    }

    public function testMatchCountsTheRightPairs(): void {
        $poll = $this->match(true);

        $payload = $this->rules->quizPayload($poll, ['I1' => 'T1', 'I2' => 'T2', 'I3' => 'T3', 'I4' => 'T1'], 0);

        $this->assertSame(0.75, $payload['share']);
        $this->assertSame(750, $payload['points']);
        $this->assertFalse($payload['correct']);
    }

    public function testWithoutTheSwitchAPartlyRightAnswerStaysWorthNothing(): void {
        foreach ([
            [$this->multi(false), ['A', 'B']],
            [$this->poll('rank', ['order' => ['A', 'B', 'C']], self::options('A', 'B', 'C')), ['A', 'C', 'B']],
            [$this->match(false), ['I1' => 'T1', 'I2' => 'T2', 'I3' => 'T3', 'I4' => 'T1']],
        ] as [$poll, $value]) {
            $payload = $this->rules->quizPayload($poll, $value, 0);
            $this->assertSame(['value' => $value, 'points' => 0, 'correct' => false, 'elapsed' => 0], $payload, $poll->getType());
        }
        $full = $this->rules->quizPayload($this->multi(false), ['A', 'B', 'C'], 0);
        $this->assertSame(['value' => ['A', 'B', 'C'], 'points' => QuizService::BASE_POINTS, 'correct' => true, 'elapsed' => 0], $full);
    }

    public function testTheSwitchCountsOnlyAsTrueAndOnlyForItsTypes(): void {
        $this->assertTrue($this->multi(true)->hasPartialCredit());
        $this->assertFalse($this->poll('multi', ['correct' => ['A'], 'partial' => 'yes'], self::options('A', 'B'))->hasPartialCredit());
        $this->assertFalse($this->poll('multi', ['correct' => ['A'], 'partial' => 1], self::options('A', 'B'))->hasPartialCredit());
        $choice = $this->poll('choice', ['partial' => true], self::options('A', 'B'));
        $this->assertFalse($choice->hasPartialCredit());
        $choice->setCorrectOption('A');
        $this->assertArrayNotHasKey('share', $this->rules->quizPayload($choice, 'B', 0));
    }

    // ── Tally, leaderboard, exports ────────────────────────────────────────

    public function testTallyCarriesTheCreditOnlyWithTheSwitch(): void {
        $poll = $this->multi(true);
        $votes = [
            $this->vote('tok-a', $this->rules->quizPayload($poll, ['A', 'B', 'C'], 0)),
            $this->vote('tok-b', $this->rules->quizPayload($poll, ['A', 'B'], 0)),
            $this->vote('tok-c', $this->rules->quizPayload($poll, ['D'], 0)),
            $this->vote('tok-d', ['value' => ['A'], 'points' => 0, 'correct' => false]), // before the switch
        ];

        $tally = (new TallyService())->tally($poll, $votes);
        $this->assertSame(['full' => 1, 'partial' => 1, 'average' => 42], $tally['credit']);

        $this->assertArrayNotHasKey('credit', (new TallyService())->tally($this->multi(false), $votes));
    }

    public function testLeaderboardCountsOnlyFullAnswersAsCorrectButAllPoints(): void {
        $poll = $this->multi(true);
        $byPoll = [
            1 => [$this->vote('tok-anna', $this->rules->quizPayload($poll, ['A', 'B', 'C'], 0))],
            2 => [$this->vote('tok-anna', $this->rules->quizPayload($poll, ['A', 'B'], 0))],
        ];
        $polls = $this->createMock(PollMapper::class);
        $polls->method('findByRoom')->willReturn([$this->withId($this->multi(true), 1), $this->withId($this->multi(true), 2)]);
        $voteMapper = $this->createMock(VoteMapper::class);
        $voteMapper->method('findByPoll')->willReturnCallback(static fn (int $id): array => $byPoll[$id] ?? []);
        $players = $this->createMock(PlayerMapper::class);
        $player = new Player();
        $player->setRoomId(1);
        $player->setVoterToken('tok-anna');
        $player->setNickname('Anna');
        $players->method('findByRoom')->willReturn([$player]);
        $service = (new \ReflectionClass(VoteService::class))->newInstanceWithoutConstructor();
        foreach (['pollMapper' => $polls, 'voteMapper' => $voteMapper, 'playerMapper' => $players, 'quizService' => new QuizService()] as $name => $value) {
            (new ReflectionProperty(VoteService::class, $name))->setValue($service, $value);
        }
        $room = new Room();
        $room->setId(1);
        $room->setMode('quiz');

        $rows = $service->leaderboardFor($room, null);

        $this->assertSame(1, $rows[0]['correct']);
        $this->assertSame(QuizService::BASE_POINTS + 667, $rows[0]['score']);
    }

    public function testModeratedCsvAddsFullyAndPartlyRight(): void {
        $poll = $this->multi(true);
        $votes = [
            $this->vote('tok-a', $this->rules->quizPayload($poll, ['A', 'B', 'C'], 0)),
            $this->vote('tok-b', $this->rules->quizPayload($poll, ['A', 'B'], 0)),
            $this->vote('tok-c', $this->rules->quizPayload($poll, ['A'], 0)),
            $this->vote('tok-d', $this->rules->quizPayload($poll, ['D'], 0)),
        ];
        $rows = $this->csvRows($poll, (new TallyService())->tally($poll, $votes));

        $this->assertSame([1, 'Q', 'Multiple answers', 'Fully right', 1, '25%'], $rows[count($rows) - 2]);
        $this->assertSame([1, 'Q', 'Multiple answers', 'Partly right', 2, '50%'], $rows[count($rows) - 1]);

        $plain = $this->csvRows($this->multi(false), (new TallyService())->tally($this->multi(false), $votes));
        $this->assertNotContains('Fully right', array_column($plain, 3));
    }

    public function testCreditPercent(): void {
        $this->assertSame(100, StateService::creditPercent(['correct' => true, 'share' => 1.0]));
        $this->assertSame(100, StateService::creditPercent(['correct' => true]));
        $this->assertSame(60, StateService::creditPercent(['correct' => false, 'share' => 0.6]));
        $this->assertSame(99, StateService::creditPercent(['correct' => false, 'share' => 0.999]), 'never reads as all');
        $this->assertSame(1, StateService::creditPercent(['correct' => false, 'share' => 0.001]), 'never reads as nothing');
        $this->assertSame(0, StateService::creditPercent(['correct' => false]));
        $this->assertSame(0, StateService::creditPercent(['correct' => false, 'share' => 'x']));
        $this->assertSame([], StateService::shareField(['share' => ['x']]));
        $this->assertSame(['share' => 1.0], StateService::shareField(['share' => 7]));
    }

    // ── Deck file ──────────────────────────────────────────────────────────

    public function testDeckFileCarriesTheSwitchOnlyWhenOn(): void {
        $on = DeckFile::questionOf($this->multi(true), true);
        $this->assertTrue($on['partialCredit']);
        $this->assertArrayNotHasKey('partialCredit', DeckFile::questionOf($this->multi(false), true));
        $this->assertTrue(DeckFile::questionOf($this->match(true), true)['partialCredit']);

        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnArgument(0);
        $read = (new DeckFile($l10n))->read(DeckFile::pack(DeckFile::deck('T', 'quiz', [], [$on]), []));
        $this->assertTrue($read['questions'][0]['data']['partialCredit']);
        $this->assertSame([0, 1, 2], $read['questions'][0]['data']['correctIndexes']);
    }

    // ── Helpers ────────────────────────────────────────────────────────────

    /** @return list<array{id:string,label:string}> */
    private static function options(string ...$ids): array {
        return array_map(static fn (string $id): array => ['id' => $id, 'label' => 'Option ' . $id], $ids);
    }

    private function poll(string $type, array $key, array $options): Poll {
        $poll = new Poll();
        $poll->setId(1);
        $poll->setRoomId(1);
        $poll->setType($type);
        $poll->setQuestion('Q');
        $poll->setOptions(json_encode($options));
        $poll->setAnswerKey(json_encode($key));
        return $poll;
    }

    /** Multiple answers A–E, A, B and C correct. */
    private function multi(bool $partial): Poll {
        return $this->poll('multi', ['correct' => ['A', 'B', 'C']] + ($partial ? ['partial' => true] : []), self::options('A', 'B', 'C', 'D', 'E'));
    }

    /** Matching of four items to three targets. */
    private function match(bool $partial): Poll {
        $items = [];
        foreach (['I1', 'I2', 'I3', 'I4'] as $id) {
            $items[] = ['id' => $id, 'label' => 'Item ' . $id];
        }
        $targets = [];
        foreach (['T1', 'T2', 'T3'] as $id) {
            $targets[] = ['id' => $id, 'label' => 'Target ' . $id];
        }
        $poll = $this->poll('match', ['map' => ['I1' => 'T1', 'I2' => 'T2', 'I3' => 'T3', 'I4' => 'T2']] + ($partial ? ['partial' => true] : []), []);
        $poll->setOptions(json_encode(['items' => $items, 'targets' => $targets]));
        return $poll;
    }

    private function withId(Poll $poll, int $id): Poll {
        $poll->setId($id);
        return $poll;
    }

    private function vote(string $token, array $payload): Vote {
        $vote = new Vote();
        $vote->setPollId(1);
        $vote->setVoterToken($token);
        $vote->setPayload(json_encode($payload));
        return $vote;
    }

    private function csvRows(Poll $poll, array $tally): array {
        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnArgument(0);
        $l10n->method('getLocaleCode')->willReturn('en');
        $service = (new \ReflectionClass(StateService::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(StateService::class, 'l10n'))->setValue($service, $l10n);
        return (new ReflectionMethod(StateService::class, 'csvRows'))->invoke($service, 1, $poll, $tally);
    }
}
