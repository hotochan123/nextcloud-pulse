<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Controller\RoomApiController;
use OCA\Pulse\Controller\ShareApiController;
use OCA\Pulse\Db\Poll;
use OCA\Pulse\Db\Room;
use OCA\Pulse\Db\RoomMapper;
use OCA\Pulse\Service\DeckService;
use OCA\Pulse\Service\Limits;
use OCA\Pulse\Service\NotOwnerException;
use OCA\Pulse\Service\PaceService;
use OCA\Pulse\Service\PollImageService;
use OCA\Pulse\Service\RoomService;
use OCA\Pulse\Service\ShareService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Security\RateLimiting\ILimiter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The routes of a shared deck: who gets what. A stranger gets 404 on every
 * route of the room (the owner's by code and the colleague's by id), a
 * colleague with "use" 403 on every editing route, and nothing a colleague
 * receives carries the room code or the owner's participants' answers.
 */
#[CoversClass(ShareApiController::class)]
class ShareApiControllerTest extends TestCase {
    /** uid => right on room 5 */
    private array $access = ['bob' => 'edit', 'carol' => 'use'];
    private string $uid = 'bob';
    private array $params = [];
    /** @var list<array{string, bool}> duplicateRoom calls: uid, forColleague */
    private array $copies = [];
    private int $added = 0;

    /** Editing routes and their arguments (room 5, question 9). */
    public static function editRoutes(): array {
        return [
            'addPoll' => ['addPoll', [5]],
            'updatePoll' => ['updatePoll', [5, 9]],
            'deletePoll' => ['deletePoll', [5, 9]],
            'reorder' => ['reorder', [5]],
            'uploadImage' => ['uploadImage', [5, 9]],
            'deleteImage' => ['deleteImage', [5, 9]],
        ];
    }

    /** Every route of a shared deck, editing or not. */
    public static function colleagueRoutes(): array {
        return self::editRoutes() + [
            'show' => ['show', [5]],
            'copy' => ['copy', [5]],
            'showImage' => ['showImage', [5, 9]],
        ];
    }

    #[DataProvider('colleagueRoutes')]
    public function testAStrangerGetsNotFoundOnEveryColleagueRoute(string $action, array $args): void {
        $this->uid = 'dave';
        $res = $this->controller()->$action(...$args);
        $this->assertSame(Http::STATUS_NOT_FOUND, $res->getStatus());
        $this->assertSame([], $this->copies);
        $this->assertSame(0, $this->added);
    }

    #[DataProvider('editRoutes')]
    public function testUseMayNotEdit(string $action, array $args): void {
        $this->uid = 'carol';
        $res = $this->controller()->$action(...$args);
        $this->assertSame(Http::STATUS_FORBIDDEN, $res->getStatus());
        $this->assertSame(0, $this->added);
    }

    public function testEditAddsAQuestionAndTheAnswerCarriesNoRejectedAnswers(): void {
        $this->params = ['type' => 'text', 'question' => 'Capital?', 'answers' => ['Paris']];
        $res = $this->controller()->addPoll(5);
        $this->assertSame(Http::STATUS_CREATED, $res->getStatus());
        $this->assertSame(1, $this->added);
        $data = $res->getData();
        $this->assertSame(['accepted' => ['Paris']], $data['answerKey']);
        $this->assertStringNotContainsString('ABCDEF', (string)json_encode($data));
    }

    public function testBothRightsMayCopyAndTheCopyIsMarkedForAColleague(): void {
        foreach (['bob', 'carol'] as $uid) {
            $this->uid = $uid;
            $this->assertSame(Http::STATUS_CREATED, $this->controller()->copy(5)->getStatus());
        }
        $this->assertSame([['bob', true], ['carol', true]], $this->copies);
    }

    public static function ownerRoutes(): array {
        return [
            'index' => ['index', ['ABCDEF']],
            'create' => ['create', ['ABCDEF']],
            'update' => ['update', ['ABCDEF', 1]],
            'destroy' => ['destroy', ['ABCDEF', 1]],
        ];
    }

    #[DataProvider('ownerRoutes')]
    public function testOnlyTheOwnerManagesShares(string $action, array $args): void {
        // bob may edit the deck, but the shares stay the owner's
        $this->params = ['type' => 'user', 'with' => 'dave', 'permission' => 'edit'];
        $res = $this->controller()->$action(...$args);
        $this->assertSame(Http::STATUS_NOT_FOUND, $res->getStatus());
    }

    public function testTheModeratorControllerKnowsNothingOfShares(): void {
        // Results, CSV, run control and settings stay owner-only: the
        // moderator API loads rooms only through getOwnedRoom and never
        // asks ShareService. A colleague's request with the code is a 404 there.
        $source = (string)file_get_contents(dirname(__DIR__, 2) . '/lib/Controller/RoomApiController.php');
        $this->assertStringNotContainsString('ShareService', $source);
        $this->assertStringNotContainsString('sharedRoom', $source);
    }

