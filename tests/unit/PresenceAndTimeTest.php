<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Db\Poll;
use OCA\Pulse\Db\PollMapper;
use OCA\Pulse\Db\PresenceMapper;
use OCA\Pulse\Db\Room;
use OCA\Pulse\Db\VoteMapper;
use OCA\Pulse\Service\DeckService;
use OCA\Pulse\Service\RoomService;
use OCA\Pulse\Service\StateService;
use OCA\Pulse\Service\TallyService;
use OCA\Pulse\Service\VoteService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * One source for time and presence: the desk header, its projector preview and
 * the projector read the same `present` (with the grace rule: a phone counts
 * while its last heartbeat is at most three of its poll intervals old) and
 * count the remaining time from the same `questionEndsAt` and `serverNow`.
 */
#[CoversClass(RoomService::class)]
#[CoversClass(StateService::class)]
class PresenceAndTimeTest extends TestCase {

    private const NOW = 10_000;

    /** @var list<int> last_seen of the room's phones */
    private array $lastSeen = [];
    private Poll $current;

    public function testGraceIsThreePollIntervalsOfThePhone(): void {
        $this->assertSame(5, RoomService::PHONE_MAX_POLL_SECONDS);
        $this->assertSame(3, RoomService::PRESENCE_GRACE_POLLS);
        $this->assertSame(RoomService::PHONE_MAX_POLL_SECONDS * RoomService::PRESENCE_GRACE_POLLS, RoomService::PRESENCE_WINDOW);
    }

    public function testPhoneCountsUpToTheWindowAndNotASecondLonger(): void {
        $rooms = $this->roomService();
        $this->lastSeen = [self::NOW, self::NOW - 14, self::NOW - 15];
        $this->assertSame(3, $rooms->presentCount($this->room('quiz')), 'a heartbeat 15 s old still counts');

        $this->lastSeen = [self::NOW, self::NOW - 16, self::NOW - 60];
        $this->assertSame(1, $rooms->presentCount($this->room('quiz')), 'silent for 16 s: gone');
    }

    public function testQuizResultsCarryPresenceServerTimeAndEnd(): void {
        $this->current = $this->poll(900, 30);
        $data = $this->stateService(4)->results($this->room('quiz'), 1);
        $this->assertSame(4, $data['present']);
        $this->assertSame(self::NOW, $data['serverNow']);
        $this->assertSame(930, $data['questionEndsAt']);
        $this->assertSame(900, $data['startedAt'], 'the old fields stay');
        $this->assertSame(30, $data['timeLimit']);
    }

    public function testQuizWithoutTimeLimitHasNoEnd(): void {
        $this->current = $this->poll(900, 0);
        $this->assertNull($this->stateService(0)->results($this->room('quiz'), 1)['questionEndsAt']);
        $this->current = $this->poll(0, 30);
        $this->assertNull(StateService::questionEndsAt($this->current), 'not started yet');
    }

    public function testPollResultsCarryPresenceAndServerTime(): void {
        $this->current = $this->poll(900, 0);
        $data = $this->stateService(2)->results($this->room('poll'), 1);
        $this->assertSame(2, $data['present']);
        $this->assertSame(self::NOW, $data['serverNow']);
    }

    public function testPublicStateCarriesTheEndOfARunningQuizQuestion(): void {
        $this->current = $this->poll(900, 20);
        $state = $this->stateService(3)->publicState($this->room('quiz'), null, true);
        $this->assertSame(920, $state['poll']['questionEndsAt']);
        $this->assertSame(self::NOW, $state['serverNow']);
        $this->assertSame(3, $state['present']);

        $state = $this->stateService(3)->publicState($this->room('poll'), null, true);
        $this->assertNull($state['poll']['questionEndsAt'], 'polls have no countdown');
    }

    public function testLobbyHasNoQuestionEnd(): void {
        $room = $this->room('quiz');
        $room->setActivePollId(0);
        $this->current = $this->poll(900, 20);
        $state = $this->stateService(5)->publicState($room, null, true);
        $this->assertNull($state['poll']);
        $this->assertSame(5, $state['present']);
    }

    private function roomService(): RoomService {
        $presence = $this->getMockBuilder(PresenceMapper::class)
            ->setConstructorArgs([$this->createMock(IDBConnection::class)])
            ->onlyMethods(['countActive'])
            ->getMock();
        // The mapper's query: last_seen >= $since.
        $presence->method('countActive')->willReturnCallback(
            fn (int $roomId, int $since): int => count(array_filter($this->lastSeen, static fn (int $t): bool => $t >= $since)),
        );
        $service = (new \ReflectionClass(RoomService::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(RoomService::class, 'presenceMapper'))->setValue($service, $presence);
        (new ReflectionProperty(RoomService::class, 'timeFactory'))->setValue($service, $this->time());
        return $service;
    }

    private function stateService(int $present): StateService {
        $polls = $this->createMock(PollMapper::class);
        $polls->method('find')->willReturnCallback(fn (): Poll => $this->current);
        $polls->method('findByRoom')->willReturnCallback(fn (): array => [$this->current]);

        $votes = $this->createMock(VoteMapper::class);
        $votes->method('findByPoll')->willReturn([]);
        $votes->method('countByPoll')->willReturn(0);
        $votes->method('findByPollAndToken')->willThrowException(new DoesNotExistException('none'));

        $voteService = $this->createMock(VoteService::class);
        $voteService->method('playerNickname')->willReturn(null);

        $roomService = $this->createMock(RoomService::class);
        $roomService->method('presentCount')->willReturn($present);

        $deck = $this->createMock(DeckService::class);
        $deck->method('requirePollInRoom')->willReturnCallback(fn (): Poll => $this->current);
        $deck->method('deck')->willReturnCallback(fn (): array => [$this->current]);
        $deck->method('ownerPoll')->willReturn([]);

        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnArgument(0);
        $l10n->method('getLocaleCode')->willReturn('en');

        $config = $this->createMock(IConfig::class);
        $config->method('getSystemValueString')->willReturnCallback(
            static fn (string $key, string $default = ''): string => $key === 'secret' ? 'test-secret' : $default,
        );

        $service = (new \ReflectionClass(StateService::class))->newInstanceWithoutConstructor();
        foreach ([
            'pollMapper' => $polls,
            'voteMapper' => $votes,
            'tallyService' => new TallyService(),
            'deckService' => $deck,
            'voteService' => $voteService,
            'roomService' => $roomService,
            'timeFactory' => $this->time(),
            'l10n' => $l10n,
            'config' => $config,
        ] as $name => $value) {
            (new ReflectionProperty(StateService::class, $name))->setValue($service, $value);
        }
        return $service;
    }

    private function time(): ITimeFactory {
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(self::NOW);
        return $time;
    }

    private function room(string $mode): Room {
        $room = new Room();
        $room->setId(1);
        $room->setCode('ABCDEF');
        $room->setMode($mode);
        $room->setActivePollId(1);
        return $room;
    }

    private function poll(int $startedAt, int $timeLimit): Poll {
        $poll = new Poll();
        $poll->setId(1);
        $poll->setRoomId(1);
        $poll->setType('choice');
        $poll->setQuestion('Frage');
        $poll->setOptions((string)json_encode([['id' => 'AA', 'label' => 'A'], ['id' => 'BB', 'label' => 'B']]));
        $poll->setStatus('active');
        $poll->setStartedAt($startedAt);
        $poll->setTimeLimit($timeLimit);
        return $poll;
    }
}
