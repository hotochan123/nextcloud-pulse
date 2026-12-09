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
use OCA\Pulse\Service\CodeGenerator;
use OCA\Pulse\Service\ConflictException;
use OCA\Pulse\Service\DeckService;
use OCA\Pulse\Service\Limits;
use OCA\Pulse\Service\QuizService;
use OCA\Pulse\Service\StateService;
use OCA\Pulse\Service\TallyService;
use OCA\Pulse\Service\VoteService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Slides: a deck entry with heading (question field), text and image that
 * takes no answers. Stored by the composer path in both room modes, without
 * time limit or solution; a vote and a pause/reveal are refused; its tally is
 * empty; results, CSV and the public overview leave it out (the CSV numbering
 * counts questions only). Slides at their own pace (negative IDs in the
 * frozen order) are in PaceWindowTest, PaceNextTest and SelfSlideTest.
 */
#[CoversClass(DeckService::class)]
#[CoversClass(Poll::class)]
#[CoversClass(VoteService::class)]
#[CoversClass(TallyService::class)]
#[CoversClass(StateService::class)]
class SlideTest extends TestCase {

    /** @var list<Poll> */
    private array $inserted = [];
    private ?Poll $existing = null;
    /** @var list<Poll> */
    private array $deck = [];
    /** @var array<int, list<Vote>> */
    private array $votes = [];

    // ── Composer path ───────────────────────────────────────────────────────

    public static function modes(): array {
        return ['poll' => ['poll'], 'quiz' => ['quiz']];
    }

    #[DataProvider('modes')]
    public function testSlideStoresHeadingAndText(string $mode): void {
        $poll = $this->add($mode, [
            'type' => 'slide', 'question' => '  Pause  ', 'text' => "  Coffee\r\nat 10:30\r  ",
            // a quiz client sending these gets neither: a slide has no timer and no reveal
            'timeLimit' => 30, 'explanation' => 'why', 'correctIndex' => 0, 'options' => ['A', 'B'],
        ]);

        $this->assertSame('slide', $poll->getType());
        $this->assertSame('Pause', $poll->getQuestion());
        $this->assertSame("Coffee\nat 10:30", $poll->getSlideText());
        $this->assertSame(0, $poll->getTimeLimit());
        $this->assertNull($poll->getExplanation());
        $this->assertNull($poll->getAnswerKey());
        $this->assertSame('', $poll->getCorrectOption());
        $json = $poll->jsonSerialize();
        $this->assertSame([], $json['options']);
        $this->assertSame(['text' => "Coffee\nat 10:30"], $json['slide']);
    }

    public function testSlideTextIsCutAtTheLimitAndMayBeEmpty(): void {
        $long = $this->add('poll', ['type' => 'slide', 'question' => 'H', 'text' => str_repeat('ö', DeckService::SLIDE_TEXT_MAX + 40)]);
        $this->assertSame(DeckService::SLIDE_TEXT_MAX, mb_strlen($long->getSlideText()));
        $this->assertTrue(mb_check_encoding($long->getSlideText(), 'UTF-8'));

        $none = $this->add('quiz', ['type' => 'slide', 'question' => 'H']);
        $this->assertSame('', $none->getSlideText());
        $this->assertSame(['text' => ''], $none->jsonSerialize()['slide']);
    }

    public static function hostileText(): array {
        return [
            'a list' => [['a', 'b']],
            'an object' => [['text' => 'x']],
            'a number' => [42],
            'broken UTF-8' => ["\xC3\x28"],
        ];
    }

    #[DataProvider('hostileText')]
    public function testHostileTextIsNeverAnError(mixed $raw): void {
        $poll = $this->add('poll', ['type' => 'slide', 'question' => 'H', 'text' => $raw]);
        $this->assertIsString($poll->getSlideText());
    }

    public function testMarkupStaysText(): void {
        $poll = $this->add('poll', ['type' => 'slide', 'question' => 'H', 'text' => '<script>alert(1)</script>']);
        $this->assertSame('<script>alert(1)</script>', $poll->jsonSerialize()['slide']['text']);
    }

