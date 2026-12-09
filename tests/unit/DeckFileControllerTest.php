<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Controller\DeckFileController;
use OCA\Pulse\Db\Room;
use OCA\Pulse\Db\RoomMapper;
use OCA\Pulse\Service\ConflictException;
use OCA\Pulse\Service\DeckExchangeService;
use OCA\Pulse\Service\DeckService;
use OCA\Pulse\Service\FilesExportService;
use OCA\Pulse\Service\Limits;
use OCA\Pulse\Service\NotOwnerException;
use OCA\Pulse\Service\PaceService;
use OCA\Pulse\Service\RoomService;
use OCA\Pulse\Service\ShareService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Security\RateLimiting\ILimiter;
use OCP\Security\RateLimiting\IRateLimitExceededException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Who may export and import a deck file: the owner by code (someone else's
 * room is a 404 like an unknown code), a colleague with either right by the
 * share's id (the file name never shows the code); importing into a deck:
 * the owner by code, a colleague with "edit" by the share's id ("use" is a
 * 403 before the file is read). Preview and import are rate-limited.
 */
#[CoversClass(DeckFileController::class)]
class DeckFileControllerTest extends TestCase {

    private string $uid = 'alice';
    /** uid => right on room 5 */
    private array $access = ['carol' => 'use', 'dave' => 'edit'];
    private bool $limited = false;
    private array $imported = [];
    private ?string $withCode = null;
    private array $params = [];
    private string $mode = 'quiz';
    private ?string $exported = null;
    private ?string $savedFormat = null;
    private ?int $previewTarget = null;
    private int $sourceReads = 0;
    /** what importInto returns as its polls */
    private array $importedPolls = [];

    public function testOwnerExportsByCode(): void {
        $r = $this->controller()->export('ABCDEF');
        $this->assertInstanceOf(DataDownloadResponse::class, $r);
        $this->assertSame('1', $this->withCode);
    }

    public function testSomeoneElsesRoomIsNotFound(): void {
        $this->uid = 'bob';
        $this->assertSame(404, $this->controller()->export('ABCDEF')->getStatus());
        $this->assertSame(404, $this->controller()->saveToFiles('ABCDEF')->getStatus());
        $this->assertSame(404, $this->controller()->importInto('ABCDEF')->getStatus());
        $this->assertSame([], $this->imported);
    }

    public function testColleaguesWithEitherRightExportWithoutTheCode(): void {
        foreach (['carol', 'dave'] as $uid) {
            $this->uid = $uid;
            $this->withCode = null;
            $r = $this->controller()->exportShared(5);
            $this->assertInstanceOf(DataDownloadResponse::class, $r, $uid);
            $this->assertSame('0', $this->withCode);
        }
        $this->uid = 'bob';
        $this->assertSame(404, $this->controller()->exportShared(5)->getStatus());
    }

    public function testColleagueCannotImportByTheOwnersCode(): void {
        $this->uid = 'dave';
        $this->assertSame(404, $this->controller()->importInto('ABCDEF')->getStatus());
        $this->assertSame([], $this->imported);
    }

    public function testEditorImportsIntoTheSharedDeck(): void {
        $this->uid = 'dave';
        $r = $this->controller()->importShared(5);
        $this->assertSame(201, $r->getStatus());
        $this->assertSame(['ABCDEF'], $this->imported);
    }

    public function testUserWithUseOnlyIs403AndTheFileIsNotRead(): void {
        $this->uid = 'carol';
        $r = $this->controller()->importShared(5);
        $this->assertSame(403, $r->getStatus());
        $this->assertSame(['message' => 'You may use this deck, but not edit it.'], $r->getData());
        $this->params = ['sharedId' => '5'];
        $this->assertSame(403, $this->controller()->preview()->getStatus());
        $this->assertSame([], $this->imported);
        $this->assertSame(0, $this->sourceReads);
    }

    public function testNoShareOrUnknownIdIs404AndTheFileIsNotRead(): void {
        foreach (['bob', 'alice'] as $uid) { // alice owns room 5 but has no share on it
            $this->uid = $uid;
            $this->assertSame(404, $this->controller()->importShared(5)->getStatus(), $uid);
            $this->params = ['sharedId' => '5'];
            $this->assertSame(404, $this->controller()->preview()->getStatus(), $uid);
            $this->params = [];
        }
        $this->uid = 'dave';
        $this->assertSame(404, $this->controller()->importShared(6)->getStatus());
        foreach (['6', 'abc', '-1', '1e30'] as $bad) {
            $this->params = ['sharedId' => $bad];
            $this->assertSame(404, $this->controller()->preview()->getStatus(), $bad);
        }
        $this->assertSame([], $this->imported);
        $this->assertSame(0, $this->sourceReads);
    }

