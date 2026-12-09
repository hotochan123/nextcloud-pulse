<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Db\Poll;
use OCA\Pulse\Db\PollMapper;
use OCA\Pulse\Db\Room;
use OCA\Pulse\Db\VoteMapper;
use OCA\Pulse\Service\RoomService;
use OCA\Pulse\Service\StateService;
use OCA\Pulse\Service\VoteService;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The public version fingerprint (StateService::stateVersion).
 *
 * It goes to every phone and to the projector. In raw form it contained
 * crc32(answerKey) and the vote stamp (CRC over all payloads including
 * correct/points) — with known option IDs both could be brute-forced, so the
 * solution was exposed. Now it is a keyed hash: 24 hex characters, only
 * comparable for equality. It must still change exactly when something
 * changes — otherwise the 204 cache swallows new votes.
 */
#[CoversClass(StateService::class)]
class StateVersionTest extends TestCase {

    private const ANSWER_KEY = '{"order":["AA01","BB02","CC03"]}';

    private StateService $service;
    private Poll $poll;
    private string $stamp = '1234567890';
    private int $present = 3;
    private int $players = 2;
    private bool $practice = false;
    private string $title = 'Raum';
    private string $secret = 'geheim-der-instanz';

    protected function setUp(): void {
        $this->poll = new Poll();
        $this->poll->setId(7);
        $this->poll->setRoomId(1);
        $this->poll->setType('rank');
        $this->poll->setStatus('active');
        $this->poll->setStartedAt(900);
        $this->poll->setAnswerKey(self::ANSWER_KEY);

        $polls = $this->createMock(PollMapper::class);
        $polls->method('find')->willReturnCallback(fn (): Poll => $this->poll);

        $votes = $this->createMock(VoteMapper::class);
        $votes->method('changeStamp')->willReturnCallback(fn (): string => $this->stamp);

        $roomService = $this->createMock(RoomService::class);
        $roomService->method('presentCount')->willReturnCallback(fn (): int => $this->present);

        $voteService = $this->createMock(VoteService::class);
        $voteService->method('playerCount')->willReturnCallback(fn (): int => $this->players);

        $config = $this->createMock(IConfig::class);
        $config->method('getSystemValueString')->willReturnCallback(
            fn (string $key, string $default = ''): string => $key === 'secret' ? $this->secret : $default,
        );

        $this->service = (new \ReflectionClass(StateService::class))->newInstanceWithoutConstructor();
        foreach ([
            'pollMapper' => $polls,
            'voteMapper' => $votes,
            'roomService' => $roomService,
            'voteService' => $voteService,
            'config' => $config,
        ] as $name => $value) {
            (new ReflectionProperty(StateService::class, $name))->setValue($this->service, $value);
        }
    }

