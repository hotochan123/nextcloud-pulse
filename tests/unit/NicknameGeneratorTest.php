<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Db\Player;
use OCA\Pulse\Db\PlayerMapper;
use OCA\Pulse\Db\PollMapper;
use OCA\Pulse\Db\Progress;
use OCA\Pulse\Db\ProgressMapper;
use OCA\Pulse\Db\Room;
use OCA\Pulse\Db\VoteMapper;
use OCA\Pulse\Service\DeckService;
use OCA\Pulse\Service\Limits;
use OCA\Pulse\Service\NicknameGenerator;
use OCA\Pulse\Service\PaceService;
use OCA\Pulse\Service\PaceStateService;
use OCA\Pulse\Service\RoomService;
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
 * Generated nicknames: the word lists, the names they allow, the room's
 * switch, and the join that accepts only generated names while it is on —
 * names stay unique in the room as before.
 */
#[CoversClass(NicknameGenerator::class)]
#[CoversClass(VoteService::class)]
class NicknameGeneratorTest extends TestCase {

    private const TAKEN = 'This name is already taken. Please choose another one.';
    private const NOT_GENERATED = 'Please choose one of the suggested names.';

    /** @var array<string, string> owner preferences, key => value */
    private array $prefs = [];
    /** @var Player[] */
    private array $players = [];
    /** @var Progress[] */
    private array $progress = [];
    private IConfig $config;

    protected function setUp(): void {
        $this->config = $this->createMock(IConfig::class);
        $this->config->method('getUserValue')->willReturnCallback(
            fn (string $u, string $app, string $key, mixed $d = ''): mixed => $this->prefs[$u . ':' . $app . ':' . $key] ?? $d,
        );
        $this->config->method('setUserValue')->willReturnCallback(function (string $u, string $app, string $key, mixed $v): void {
            $this->prefs[$u . ':' . $app . ':' . $key] = (string)$v;
        });
        $this->config->method('deleteUserValue')->willReturnCallback(function (string $u, string $app, string $key): void {
            unset($this->prefs[$u . ':' . $app . ':' . $key]);
        });
        $this->config->method('getSystemValueString')->willReturn('test-secret');
    }

    // ── Word lists (AK1) ────────────────────────────────────────────────────

    public static function languages(): array {
        return ['German' => ['de'], 'English' => ['en']];
    }

    #[DataProvider('languages')]
    public function testEveryCombinationFitsAndSurvivesTheJoinCleanup(string $lang): void {
        $words = NicknameGenerator::words()[$lang];
        $numbers = NicknameGenerator::numbers();
        $this->assertGreaterThanOrEqual(60, count($words));
        $this->assertSame($words, array_values(array_unique($words)), 'no word twice');

        $sanitize = new \ReflectionMethod(VoteService::class, 'sanitizeNickname');
        $service = $this->voteService(false);
        $keys = [];
        foreach ($words as $word) {
            $this->assertMatchesRegularExpression('/^\p{Lu}\p{Ll}+$/u', $word);
            foreach ($numbers as $number) {
                $name = $word . ' ' . $number;
                $this->assertLessThanOrEqual(24, mb_strlen($name), $name);
                $this->assertSame($name, $sanitize->invoke($service, $name), 'the join stores it unchanged');
                $this->assertTrue(NicknameGenerator::isGenerated($name));
                $keys[TallyService::nameKey($name)] = true;
            }
        }
        $this->assertCount(count($words) * count($numbers), $keys, 'no two combinations share a name key');
    }

    public function testNumbersAreTwoDigitsWithoutHateCodes(): void {
        $numbers = NicknameGenerator::numbers();
        $this->assertSame('10', $numbers[0]);
        $this->assertSame('99', $numbers[count($numbers) - 1]);
        foreach (['14', '18', '28', '88'] as $code) {
            $this->assertNotContains($code, $numbers);
        }
        // Enough names for a full room: 600 players among > 4000 names per language.
        $this->assertGreaterThan(4000, count(NicknameGenerator::words()['de']) * count($numbers));
    }

