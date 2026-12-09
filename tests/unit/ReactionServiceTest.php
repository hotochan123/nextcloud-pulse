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
use OCA\Pulse\Service\PaceService;
use OCA\Pulse\Service\QaLimitException;
use OCA\Pulse\Service\ReactionService;
use OCA\Pulse\Service\ReactionStamp;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception;
use OCP\IConfig;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Live reactions (ReactionService) over in-memory mappers: one row per room
 * and per phone, each phone once per kind (a second tap takes it back), the
 * desk's people counts and the projector's rises, the limit per phone (also against parallel
 * taps), the room's cap, the projector switch and what the projector gets.
 */
#[CoversClass(ReactionService::class)]
class ReactionServiceTest extends TestCase {
    private const ANNA = 'AnnaAnnaAnnaAnnaAnnaAnnaAnnaAnna';
    private const BEN = 'BennBennBennBennBennBennBennBenn';

    private int $now = 1000;
    private int $nextId = 1;
    /** @var array<int, Poll> */
    private array $polls = [];
    /** @var array<int, Vote> */
    private array $votes = [];
    /** @var array<string, string> owner preferences */
    private array $prefs = [];
    private int $stampChanges = 0;
    private int $locks = 0;
    /** Called before each compare-and-set: another request's write in between. */
    private ?\Closure $beforeCas = null;
    /** Called before each insert of a phone row (a parallel first tap). */
    private ?\Closure $beforeInsert = null;
    private ?int $voteCount = null;
    private ReactionService $service;

    protected function setUp(): void {
        $polls = $this->createMock(PollMapper::class);
        $polls->method('insert')->willReturnCallback(function (Poll $p): Poll {
            $p->setId($this->nextId++);
            $this->polls[$p->getId()] = clone $p;
            return $p;
        });
        $polls->method('findRx')->willReturnCallback(fn (int $roomId): array => array_values(array_map(
            static fn (Poll $p): Poll => clone $p,
            array_filter($this->polls, static fn (Poll $p): bool => $p->getRoomId() === $roomId && $p->getType() === PollMapper::RX_TYPE),
        )));

        $votes = $this->createMock(VoteMapper::class);
        $votes->method('insert')->willReturnCallback(function (Vote $v): Vote {
            if ($this->beforeInsert !== null) {
                ($this->beforeInsert)($v);
            }
            foreach ($this->votes as $o) {
                if ($o->getPollId() === $v->getPollId() && $o->getVoterToken() === $v->getVoterToken()) {
                    throw new class('unique') extends Exception {
                        public function getReason(): ?int {
                            return Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION;
                        }
                    };
                }
            }
            $v->setId($this->nextId++);
            $this->votes[$v->getId()] = clone $v;
            return $v;
        });
        $votes->method('findByPollAndToken')->willReturnCallback(function (int $pollId, string $token): Vote {
            foreach ($this->votes as $v) {
                if ($v->getPollId() === $pollId && $v->getVoterToken() === $token) {
                    return clone $v;
                }
            }
            throw new DoesNotExistException('none');
        });
        $votes->method('updatePayloadIf')->willReturnCallback(function (int $id, string $old, string $new): bool {
            if ($this->beforeCas !== null) {
                ($this->beforeCas)($id);
            }
            if (!isset($this->votes[$id]) || $this->votes[$id]->getPayload() !== $old) {
                return false;
            }
            $this->votes[$id]->setPayload($new);
            return true;
        });
        $votes->method('findByPolls')->willReturnCallback(fn (array $ids, ?string $token = null): array => array_values(array_filter(
            $this->votes,
            static fn (Vote $v): bool => in_array($v->getPollId(), $ids, true) && ($token === null || $v->getVoterToken() === $token),
        )));
        $votes->method('countByPoll')->willReturnCallback(fn (int $id): int => $this->voteCount
            ?? count(array_filter($this->votes, static fn (Vote $v): bool => $v->getPollId() === $id)));

        $pace = $this->createMock(PaceService::class);
        $pace->method('locked')->willReturnCallback(function (Room $r, callable $fn): mixed {
            $this->locks++;
            return $fn($r);
        });

        $stamp = $this->createMock(ReactionStamp::class);
        $stamp->method('stamp')->willReturnCallback(fn (): string => 'g' . $this->stampChanges);
        $stamp->method('changed')->willReturnCallback(function (): void {
            $this->stampChanges++;
        });

        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturnCallback(fn (): int => $this->now);

        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnCallback(fn (string $s, array $p = []): string => $p === [] ? $s : vsprintf($s, $p));

        $config = $this->createMock(IConfig::class);
        $config->method('getUserValue')->willReturnCallback(fn (string $uid, string $app, string $key, mixed $default = ''): mixed => $this->prefs[$key] ?? $default);
        $config->method('setUserValue')->willReturnCallback(function (string $uid, string $app, string $key, mixed $value): void {
            $this->prefs[$key] = (string)$value;
        });
        $config->method('deleteUserValue')->willReturnCallback(function (string $uid, string $app, string $key): void {
            unset($this->prefs[$key]);
        });

        $this->service = new ReactionService($polls, $votes, $pace, $stamp, $time, $l10n, $config);
    }