    public function testVersionIs24HexCharacters(): void {
        $this->assertMatchesRegularExpression('/^[0-9a-f]{24}$/', $this->version());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{24}$/', $this->version(active: 0), 'also in the lobby');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{24}$/', $this->version(presence: true), 'also with presence');
    }

    public function testSameStateGivesSameVersion(): void {
        $this->assertSame($this->version(), $this->version());
        $this->assertSame($this->version(active: 0), $this->version(active: 0));
    }

    public function testChangedVoteChangesTheVersion(): void {
        // Upsert: same count, different payload -> different stamp.
        $before = $this->version();
        $this->stamp = '987654321';

        $this->assertNotSame($before, $this->version());
    }

    public function testStatusStartTimeAndSolutionChangeTheVersion(): void {
        $base = $this->version();

        $this->poll->setStatus('locked');
        $locked = $this->version();
        $this->assertNotSame($base, $locked, 'reveal');

        $this->poll->setStartedAt(950);
        $restarted = $this->version();
        $this->assertNotSame($locked, $restarted, 'timer restarted');

        $this->poll->setAnswerKey('{"accepted":["ja"],"rejected":[]}');
        $this->assertNotSame($restarted, $this->version(), 'free text graded (answerKey)');
    }

    public function testPresenceOnlyWithTheSwitch(): void {
        $without = $this->version();
        $with = $this->version(presence: true);
        $this->present = 4;

        $this->assertSame($without, $this->version(), 'voters do not poll again because of heartbeats');
        $this->assertNotSame($with, $this->version(presence: true), 'spectator view sees new joins');
    }

    public function testLobbyCountsThosePresent(): void {
        $before = $this->version(active: 0);
        $this->present = 9;

        $this->assertNotSame($before, $this->version(active: 0));
    }

    public function testContainsNoRawFingerprint(): void {
        $version = $this->version();
        $raw = '7:active:900:' . $this->stamp . ':' . crc32(self::ANSWER_KEY);

        $this->assertStringNotContainsString((string)crc32(self::ANSWER_KEY), $version, 'no CRC over the answerKey');
        $this->assertStringNotContainsString($this->stamp, $version, 'no vote stamp');
        $this->assertStringNotContainsString(':', $version);
        $this->assertNotSame(substr(hash('sha256', $raw), 0, 24), $version, 'no unkeyed hash');
        $this->assertNotSame(substr(hash_hmac('sha256', $raw, 'pulse-state:'), 0, 24), $version,
            'not recomputable without the instance secret');
    }

    public function testVersionDependsOnTheInstanceSecret(): void {
        // Whoever does not know the key cannot check candidate solutions
        // against the version.
        $before = $this->version();
        $this->secret = 'anderes-geheimnis';

        $this->assertNotSame($before, $this->version());
    }

    public function testTogglingRevealAtEndChangesTheVersion(): void {
        // Locked question, then "Reveal at the end" switched on: no status
        // changes, but phone and projector must no longer show the reveal.
        $this->poll->setStatus('locked');
        $shown = $this->version();
        $hidden = $this->version(revealAtEnd: true);

        $this->assertNotSame($shown, $hidden, 'on');
        $this->assertSame($shown, $this->version(), 'off: back to what it was');
        $this->assertNotSame($this->version(presence: true), $this->version(presence: true, revealAtEnd: true), 'also for the projector');
    }

    public function testRevealAtEndOnRunningQuestionChangesNothing(): void {
        // Running question: hidden either way — no reason for full polls.
        $this->assertSame($this->version(), $this->version(revealAtEnd: true));
    }

    public function testPracticeRunChangesTheVersion(): void {
        $this->poll->setStatus('locked');

        $this->assertNotSame($this->version(), $this->version(practice: true));
    }

    public function testLobbySeesResetPracticeRunAndTitle(): void {
        // Reset and the practice-run toggle delete all players; their own
        // heartbeat immediately brings presence back to its old value.
        $base = $this->version(active: 0);

        $this->players = 0;
        $reset = $this->version(active: 0);
        $this->assertNotSame($base, $reset, 'players deleted');

        $this->practice = true;
        $practice = $this->version(active: 0);
        $this->assertNotSame($reset, $practice, 'practice-run banner');

        $this->title = 'Neuer Titel';
        $this->assertNotSame($practice, $this->version(active: 0), 'title');
    }

    public function testEditedQuestionWithoutVotesChangesTheVersion(): void {
        // Poll: editing changes neither status nor start time nor stamp.
        $before = $this->version();
        $this->poll->setQuestion('Neu formuliert?');

        $this->assertNotSame($before, $this->version());
    }

    public function testLiveReactionsChangeOnlyTheProjectorsVersionWhileShown(): void {
        // ReactionService::screenVersion: '' while the switch is off.
        $part = ':xg1';
        $rx = $this->createMock(\OCA\Pulse\Service\ReactionService::class);
        $rx->method('screenVersion')->willReturnCallback(function () use (&$part): string {
            return $part;
        });
        (new ReflectionProperty(StateService::class, 'reactions'))->setValue($this->service, $rx);

        foreach ([7, 0] as $active) {
            $part = ':xg1';
            $phone = $this->version(active: $active);
            $screen = $this->version(active: $active, presence: true);
            $part = ':xg2';
            $this->assertSame($phone, $this->version(active: $active), 'a reaction never makes the phones poll again');
            $this->assertNotSame($screen, $this->version(active: $active, presence: true), 'the projector sees a new reaction');
            $part = '';
            $off = $this->version(active: $active, presence: true);
            $this->assertSame($off, $this->version(active: $active, presence: true), 'switched off: reactions leave it alone');
            $this->assertSame($phone, $this->version(active: $active));
        }
    }

    private function version(int $active = 7, bool $presence = false, bool $revealAtEnd = false, bool $practice = false): string {
        $room = new Room();
        $room->setId(1);
        $room->setMode('quiz');
        $room->setActivePollId($active);
        $room->setRevealAtEnd($revealAtEnd);
        $room->setPractice($practice || $this->practice);
        $room->setTitle($this->title);
        return $this->service->stateVersion($room, $presence);
    }
}
