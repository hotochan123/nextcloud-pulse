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
use OCA\Pulse\Service\ModerationService;
use OCA\Pulse\Service\PaceService;
use OCA\Pulse\Service\PollNotFoundException;
use OCA\Pulse\Service\QaLimitException;
use OCA\Pulse\Service\QaService;
use OCA\Pulse\Service\QaStamp;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Audience questions (QaService) over in-memory mappers: the release gate,
 * one vote per phone, the projector, the caps, what the audience may see,
 * the AI check and the CSV rows.
 */
#[CoversClass(QaService::class)]
class QaServiceTest extends TestCase {
    private const ANNA = 'AnnaAnnaAnnaAnnaAnnaAnnaAnnaAnna';
    private const BEN = 'BennBennBennBennBennBennBennBenn';
    private const CARL = 'CarlCarlCarlCarlCarlCarlCarlCarl';

    private int $now = 1000;
    private int $nextId = 1;
    /** @var array<int, Poll> */
    private array $polls = [];
    /** @var array<int, Vote> */
    private array $votes = [];
    private bool $aiHelp = false;
    /** @var list<Task> */
    private array $scheduled = [];
    private ?\Throwable $scheduleFails = null;
    private int $stampChanges = 0;
    private QaService $service;

    protected function setUp(): void {
        $polls = $this->createMock(PollMapper::class);
        $polls->method('insert')->willReturnCallback(function (Poll $p): Poll {
            $p->setId($this->nextId++);
            $this->polls[$p->getId()] = clone $p;
            return $p;
        });
        $polls->method('update')->willReturnCallback(function (Poll $p): Poll {
            $this->polls[$p->getId()] = clone $p;
            return $p;
        });
        $polls->method('findQa')->willReturnCallback(function (int $id): Poll {
            if (!isset($this->polls[$id]) || $this->polls[$id]->getType() !== PollMapper::QA_TYPE) {
                throw new DoesNotExistException('none');
            }
            return clone $this->polls[$id];
        });
        $polls->method('findQaByRoom')->willReturnCallback(fn (int $roomId): array => array_values(array_map(
            static fn (Poll $p): Poll => clone $p,
            array_filter($this->polls, static fn (Poll $p): bool => $p->getRoomId() === $roomId && $p->getType() === PollMapper::QA_TYPE),
        )));
        $polls->method('setStatus')->willReturnCallback(function (int $id, string $status): void {
            $this->polls[$id]->setStatus($status);
        });

        $votes = $this->createMock(VoteMapper::class);
        $votes->method('insert')->willReturnCallback(function (Vote $v): Vote {
            foreach ($this->votes as $o) {
                if ($o->getPollId() === $v->getPollId() && $o->getVoterToken() === $v->getVoterToken()) {
                    $this->fail('unique index (poll_id, voter_token) violated');
                }
            }
            $v->setId($this->nextId++);
            $this->votes[$v->getId()] = $v;
            return $v;
        });
        $votes->method('delete')->willReturnCallback(function (Vote $v): Vote {
            unset($this->votes[$v->getId()]);
            return $v;
        });
        $votes->method('findByPollAndToken')->willReturnCallback(function (int $pollId, string $token): Vote {
            foreach ($this->votes as $v) {
                if ($v->getPollId() === $pollId && $v->getVoterToken() === $token) {
                    return $v;
                }
            }
            throw new DoesNotExistException('none');
        });
        $votes->method('findByPolls')->willReturnCallback(fn (array $ids, ?string $token = null): array => array_values(array_filter(
            $this->votes,
            static fn (Vote $v): bool => in_array($v->getPollId(), $ids, true) && ($token === null || $v->getVoterToken() === $token),
        )));
        $votes->method('countByPolls')->willReturnCallback(function (array $ids): array {
            $out = [];
            foreach ($this->votes as $v) {
                if (in_array($v->getPollId(), $ids, true)) {
                    $out[$v->getPollId()] = ($out[$v->getPollId()] ?? 0) + 1;
                }
            }
            return $out;
        });

        $pace = $this->createMock(PaceService::class);
        $pace->method('locked')->willReturnCallback(fn (Room $r, callable $fn): mixed => $fn($r));

        $stamp = $this->createMock(QaStamp::class);
        $stamp->method('stamp')->willReturnCallback(fn (): string => 'g' . $this->stampChanges);
        $stamp->method('changed')->willReturnCallback(function (): void {
            $this->stampChanges++;
        });

        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturnCallback(fn (): int => $this->now);

        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnCallback(fn (string $s, array $p = []): string => $p === [] ? $s : vsprintf($s, $p));

        $tasks = $this->createMock(IManager::class);
        $tasks->method('scheduleTask')->willReturnCallback(function (Task $t): void {
            if ($this->scheduleFails !== null) {
                throw $this->scheduleFails;
            }
            $t->setId(500 + count($this->scheduled));
            $this->scheduled[] = $t;
        });

        $moderation = $this->createMock(ModerationService::class);
        $moderation->method('aiHelp')->willReturnCallback(fn (): bool => $this->aiHelp);
        $moderation->method('aiAvailable')->willReturn(true);

        $this->service = new QaService($polls, $votes, $pace, $stamp, $time, $l10n, $tasks, $this->createMock(LoggerInterface::class), $moderation);
    }