    public function testNoWordIsInBothLanguages(): void {
        // The phone's language shows in its names (and the E2E case tells them apart).
        $w = NicknameGenerator::words();
        $this->assertSame([], array_values(array_intersect($w['de'], $w['en'])));
    }

    #[DataProvider('languages')]
    public function testNoTwoWordsOfAListLookAlike(string $lang): void {
        // Two combinations clash (TallyService::namesClash) only if their words
        // look alike (the numbers differ in a digit); checking the words keeps this small.
        $words = NicknameGenerator::words()[$lang];
        foreach ($words as $i => $a) {
            foreach ($words as $j => $b) {
                if ($i < $j) {
                    $this->assertFalse(TallyService::namesClash($a, $b), "$a / $b");
                }
            }
        }
    }

    public static function notGenerated(): array {
        return [
            'free name' => ['Anna'],
            'free word, number' => ['Anna 42'],
            'word only' => ['Otter'],
            'word, skipped number' => ['Otter 88'],
            'word, one digit' => ['Otter 7'],
            'word, leading zero' => ['Otter 042'],
            'word, three digits' => ['Otter 100'],
            'number first' => ['42 Otter'],
            'lowercase' => ['otter 42'],
            'uppercase' => ['OTTER 42'],
            'two spaces' => ['Otter  42'],
            'no space' => ['Otter42'],
            'three words' => ['Otter 42 Anna'],
            'zero-width space' => ["Maple 42\u{200B}"],
            'lookalike' => ['Оtter 42'], // Cyrillic О
            'fullwidth digits' => ['Otter ４２'],
            'empty' => [''],
        ];
    }

    #[DataProvider('notGenerated')]
    public function testOnlyExactListNamesAreGenerated(string $name): void {
        $this->assertFalse(NicknameGenerator::isGenerated($name));
    }

    public function testExamplesAreGenerated(): void {
        $this->assertTrue(NicknameGenerator::isGenerated('Eiche 42'));
        $this->assertTrue(NicknameGenerator::isGenerated('Otter 17'));
        $this->assertTrue(NicknameGenerator::isGenerated('Maple 63'));
    }

    #[DataProvider('languages')]
    public function testSuggestGivesDifferentNamesOfTheLanguage(string $lang): void {
        $words = NicknameGenerator::words()[$lang];
        for ($round = 0; $round < 50; $round++) {
            $names = NicknameGenerator::suggest($lang, 3);
            $this->assertCount(3, $names);
            $this->assertSame($names, array_values(array_unique($names)));
            foreach ($names as $name) {
                [$word, $number] = explode(' ', $name);
                $this->assertContains($word, $words);
                $this->assertContains($number, NicknameGenerator::numbers());
            }
        }
    }

    public function testSuggestRetriesADrawnNameAndFallsBackToEnglish(): void {
        // A random source that repeats itself still yields three different names.
        $seq = [0, 0, 0, 0, 1, 0, 2, 0];
        $names = NicknameGenerator::suggest('fr', 3, static function () use (&$seq): int {
            return array_shift($seq) ?? 3;
        });
        $en = NicknameGenerator::words()['en'];
        $this->assertSame([$en[0] . ' 10', $en[1] . ' 10', $en[2] . ' 10'], $names);
    }

    // ── The switch (AK3) ────────────────────────────────────────────────────

    public function testSwitchIsAnOwnerPreferenceOfTheQuizRoom(): void {
        $room = $this->room('live');
        $this->assertFalse(NicknameGenerator::enabled($this->config, $room), 'off by default');
        NicknameGenerator::set($this->config, $room, true);
        $this->assertSame(['alice:pulse:nicknames.5' => '1'], $this->prefs);
        $this->assertTrue(NicknameGenerator::enabled($this->config, $room));
        $this->assertFalse(NicknameGenerator::enabled(null, $room), 'without config: off');

        $poll = $this->room('live');
        $poll->setMode('poll');
        $this->assertFalse(NicknameGenerator::enabled($this->config, $poll), 'a poll has no names');

        NicknameGenerator::set($this->config, $room, false);
        $this->assertSame([], $this->prefs);
    }

