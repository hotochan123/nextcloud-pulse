<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Controller;

use OCA\Pulse\AppInfo\Application;
use OCA\Pulse\Db\Poll;
use OCA\Pulse\Db\Room;
use OCA\Pulse\Db\RoomMapper;
use OCA\Pulse\Service\ConflictException;
use OCA\Pulse\Service\DeckExchangeService;
use OCA\Pulse\Service\DeckService;
use OCA\Pulse\Service\DeckSheet;
use OCA\Pulse\Service\FilesExportException;
use OCA\Pulse\Service\FilesExportService;
use OCA\Pulse\Service\Input;
use OCA\Pulse\Service\Limits;
use OCA\Pulse\Service\NotEditorException;
use OCA\Pulse\Service\NotOwnerException;
use OCA\Pulse\Service\PaceService;
use OCA\Pulse\Service\PollNotFoundException;
use OCA\Pulse\Service\RoomGoneException;
use OCA\Pulse\Service\RoomService;
use OCA\Pulse\Service\ShareService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Security\RateLimiting\ILimiter;
use OCP\Security\RateLimiting\IRateLimitExceededException;

/**
 * Deck files (DeckExchangeService): export a room's deck, preview a file and
 * import it as a new room or into a room's deck. Login required, CSRF on.
 *
 * Export: the owner by room code (someone else's room is a 404 like an
 * unknown code, as in RoomApiController), a colleague by the share's room id
 * with either right (the file name then never carries the code). Import into
 * a deck: the owner by code, a colleague with the right "edit" by the share's
 * room id ("use" is a 403, as on the colleague's other editing routes), both
 * under the same self-paced guard as adding a question. Preview and import
 * are rate-limited (each unpacks a file).
 */
class DeckFileController extends Controller {
    public function __construct(
        IRequest $request,
        private IUserSession $userSession,
        private DeckExchangeService $exchange,
        private DeckService $deckService,
        private RoomService $roomService,
        private ShareService $shares,
        private PaceService $paceService,
        private FilesExportService $filesExport,
        private RoomMapper $roomMapper,
        private ITimeFactory $timeFactory,
        private ILimiter $limiter,
        private Limits $limits,
        private IL10N $l10n,
    ) {
        parent::__construct(Application::APP_ID, $request);
    }

    // ── Export ──────────────────────────────────────────────────────────────

    #[NoAdminRequired]
    public function export(string $code): Response {
        return $this->guard(fn (): Response => $this->download($this->ownedRoom($code), true));
    }

    #[NoAdminRequired]
    public function saveToFiles(string $code): JSONResponse {
        if ($limited = $this->rateLimited(Limits::RATE_SAVE_FILE)) {
            return $limited;
        }
        return $this->guard(fn (): JSONResponse => $this->save($this->ownedRoom($code), true));
    }

    #[NoAdminRequired]
    public function exportShared(int $id): Response {
        return $this->guard(fn (): Response => $this->download($this->sharedRoom($id), false));
    }

    #[NoAdminRequired]
    public function saveSharedToFiles(int $id): JSONResponse {
        if ($limited = $this->rateLimited(Limits::RATE_SAVE_FILE)) {
            return $limited;
        }
        return $this->guard(fn (): JSONResponse => $this->save($this->sharedRoom($id), false));
    }

    private function download(Room $room, bool $withCode): Response {
        $format = $this->format();
        return new DataDownloadResponse(
            $this->exchange->export($room, $format),
            $this->filesExport->deckFileName($room, $withCode, $format),
            $format === 'moodle' ? 'application/xml' : 'application/zip',
        );
    }

    private function save(Room $room, bool $withCode): JSONResponse {
        $format = $this->format();
        try {
            return new JSONResponse($this->filesExport->saveDeck($room, $this->uid(), $this->exchange->export($room, $format), $withCode, $format), Http::STATUS_CREATED);
        } catch (FilesExportException $e) {
            return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
        }
    }

    /** The export format asked for: `moodle` (Moodle XML), anything else Pulse's own. */
    private function format(): string {
        return $this->request->getParam('format') === 'moodle' ? 'moodle' : 'pulse';
    }

    // ── Import ──────────────────────────────────────────────────────────────

    /**
     * Body: multipart `file` or `path` (in Files); optional `code` = the own
     * room the questions would go into, or (without a code) `sharedId` = a
     * deck shared with this account with the right "edit".
     */
    #[NoAdminRequired]
    public function preview(): JSONResponse {
        if ($limited = $this->rateLimited(Limits::RATE_IMPORT)) {
            return $limited;
        }
        return $this->guard(function (): JSONResponse {
            $code = $this->request->getParam('code');
            $sharedId = $this->request->getParam('sharedId');
            if (is_string($code) && $code !== '') {
                $target = $this->ownedRoom($code);
            } elseif ($sharedId !== null && $sharedId !== '') {
                $target = $this->editableSharedRoom(Input::int($sharedId) ?? 0);
            } else {
                $target = null;
            }
            return new JSONResponse($this->exchange->preview($this->source(), $target, $this->name()));
        });
    }

    /** Import as a new room. Body: the source and `pick` (indexes). */
    #[NoAdminRequired]
    public function importRoom(): JSONResponse {
        if ($limited = $this->rateLimited(Limits::RATE_IMPORT)) {
            return $limited;
        }
        return $this->guard(function (): JSONResponse {
            $result = $this->exchange->importAsRoom($this->source(), $this->pick(), $this->uid(), $this->name());
            $result['room'] = $this->deckService->roomView($result['room']);
            return new JSONResponse($result, Http::STATUS_CREATED);
        });
    }