    // ── Release gate (AK1, AK2) ─────────────────────────────────────────────

    public function testNewQuestionWaitsForReleaseAndOnlyItsAuthorSeesIt(): void {
        $this->service->ask($this->room(), self::ANNA, '  Why is the sky blue? ', '');
        $this->service->ask($this->room(), self::ANNA, 'And named?', 'Anna');

        $anna = $this->service->publicList($this->room(), self::ANNA)['items'];
        $this->assertCount(2, $anna);
        $this->assertSame(['new', 'new'], array_column($anna, 'state'));
        $this->assertSame([true, true], array_column($anna, 'mine'));
        $this->assertContains('Why is the sky blue?', array_column($anna, 'text'));
        $this->assertContains('Anna', array_column($anna, 'name'));

        $this->assertSame([], $this->service->publicList($this->room(), self::BEN)['items'], 'another phone sees nothing before the release');
        $this->assertSame([], $this->service->publicList($this->room(), null)['items']);
        $this->assertNull($this->service->screenItem($this->room()));
        $this->assertCount(2, $this->service->deskList($this->room())['items'], 'the desk sees both');
    }

    public function testReleaseHideAndShow(): void {
        $id = $this->ask(self::ANNA, 'Released?');
        $this->service->act($this->room(), $id, 'release');
        $this->assertSame([$id], array_column($this->service->publicList($this->room(), self::BEN)['items'], 'id'));

        $this->service->act($this->room(), $id, 'hide');
        $this->assertSame([], $this->service->publicList($this->room(), self::BEN)['items']);
        $own = $this->service->publicList($this->room(), self::ANNA)['items'];
        $this->assertSame('hidden', $own[0]['state'], 'the author still sees their own, as not shown');

        $this->service->act($this->room(), $id, 'show');
        $this->assertSame('live', $this->service->publicList($this->room(), self::BEN)['items'][0]['state']);
    }

    public function testHidingAQuestionOnTheProjectorTakesItOff(): void {
        $id = $this->released(self::ANNA, 'On screen');
        $this->service->act($this->room(), $id, 'screen');
        $this->assertSame($id, $this->service->screenItem($this->room())['id'] ?? null);
        $this->service->act($this->room(), $id, 'hide');
        $this->assertNull($this->service->screenItem($this->room()));
    }

    // ── Votes and order (AK3) ───────────────────────────────────────────────

    public function testOneVotePerPhoneTakeBackAndOrder(): void {
        $a = $this->released(self::ANNA, 'First');
        $b = $this->released(self::BEN, 'Second');

        $this->service->vote($this->room(), self::CARL, $b, true);
        $this->service->vote($this->room(), self::CARL, $b, true); // second tap with up=1: still one
        $this->service->vote($this->room(), self::ANNA, $b, true);

        $list = $this->service->publicList($this->room(), self::CARL)['items'];
        $this->assertSame([$b, $a], array_column($list, 'id'), 'sorted by votes');
        $this->assertSame([2, 0], array_column($list, 'votes'));
        $this->assertSame([true, false], array_column($list, 'voted'));

        $this->service->vote($this->room(), self::CARL, $b, false);
        $this->service->vote($this->room(), self::ANNA, $b, false);
        $list = $this->service->publicList($this->room(), self::CARL)['items'];
        $this->assertSame([$a, $b], array_column($list, 'id'), 'equal votes: older first');
        $this->assertSame([0, 0], array_column($list, 'votes'));
    }