    public function testEditorPreviewsAgainstTheSharedDeck(): void {
        $this->uid = 'dave';
        $this->params = ['sharedId' => '5'];
        $this->assertSame(200, $this->controller()->preview()->getStatus());
        $this->assertSame(5, $this->previewTarget);
        $this->params = [];
        $this->controller()->preview();
        $this->assertSame(0, $this->previewTarget);
    }

    public function testEditorOnAnOpenSelfPacedDeckIs409AndNothingImported(): void {
        $this->uid = 'dave';
        $r = $this->controller(selfOpen: true)->importShared(5);
        $this->assertSame(409, $r->getStatus());
        $this->assertSame([], $this->imported);
        $this->limited = true;
        $this->assertSame(429, $this->controller()->importShared(5)->getStatus());
        $this->assertSame([], $this->imported);
    }

    public function testEditorGetsTheQuestionsAsAColleagueSeesThem(): void {
        $this->uid = 'dave';
        $this->importedPolls = [new \OCA\Pulse\Db\Poll()];
        $data = $this->controller()->importShared(5)->getData();
        $this->assertSame(1, count($data['polls']));
        $poll = $data['polls'][0];
        $this->assertSame('active', $poll['status']);
        $this->assertSame(0, $poll['startedAt']);
        $this->assertSame(['accepted' => ['yes']], $poll['answerKey']);
        $this->assertStringNotContainsString('ABCDEF', json_encode($data));
    }

    public function testOwnerImportsIntoTheDeck(): void {
        $r = $this->controller()->importInto('ABCDEF');
        $this->assertSame(201, $r->getStatus());
        $this->assertSame(['ABCDEF'], $this->imported);
    }

    public function testOpenSelfPacedDeckIs409AndNothingImported(): void {
        $r = $this->controller(selfOpen: true)->importInto('ABCDEF');
        $this->assertSame(409, $r->getStatus());
        $this->assertSame([], $this->imported);
    }

    public function testRateLimitIs429(): void {
        $this->limited = true;
        $this->assertSame(429, $this->controller()->preview()->getStatus());
        $this->assertSame(429, $this->controller()->importRoom()->getStatus());
        $this->assertSame(429, $this->controller()->importInto('ABCDEF')->getStatus());
        $this->assertSame([], $this->imported);
    }

    public function testNotADeckIs400(): void {
        $r = $this->controller(bad: true)->preview();
        $this->assertSame(400, $r->getStatus());
        $this->assertSame(['message' => 'This is not a Pulse deck file.'], $r->getData());
    }

    public function testTemplateDownloads(): void {
        $c = $this->controller();
        $csv = $c->template('csv');
        $this->assertInstanceOf(DataDownloadResponse::class, $csv);
        $this->assertStringContainsString('pulse-questions.csv', self::headers($csv)['Content-Disposition']);
        $this->assertStringStartsWith('text/csv', self::headers($csv)['Content-Type']);
        $this->assertStringStartsWith("\xEF\xBB\xBFQuestion;\"Option A\"", $csv->render());
        $xlsx = $c->template('xlsx');
        $this->assertStringContainsString('pulse-questions.xlsx', self::headers($xlsx)['Content-Disposition']);
        $this->assertStringStartsWith('PK', $xlsx->render());
        $this->assertSame(404, $c->template('ods')->getStatus());
    }

    public function testMoodleExportForQuizRoomsOnlyWithTheSameRights(): void {
        $this->params = ['format' => 'moodle'];
        $r = $this->controller()->export('ABCDEF');
        $this->assertInstanceOf(DataDownloadResponse::class, $r);
        $this->assertSame('moodle', $this->exported);
        $this->assertStringStartsWith('application/xml', self::headers($r)['Content-Type']);
        $this->assertStringContainsString('x.xml', self::headers($r)['Content-Disposition']);
        $this->assertSame('<quiz/>', $r->render());

        $saved = $this->controller()->saveToFiles('ABCDEF');
        $this->assertSame(201, $saved->getStatus());
        $this->assertSame('moodle', $this->savedFormat);
        $this->assertSame('/Pulse/x.xml', $saved->getData()['path']);

        $this->uid = 'carol';
        $this->assertInstanceOf(DataDownloadResponse::class, $this->controller()->exportShared(5));
        $this->assertSame(201, $this->controller()->saveSharedToFiles(5)->getStatus());
        $this->assertSame('0', $this->withCode);
        $this->uid = 'bob';
        $this->assertSame(404, $this->controller()->export('ABCDEF')->getStatus());
        $this->assertSame(404, $this->controller()->exportShared(5)->getStatus());

        $this->uid = 'alice';
        $this->mode = 'poll';
        $this->exported = null;
        $refused = $this->controller()->export('ABCDEF');
        $this->assertSame(409, $refused->getStatus());
        $this->assertSame(['message' => 'Moodle XML export is only for quiz rooms.'], $refused->getData());
        $this->assertNull($this->exported);

        // without a format (or an unknown one) Pulse's own file as before
        foreach ([[], ['format' => 'docx']] as $params) {
            $this->params = $params;
            $plain = $this->controller()->export('ABCDEF');
            $this->assertSame('pulse', $this->exported);
            $this->assertStringStartsWith('application/zip', self::headers($plain)['Content-Type']);
        }
    }

