<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Db\Poll;
use OCA\Pulse\Db\Progress;
use OCA\Pulse\Service\PaceStateService;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Slides at their own pace: the frozen order holds them as negative IDs
 * ([11,-14,12,13,-15]), the phone shows an open slide as a card, and every
 * count stays with the questions — "Question k of n", finished, the
 * projector's race, the progress view, the CSV and the review. Time on a
 * slide counts nowhere: the race clock (leaderboard tie-break, CSV time)
 * comes from the answers only.
 */
#[CoversClass(PaceStateService::class)]
class SelfSlideTest extends PaceStateTestCase {

    /** Index of each entry in the frozen order. */
    private const SEQ = [11 => 0, 14 => 1, 12 => 2, 13 => 3, 15 => 4];

    protected function setUp(): void {
        parent::setUp();
        $this->polls[14] = $this->slide(14, 'Pause', 'Kaffee um 10:30', 'pic.png');
        $this->polls[15] = $this->slide(15, 'Danke', '', '');
        $this->room->setDeckOrder('[11,-14,12,13,-15]');
    }

    public function testThePhoneShowsAnOpenSlideWithoutClockAndCountsTheNextQuestion(): void {
        $this->at(11, 'tok-anna', self::NOW - 60, self::NOW - 50);
        $this->vote(11, 'tok-anna', 'AA', 900, true, self::NOW - 55);
        // On the slide for 50 s — longer than its stored limit of 20 s.
        $this->at(14, 'tok-anna', self::NOW - 50);

        $s = $this->phone();
        $this->assertSame('slide', $s['poll']['type']);
        $this->assertSame('Pause', $s['poll']['question']);
        $this->assertSame(['text' => 'Kaffee um 10:30'], $s['poll']['slide']);
        $this->assertSame('pic.png', $s['poll']['image']);
        $this->assertSame(0, $s['poll']['timeLimit']);
        $this->assertFalse($s['hasVoted']);
        $this->assertSame(2, $s['progress']['k']);
        $this->assertSame(3, $s['progress']['n']);
        $this->assertSame(3, $s['window']['total']);
        $this->assertFalse($s['progress']['timeUp']);
        $this->assertFalse($s['progress']['finished']);
        $this->assertFalse($s['progress']['last']);
        $this->assertSame(14, $s['progress']['after']);
    }

    public function testATrailingSlideComesAfterTheLastQuestionAndThePersonIsFinished(): void {
        $this->through('tok-anna');
        $this->at(15, 'tok-anna', self::NOW - 1);

        $s = $this->phone();
        $this->assertSame('slide', $s['poll']['type']);
        $this->assertTrue($s['progress']['finished']);
        $this->assertTrue($s['progress']['last']);
        $this->assertSame(3, $s['progress']['k']);
    }

    public function testTheLastQuestionIsNotTheLastEntryWhenASlideFollows(): void {
        foreach ([11, 14, 12] as $id) {
            $this->at($id, 'tok-anna', self::NOW - 90, self::NOW - 40);
        }
        $this->at(13, 'tok-anna', self::NOW - 40);

        $s = $this->phone();
        $this->assertSame(3, $s['progress']['k']);
        $this->assertFalse($s['progress']['last']);
        $this->assertFalse($s['progress']['finished']);
    }

    public function testTheRaceCountsQuestionsOnlyAndASlideUnderTheQuestionAfterIt(): void {
        $this->at(11, 'tok-anna', self::NOW - 60, self::NOW - 50);
        $this->at(14, 'tok-anna', self::NOW - 50);              // on the slide before question 2
        $this->through('tok-ben');
        $this->at(15, 'tok-ben', self::NOW - 1);                 // on the trailing slide: finished
        $this->at(11, 'tok-cem', self::NOW - 60, self::NOW - 40);
        $this->at(14, 'tok-cem', self::NOW - 40, self::NOW - 30);
        $this->at(12, 'tok-cem', self::NOW - 30);                // on question 2

        $race = $this->beamer()['race'];
        $this->assertSame(3, $race['n']);
        $this->assertSame([0, 2, 0], $race['onQuestion']);
        $this->assertSame(1, $race['finished']);
        $this->assertSame(3, $race['started']);
    }