    public function testRoomViewCarriesTheSwitch(): void {
        $deck = (new \ReflectionClass(DeckService::class))->newInstanceWithoutConstructor();
        $polls = $this->createMock(PollMapper::class);
        $polls->method('findByRoom')->willReturn([]);
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(1000);
        foreach (['pollMapper' => $polls, 'timeFactory' => $time, 'config' => $this->config] as $name => $value) {
            (new ReflectionProperty(DeckService::class, $name))->setValue($deck, $value);
        }
        $room = $this->room('live');
        $this->assertFalse($deck->roomView($room)['generatedNames']);
        NicknameGenerator::set($this->config, $room, true);
        $this->assertTrue($deck->roomView($room)['generatedNames']);
    }

    public function testLivePublicStateAndLobbyVersionCarryTheSwitch(): void {
        $state = (new \ReflectionClass(StateService::class))->newInstanceWithoutConstructor();
        $votes = $this->createMock(VoteService::class);
        $votes->method('playerNickname')->willReturn(null);
        $votes->method('playerCount')->willReturn(0);
        $rooms = $this->createMock(RoomService::class);
        $rooms->method('presentCount')->willReturn(0);
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(1000);
        foreach (['voteService' => $votes, 'roomService' => $rooms, 'timeFactory' => $time, 'config' => $this->config] as $name => $value) {
            (new ReflectionProperty(StateService::class, $name))->setValue($state, $value);
        }
        $room = $this->room('live');
        $this->assertFalse($state->publicState($room, null)['generatedNames']);
        $before = $state->stateVersion($room);

        NicknameGenerator::set($this->config, $room, true);
        $this->assertTrue($state->publicState($room, null)['generatedNames']);
        $this->assertNotSame($before, $state->stateVersion($room), 'the lobby phones refetch');

        $poll = $this->room('live');
        $poll->setMode('poll');
        NicknameGenerator::set($this->config, $poll, true);
        $this->assertArrayNotHasKey('generatedNames', $state->publicState($poll, null), 'a poll has no name form');
    }

    public function testSelfPacedStateCarriesTheSwitch(): void {
        $pace = (new \ReflectionClass(PaceStateService::class))->newInstanceWithoutConstructor();
        $polls = $this->createMock(PollMapper::class);
        $polls->method('countByRoom')->willReturn(2);
        foreach (['pollMapper' => $polls, 'config' => $this->config] as $name => $value) {
            (new ReflectionProperty(PaceStateService::class, $name))->setValue($pace, $value);
        }
        $head = new \ReflectionMethod(PaceStateService::class, 'head');
        $room = $this->room('self');
        $this->assertFalse($head->invoke($pace, $room, 1000)['generatedNames']);
        NicknameGenerator::set($this->config, $room, true);
        $this->assertTrue($head->invoke($pace, $room, 1000)['generatedNames']);
    }

    // ── Joining (AK2) ───────────────────────────────────────────────────────

    public static function paces(): array {
        return ['live' => ['live'], 'self-paced' => ['self']];
    }

    #[DataProvider('paces')]
    public function testSwitchOnAcceptsOnlyGeneratedNames(string $pace): void {
        $room = $this->room($pace);
        NicknameGenerator::set($this->config, $room, true);
        $service = $this->voteService(true);

        $this->assertJoinFails($service, $room, 'tok-1', 'Anna', self::NOT_GENERATED);
        $this->assertJoinFails($service, $room, 'tok-1', 'Maple 42 ', null, 'Maple 42');
        $this->assertJoinFails($service, $room, 'tok-1', 'maple 42', self::NOT_GENERATED);

        $this->assertSame('Otter 42', $service->quizJoin($room, 'tok-2', 'Otter 42')->getNickname());
        $this->assertJoinFails($service, $room, 'tok-3', 'Otter 42', self::TAKEN);
        $this->assertSame('Owl 42', $service->quizJoin($room, 'tok-3', 'Owl 42')->getNickname());
    }