    /** The headers a response set itself (getHeaders() would ask the server for more). */
    private static function headers(\OCP\AppFramework\Http\Response $r): array {
        return (array)\Closure::bind(fn () => $this->headers, $r, \OCP\AppFramework\Http\Response::class)();
    }

    private function controller(bool $bad = false, bool $selfOpen = false): DeckFileController {
        $room = new Room();
        $room->setId(5);
        $room->setCode('ABCDEF');
        $room->setOwnerUid('alice');
        $room->setMode($this->mode);
        $room->setTouchedAt(1_800_000_000);
        if ($selfOpen) {
            $room->setPace('self');
        }
        $pace = $this->createMock(PaceService::class);
        $pace->method('locked')->willReturnCallback(fn (Room $r, callable $fn) => $fn($r));
        $pace->method('assertDeckEditable')->willReturnCallback(static function () use ($selfOpen): void {
            if ($selfOpen) {
                throw new ConflictException('The questions are locked.');
            }
        });

        $request = $this->createMock(IRequest::class);
        $request->method('getParam')->willReturnCallback(fn (string $k) => $this->params[$k] ?? null);
        $request->method('getUploadedFile')->willReturn(null);

        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturnCallback(fn (): string => $this->uid);
        $session = $this->createMock(IUserSession::class);
        $session->method('getUser')->willReturn($user);

        $exchange = $this->createMock(DeckExchangeService::class);
        $exchange->method('export')->willReturnCallback(function (Room $r, string $format = 'pulse'): string {
            if ($format === 'moodle' && $r->getMode() !== 'quiz') {
                throw new ConflictException('Moodle XML export is only for quiz rooms.');
            }
            $this->exported = $format;
            return $format === 'moodle' ? '<quiz/>' : 'PK';
        });
        $exchange->method('source')->willReturnCallback(function () use ($bad): string {
            $this->sourceReads++;
            if ($bad) {
                throw new \InvalidArgumentException('This is not a Pulse deck file.');
            }
            return 'BYTES';
        });
        $exchange->method('preview')->willReturnCallback(function (string $bytes, ?Room $target): array {
            $this->previewTarget = $target?->getId() ?? 0;
            return ['questions' => []];
        });
        $exchange->method('importInto')->willReturnCallback(function (Room $r): array {
            $this->imported[] = $r->getCode();
            return ['polls' => $this->importedPolls, 'added' => count($this->importedPolls), 'skipped' => [], 'imagesSkipped' => 0];
        });
        $deck = $this->createMock(DeckService::class);
        $deck->method('ownerPoll')->willReturn(['id' => 9, 'status' => 'closed', 'startedAt' => 1_800_000_000, 'answerKey' => ['accepted' => ['yes'], 'rejected' => ['no']]]);

        $rooms = $this->createMock(RoomService::class);
        $rooms->method('getOwnedRoom')->willReturnCallback(function (string $code, string $uid) use ($room): Room {
            if ($uid !== 'alice') {
                throw new NotOwnerException();
            }
            return $room;
        });
        $shares = $this->createMock(ShareService::class);
        $shares->method('sharedRoom')->willReturnCallback(function (int $id) use ($room): array {
            $access = $this->access[$this->uid] ?? null;
            if ($id !== 5 || $access === null) {
                throw new DoesNotExistException('none');
            }
            return [$room, $access];
        });
        $files = $this->createMock(FilesExportService::class);
        $files->method('deckFileName')->willReturnCallback(function (Room $r, bool $withCode, string $format = 'pulse'): string {
            $this->withCode = $withCode ? '1' : '0';
            return $format === 'moodle' ? 'x.xml' : 'x.pulse';
        });
        $files->method('saveDeck')->willReturnCallback(function (Room $r, string $uid, string $content, bool $withCode, string $format = 'pulse'): array {
            $this->savedFormat = $format;
            return ['fileId' => 1, 'name' => 'x', 'path' => '/Pulse/x' . ($format === 'moodle' ? '.xml' : '.pulse')];
        });

        $limiter = $this->createMock(ILimiter::class);
        $limiter->method('registerUserRequest')->willReturnCallback(function (): void {
            if ($this->limited) {
                throw new class('limited') extends \Exception implements IRateLimitExceededException {
                };
            }
        });
        $clock = $this->createMock(ITimeFactory::class);
        $clock->method('getTime')->willReturn(1_800_000_000);
        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnArgument(0);

        return new DeckFileController(
            $request,
            $session,
            $exchange,
            $deck,
            $rooms,
            $shares,
            $pace,
            $files,
            $this->createMock(RoomMapper::class),
            $clock,
            $limiter,
            $this->createMock(Limits::class),
            $l10n,
        );
    }
}
