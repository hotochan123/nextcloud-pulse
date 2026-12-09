<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Controller\RoomApiController;
use OCA\Pulse\Controller\ShareApiController;
use OCA\Pulse\Db\Poll;
use OCA\Pulse\Db\PollMapper;
use OCA\Pulse\Db\Room;
use OCA\Pulse\Db\RoomMapper;
use OCA\Pulse\Db\VoteMapper;
use OCA\Pulse\Listener\UserDeletedListener;
use OCA\Pulse\Service\CodeGenerator;
use OCA\Pulse\Service\DeckService;
use OCA\Pulse\Service\EditConflictException;
use OCA\Pulse\Service\Limits;
use OCA\Pulse\Service\PaceService;
use OCA\Pulse\Service\PollImageService;
use OCA\Pulse\Service\RoomService;
use OCA\Pulse\Service\ShareService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Security\RateLimiting\ILimiter;
use OCP\User\Events\UserDeletedEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionProperty;

/**
 * Two people edit the same question (owner and a colleague with "edit", or
 * two windows): each question carries an edit stamp (version, who, when).
 * A save that sends the version it loaded is refused with 409 once someone
 * else saved in between — nothing written, no votes lost — and the answer
 * carries the current question, who saved it, when, and which field groups
 * differ. A save without a version goes through as before. The stamp never
 * reaches the public pages, and a deleted account leaves no id in it.
 */
#[CoversClass(DeckService::class)]
#[CoversClass(EditConflictException::class)]
#[CoversClass(RoomApiController::class)]
#[CoversClass(ShareApiController::class)]
#[CoversClass(UserDeletedListener::class)]
class EditConflictTest extends TestCase {
    private Poll $poll;
    private PollMapper&MockObject $polls;
    private VoteMapper&MockObject $votes;
    private DeckService $service;
    /** @var list<array{int,int}> updateAtVersion calls: id, base version */
    private array $claims = [];
    private bool $claimWins = true;
    private int $updates = 0;
    private array $params = [];
    private string $uid = 'bob';

    protected function setUp(): void {
        $this->poll = new Poll();
        $this->poll->setId(7);
        $this->poll->setRoomId(1);
        $this->poll->setType('choice');
        $this->poll->setQuestion('Capital?');
        $this->poll->setOptions(json_encode([['id' => 'A1', 'label' => 'Berlin'], ['id' => 'A2', 'label' => 'Bonn']]));
        $this->poll->setCorrectOption('A1');
        $this->poll->setTimeLimit(20);
        $this->poll->setVersion(3);
        $this->poll->setUpdatedBy('carol');
        $this->poll->setUpdatedAt(4000);
        $this->poll->resetUpdatedFields();

        $this->polls = $this->createMock(PollMapper::class);
        $this->polls->method('find')->willReturnCallback(fn (): Poll => $this->poll);
        $this->polls->method('update')->willReturnCallback(function (Poll $p): Poll {
            $this->updates++;
            return $p;
        });
        $this->polls->method('updateAtVersion')->willReturnCallback(function (Poll $p, int $base): ?Poll {
            $this->claims[] = [$p->getId(), $base];
            if (!$this->claimWins) {
                return null;
            }
            $this->updates++;
            return $p;
        });
        $this->votes = $this->createMock(VoteMapper::class);

        $codes = $this->createMock(CodeGenerator::class);
        $n = 0;
        $codes->method('optionId')->willReturnCallback(static function () use (&$n): string {
            return 'N' . (++$n);
        });
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(5000);
        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnArgument(0);
        $users = $this->createMock(IUserManager::class);
        $users->method('getDisplayName')->willReturnCallback(static fn (string $uid): ?string => ['carol' => 'Carol Krause', 'bob' => 'Bob'][$uid] ?? null);

        $this->service = (new \ReflectionClass(DeckService::class))->newInstanceWithoutConstructor();
        foreach ([
            'pollMapper' => $this->polls,
            'voteMapper' => $this->votes,
            'codeGenerator' => $codes,
            'timeFactory' => $time,
            'l10n' => $l10n,
            'limits' => new Limits($this->createMock(IAppConfig::class)),
            'users' => $users,
        ] as $name => $value) {
            (new ReflectionProperty(DeckService::class, $name))->setValue($this->service, $value);
        }
    }