    #[DataProvider('paces')]
    public function testEarlierFreeNameStaysButCannotBeSwappedForAnother(string $pace): void {
        $room = $this->room($pace);
        $service = $this->voteService(true);
        $this->assertSame('Anna', $service->quizJoin($room, 'tok-anna', 'Anna')->getNickname(), 'switch off: free names');

        NicknameGenerator::set($this->config, $room, true);
        $this->assertSame('Anna', $service->quizJoin($room, 'tok-anna', 'Anna')->getNickname(), 'her own name again');
        $this->assertJoinFails($service, $room, 'tok-anna', 'Anna2', self::NOT_GENERATED);
        $this->assertSame('Maple 42', $service->quizJoin($room, 'tok-anna', 'Maple 42')->getNickname(), 'not started yet: a generated name');
    }

    #[DataProvider('paces')]
    public function testSwitchOffAllowsFreeAndGeneratedNames(string $pace): void {
        $room = $this->room($pace);
        $service = $this->voteService(true);
        $this->assertSame('Anna', $service->quizJoin($room, 'tok-1', 'Anna')->getNickname());
        $this->assertSame('Maple 42', $service->quizJoin($room, 'tok-2', 'Maple 42')->getNickname());
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function assertJoinFails(VoteService $service, Room $room, string $token, string $name, ?string $message, ?string $stored = null): void {
        if ($message === null) {
            // Not a failure after all: a trailing space is cleaned off before the check.
            $this->assertSame($stored, $service->quizJoin($room, $token, $name)->getNickname());
            $this->players = array_values(array_filter($this->players, static fn (Player $p): bool => $p->getVoterToken() !== $token));
            return;
        }
        try {
            $service->quizJoin($room, $token, $name);
            $this->fail('join with "' . $name . '" should fail');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    /** A VoteService that joins against $this->players (register adds or renames). */
    private function voteService(bool $withConfig): VoteService {
        $players = $this->createMock(PlayerMapper::class);
        $players->method('findByRoom')->willReturnCallback(fn (): array => $this->players);
        $players->method('register')->willReturnCallback(function (int $roomId, string $token, string $name): Player {
            foreach ($this->players as $p) {
                if ($p->getVoterToken() === $token) {
                    $p->setNickname($name);
                    return $p;
                }
            }
            $p = new Player();
            $p->setRoomId($roomId);
            $p->setVoterToken($token);
            $p->setNickname($name);
            $p->setCreatedAt(1000);
            $this->players[] = $p;
            return $p;
        });

        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(1000);
        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnArgument(0);
        $pace = $this->createMock(PaceService::class);
        $pace->method('locked')->willReturnCallback(static fn (Room $room, callable $fn): mixed => $fn($room));
        $polls = $this->createMock(PollMapper::class);
        $polls->method('findByRoom')->willReturn([]);
        $votes = $this->createMock(VoteMapper::class);
        $votes->method('findByPolls')->willReturn([]);
        $progress = $this->createMock(ProgressMapper::class);
        $progress->method('findByRoomAndToken')->willReturn([]);
        $progress->method('findByRoom')->willReturn([]);

        $service = (new \ReflectionClass(VoteService::class))->newInstanceWithoutConstructor();
        $props = [
            'playerMapper' => $players,
            'pollMapper' => $polls,
            'voteMapper' => $votes,
            'progressMapper' => $progress,
            'paceService' => $pace,
            'limits' => new Limits($this->createMock(IAppConfig::class)),
            'timeFactory' => $time,
            'l10n' => $l10n,
        ];
        if ($withConfig) {
            $props['config'] = $this->config;
        }
        foreach ($props as $name => $value) {
            (new ReflectionProperty(VoteService::class, $name))->setValue($service, $value);
        }
        return $service;
    }

    private function room(string $pace): Room {
        $room = new Room();
        $room->setId(5);
        $room->setCode('ABCDEF');
        $room->setTitle('');
        $room->setOwnerUid('alice');
        $room->setMode('quiz');
        $room->setPace($pace);
        return $room;
    }
}