    public function testNoVoteForOwnQuestion(): void {
        $a = $this->released(self::ANNA, 'Mine');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('You cannot vote for your own question.');
        $this->service->vote($this->room(), self::ANNA, $a, true);
    }

    public function testNoVoteForAQuestionThatIsNotReleased(): void {
        $a = $this->ask(self::ANNA, 'Waiting');
        $this->expectException(PollNotFoundException::class);
        $this->service->vote($this->room(), self::BEN, $a, true);
    }

    public function testNoVoteForAnAnsweredQuestion(): void {
        $a = $this->released(self::ANNA, 'Done');
        $this->service->act($this->room(), $a, 'answer');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('This question has been answered.');
        $this->service->vote($this->room(), self::BEN, $a, true);
    }

    public function testQuestionOfAnotherRoomIsNotFound(): void {
        $a = $this->released(self::ANNA, 'Elsewhere');
        $other = $this->room();
        $other->setId(6);
        foreach ([fn () => $this->service->vote($other, self::BEN, $a, true), fn () => $this->service->act($other, $a, 'hide')] as $call) {
            try {
                $call();
                $this->fail('expected PollNotFoundException');
            } catch (PollNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAnsweredQuestionsComeLast(): void {
        $a = $this->released(self::ANNA, 'A');
        $b = $this->released(self::BEN, 'B');
        $this->service->vote($this->room(), self::CARL, $a, true);
        $this->service->act($this->room(), $a, 'answer');
        $list = $this->service->publicList($this->room(), self::CARL)['items'];
        $this->assertSame([$b, $a], array_column($list, 'id'));
        $this->assertSame(['live', 'answered'], array_column($list, 'state'));
    }

    // ── Projector (AK4) ─────────────────────────────────────────────────────

    public function testOnlyOneQuestionOnTheProjector(): void {
        $a = $this->released(self::ANNA, 'A', 'Anna');
        $b = $this->released(self::BEN, 'B');
        $this->service->act($this->room(), $a, 'screen');
        $this->assertSame(['id' => $a, 'text' => 'A', 'name' => 'Anna', 'votes' => 0], $this->service->screenItem($this->room()));

        $this->service->act($this->room(), $b, 'screen');
        $this->assertSame($b, $this->service->screenItem($this->room())['id']);
        $this->assertSame('live', $this->polls[$a]->getStatus(), 'the former one goes back to released');

        $this->service->vote($this->room(), self::CARL, $b, true);
        $this->assertSame(1, $this->service->screenItem($this->room())['votes']);

        $this->service->act($this->room(), $b, 'unscreen');
        $this->assertNull($this->service->screenItem($this->room()));
        $this->service->act($this->room(), $a, 'screen');
        $this->service->act($this->room(), $a, 'answer');
        $this->assertNull($this->service->screenItem($this->room()), 'answered takes it off the projector');
    }

    public function testEveryWriteChangesTheVersion(): void {
        $v0 = $this->service->version($this->room());
        $a = $this->ask(self::ANNA, 'A');
        $v1 = $this->service->version($this->room());
        $this->service->act($this->room(), $a, 'release');
        $v2 = $this->service->version($this->room());
        $this->service->vote($this->room(), self::BEN, $a, true);
        $v3 = $this->service->version($this->room());
        $this->assertCount(4, array_unique([$v0, $v1, $v2, $v3]));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function badTransitions(): array {
        return [
            'release a released one' => ['live', 'release'],
            'screen a new one' => ['new', 'screen'],
            'answer a new one' => ['new', 'answer'],
            'show a released one' => ['live', 'show'],
            'reopen a released one' => ['live', 'reopen'],
            'unscreen a released one' => ['live', 'unscreen'],
            'hide a hidden one' => ['hidden', 'hide'],
            'unknown action' => ['new', 'delete'],
        ];
    }

    #[DataProvider('badTransitions')]
    public function testActionThatDoesNotFitIsRefused(string $state, string $action): void {
        $a = $this->ask(self::ANNA, 'A');
        $this->polls[$a]->setStatus($state);
        $this->expectException(\InvalidArgumentException::class);
        $this->service->act($this->room(), $a, $action);
    }

    // ── Caps and input (AK5) ────────────────────────────────────────────────

    public function testTenQuestionsPerPhone(): void {
        for ($i = 1; $i <= QaService::PER_PHONE; $i++) {
            $this->ask(self::ANNA, "Q$i");
        }
        $this->assertSame(0, $this->service->publicList($this->room(), self::ANNA)['mineLeft']);
        try {
            $this->ask(self::ANNA, 'one more');
            $this->fail('expected QaLimitException');
        } catch (QaLimitException $e) {
            $this->assertSame('You have sent the maximum number of questions.', $e->getMessage());
        }
        $this->ask(self::BEN, 'another phone still may');
        $this->assertSame(QaService::PER_PHONE + 1, count($this->polls));
    }

    public function testRoomCap(): void {
        $this->fill(QaService::PER_ROOM, 'new');
        $this->expectException(QaLimitException::class);
        $this->ask(self::ANNA, 'too many');
    }

    public function testHiddenQuestionsMakeRoomAgain(): void {
        // A script behind one address used to fill the cap for good: the desk
        // could hide the flood, but every hidden one still counted (security
        // audit 2026-12, L6).
        $this->fill(QaService::PER_ROOM, 'hidden');

        $this->ask(self::ANNA, 'a real question');

        $this->assertSame(QaService::PER_ROOM + 1, count($this->polls));
    }

    public function testTheRowsOfARoomStayBounded(): void {
        $this->fill(QaService::ROWS_MAX, 'hidden');
        $this->expectException(QaLimitException::class);
        $this->ask(self::ANNA, 'one row too many');
    }

    private function fill(int $n, string $status): void {
        for ($i = 0; $i < $n; $i++) {
            $p = new Poll();
            $p->setId($this->nextId++);
            $p->setRoomId(5);
            $p->setType(PollMapper::QA_TYPE);
            $p->setStatus($status);
            $this->polls[$p->getId()] = $p;
        }
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function badInput(): array {
        return [
            'empty' => ['', ''],
            'only blanks and invisible ones' => [" \u{200B}\t\n ", ''],
            'one character too long' => [str_repeat('a', QaService::MAX_TEXT + 1), ''],
            'name too long' => ['ok?', str_repeat('n', QaService::MAX_NAME + 1)],
            'megabyte body' => [str_repeat('x', 1_000_000), ''],
        ];
    }

    #[DataProvider('badInput')]
    public function testBadInputIsRefused(string $text, string $name): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->service->ask($this->room(), self::ANNA, $text, $name);
    }

    public function testTextAtTheLimitAndCleanedUp(): void {
        $text = str_repeat('é', QaService::MAX_TEXT);
        $id = $this->ask(self::ANNA, $text);
        $this->assertSame($text, $this->polls[$id]->getQuestion());
        $id = $this->ask(self::ANNA, "Line\none\u{0007}  two", "  Bob\u{200B} ");
        $this->assertSame('Line one two', $this->polls[$id]->getQuestion());
        $this->assertSame('Bob', json_decode($this->polls[$id]->getOptions(), true)['name']);
    }

    public function testSelfPacedRoomHasNoQuestions(): void {
        $room = $this->room();
        $room->setMode('quiz');
        $room->setPace(PaceService::PACE_SELF);
        $this->assertFalse(QaService::available($room));
        $this->assertSame(['available' => false, 'items' => [], 'mineLeft' => 0], $this->service->publicList($room, self::ANNA));
        $this->expectException(\InvalidArgumentException::class);
        $this->service->ask($room, self::ANNA, 'Q?', '');
    }

    // ── What the audience sees (AK6) ────────────────────────────────────────

    public function testPublicListHoldsNoTokenNoAiStateNoForeignHiddenOrNew(): void {
        $this->aiHelp = true;
        $hidden = $this->released(self::BEN, 'hidden secret');
        $this->service->act($this->room(), $hidden, 'hide');
        $this->ask(self::BEN, 'waiting secret');
        $this->released(self::BEN, 'visible one');

        $json = (string)json_encode($this->service->publicList($this->room(), self::ANNA));
        $this->assertStringNotContainsString(self::BEN, $json);
        $this->assertStringNotContainsString(self::ANNA, $json);
        $this->assertStringNotContainsString('secret', $json);
        $this->assertStringNotContainsString('pending', $json);
        $this->assertStringNotContainsString('"ai"', $json);
        $this->assertStringContainsString('visible one', $json);

        $screen = (string)json_encode($this->service->screenItem($this->room()));
        $this->assertStringNotContainsString(self::BEN, $screen);
    }

    // ── AI check (AK8) ──────────────────────────────────────────────────────

    public function testNoCheckWhileAiHelpIsOff(): void {
        $id = $this->ask(self::ANNA, 'badword');
        $this->assertSame([], $this->scheduled);
        $this->assertSame('', $this->service->deskList($this->room())['items'][0]['ai']);
        $this->assertSame($id, $this->service->deskList($this->room())['items'][0]['id']);
    }

    public function testFlaggedQuestionIsHeldOthersPass(): void {
        $this->aiHelp = true;
        $bad = $this->ask(self::ANNA, 'badword');
        $good = $this->ask(self::BEN, 'fine');
        $this->assertCount(2, $this->scheduled);
        $this->assertSame('pulse-qa:' . $bad, $this->scheduled[0]->getCustomId());
        $this->assertStringContainsString('"badword"', $this->scheduled[0]->getInput()['input']);
        $this->assertStringNotContainsString(self::ANNA, $this->scheduled[0]->getInput()['input']);
        $this->assertSame('pending', $this->deskItem($bad)['ai']);

        $this->finish($this->scheduled[0], '{"flagged": [1]}');
        $this->finish($this->scheduled[1], '{"flagged": []}');
        $this->assertSame('held', $this->deskItem($bad)['ai']);
        $this->assertSame('ok', $this->deskItem($good)['ai']);
        $this->assertSame('new', $this->deskItem($bad)['state'], 'release stays the moderator\'s call');
        $this->assertFalse($this->service->deskList($this->room())['aiUnavailable']);
    }

    public function testFailingCheckLetsItPassAndTheDeskSaysSo(): void {
        $this->aiHelp = true;
        $id = $this->ask(self::ANNA, 'anything');
        $task = $this->scheduled[0];
        $task->setStatus(Task::STATUS_FAILED);
        $this->service->onTaskResult($task, false);
        $this->assertSame('ok', $this->deskItem($id)['ai']);
        $this->assertTrue($this->service->deskList($this->room())['aiUnavailable']);

        $this->scheduleFails = new \RuntimeException('no worker');
        $id2 = $this->ask(self::BEN, 'unscheduled');
        $this->assertSame('ok', $this->deskItem($id2)['ai']);
    }

    public function testTaskOfAnotherAppOrStaleTaskIsIgnored(): void {
        $this->aiHelp = true;
        $id = $this->ask(self::ANNA, 'x');
        $foreign = new Task('core:text2text', ['input' => ''], 'otherapp', 'owner', 'pulse-qa:' . $id);
        $this->service->onTaskResult($foreign, true);
        $stale = new Task('core:text2text', ['input' => ''], 'pulse', 'owner', 'pulse-qa:' . $id);
        $stale->setId(999);
        $this->service->onTaskResult($stale, true);
        $this->assertSame('pending', $this->deskItem($id)['ai']);
    }

    // ── CSV (AK9) ───────────────────────────────────────────────────────────

    public function testCsvRowsWithVotesStateAndFormulaGuard(): void {
        $a = $this->released(self::ANNA, '=1+1', '=HYPERLINK("x")');
        $this->ask(self::BEN, 'still new');
        $this->service->vote($this->room(), self::CARL, $a, true);
        $this->assertSame([
            ['Q1', "'=1+1", 'Audience question', "'=HYPERLINK(\"x\")", 1, 'Released'],
            ['Q2', 'still new', 'Audience question', '', 0, 'New'],
        ], $this->service->csvRows($this->room()));
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    private function room(): Room {
        $room = new Room();
        $room->setId(5);
        $room->setCode('ABCDEF');
        $room->setOwnerUid('owner');
        $room->setMode('poll');
        $room->setPace('live');
        return $room;
    }

    private function ask(string $token, string $text, string $name = ''): int {
        $before = array_keys($this->polls);
        $this->service->ask($this->room(), $token, $text, $name);
        $new = array_values(array_diff(array_keys($this->polls), $before));
        $this->assertCount(1, $new);
        return $new[0];
    }

    private function released(string $token, string $text, string $name = ''): int {
        $id = $this->ask($token, $text, $name);
        $this->service->act($this->room(), $id, 'release');
        return $id;
    }

    private function deskItem(int $id): array {
        foreach ($this->service->deskList($this->room())['items'] as $item) {
            if ($item['id'] === $id) {
                return $item;
            }
        }
        $this->fail("no desk item $id");
    }

    private function finish(Task $task, string $output): void {
        $task->setOutput(['output' => $output]);
        $this->service->onTaskResult($task, true);
    }
}