    // ── DeckService ──────────────────────────────────────────────────────────

    public function testAStaleVersionIsRefusedAndNothingIsWritten(): void {
        $this->votes->expects($this->never())->method('deleteByPoll');
        try {
            $this->service->updatePoll($this->room(), 7, $this->data(question: 'Capital of Germany?'), 'bob', 2);
            $this->fail('a stale version must be refused');
        } catch (EditConflictException $e) {
            $this->assertSame($this->poll, $e->current);
            $this->assertSame('Carol Krause', $e->updatedBy);
            $this->assertSame(['question'], $e->fields);
            $body = $e->body(['id' => 7]);
            $this->assertTrue($body['conflict']);
            $this->assertSame(['id' => 7], $body['current']);
            $this->assertSame(4000, $body['updatedAt']);
            $this->assertSame('Carol Krause', $body['updatedBy']);
        }
        $this->assertSame(0, $this->updates);
        $this->assertSame([], $this->claims);
        $this->assertSame('Capital?', $this->poll->getQuestion());
        $this->assertSame(3, $this->poll->getVersion());
    }

    public function testTheLoadedVersionSavesAndCountsUp(): void {
        $saved = $this->service->updatePoll($this->room(), 7, $this->data(question: 'New?'), 'bob', 3);
        $this->assertSame([[7, 3]], $this->claims);
        $this->assertSame(1, $this->updates);
        $this->assertSame(4, $saved->getVersion());
        $this->assertSame('bob', $saved->getUpdatedBy());
        $this->assertSame(5000, $saved->getUpdatedAt());
        $this->assertSame('New?', $saved->getQuestion());
    }

    public function testWithoutAVersionTheLastSaveWinsAsBefore(): void {
        $saved = $this->service->updatePoll($this->room(), 7, $this->data(question: 'New?'), 'bob');
        $this->assertSame([], $this->claims);
        $this->assertSame(4, $saved->getVersion());
        $this->assertSame('bob', $saved->getUpdatedBy());
    }

    public function testOfTwoSavesOfTheSameVersionTheSecondIsRefused(): void {
        // Both read version 3; the other one took 4 first (updateAtVersion: 0 rows, nothing written).
        $this->claimWins = false;
        $this->votes->expects($this->never())->method('deleteByPoll');
        $this->expectException(EditConflictException::class);
        try {
            $this->service->updatePoll($this->room(), 7, $this->data(question: 'Mine?'), 'bob', 3);
        } finally {
            $this->assertSame(0, $this->updates);
        }
    }

    public function testFieldsNameOnlyWhatDiffers(): void {
        // the same content: new option ids do not count as a change
        $this->assertSame([], $this->conflictFields($this->data()));
        $this->assertSame(['question'], $this->conflictFields($this->data(question: 'Other?')));
        $this->assertSame(['solution', 'time'], $this->conflictFields($this->data(correct: 1, time: 30)));
        $this->assertSame(['answers'], $this->conflictFields($this->data(options: ['Berlin', 'Köln'])));
        $this->assertSame(['type', 'answers', 'solution', 'time'], $this->conflictFields(['type' => 'number', 'question' => 'Capital?', 'target' => 3]));
        $this->assertSame(['explanation'], $this->conflictFields($this->data() + ['explanation' => 'Since 1990.']));
    }

    public function testTheStampGoesToOwnerAndColleagueButNeverToThePublic(): void {
        $owner = $this->service->ownerPoll($this->poll);
        $this->assertSame(3, $owner['version']);
        $this->assertSame('Carol Krause', $owner['updatedBy']);
        $this->assertSame(4000, $owner['updatedAt']);
        $colleague = ShareService::sharedPoll($owner);
        $this->assertSame('Carol Krause', $colleague['updatedBy']);

        $public = $this->poll->jsonSerialize();
        foreach (['version', 'updatedBy', 'updatedAt'] as $key) {
            $this->assertArrayNotHasKey($key, $public);
        }
        $this->assertStringNotContainsString('carol', strtolower((string)json_encode($public)));
    }