    private function room(string $pace = 'live', int $id = 5): Room {
        $room = new Room();
        $room->setId($id);
        $room->setCode('ABCDEF');
        $room->setOwnerUid('alice');
        $room->setMode($pace === 'self' ? 'quiz' : 'poll');
        $room->setPace($pace);
        return $room;
    }

    public function testKindsInTheOrderOfThePhonesBar(): void {
        $this->assertSame(['heart', 'like', 'question', 'slower', 'laugh', 'clap'], ReactionService::KINDS);
    }

    public function testReactionsAddUpOverPhones(): void {
        $room = $this->room();
        $this->service->react($room, self::ANNA, 'heart');
        $this->service->react($room, self::ANNA, 'slower');
        $this->service->react($room, self::BEN, 'heart');

        $this->assertSame(['heart' => 2, 'like' => 0, 'question' => 0, 'slower' => 1, 'laugh' => 0, 'clap' => 0], $this->service->counts($room));
        $this->assertCount(1, $this->polls, 'one reaction row per room');
        $this->assertSame(PollMapper::RX_TYPE, array_values($this->polls)[0]->getType());
        $this->assertCount(2, $this->votes, 'one row per phone');
        $this->assertSame(1, $this->locks, 'only creating the room row takes the room lock');
        $this->assertSame(3, $this->stampChanges);
    }

    public function testRoomsDoNotMix(): void {
        $this->service->react($this->room(), self::ANNA, 'clap');
        $this->assertSame(0, $this->service->counts($this->room(id: 6))['clap']);
    }

    public function testParallelFirstTapsOfOnePhoneKeepOneRow(): void {
        $room = $this->room();
        $this->service->react($room, self::BEN, 'like');
        // Anna's first tap: another request of hers inserts her row first.
        $this->beforeInsert = function (Vote $v): void {
            $this->beforeInsert = null;
            $other = clone $v;
            $other->setId($this->nextId++);
            $other->setPayload((string)json_encode(['c' => ['like' => 1], 'p' => ['like'], 'w' => $this->now, 'n' => 1]));
            $this->votes[$other->getId()] = $other;
        };
        // her second tap on the same kind: it takes the first one back
        $this->assertSame([], $this->service->react($room, self::ANNA, 'like'));

        $this->assertCount(2, $this->votes);
        $this->assertSame(1, $this->service->counts($room)['like']);
        $this->assertSame(2, $this->service->rises($room)['like']);
    }

    public function testTenPerPhoneInTenSeconds(): void {
        $room = $this->room();
        for ($i = 0; $i < ReactionService::PER_PHONE; $i++) {
            $this->service->react($room, self::ANNA, 'clap');
        }
        try {
            $this->service->react($room, self::ANNA, 'clap');
            $this->fail('the 11th tap passed');
        } catch (QaLimitException $e) {
            $this->assertSame('Slow down a little.', $e->getMessage());
        }
        // another phone is not affected
        $this->service->react($room, self::BEN, 'clap');
        $this->now += ReactionService::WINDOW - 1;
        $this->expectException(QaLimitException::class);
        $this->service->react($room, self::ANNA, 'clap');
    }

    public function testNewWindowAfterTenSeconds(): void {
        $room = $this->room();
        for ($i = 0; $i < ReactionService::PER_PHONE; $i++) {
            $this->service->react($room, self::ANNA, 'heart');
        }
        $this->now += ReactionService::WINDOW;
        $this->service->react($room, self::ANNA, 'heart');

        // eleven taps: on, off, …, on
        $this->assertSame(1, $this->service->counts($room)['heart']);
        $this->assertSame(6, $this->service->rises($room)['heart']);
    }