    /** Add the picked questions of a file to an own room's deck. */
    #[NoAdminRequired]
    public function importInto(string $code): JSONResponse {
        if ($limited = $this->rateLimited(Limits::RATE_IMPORT)) {
            return $limited;
        }
        return $this->guard(function () use ($code): JSONResponse {
            $result = $this->importIntoRoom($this->ownedRoom($code));
            $result['polls'] = array_map(fn (Poll $p): array => $this->deckService->ownerPoll($p), $result['polls']);
            return new JSONResponse($result, Http::STATUS_CREATED);
        });
    }

    /**
     * Add the picked questions of a file to a deck shared with this account
     * with the right "edit". The file comes from the colleague's device or
     * own Files; images count against the owner's budget (as an upload by a
     * colleague does). The questions come back as a colleague sees them.
     */
    #[NoAdminRequired]
    public function importShared(int $id): JSONResponse {
        if ($limited = $this->rateLimited(Limits::RATE_IMPORT)) {
            return $limited;
        }
        return $this->guard(function () use ($id): JSONResponse {
            $result = $this->importIntoRoom($this->editableSharedRoom($id));
            $result['polls'] = array_map(fn (Poll $p): array => ShareService::sharedPoll($this->deckService->ownerPoll($p)), $result['polls']);
            return new JSONResponse($result, Http::STATUS_CREATED);
        });
    }

    /** importInto under the deck-change guard (self-paced: not while open). */
    private function importIntoRoom(Room $room): array {
        $bytes = $this->source();
        $pick = $this->pick();
        $name = $this->name();
        $run = fn (Room $r): array => $this->exchange->importInto($r, $bytes, $pick, $name);
        return PaceService::isSelf($room)
            ? $this->paceService->locked($room, function (Room $r) use ($run): array {
                $this->paceService->assertDeckEditable($r);
                return $run($r);
            })
            : $run($room);
    }

    private function source(): string {
        $upload = $this->request->getUploadedFile('file');
        return $this->exchange->source(is_array($upload) ? $upload : null, $this->request->getParam('path'), $this->uid());
    }

    /** The name of the file sent (title of a spreadsheet or GIFT deck). */
    private function name(): string {
        return DeckExchangeService::sourceName($this->request->getUploadedFile('file'), $this->request->getParam('path'));
    }

    /** `pick` as sent: a list, or a JSON list (multipart sends text). */
    private function pick(): mixed {
        $pick = $this->request->getParam('pick');
        if (is_string($pick)) {
            $pick = json_decode($pick, true);
        }
        return $pick;
    }

    /** The spreadsheet template (DeckSheet): `csv` or `xlsx`. */
    #[NoAdminRequired]
    public function template(string $format): Response {
        return match ($format) {
            'csv' => new DataDownloadResponse(DeckSheet::templateCsv(), 'pulse-questions.csv', 'text/csv; charset=utf-8'),
            'xlsx' => new DataDownloadResponse(DeckSheet::templateXlsx(), 'pulse-questions.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
            default => new JSONResponse(['message' => $this->l10n->t('Not found.')], Http::STATUS_NOT_FOUND),
        };
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /** @param callable(): Response $fn */
    private function guard(callable $fn): Response {
        try {
            return $fn();
        } catch (DoesNotExistException|RoomGoneException) {
            return new JSONResponse(['message' => $this->l10n->t('Room not found.')], Http::STATUS_NOT_FOUND);
        } catch (PollNotFoundException $e) {
            return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_NOT_FOUND);
        } catch (ConflictException $e) {
            return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
        } catch (NotEditorException) {
            return new JSONResponse(['message' => $this->l10n->t('You may use this deck, but not edit it.')], Http::STATUS_FORBIDDEN);
        } catch (\InvalidArgumentException $e) {
            return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        }
    }

    /** @throws DoesNotExistException unknown or someone else's room */
    private function ownedRoom(string $code): Room {
        try {
            $room = $this->roomService->getOwnedRoom($code, $this->uid());
        } catch (NotOwnerException) {
            throw new DoesNotExistException('Room not found');
        }
        $this->touch($room);
        return $room;
    }

    /** @throws DoesNotExistException not shared with this account */
    private function sharedRoom(int $id): Room {
        [$room] = $this->shares->sharedRoom($id, $this->uid());
        $this->touch($room);
        return $room;
    }

    /**
     * @throws DoesNotExistException not shared with this account
     * @throws NotEditorException shared with the right "use" only
     */
    private function editableSharedRoom(int $id): Room {
        [$room, $access] = $this->shares->sharedRoom($id, $this->uid());
        if ($access !== ShareService::PERM_EDIT) {
            throw new NotEditorException();
        }
        $this->touch($room);
        return $room;
    }

    private function touch(Room $room): void {
        $now = $this->timeFactory->getTime();
        if ($room->getTouchedAt() >= $now - RoomMapper::TOUCH_INTERVAL) {
            return;
        }
        $this->roomMapper->touch($room->getId(), $now);
    }

    private function uid(): string {
        return $this->userSession->getUser()?->getUID() ?? '';
    }

    private function rateLimited(string $action): ?JSONResponse {
        $user = $this->userSession->getUser();
        if ($user === null) {
            return null;
        }
        try {
            $this->limiter->registerUserRequest('pulse-' . $action, $this->limits->rate($action), Limits::RATE_PERIOD, $user);
        } catch (IRateLimitExceededException) {
            return new JSONResponse(['message' => $this->l10n->t('Too many attempts. Please wait a moment.')], Http::STATUS_TOO_MANY_REQUESTS);
        }
        return null;
    }
}