    public function testEmptyHeadingIsRefused(): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The heading must not be empty.');
        $this->add('quiz', ['type' => 'slide', 'question' => '   ', 'text' => 'body']);
    }

    public function testOtherTypesCarryNoSlideField(): void {
        $poll = $this->add('poll', ['type' => 'choice', 'question' => 'Q', 'options' => ['A', 'B']]);
        $this->assertNull($poll->jsonSerialize()['slide']);
        $this->assertSame('', $poll->getSlideText());
    }

    public function testEditingAQuestionIntoASlideDropsItsAnswerFields(): void {
        $this->existing = $this->stored(7, 'choice', '[{"id":"AA","label":"A"},{"id":"BB","label":"B"}]');
        $this->existing->setCorrectOption('AA');
        $this->existing->setTimeLimit(30);

        $this->deck()->updatePoll($this->room('quiz'), 7, ['type' => 'slide', 'question' => 'Now a slide', 'text' => 't']);

        $this->assertSame('slide', $this->existing->getType());
        $this->assertSame('', $this->existing->getCorrectOption());
        $this->assertSame(0, $this->existing->getTimeLimit());
        $this->assertSame([], $this->existing->jsonSerialize()['options']);
    }

    // ── No answers, nothing to reveal ───────────────────────────────────────

    #[DataProvider('modes')]
    public function testVoteOnARunningSlideIsRefused(string $mode): void {
        $votes = $this->createMock(VoteMapper::class);
        $votes->expects($this->never())->method('insert');
        $votes->expects($this->never())->method('update');
        $polls = $this->createMock(PollMapper::class);
        $polls->method('find')->willReturn($this->stored(7, 'slide', '{"text":"x"}'));
        $service = $this->withDeps(VoteService::class, [
            'voteMapper' => $votes,
            'pollMapper' => $polls,
            'answers' => new AnswerRules($this->l10n(), new QuizService()),
            'timeFactory' => $this->clock(),
            'l10n' => $this->l10n(),
        ]);
        $room = $this->room($mode);
        $room->setActivePollId(7);

        try {
            $service->recordVote($room, 'tok', 'AA', false, 7);
            $this->fail('vote on a slide accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('This slide takes no answers.', $e->getMessage());
        }
    }

    public function testPauseAndRevealOfASlideAreRefused(): void {
        $this->existing = $this->stored(7, 'slide', '{"text":""}');
        $polls = $this->createMock(PollMapper::class);
        $polls->method('find')->willReturnCallback(fn (): Poll => $this->existing);
        $polls->expects($this->never())->method('setStatus');
        $deck = $this->deck($polls);

        foreach (['lockPoll', 'unlockPoll'] as $action) {
            try {
                $deck->$action($this->room('quiz'), 7);
                $this->fail($action . ' on a slide accepted');
            } catch (ConflictException $e) {
                $this->assertSame('A slide has nothing to reveal.', $e->getMessage());
            }
        }
    }

    public function testTallyOfASlideIsEmpty(): void {
        $tally = (new TallyService())->tally($this->stored(7, 'slide', '{"text":"x"}'), []);
        $this->assertSame(['type' => 'slide', 'total' => 0, 'results' => []], $tally);
    }

    // ── Results leave slides out ─────────────────────────────────────────────

    public function testCsvAndSummaryLeaveSlidesOutAndNumberQuestionsOnly(): void {
        $this->deck = [
            $this->stored(1, 'slide', '{"text":"Welcome"}'),
            $this->stored(2, 'choice', '[{"id":"AA","label":"Yes"},{"id":"BB","label":"No"}]'),
            $this->stored(3, 'slide', '{"text":"Break"}'),
            $this->stored(4, 'choice', '[{"id":"CC","label":"Red"},{"id":"DD","label":"Blue"}]'),
        ];
        $this->votes[2] = [$this->vote(2, 'AA')];
        $state = $this->state();

        $csv = $state->exportCsv($this->room('poll'));
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $lines = array_map(
            static fn (string $l): array => str_getcsv($l, ';', '"', ''),
            preg_split('/\r?\n/', trim(substr($csv, 3))),
        );
        $rows = array_slice($lines, 1);
        $this->assertSame(['1', '1', '2', '2'], array_column($rows, 0), 'No. counts questions only');
        $this->assertSame(['Q2', 'Q2', 'Q4', 'Q4'], array_column($rows, 1));

        $this->assertSame([2, 4], array_map(static fn (array $r): int => $r['poll']->getId(), $state->resultRows($this->room('poll'))));
        $this->assertCount(2, $state->summary($this->room('poll')));
    }

    public function testPublicOverviewLeavesSlidesOut(): void {
        $this->deck = [
            $this->stored(1, 'slide', '{"text":"Welcome"}'),
            $this->stored(2, 'choice', '[{"id":"AA","label":"Yes"},{"id":"BB","label":"No"}]'),
        ];
        foreach ($this->deck as $p) {
            $p->setStartedAt(100); // both were shown
        }
        $room = $this->room('poll');
        $room->setActivePollId(1);

        $summary = $this->state()->publicSummary($room, null);

        $this->assertSame([2], array_map(static fn (array $i): int => $i['poll']['id'], $summary['items']));
    }

    public function testQuizEndedOnASlideStillReleasesTheOverview(): void {
        // "Reveal at the end", ended while the last slide was on the screen.
        $q = $this->stored(2, 'choice', '[{"id":"AA","label":"Yes"},{"id":"BB","label":"No"}]');
        $q->setStartedAt(100);
        $slide = $this->stored(3, 'slide', '{"text":"Thanks"}');
        $slide->setStartedAt(200);
        $slide->setStatus('ended');
        $this->deck = [$q, $slide];
        $room = $this->room('quiz');
        $room->setRevealAtEnd(true);
        $room->setPractice(true); // no leaderboard: the overview alone
        $room->setActivePollId(3);

        $summary = $this->state()->publicSummary($room, null);

        $this->assertTrue($summary['available']);
        $this->assertSame([2], array_map(static fn (array $i): int => $i['poll']['id'], $summary['items']));
        $this->assertTrue($summary['items'][0]['revealed']);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function add(string $mode, array $data): Poll {
        $this->deck()->addPoll($this->room($mode), $data);
        $this->assertNotEmpty($this->inserted);
        return $this->inserted[count($this->inserted) - 1];
    }

    private function deck(?PollMapper $polls = null): DeckService {
        if ($polls === null) {
            $polls = $this->createMock(PollMapper::class);
            $polls->method('insert')->willReturnCallback(function (Poll $p): Poll {
                $this->inserted[] = $p;
                return $p;
            });
            $polls->method('update')->willReturnArgument(0);
            $polls->method('find')->willReturnCallback(fn (): Poll => $this->existing);
        }
        $codes = $this->createMock(CodeGenerator::class);
        $n = 0;
        $codes->method('optionId')->willReturnCallback(static function () use (&$n): string {
            return 'OPT' . (++$n);
        });
        return $this->withDeps(DeckService::class, [
            'pollMapper' => $polls,
            'voteMapper' => $this->createMock(VoteMapper::class),
            'codeGenerator' => $codes,
            'timeFactory' => $this->clock(),
            'l10n' => $this->l10n(),
            'limits' => new Limits($this->createMock(IAppConfig::class)),
        ]);
    }

    private function state(): StateService {
        $deck = $this->createMock(DeckService::class);
        $deck->method('deck')->willReturnCallback(fn (): array => $this->deck);
        $polls = $this->createMock(PollMapper::class);
        $polls->method('findByRoom')->willReturnCallback(fn (): array => $this->deck);
        $votes = $this->createMock(VoteMapper::class);
        $votes->method('findByPoll')->willReturnCallback(fn (int $id): array => $this->votes[$id] ?? []);
        $votes->method('countByPoll')->willReturnCallback(fn (int $id): int => count($this->votes[$id] ?? []));
        $config = $this->createMock(IConfig::class);
        $config->method('getSystemValueString')->willReturn('secret');
        $l10n = $this->l10n();
        $l10n->method('getLocaleCode')->willReturn('en');
        return $this->withDeps(StateService::class, [
            'deckService' => $deck,
            'pollMapper' => $polls,
            'voteMapper' => $votes,
            'tallyService' => new TallyService(),
            'timeFactory' => $this->clock(),
            'l10n' => $l10n,
            'config' => $config,
        ]);
    }

    private function stored(int $id, string $type, string $options): Poll {
        $poll = new Poll();
        $poll->setId($id);
        $poll->setRoomId(1);
        $poll->setType($type);
        $poll->setQuestion('Q' . $id);
        $poll->setOptions($options);
        $poll->setStatus('active');
        return $poll;
    }

    private function vote(int $pollId, string $value): Vote {
        $vote = new Vote();
        $vote->setPollId($pollId);
        $vote->setVoterToken('t' . $pollId . $value);
        $vote->setPayload(json_encode(['value' => $value]));
        return $vote;
    }

    private function room(string $mode): Room {
        $room = new Room();
        $room->setId(1);
        $room->setCode('ABCDEF');
        $room->setOwnerUid('alice');
        $room->setMode($mode);
        return $room;
    }

    private function clock(): ITimeFactory {
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(5000);
        return $time;
    }

    private function l10n(): IL10N&\PHPUnit\Framework\MockObject\MockObject {
        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnArgument(0);
        return $l10n;
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function withDeps(string $class, array $deps): object {
        $service = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        foreach ($deps as $name => $value) {
            (new ReflectionProperty($class, $name))->setValue($service, $value);
        }
        return $service;
    }
}