    public function testProgressLeavesSlidesOutOfQuestionsAndSkips(): void {
        $this->at(11, 'tok-anna', self::NOW - 60, self::NOW - 50);
        $this->vote(11, 'tok-anna', 'AA', 900, true, self::NOW - 55);
        $this->at(14, 'tok-anna', self::NOW - 50, self::NOW - 10); // slide left without a vote
        $this->at(12, 'tok-anna', self::NOW - 10);

        $p = $this->service->progress($this->room);
        $this->assertSame(3, $p['n']);
        $this->assertSame([11, 12, 13], array_column($p['questions'], 'pollId'));
        $anna = $this->playerOf($p, 'Anna');
        $this->assertSame(0, $anna['skipped']);
        $this->assertSame(2, $anna['k']);
        $this->assertFalse($anna['finished']);
    }

    public function testTimeOnASlideCountsNowhere(): void {
        // Same answers, same answer times; Anna lingered 100 s on the slide, Ben 0 s.
        foreach (['tok-anna' => 100, 'tok-ben' => 0] as $token => $linger) {
            $t = self::NOW - 400;
            $this->at(11, $token, $t, $t + 5);
            $this->vote(11, $token, 'AA', 900, true, $t + 5, elapsed: 5);
            $this->at(14, $token, $t + 5, $t + 5 + $linger);
            $t += 5 + $linger;
            $this->at(12, $token, $t, $t + 7);
            $this->vote(12, $token, ['JU01', 'SA02', 'NE03'], 800, true, $t + 7, elapsed: 7);
            $this->at(13, $token, $t + 7, $t + 10);
            $this->vote(13, $token, 'Jupiter', 700, true, $t + 10, elapsed: 3);
        }
        $this->close();

        $csv = $this->csvPlayers();
        $this->assertSame($csv['Anna'][9], $csv['Ben'][9], 'Time (s)');
        $this->assertSame('15', $csv['Anna'][9]);
        $this->assertSame($csv['Anna'][0], $csv['Ben'][0], 'equal rank');
        $this->assertSame('3 / 3', $csv['Anna'][5]);
        $this->assertSame('yes', $csv['Anna'][6]);
    }

    public function testTheReviewHasNoSlide(): void {
        $this->through('tok-anna');
        $this->at(15, 'tok-anna', self::NOW - 1, self::NOW);
        $this->release();

        $items = $this->service->publicSummary($this->room, 'tok-anna')['items'];
        $this->assertSame([11, 12, 13], array_map(static fn (array $i): int => $i['poll']['id'], $items));
    }

    public function testASlideImageOnlyForWhoReachedIt(): void {
        $this->at(11, 'tok-anna', self::NOW - 60, self::NOW - 50);
        $this->at(14, 'tok-anna', self::NOW - 50);
        $this->assertTrue($this->service->imageVisible($this->room, $this->polls[14], 'tok-anna'));
        $this->assertFalse($this->service->imageVisible($this->room, $this->polls[14], 'tok-ben'));
    }

    // ── Helpers ────────────────────────────────────────────────────────────

    private function slide(int $id, string $heading, string $text, string $image): Poll {
        $poll = new Poll();
        $poll->setId($id);
        $poll->setRoomId(5);
        $poll->setType('slide');
        $poll->setQuestion($heading);
        $poll->setOptions(json_encode(['text' => $text]));
        $poll->setStatus('active');
        $poll->setTimeLimit(20);
        if ($image !== '') {
            $poll->setImage($image);
        }
        return $poll;
    }

    /** Progress row with seq = index in the frozen order, slides included. */
    private function at(int $pollId, string $token, int $startedAt, int $leftAt = 0): Progress {
        $row = new Progress();
        $row->setRoomId(5);
        $row->setPollId($pollId);
        $row->setVoterToken($token);
        $row->setSeq(self::SEQ[$pollId]);
        $row->setStartedAt($startedAt);
        $row->setLeftAt($leftAt);
        $this->rows[] = $row;
        return $row;
    }

    /** Through all questions (and the slide between), the last one answered. */
    private function through(string $token): void {
        foreach ([11, 14, 12, 13] as $id) {
            $this->at($id, $token, self::NOW - 100, self::NOW - 2);
        }
        $this->vote(13, $token, 'Jupiter', 700, true, self::NOW - 50);
    }

    private function playerOf(array $progress, string $name): array {
        foreach ($progress['players'] as $p) {
            if ($p['nickname'] === $name) {
                return $p;
            }
        }
        $this->fail('no player ' . $name);
    }

    /** @return array<string, list<string>> name -> CSV players line */
    private function csvPlayers(): array {
        $raw = substr($this->service->exportCsv($this->room, 'players'), 3);
        $out = [];
        foreach (array_slice(preg_split('/\r?\n/', trim($raw)), 1) as $line) {
            $cells = str_getcsv($line, ';', '"', '');
            $out[$cells[1]] = $cells;
        }
        return $out;
    }
}