    public function testAStaleRowIsReadAgainAndTheLimitHolds(): void {
        $room = $this->room();
        $this->service->react($room, self::ANNA, 'heart');
        // Before each of her compare-and-sets a parallel tap of the same phone
        // lands (one more tap in the window), as a script with 50 requests would.
        $this->beforeCas = function (int $id): void {
            [$counts, $w, $n] = ReactionService::decode($this->votes[$id]->getPayload());
            if ($n >= ReactionService::PER_PHONE) {
                return;
            }
            $counts['heart'] = ($counts['heart'] ?? 0) + 1;
            $this->votes[$id]->setPayload((string)json_encode(['c' => $counts, 'w' => $w, 'n' => $n + 1]));
        };
        $passed = 0;
        for ($i = 0; $i < 20; $i++) {
            try {
                $this->service->react($room, self::ANNA, 'heart');
                $passed++;
            } catch (QaLimitException) {
            }
        }
        $this->assertLessThanOrEqual(ReactionService::PER_PHONE, $this->service->rises($room)['heart'], 'never more than the limit in one window');
        $this->assertLessThanOrEqual(1, $this->service->counts($room)['heart'], 'one phone counts once');
        [, , $n] = ReactionService::decode(array_values($this->votes)[0]->getPayload());
        $this->assertSame(ReactionService::PER_PHONE, $n);
    }

    public function testLosingEveryRaceIsTooFastNotAnError(): void {
        $room = $this->room();
        $this->service->react($room, self::ANNA, 'heart');
        $this->beforeCas = function (int $id): void {
            // someone else writes the row every time (window unchanged, no tap of the limit used up)
            $this->votes[$id]->setPayload($this->votes[$id]->getPayload() . ' ');
        };
        $this->expectException(QaLimitException::class);
        $this->service->react($room, self::ANNA, 'heart');
    }

    public function testRoomCapOnPhones(): void {
        $room = $this->room();
        $this->service->react($room, self::ANNA, 'heart');
        $this->voteCount = ReactionService::PER_ROOM;
        // a phone that already has its row goes on
        $this->service->react($room, self::ANNA, 'heart');
        $this->expectException(QaLimitException::class);
        $this->service->react($room, self::BEN, 'heart');
    }

    public static function badKinds(): array {
        return [['love'], [''], ['HEART'], ['heart ']];
    }

    #[DataProvider('badKinds')]
    public function testUnknownKindIsRefused(string $kind): void {
        $this->expectException(\InvalidArgumentException::class);
        try {
            $this->service->react($this->room(), self::ANNA, $kind);
        } finally {
            $this->assertSame([], $this->polls, 'nothing written');
        }
    }