    public function testAnUnknownEditorIsNullLikeNoneNeverItsRawId(): void {
        // A deleted account (or one Pulse never heard of): its id is not shown,
        // the client says "Someone".
        $this->poll->setUpdatedBy('gone');
        $this->assertNull($this->service->ownerPoll($this->poll)['updatedBy']);
        $this->poll->setUpdatedBy(null);
        $this->assertNull($this->service->ownerPoll($this->poll)['updatedBy']);
    }

    // ── Controllers ──────────────────────────────────────────────────────────

    public function testTheOwnerGets409WithTheCurrentQuestion(): void {
        $this->params = $this->data(question: 'Mine?') + ['version' => 2];
        $res = $this->ownerController()->updatePoll('ABCDEF', 7);
        $this->assertSame(Http::STATUS_CONFLICT, $res->getStatus());
        $data = $res->getData();
        $this->assertTrue($data['conflict']);
        $this->assertSame('Capital?', $data['current']['question']);
        $this->assertSame(3, $data['current']['version']);
        $this->assertSame('A1', $data['current']['correctOption'], 'the owner view');
        $this->assertSame('Carol Krause', $data['updatedBy']);
        $this->assertSame(['question'], $data['fields']);
        $this->assertSame(0, $this->updates);
    }

    public function testTheOwnerSavesWithTheCurrentVersion(): void {
        $this->params = $this->data(question: 'Mine?') + ['version' => '3'];
        $res = $this->ownerController()->updatePoll('ABCDEF', 7);
        $this->assertSame(Http::STATUS_OK, $res->getStatus());
        $this->assertSame(4, $res->getData()['version']);
        $this->assertSame('Bob', $res->getData()['updatedBy'], 'the saving account');
    }

    public function testAVersionThatIsNoNumberIs400(): void {
        foreach (['x', ['3'], '1e100'] as $bad) {
            $this->params = $this->data() + ['version' => $bad];
            $this->assertSame(Http::STATUS_BAD_REQUEST, $this->ownerController()->updatePoll('ABCDEF', 7)->getStatus(), var_export($bad, true));
        }
        $this->assertSame(0, $this->updates);
    }

    public function testAColleagueWithEditGetsTheSame409InColleagueForm(): void {
        $this->poll->setType('text');
        $this->poll->setOptions('[]');
        $this->poll->setCorrectOption('');
        $this->poll->setAnswerKey(json_encode(['accepted' => ['Paris', 'Paname'], 'rejected' => ['Lyon'], 'graded' => ['Paname']]));
        $this->params = ['type' => 'text', 'question' => 'Capital?', 'answers' => ['Paris', 'Lutèce'], 'timeLimit' => 20, 'version' => 1];

        $res = $this->colleagueController('edit')->updatePoll(5, 7);

        $this->assertSame(Http::STATUS_CONFLICT, $res->getStatus());
        $data = $res->getData();
        $this->assertTrue($data['conflict']);
        $this->assertSame(['Paris'], $data['current']['answerKey']['accepted'], 'no participant answers for a colleague');
        $this->assertArrayNotHasKey('rejected', $data['current']['answerKey']);
        $this->assertSame(['solution'], $data['fields']);
        $this->assertStringNotContainsString('ABCDEF', (string)json_encode($data), 'no room code');
        $this->assertSame(0, $this->updates);
    }

    public function testAColleagueWithEditSavesTheCurrentVersion(): void {
        $this->params = $this->data(question: 'Mine?') + ['version' => 3];
        $res = $this->colleagueController('edit')->updatePoll(5, 7);
        $this->assertSame(Http::STATUS_OK, $res->getStatus());
        $this->assertSame(4, $res->getData()['version']);
        $this->assertSame('bob', $this->poll->getUpdatedBy());
    }

    public function testAColleagueWithUseStaysForbidden(): void {
        $this->params = $this->data() + ['version' => 3];
        $this->assertSame(Http::STATUS_FORBIDDEN, $this->colleagueController('use')->updatePoll(5, 7)->getStatus());
        $this->assertSame(0, $this->updates);
    }

    // ── Deleted account ──────────────────────────────────────────────────────