    public function testEveryPollFieldIsPassedOn(): void {
        // the colleague's editor sends the same fields as the owner's
        $this->params = array_fill_keys(RoomApiController::POLL_FIELDS, 'x');
        $seen = null;
        $deck = $this->createMock(DeckService::class);
        $deck->method('addPoll')->willReturnCallback(function (Room $r, array $data) use (&$seen): Poll {
            $seen = $data;
            return $this->poll();
        });
        $deck->method('ownerPoll')->willReturn(['answerKey' => []]);
        $this->controller($deck)->addPoll(5);
        $this->assertSame(RoomApiController::POLL_FIELDS, array_keys($seen));
    }

    public static function destructiveRoutes(): array {
        return ['updatePoll' => ['updatePoll', 'updatePoll'], 'deletePoll' => ['deletePoll', 'deletePoll']];
    }

    #[DataProvider('destructiveRoutes')]
    public function testAColleagueNeverTakesTheOwnersAnswersAlong(string $action, string $write): void {
        // An edit or delete wipes the question's votes and restarts a running
        // one (security audit 2026-12, L10): checked first, 409, nothing written.
        $this->params = ['type' => 'text', 'question' => 'Capital?'];
        $deck = $this->createMock(DeckService::class);
        $deck->expects($this->once())->method('assertColleagueMayChange')->with($this->anything(), 9)
            ->willThrowException(new \OCA\Pulse\Service\ConflictException('This question already has answers in the owner\'s room. Copy the deck to change it.'));
        $deck->expects($this->never())->method($write);

        $res = $this->controller($deck)->$action(5, 9);

        $this->assertSame(Http::STATUS_CONFLICT, $res->getStatus());
        $this->assertStringContainsString('Copy the deck', $res->getData()['message']);
    }

    // ── Helpers ────────────────────────────────────────────────────────────

    private function poll(): Poll {
        $poll = new Poll();
        $poll->setId(9);
        $poll->setRoomId(5);
        $poll->setType('text');
        $poll->setQuestion('Capital?');
        $poll->setAnswerKey(json_encode(['accepted' => ['Paris'], 'rejected' => ['Lyon']]));
        return $poll;
    }

    private function controller(?DeckService $deck = null): ShareApiController {
        $room = new Room();
        $room->setId(5);
        $room->setCode('ABCDEF');
        $room->setOwnerUid('alice');
        $room->setTouchedAt(1_800_000_000);

        $request = $this->createMock(IRequest::class);
        $request->method('getParam')->willReturnCallback(fn (string $k, $d = null) => $this->params[$k] ?? $d);
        $request->method('getUploadedFile')->willReturn(null);

        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturnCallback(fn (): string => $this->uid);
        $session = $this->createMock(IUserSession::class);
        $session->method('getUser')->willReturn($user);

        $shares = $this->createMock(ShareService::class);
        $shares->method('sharedRoom')->willReturnCallback(function (int $id) use ($room): array {
            $access = $this->access[$this->uid] ?? null;
            if ($id !== 5 || $access === null) {
                throw new DoesNotExistException('none');
            }
            return [$room, $access];
        });
        $shares->method('sharedView')->willReturn(['id' => 5]);
        $shares->method('listForRoom')->willReturn([]);

        $rooms = $this->createMock(RoomService::class);
        $rooms->method('getOwnedRoom')->willReturnCallback(function (string $code, string $uid) use ($room): Room {
            if ($uid !== 'alice') {
                throw new NotOwnerException();
            }
            return $room;
        });
        $rooms->method('duplicateRoom')->willReturnCallback(function (Room $src, string $uid, bool $forColleague) use ($room): Room {
            $this->copies[] = [$uid, $forColleague];
            return $room;
        });

        if ($deck === null) {
            $deck = $this->createMock(DeckService::class);
            $deck->method('addPoll')->willReturnCallback(function (): Poll {
                $this->added++;
                return $this->poll();
            });
            $deck->method('updatePoll')->willReturnCallback(fn (): Poll => $this->poll());
            $deck->method('requirePollInRoom')->willReturnCallback(fn (): Poll => $this->poll());
            $deck->method('ownerPoll')->willReturnCallback(static fn (Poll $p): array => $p->jsonSerialize() + ['answerKey' => $p->getAnswerKeyArray()]);
            $deck->method('deck')->willReturn([]);
            $deck->method('roomView')->willReturn(['code' => 'NEWONE']);
        }

        $clock = $this->createMock(ITimeFactory::class);
        $clock->method('getTime')->willReturn(1_800_000_000);
        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnCallback(static fn (string $text, array $p = []): string => vsprintf($text, $p));

        return new ShareApiController(
            $request,
            $session,
            $shares,
            $rooms,
            $deck,
            $this->createMock(PollImageService::class),
            $this->createMock(PaceService::class),
            $this->createMock(RoomMapper::class),
            $clock,
            $this->createMock(ILimiter::class),
            $this->createMock(Limits::class),
            $l10n,
        );
    }
}