    public function testSelfPacedRoomHasNoReactions(): void {
        $room = $this->room('self');
        $this->assertNull($this->service->screenItem($room));
        $this->assertSame('', $this->service->screenVersion($room));
        $this->assertFalse($this->service->desk($room)['available']);
        try {
            $this->service->setOnScreen($room, false);
            $this->fail('switch in a self-paced room');
        } catch (\InvalidArgumentException) {
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->service->react($room, self::ANNA, 'heart');
    }

    public function testProjectorSwitch(): void {
        $room = $this->room();
        $this->service->react($room, self::ANNA, 'laugh');
        $this->assertTrue($this->service->onScreen($room), 'on by default');
        $this->assertSame(1, $this->service->screenItem($room)['counts']['laugh']);
        $this->assertSame(':xg' . $this->stampChanges, $this->service->screenVersion($room));

        $this->service->setOnScreen($room, false);
        $this->assertSame(['reactions_off.5' => '1'], $this->prefs);
        $this->assertNull($this->service->screenItem($room));
        $this->assertSame('', $this->service->screenVersion($room));
        // the desk still counts
        $this->service->react($room, self::BEN, 'laugh');
        $desk = $this->service->desk($room);
        $this->assertSame(2, $desk['counts']['laugh']);
        $this->assertFalse($desk['onScreen']);

        $this->service->setOnScreen($room, true);
        $this->assertSame([], $this->prefs, 'on = no preference left');
        $this->assertSame(2, $this->service->screenItem($room)['counts']['laugh']);
    }

    public function testWhatTheProjectorGetsHoldsNoToken(): void {
        $room = $this->room();
        $this->service->react($room, self::ANNA, 'like');
        $json = (string)json_encode([$this->service->screenItem($room), $this->service->desk($room)]);
        $this->assertStringNotContainsString(self::ANNA, $json);
    }

    public function testBrokenRowCountsAsEmpty(): void {
        $this->assertSame([[], 0, 0, []], ReactionService::decode('not json'));
        $this->assertSame([[], 0, 0, []], ReactionService::decode('{"c":"x","w":"1","n":[]}'));
        $this->assertSame([['clap' => 2], 5, 1, ['clap']], ReactionService::decode('{"c":{"clap":2,"evil":9,"heart":-1,"like":"3"},"w":5,"n":1}'));
        // pressed kinds: known ones only, once each, in the order of the bar
        $this->assertSame([[], 0, 0, ['heart', 'clap']], ReactionService::decode('{"p":["clap","evil",3,["x"],"heart","clap"]}'));
        $this->assertSame([['clap' => 2], 0, 0, []], ReactionService::decode('{"c":{"clap":2},"p":"clap"}'));
    }

    public function testASecondTapTakesTheReactionBack(): void {
        $room = $this->room();
        $this->assertSame(['heart'], $this->service->react($room, self::ANNA, 'heart'));
        $this->assertSame(1, $this->service->counts($room)['heart']);
        $this->assertSame(['heart'], $this->service->mine($room, self::ANNA));

        $this->assertSame([], $this->service->react($room, self::ANNA, 'heart'));
        $this->assertSame(0, $this->service->counts($room)['heart']);
        $this->assertSame([], $this->service->mine($room, self::ANNA));
        $this->assertSame(2, $this->stampChanges, 'a take-back is a change as well');
    }

    public function testEachPhoneCountsOncePerKind(): void {
        $room = $this->room();
        $this->service->react($room, self::ANNA, 'like');
        $this->assertSame(['like', 'clap'], $this->service->react($room, self::ANNA, 'clap'));
        $this->service->react($room, self::BEN, 'like');
        $this->assertSame(['like' => 2, 'clap' => 1], array_filter($this->service->counts($room)));
        $this->assertSame(['like'], $this->service->mine($room, self::BEN), 'only the own kinds');

        $this->service->react($room, self::BEN, 'like');
        $this->assertSame(['like' => 1, 'clap' => 1], array_filter($this->service->counts($room)));
        $this->assertSame([], $this->service->mine($room, self::BEN));
        $this->assertSame(['like', 'clap'], $this->service->mine($room, self::ANNA));
    }

    public function testTenTapsOfOnePhoneNeverCountMoreThanOne(): void {
        $room = $this->room();
        for ($i = 0; $i < ReactionService::PER_PHONE; $i++) {
            $this->service->react($room, self::ANNA, 'clap');
            $this->assertLessThanOrEqual(1, $this->service->counts($room)['clap']);
        }
        $this->expectException(QaLimitException::class);
        $this->service->react($room, self::ANNA, 'clap');
    }

    public function testTheProjectorRisesOnEverySwitchOnAndNeverOnATakeBack(): void {
        $room = $this->room();
        $this->service->react($room, self::ANNA, 'heart');
        $this->assertSame(1, $this->service->screenItem($room)['counts']['heart']);
        $this->service->react($room, self::ANNA, 'heart');
        $this->assertSame(1, $this->service->screenItem($room)['counts']['heart'], 'a take-back lets nothing rise');
        $this->service->react($room, self::ANNA, 'heart');
        $this->assertSame(2, $this->service->screenItem($room)['counts']['heart']);
        // one takes back, another switches on: one more rises, the people count stays
        $this->service->react($room, self::ANNA, 'heart');
        $this->service->react($room, self::BEN, 'heart');
        $this->assertSame(3, $this->service->screenItem($room)['counts']['heart']);
        $this->assertSame(1, $this->service->counts($room)['heart']);
    }

    public function testARowFromBeforeCountsItsKindsAsPressed(): void {
        $room = $this->room();
        $this->service->react($room, self::BEN, 'like');
        $rxId = array_key_first($this->polls);
        $old = new Vote();
        $old->setId($this->nextId++);
        $old->setPollId($rxId);
        $old->setVoterToken(self::ANNA);
        $old->setPayload('{"c":{"heart":3,"clap":1},"w":1,"n":4}');
        $this->votes[$old->getId()] = $old;

        $this->assertSame(['heart' => 1, 'like' => 1, 'clap' => 1], array_filter($this->service->counts($room)));
        $this->assertSame(3, $this->service->rises($room)['heart']);
        $this->assertSame(['heart', 'clap'], $this->service->mine($room, self::ANNA));

        $this->assertSame(['clap'], $this->service->react($room, self::ANNA, 'heart'));
        $this->assertSame(0, $this->service->counts($room)['heart']);
        $this->assertSame(3, $this->service->rises($room)['heart']);
    }

    public function testATapWithItsTargetStateSetsItInsteadOfSwitching(): void {
        $room = $this->room();
        $this->assertSame(['like'], $this->service->react($room, self::ANNA, 'like', true));
        $this->assertSame(['like'], $this->service->react($room, self::ANNA, 'like', true), 'on twice stays on');
        $this->assertSame(1, $this->service->counts($room)['like']);
        $this->assertSame(1, $this->service->rises($room)['like'], 'a repeated "on" lets nothing rise');
        $this->assertSame([], $this->service->react($room, self::ANNA, 'like', false));
        $this->assertSame([], $this->service->react($room, self::ANNA, 'like', false), 'off twice stays off');
        $this->assertSame(0, $this->service->counts($room)['like']);
        [, , $n] = ReactionService::decode(array_values($this->votes)[0]->getPayload());
        $this->assertSame(4, $n, 'every tap counts towards the limit');
    }

    public function testTakingBackBeforeTheFirstTapWritesNoRow(): void {
        $room = $this->room();
        $this->assertSame([], $this->service->react($room, self::ANNA, 'clap', false));
        $this->assertSame([], $this->votes);
        $this->assertSame(0, $this->service->counts($room)['clap']);
    }

    public function testMineWithoutRowsOrInASelfPacedRoom(): void {
        $this->assertSame([], $this->service->mine($this->room(), self::ANNA));
        $this->service->react($this->room(), self::BEN, 'like');
        $this->assertSame([], $this->service->mine($this->room(), self::ANNA));
        $this->assertSame([], $this->service->mine($this->room('self'), self::BEN));
    }

    public function testParallelTapsNeverPressAKindTwice(): void {
        $room = $this->room();
        $this->service->react($room, self::ANNA, 'heart');
        // a parallel tap of hers lands before each compare-and-set
        $this->beforeCas = function (int $id): void {
            $this->beforeCas = null;
            $this->votes[$id]->setPayload((string)json_encode(['c' => ['heart' => 1, 'like' => 1], 'p' => ['heart', 'like'], 'w' => $this->now, 'n' => 2]));
        };
        $this->assertSame(['heart', 'like', 'clap'], $this->service->react($room, self::ANNA, 'clap'));
        [, , $n, $pressed] = ReactionService::decode(array_values($this->votes)[0]->getPayload());
        $this->assertSame(['heart', 'like', 'clap'], $pressed);
        $this->assertSame(3, $n);
    }

    /** $n phones, each with its own token, press $kind once. */
    private function press(Room $room, string $kind, int $n, string $prefix): void {
        for ($i = 0; $i < $n; $i++) {
            $this->service->react($room, $this->token($prefix, $kind, $i), $kind);
        }
    }

    private function token(string $prefix, string $kind, int $i): string {
        return str_pad($prefix . $kind . $i, 32, 'x');
    }

    public function testTheDeskHintsFromFivePeopleOnQuestionOrSlower(): void {
        $room = $this->room();
        $this->press($room, 'slower', 4, 'a');
        $this->assertSame([], $this->service->desk($room)['hints'], 'four are not enough');
        $this->press($room, 'heart', 10, 'b');
        $this->press($room, 'like', 7, 'b');
        $this->assertSame([], $this->service->desk($room)['hints'], 'other kinds never hint');
        $this->press($room, 'slower', 1, 'c');
        $this->assertSame([['kind' => 'slower', 'count' => 5]], $this->service->desk($room)['hints']);
        $this->press($room, 'question', 5, 'd');
        $this->press($room, 'slower', 1, 'e');
        $this->assertSame([['kind' => 'question', 'count' => 5], ['kind' => 'slower', 'count' => 6]], $this->service->desk($room)['hints']);
        // one takes it back: below five, that hint is gone
        $this->service->react($room, $this->token('d', 'question', 0), 'question');
        $this->assertSame([['kind' => 'slower', 'count' => 6]], $this->service->desk($room)['hints']);
    }

    public function testTenTapsOfOnePhoneNeverMakeAHint(): void {
        $room = $this->room();
        for ($i = 0; $i < 9; $i++) {
            $this->service->react($room, self::ANNA, 'slower');
        }
        $this->assertSame([], $this->service->desk($room)['hints']);
    }

    public function testTheProjectorNeverGetsTheHints(): void {
        $room = $this->room();
        $this->press($room, 'slower', 6, 'a');
        $this->assertNotSame([], $this->service->desk($room)['hints']);
        $this->assertSame(['counts'], array_keys($this->service->screenItem($room)));
        $this->assertSame([], $this->service->desk($this->room('self'))['hints']);
    }

    public function testHintsIgnoreBrokenCounts(): void {
        $this->assertSame([], ReactionService::hints([]));
        $this->assertSame([], ReactionService::hints(['slower' => '9', 'question' => 4.5]));
        $this->assertSame([['kind' => 'question', 'count' => 5]], ReactionService::hints(['question' => 5, 'heart' => 99]));
    }
}