    public function testADeletedAccountLeavesNoIdInTheStamps(): void {
        $polls = $this->createMock(PollMapper::class);
        $polls->expects($this->once())->method('forgetEditor')->with('carol');
        $rooms = $this->createMock(RoomMapper::class);
        $rooms->method('findByOwner')->willReturn([]);
        $listener = new UserDeletedListener($rooms, $this->createMock(RoomService::class), $this->createMock(LoggerInterface::class), null, $polls);
        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturn('carol');
        $listener->handle(new UserDeletedEvent($user));
    }

    public function testAFailingCleanupDoesNotEscape(): void {
        $polls = $this->createMock(PollMapper::class);
        $polls->method('forgetEditor')->willThrowException(new \RuntimeException('db'));
        $rooms = $this->createMock(RoomMapper::class);
        $rooms->expects($this->once())->method('findByOwner')->willReturn([]);
        $listener = new UserDeletedListener($rooms, $this->createMock(RoomService::class), $this->createMock(LoggerInterface::class), null, $polls);
        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturn('carol');
        $listener->handle(new UserDeletedEvent($user));
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /** @return list<string> */
    private function conflictFields(array $data): array {
        try {
            $this->service->updatePoll($this->room(), 7, $data, 'bob', 0);
        } catch (EditConflictException $e) {
            return $e->fields;
        }
        $this->fail('expected a conflict');
    }

    private function data(string $question = 'Capital?', int $correct = 0, int $time = 20, array $options = ['Berlin', 'Bonn']): array {
        return ['type' => 'choice', 'question' => $question, 'options' => $options, 'correctIndex' => $correct, 'timeLimit' => $time];
    }

    private function room(): Room {
        $room = new Room();
        $room->setId(1);
        $room->setCode('ABCDEF');
        $room->setMode('quiz');
        $room->setOwnerUid('alice');
        return $room;
    }

    private function request(): IRequest {
        $request = $this->createMock(IRequest::class);
        $request->method('getParam')->willReturnCallback(
            fn (string $key, mixed $default = null): mixed => array_key_exists($key, $this->params) ? $this->params[$key] : $default,
        );
        return $request;
    }

    private function session(): IUserSession {
        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturnCallback(fn (): string => $this->uid);
        $session = $this->createMock(IUserSession::class);
        $session->method('getUser')->willReturn($user);
        return $session;
    }

    private function l10n(): IL10N {
        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnArgument(0);
        return $l10n;
    }

    private function ownerController(): RoomApiController {
        $rooms = $this->createMock(RoomService::class);
        $rooms->method('getOwnedRoom')->willReturnCallback(fn (): Room => $this->room());
        return new RoomApiController(
            $this->request(),
            $this->session(),
            $rooms,
            $this->service,
            $this->createMock(\OCA\Pulse\Service\StateService::class),
            $this->createMock(\OCA\Pulse\Service\VoteService::class),
            $this->createMock(\OCA\Pulse\Service\DemoService::class),
            $this->createMock(PollImageService::class),
            $this->l10n(),
            $this->createMock(PaceService::class),
            $this->createMock(\OCA\Pulse\Service\PaceStateService::class),
            $this->createMock(RoomMapper::class),
            $this->createMock(ITimeFactory::class),
            $this->createMock(ILimiter::class),
            new Limits($this->createMock(IAppConfig::class)),
            $this->createMock(\OCA\Pulse\Service\FilesExportService::class),
        );
    }

    private function colleagueController(string $access): ShareApiController {
        $shares = $this->createMock(ShareService::class);
        $shares->method('sharedRoom')->willReturnCallback(function (int $id) use ($access): array {
            if ($id !== 5) {
                throw new DoesNotExistException('none');
            }
            return [$this->room(), $access];
        });
        $votes = new ReflectionProperty(DeckService::class, 'voteMapper');
        $votes->getValue($this->service)->method('countByPoll')->willReturn(0);
        return new ShareApiController(
            $this->request(),
            $this->session(),
            $shares,
            $this->createMock(RoomService::class),
            $this->service,
            $this->createMock(PollImageService::class),
            $this->createMock(PaceService::class),
            $this->createMock(RoomMapper::class),
            $this->createMock(ITimeFactory::class),
            $this->createMock(ILimiter::class),
            new Limits($this->createMock(IAppConfig::class)),
            $this->l10n(),
        );
    }
}
