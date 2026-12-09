<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Controller;

use OCA\Pulse\AppInfo\Application;
use OCA\Pulse\Db\Poll;
use OCA\Pulse\Db\Room;
use OCA\Pulse\Db\RoomMapper;
use OCA\Pulse\Service\AiDraftException;
use OCA\Pulse\Service\ConflictException;
use OCA\Pulse\Service\DeckService;
use OCA\Pulse\Service\DemoService;
use OCA\Pulse\Service\EditConflictException;
use OCA\Pulse\Service\FilesExportException;
use OCA\Pulse\Service\FilesExportService;
use OCA\Pulse\Service\Input;
use OCA\Pulse\Service\GradingSuggestionService;
use OCA\Pulse\Service\Limits;
use OCA\Pulse\Service\ModerationService;
use OCA\Pulse\Service\NicknameGenerator;
use OCA\Pulse\Service\NotOwnerException;
use OCA\Pulse\Service\PaceService;
use OCA\Pulse\Service\PaceStateService;
use OCA\Pulse\Service\PollImageService;
use OCA\Pulse\Service\PollNotFoundException;
use OCA\Pulse\Service\QaService;
use OCA\Pulse\Service\ReactionService;
use OCA\Pulse\Service\RoomGoneException;
use OCA\Pulse\Service\RoomService;
use OCA\Pulse\Service\StateService;
use OCA\Pulse\Service\ThemeService;
use OCA\Pulse\Service\VoteService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Security\RateLimiting\ILimiter;
use OCP\Security\RateLimiting\IRateLimitExceededException;

/**
 * Moderator API. Login required; CSRF protection stays on (the SPA sends the
 * Nextcloud request token along automatically). #[NoAdminRequired] so that not
 * only admins can create rooms.
 *
 * Self-paced quiz (PaceService::isSelf): every writing action runs
 * under the room lock (PaceService::locked); its guard checks the freshly
 * locked row — not the room that withRoom read earlier. That way there is
 * no check-then-act between two tabs or between add-in and browser.
 * Moderated rooms still run without a transaction, as before.
 *
 * Retention: every request that names one of the owner's rooms loads it
 * through ownedRoom() and thereby records owner activity (touch) — reading
 * and writing alike, in every room mode. See RoomService::lastActivity.
 *
 * Someone else's room answers exactly like an unknown code (404 "Room not
 * found."), never 403: otherwise every logged-in account could test room
 * codes here without the brute-force protection of the public routes.
 *
 * The actions that create something (room, copy, question, image, demo
 * votes) are rate-limited per account (rateLimited, Limits); the reads are
 * not — the presenter polls results and progress every one to two seconds,
 * from several tabs at once, and a 429 there would freeze the live view.
 */
class RoomApiController extends Controller {
    /**
     * The question fields addPoll and updatePoll pass on to DeckService,
     * one request parameter each (pollParams). A new question field goes
     * here — PollParamsTest compares the list with what DeckService reads.
     */
    public const POLL_FIELDS = [
        'type', 'question', 'options', 'maxWords', 'scaleMax', 'scaleMode', 'aspects',
        'range', 'axisX', 'axisY', 'cornerLabels', 'heatmapThreshold', 'minLabel', 'maxLabel',
        'correctIndex', 'correctIndexes', 'target', 'tolerance', 'answers', 'pairs', 'timeLimit', 'explanation', 'text',
        'partialCredit',
    ];

    public function __construct(
        IRequest $request,
        private IUserSession $userSession,
        private RoomService $roomService,
        private DeckService $deckService,
        private StateService $stateService,
        private VoteService $voteService,
        private DemoService $demoService,
        private PollImageService $imageService,
        private IL10N $l10n,
        // only touched in self-paced mode:
        private PaceService $paceService,
        private PaceStateService $paceState,
        private RoomMapper $roomMapper,          // touch (owner activity, any room)
        private ITimeFactory $timeFactory,
        private ILimiter $limiter,
        private Limits $limits,
        private FilesExportService $filesExport,
        // filter before the projector; null only in tests that do not reach it
        private ?ModerationService $moderation = null,
        // "Group with AI"; null only in tests that do not reach it
        private ?ThemeService $themes = null,
        // AI grading suggestion; null only in tests that do not reach it
        private ?GradingSuggestionService $grading = null,
        // audience questions; null only in tests that do not reach them
        private ?QaService $qa = null,
        // live reactions; null only in tests that do not reach them
        private ?ReactionService $reactions = null,
        // the switch "Generated nicknames"; null only in tests that do not reach it
        private ?IConfig $config = null,
    ) {
        parent::__construct(Application::APP_ID, $request);
    }

    #[NoAdminRequired]
    public function index(): JSONResponse {
        return new JSONResponse($this->roomService->listRooms($this->uid()));
    }

    /** Overall summary: all questions with their tally. */
    #[NoAdminRequired]
    public function summary(string $code): JSONResponse {
        return $this->withRoom($code, function ($room) {
            return new JSONResponse($this->stateService->summary($room));
        });
    }

    /** The summary's overview numbers: participants and slides. */
    #[NoAdminRequired]
    public function summaryOverview(string $code): JSONResponse {
        return $this->withRoom($code, function ($room) {
            return new JSONResponse($this->stateService->summaryOverview($room));
        });
    }

    /**
     * Results as a CSV download.
     * In self-paced mode additionally `?view=players` (one row per person) and
     * `?view=answers` (one row per vote, with times); moderated rooms have
     * no per-person times, so the parameter is ignored there.
     */
    #[NoAdminRequired]
    public function exportCsv(string $code): Response {
        return $this->withRoom($code, function ($room) {
            $view = Input::str($this->request->getParam('view'));
            if (PaceService::isSelf($room) && ($view === 'players' || $view === 'answers')) {
                // One literal t() per word — otherwise build/l10n-check.js reports the
                // translation as orphaned.
                $label = match ($view) {
                    'players' => $this->l10n->t('players'),
                    'answers' => $this->l10n->t('answers'),
                };
                return new DataDownloadResponse(
                    $this->paceState->exportCsv($room, $view),
                    'pulse-' . $room->getCode() . '-' . $label . '.csv',
                    'text/csv; charset=utf-8',
                );
            }
            return new DataDownloadResponse(
                $this->stateService->exportCsv($room),
                'pulse-' . $room->getCode() . '-' . $this->l10n->t('results') . '.csv',
                'text/csv; charset=utf-8',
            );
        });
    }

    /**
     * The summary's results CSV (the same content as exportCsv without a
     * view) saved into the moderator's Files, folder "Pulse". 201 with the
     * new file's id and name; a Files problem is a 409 with its message.
     * Rate-limited: every call writes a new file.
     */
    #[NoAdminRequired]
    public function saveCsvToFiles(string $code): JSONResponse {
        if ($limited = $this->rateLimited(Limits::RATE_SAVE_FILE)) {
            return $limited;
        }
        return $this->withRoom($code, function ($room) {
            try {
                return new JSONResponse($this->filesExport->saveResults($room, $this->uid()), Http::STATUS_CREATED);
            } catch (FilesExportException $e) {
                return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
            }
        });
    }

    #[NoAdminRequired]
    public function create(): JSONResponse {
        if ($limited = $this->rateLimited(Limits::RATE_CREATE)) {
            return $limited;
        }
        $mode = Input::str($this->request->getParam('mode'), 'poll');
        $title = Input::str($this->request->getParam('title'));
        try {
            $room = $this->roomService->createRoom($this->uid(), $mode, $title);
        } catch (\InvalidArgumentException $e) {
            return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        }
        return new JSONResponse($room, Http::STATUS_CREATED);
    }

    /** Copy a room as a template: questions yes, votes and participants no. */
    #[NoAdminRequired]
    public function duplicate(string $code): JSONResponse {
        if ($limited = $this->rateLimited(Limits::RATE_DUPLICATE)) {
            return $limited;
        }
        return $this->withRoom($code, function ($room) {
            $copy = $this->roomService->duplicateRoom($room, $this->uid());
            return new JSONResponse($this->deckService->roomView($copy), Http::STATUS_CREATED);
        }, Http::STATUS_BAD_REQUEST);
    }

    /** Rename a room; an empty title removes it again. */
    #[NoAdminRequired]
    public function rename(string $code): JSONResponse {
        return $this->withRoom($code, function ($room) {
            $this->roomService->setTitle($room, Input::str($this->request->getParam('title')));
            return new JSONResponse($this->deckService->roomView($room));
        });
    }

    /**
     * Quiz leaderboard (moderator; without the "me" marker). In a moderated
     * quiz every row also carries `playerId` — the ID the `removePlayer`
     * action of pace() takes; self-paced the IDs come with /progress.
     */
    #[NoAdminRequired]
    public function leaderboard(string $code): JSONResponse {
        return $this->withRoom($code, function ($room) {
            return new JSONResponse($this->voteService->leaderboardFor($room, null, [], true));
        });
    }

    #[NoAdminRequired]
    public function show(string $code): JSONResponse {
        return $this->withRoom($code, function ($room) {
            return new JSONResponse($this->deckService->roomView($room));
        });
    }

    #[NoAdminRequired]
    public function destroy(string $code): JSONResponse {
        return $this->withRoom($code, function ($room) {
            $this->roomService->deleteRoom($room);
            return new JSONResponse([]);
        });
    }

    /** Empty the whole room: votes + participants + leaderboard gone, questions stay. */
    #[NoAdminRequired]
    public function resetRoom(string $code): JSONResponse {
        return $this->withRoom($code, function ($room) {
            $room = $this->notOpen($room, function (Room $r): Room {
                $this->roomService->resetRoom($r);
                return $r;
            });
            return new JSONResponse($this->deckService->roomView($room));
        });
    }

    /** Switch the practice run on/off. Body: { on: bool }. Empties the room when switching. */
    #[NoAdminRequired]
    public function practice(string $code): JSONResponse {
        return $this->withRoom($code, function ($room) {
            $on = Input::flag($this->request->getParam('on')) ?? false;
            $room = $this->notOpen($room, function (Room $r) use ($on): Room {
                $this->roomService->setPractice($r, $on);
                return $r;
            });
            return new JSONResponse($this->deckService->roomView($room));
        });
    }

    /** Switch reveal only at the end (instead of per question) on/off. Body: { on: bool }. */
    #[NoAdminRequired]
    public function reveal(string $code): JSONResponse {
        return $this->withRoom($code, function ($room) {
            $on = Input::flag($this->request->getParam('on')) ?? false;
            $this->roomService->setRevealAtEnd($room, $on);
            return new JSONResponse($this->deckService->roomView($room));
        });
    }

    /** End the quiz: mark the current question as ended -> releases the final standings. */
    #[NoAdminRequired]
    public function endQuiz(string $code): JSONResponse {
        return $this->withRoom($code, function ($room) {
            $this->liveControl($room, fn (Room $r) => $this->roomService->endQuiz($r));
            return new JSONResponse([]);
        });
    }

    /**
     * Control a self-paced quiz. Body: { action, … } with
     * `set` {pace} · `open` {closesAt, timed, feedback} · `close` {release} ·
     * `extend` {closesAt} · `release` · `lockJoins` · `unlockJoins` ·
     * `removePlayer` {playerId}. The last three are player administration
     * and work in a moderated (live) quiz as well: there `playerId` comes
     * from leaderboard(), and a poll room gets 409. Settings missing when
     * opening take the default (a race without a deadline, homework with
     * one). `close` without
     * `release` releases, as before, exactly when there is no deadline (old
     * tabs, API clients); `release: false` closes without releasing ("Stop
     * without releasing", a single call), `release: true` always releases on closing.
     * Every action runs under the room lock (PaceService). Response: the room
     * as for GET /rooms/{code}, including `window`.
     *
     * Each parameter is read only in the branch of its action — whatever another
     * action sends along does no harm. Unusable input (list, object, 1e999) is a
     * 400 before the room lock is taken; text that the service checks anyway
     * (`pace`, `feedback`) arrives as '' and fails there ("Unknown …").
     */
    #[NoAdminRequired]
    public function pace(string $code): JSONResponse {
        return $this->withRoom($code, function ($room) {
            $action = Input::str($this->request->getParam('action'));
            $room = match ($action) {
                'set' => $this->paceService->setPace($room, Input::str($this->request->getParam('pace'))),
                'open' => $this->paceService->openWindow(
                    $room,
                    $this->closesAt(),
                    $this->optFlag('timed'),
                    // missing = default; a list becomes '' -> "Unknown feedback setting."
                    $this->request->getParam('feedback') === null ? null : Input::str($this->request->getParam('feedback')),
                ),
                'close' => $this->paceService->closeWindow($room, $this->optFlag('release')),
                'extend' => $this->paceService->extendWindow($room, $this->closesAt()),
                'release' => $this->paceService->releaseWindow($room),
                'lockJoins' => $this->paceService->setJoinsLocked($room, true),
                'unlockJoins' => $this->paceService->setJoinsLocked($room, false),
                'removePlayer' => $this->paceService->removePlayer($room, Input::int($this->request->getParam('playerId')) ?? 0),
                default => throw new \InvalidArgumentException($this->l10n->t('Unknown action.')),
            };
            return new JSONResponse($this->deckService->roomView($room));
        }, Http::STATUS_BAD_REQUEST);
    }

    /**
     * Self-paced progress: per person and per question (race as well as
     * homework), polled adaptively with `?v=` like results(). `?scores=1` shows
     * points even with feedback "At the end" — an explicit switch, because the
     * laptop is often connected to the projector. Can also return 204 (notModified).
     */
    #[NoAdminRequired]
    public function progress(string $code): Response {
        return $this->withRoom($code, function ($room) {
            if (!PaceService::isSelf($room)) {
                return new JSONResponse(['message' => $this->l10n->t('This room is not self-paced.')], Http::STATUS_CONFLICT);
            }
            $scores = Input::flag($this->request->getParam('scores')) ?? false;
            $data = $this->paceState->progress($room, $scores);
            // Version from the finished payload — without serverNow and "last
            // seen" (otherwise every phone heartbeat would change it, see PaceStateService::version).
            $version = $this->paceState->version($data);
            if ($unchanged = $this->notModified($version)) {
                return $unchanged;
            }
            $data['version'] = $version;
            return new JSONResponse($data);
        });
    }

    #[NoAdminRequired]
    public function addPoll(string $code): JSONResponse {
        if ($limited = $this->rateLimited(Limits::RATE_ADD_POLL)) {
            return $limited;
        }
        return $this->withRoom($code, function ($room) {
            $poll = $this->deckChange($room, fn (Room $r): Poll => $this->deckService->addPoll($r, $this->pollParams(), $this->uid()));
            return new JSONResponse($this->deckService->ownerPoll($poll), Http::STATUS_CREATED);
        }, Http::STATUS_BAD_REQUEST);
    }

    #[NoAdminRequired]
    public function updatePoll(string $code, int $pollId): JSONResponse {
        return $this->withRoom($code, function ($room) use ($pollId) {
            $version = $this->editVersion();
            $poll = $this->deckChange($room, fn (Room $r): Poll => $this->deckService->updatePoll($r, $pollId, $this->pollParams(), $this->uid(), $version));
            return new JSONResponse($this->deckService->ownerPoll($poll));
        }, Http::STATUS_BAD_REQUEST);
    }

    /** Reorder the deck. Body: { order: [pollId, pollId, …] }. */
    #[NoAdminRequired]
    public function reorder(string $code): JSONResponse {
        return $this->withRoom($code, function ($room) {
            $order = $this->request->getParam('order', []);
            if (!is_array($order)) {
                return new JSONResponse(['message' => $this->l10n->t('Invalid order.')], Http::STATUS_BAD_REQUEST);
            }
            $this->deckChange($room, fn (Room $r) => $this->deckService->reorder($r, $order));
            return new JSONResponse([]);
        }, Http::STATUS_BAD_REQUEST);
    }

    /** Set the cursor (deck navigation). pollId=0 or missing => presentation is idle. */
    #[NoAdminRequired]
    public function setCurrent(string $code): JSONResponse {
        return $this->withRoom($code, function ($room) {
            // 0 or missing = presentation is idle; unusable input (list, text, 1e100)
            // must not silently mean that.
            $raw = $this->request->getParam('pollId');
            $pollId = $raw === null ? 0 : Input::int($raw);
            if ($pollId === null) {
                return new JSONResponse(['message' => $this->l10n->t('Invalid request.')], Http::STATUS_BAD_REQUEST);
            }
            $this->liveControl($room, fn (Room $r) => $this->deckService->setCurrent($r, $pollId));
            return new JSONResponse(['activePollId' => $pollId]);
        }, Http::STATUS_NOT_FOUND);
    }

    #[NoAdminRequired]
    public function deletePoll(string $code, int $pollId): JSONResponse {
        return $this->withRoom($code, function ($room) use ($pollId) {
            $this->deckChange($room, fn (Room $r) => $this->deckService->deletePoll($r, $pollId));
            return new JSONResponse([]);
        }, Http::STATUS_NOT_FOUND);
    }

    #[NoAdminRequired]
    public function results(string $code, int $pollId): Response {
        return $this->withRoom($code, function ($room) use ($pollId) {
            // Its own catch rather than withRoom's 404: only the version read
            // answers 404; a question deleted before results() below stays a 500.
            try {
                $version = $this->stateService->resultsVersion($room, $pollId);
            } catch (\InvalidArgumentException $e) {
                return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_NOT_FOUND);
            }
            // Unchanged since the last poll? -> 204, without building tally/leaderboard.
            if ($unchanged = $this->notModified($version)) {
                return $unchanged;
            }
            $data = $this->stateService->results($room, $pollId);
            $data['version'] = $version;
            return new JSONResponse($data);
        });
    }

    #[NoAdminRequired]
    public function resetPoll(string $code, int $pollId): JSONResponse {
        return $this->withRoom($code, function ($room) use ($pollId) {
            $this->deckChange($room, fn (Room $r) => $this->deckService->resetPoll($r, $pollId));
            return new JSONResponse([]);
        }, Http::STATUS_NOT_FOUND);
    }

    /** Grade a free-text answer. Body: { answer: string, correct: bool }. */
    #[NoAdminRequired]
    public function gradeAnswer(string $code, int $pollId): JSONResponse {
        return $this->withRoom($code, function ($room) use ($pollId) {
            // With NUL, exactly as the vote is stored (Input::rawStr).
            $answer = Input::rawStr($this->request->getParam('answer'));
            $correct = Input::flag($this->request->getParam('correct')) ?? false;
            // Its own catch rather than withRoom's map: only the grading
            // answers, and with 400 even for a missing question (PaceRun reads
            // a 404 on /grade as "room deleted"); a question deleted before
            // results() below stays a 500.
            try {
                $this->voteService->gradeTextAnswer($room, $pollId, $answer, $correct);
            } catch (\InvalidArgumentException $e) {
                return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
            }
            return new JSONResponse($this->stateService->results($room, $pollId));
        });
    }

    /**
     * Upload an image for the question (multipart, field name `image`). Replaces an
     * existing one. The image is re-encoded on the server — see
     * PollImageService.
     */
    #[NoAdminRequired]
    public function uploadImage(string $code, int $pollId): JSONResponse {
        if ($limited = $this->rateLimited(Limits::RATE_UPLOAD_IMAGE)) {
            return $limited;
        }
        return $this->withRoom($code, function ($room) use ($pollId) {
            // null = no image sent along (response below)
            $poll = $this->deckChange($room, function (Room $r) use ($pollId): ?Poll {
                $poll = $this->deckService->requirePollInRoom($r, $pollId);
                $upload = $this->request->getUploadedFile('image');
                return is_array($upload) ? $this->imageService->store($poll, $upload) : null;
            });
            if ($poll === null) {
                return new JSONResponse(['message' => $this->l10n->t('No image received.')], Http::STATUS_BAD_REQUEST);
            }
            return new JSONResponse($this->deckService->ownerPoll($poll));
        }, Http::STATUS_BAD_REQUEST);
    }

    /** Remove the question's image. */
    #[NoAdminRequired]
    public function deleteImage(string $code, int $pollId): JSONResponse {
        return $this->withRoom($code, function ($room) use ($pollId) {
            $poll = $this->deckChange($room, fn (Room $r): Poll => $this->imageService->remove(
                $this->deckService->requirePollInRoom($r, $pollId),
            ));
            return new JSONResponse($this->deckService->ownerPoll($poll));
        }, Http::STATUS_NOT_FOUND);
    }

    /**
     * Serve the image — moderator view (deck editor, preview): without the
     * visibility barrier of the public route, because whoever owns the room
     * knows its questions anyway.
     *
     * NoCSRFRequired is mandatory here, not a convenience switch: the URL
     * sits in an <img src>, and the browser attaches no request token to such a
     * request -> Nextcloud answered with 412 "CSRF check failed", and the image
     * stayed empty in the moderator. Harmless, because the route only reads and
     * checks the owner.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function showImage(string $code, int $pollId): Response {
        try {
            $room = $this->ownedRoom($code);
        } catch (DoesNotExistException) {
            return $this->roomNotFound();
        }
        try {
            $poll = $this->deckService->requirePollInRoom($room, $pollId);
        } catch (\InvalidArgumentException) {
            return new JSONResponse(['message' => $this->l10n->t('Not found.')], Http::STATUS_NOT_FOUND);
        }
        $img = $this->imageService->read($poll);
        if ($img === null) {
            return new JSONResponse(['message' => $this->l10n->t('No image.')], Http::STATUS_NOT_FOUND);
        }
        return new DataDisplayResponse($img['content'], Http::STATUS_OK, ['Content-Type' => $img['mime']]);
    }

    #[NoAdminRequired]
    public function lockPoll(string $code, int $pollId): JSONResponse {
        return $this->withRoom($code, function ($room) use ($pollId) {
            $this->liveControl($room, fn (Room $r) => $this->deckService->lockPoll($r, $pollId));
            return new JSONResponse([]);
        }, Http::STATUS_NOT_FOUND);
    }

    #[NoAdminRequired]
    public function unlockPoll(string $code, int $pollId): JSONResponse {
        return $this->withRoom($code, function ($room) use ($pollId) {
            $this->liveControl($room, fn (Room $r) => $this->deckService->unlockPoll($r, $pollId));
            return new JSONResponse([]);
        }, Http::STATUS_NOT_FOUND);
    }

    /**
     * Hide a free-text or word-cloud answer from the projector, or show it
     * again (also lets an answer the AI held back through).
     * Body: { answer: string, action: 'hide'|'show' }. Answers with the
     * fresh moderator results of the question.
     */
    #[NoAdminRequired]
    public function moderateAnswer(string $code, int $pollId): JSONResponse {
        return $this->withRoom($code, function ($room) use ($pollId) {
            $answer = Input::rawStr($this->request->getParam('answer'));
            $action = Input::str($this->request->getParam('action'));
            $this->moderationService()->moderate($room, $pollId, $answer, $action);
            return new JSONResponse($this->stateService->results($room, $pollId));
        }, Http::STATUS_BAD_REQUEST);
    }

    /**
     * The room's switch "AI help". Body: { on: bool }. 409 without a provider or before the AI notice is confirmed (notice: true).
     * Answers with the room view.
     */
    #[NoAdminRequired]
    public function aiHelp(string $code): JSONResponse {
        return $this->withRoom($code, function ($room) {
            $on = Input::flag($this->request->getParam('on')) ?? throw new \InvalidArgumentException($this->l10n->t('Invalid request.'));
            try {
                $this->moderationService()->setAiHelp($room, $on);
            } catch (AiDraftException $e) {
                return new JSONResponse(['message' => $e->getMessage()] + $e->data(), $e->status());
            }
            return new JSONResponse($this->deckService->roomView($room));
        }, Http::STATUS_BAD_REQUEST);
    }

    /**
     * The quiz room's switch "Generated nicknames" (NicknameGenerator). Body: { on: bool }.
     * 400 in a poll room. Answers with the room view.
     */
    #[NoAdminRequired]
    public function nicknames(string $code): JSONResponse {
        return $this->withRoom($code, function ($room) {
            $on = Input::flag($this->request->getParam('on')) ?? throw new \InvalidArgumentException($this->l10n->t('Invalid request.'));
            if ($room->getMode() !== 'quiz') {
                throw new \InvalidArgumentException($this->l10n->t('This room is not a quiz.'));
            }
            NicknameGenerator::set($this->config ?? throw new \LogicException('IConfig missing'), $room, $on);
            return new JSONResponse($this->deckService->roomView($room));
        }, Http::STATUS_BAD_REQUEST);
    }

    /**
     * "Group with AI" for a free-text or word-cloud question. Body:
     * { action: 'start'|'show'|'hide' } – start the grouping, release the
     * themes to the projector, take them back. 409 while "AI help" is off,
     * without a provider, before the AI notice is confirmed (notice: true) or
     * while a grouping runs, 429 at the daily AI limit. Answers with the fresh
     * moderator results of the question.
     */
    #[NoAdminRequired]
    public function groupAnswers(string $code, int $pollId): JSONResponse {
        $action = Input::str($this->request->getParam('action'));
        // each start is a call to the AI provider the admin pays for
        if ($action === 'start' && ($limited = $this->rateLimited(Limits::RATE_AI_GROUP))) {
            return $limited;
        }
        return $this->withRoom($code, function ($room) use ($pollId, $action) {
            try {
                ($this->themes ?? throw new \LogicException('ThemeService missing'))->act($room, $pollId, $action);
            } catch (AiDraftException $e) {
                return new JSONResponse(['message' => $e->getMessage()] + $e->data(), $e->status());
            }
            return new JSONResponse($this->stateService->results($room, $pollId));
        }, Http::STATUS_BAD_REQUEST);
    }

    /**
     * AI grading suggestion for a free-text question of a live quiz. Body:
     * { action: 'start'|'flip'|'accept', answer?: string } – ask the AI for a
     * proposal per open answer, flip one proposal, grade every open answer
     * with its proposal. 409 while "AI help" is off, without a provider, before
     * the AI notice is confirmed (notice: true), while a suggestion runs or when
     * there is nothing to flip or accept, 429 at the daily AI limit. Answers
     * with the fresh moderator results of the question.
     */
    #[NoAdminRequired]
    public function gradeSuggestion(string $code, int $pollId): JSONResponse {
        $action = Input::str($this->request->getParam('action'));
        // each start is a call to the AI provider the admin pays for
        if ($action === 'start' && ($limited = $this->rateLimited(Limits::RATE_AI_GRADE))) {
            return $limited;
        }
        return $this->withRoom($code, function ($room) use ($pollId, $action) {
            $answer = Input::rawStr($this->request->getParam('answer'));
            try {
                ($this->grading ?? throw new \LogicException('GradingSuggestionService missing'))->act($room, $pollId, $action, $answer);
            } catch (AiDraftException $e) {
                return new JSONResponse(['message' => $e->getMessage()] + $e->data(), $e->status());
            }
            return new JSONResponse($this->stateService->results($room, $pollId));
        }, Http::STATUS_BAD_REQUEST);
    }

    private function moderationService(): ModerationService {
        return $this->moderation ?? throw new \LogicException('ModerationService missing');
    }

    /**
     * Audience questions of the room for the desk, every state, with votes
     * and AI check. Polled with `?v=`: 204 when nothing changed.
     */
    #[NoAdminRequired]
    public function questions(string $code): Response {
        return $this->withRoom($code, function ($room) {
            $qa = $this->qa ?? throw new \LogicException('QaService missing');
            $version = $qa->version($room);
            if ($unchanged = $this->notModified($version)) {
                return $unchanged;
            }
            $data = $qa->deskList($room);
            $data['version'] = $version;
            return new JSONResponse($data);
        });
    }

    /**
     * An action on one audience question. Body: { action } of
     * QaService::ACTIONS. Answers with the desk's list. A question of another
     * room is a 404, an action that does not fit its state a 400.
     */
    #[NoAdminRequired]
    public function question(string $code, int $id): JSONResponse {
        return $this->withRoom($code, function ($room) use ($id) {
            $qa = $this->qa ?? throw new \LogicException('QaService missing');
            $qa->act($room, $id, Input::str($this->request->getParam('action')));
            $version = $qa->version($room);
            $data = $qa->deskList($room);
            $data['version'] = $version;
            return new JSONResponse($data);
        }, Http::STATUS_BAD_REQUEST);
    }

    /**
     * Live reactions of the room for the desk: counts per reaction, the
     * projector switch and the version. Polled with `?v=`: 204 when nothing changed.
     */
    #[NoAdminRequired]
    public function reactions(string $code): Response {
        return $this->withRoom($code, function ($room) {
            $rx = $this->reactions ?? throw new \LogicException('ReactionService missing');
            $version = $rx->version($room);
            if ($unchanged = $this->notModified($version)) {
                return $unchanged;
            }
            return new JSONResponse($rx->desk($room));
        });
    }

    /**
     * The switch "Reactions on projector". Body: { onScreen: 1|0 }. Answers
     * like reactions(). 400 in a self-paced room or without the flag.
     */
    #[NoAdminRequired]
    public function setReactions(string $code): JSONResponse {
        return $this->withRoom($code, function ($room) {
            $rx = $this->reactions ?? throw new \LogicException('ReactionService missing');
            $on = Input::flag($this->request->getParam('onScreen'));
            if ($on === null) {
                throw new \InvalidArgumentException($this->l10n->t('Invalid request.'));
            }
            $rx->setOnScreen($room, $on);
            return new JSONResponse($rx->desk($room));
        }, Http::STATUS_BAD_REQUEST);
    }

    /**
     * Generate demo/test votes for the active question (preview of the rendering
     * with many participants). Body: { count }.
     */
    #[NoAdminRequired]
    public function demoSeed(string $code): JSONResponse {
        if ($limited = $this->rateLimited(Limits::RATE_DEMO)) {
            return $limited;
        }
        return $this->withRoom($code, function ($room) {
            $count = Input::int($this->request->getParam('count')) ?? 25;
            return new JSONResponse($this->liveControl($room, fn (Room $r): array => $this->demoService->seedDemoVotes($r, $count)));
        }, Http::STATUS_BAD_REQUEST);
    }

    /** Remove all demo/test votes of the room again. */
    #[NoAdminRequired]
    public function demoClear(string $code): JSONResponse {
        return $this->withRoom($code, function ($room) {
            return new JSONResponse($this->demoService->clearDemoVotes($room));
        });
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function uid(): string {
        return $this->userSession->getUser()?->getUID() ?? '';
    }

    /**
     * The version of the question the composer loaded (edit stamp), null when
     * not sent: then the save goes through as before.
     *
     * @throws \InvalidArgumentException not a whole number (400)
     */
    private function editVersion(): ?int {
        $raw = $this->request->getParam('version');
        if ($raw === null) {
            return null;
        }
        $version = Input::int($raw);
        if ($version === null) {
            throw new \InvalidArgumentException($this->l10n->t('Invalid version.'));
        }
        return $version;
    }

    /**
     * Deadline from the request (`open`, `extend`): missing = none (0). Unusable
     * (list, text, 1e999) is a 400 instead of silently "no deadline" — when extending
     * that would mean "open until someone closes it".
     *
     * @throws \InvalidArgumentException
     */
    private function closesAt(): int {
        $raw = $this->request->getParam('closesAt');
        if ($raw === null) {
            return 0;
        }
        return Input::int($raw)
            ?? throw new \InvalidArgumentException($this->l10n->t('The deadline must be between one minute and 30 days from now.'));
    }

    /**
     * Optional switch in /pace: missing = null (the service's default).
     * Boolean values like filter_var (true/false, 1/0, "on"/"off", "yes"/"no",
     * '' = false). Anything else is a 400 — never silently the default.
     *
     * @throws \InvalidArgumentException 'Invalid request.'
     */
    private function optFlag(string $name): ?bool {
        $raw = $this->request->getParam($name);
        if ($raw === null) {
            return null;
        }
        return Input::flag($raw) ?? throw new \InvalidArgumentException($this->l10n->t('Invalid request.'));
    }

    /**
     * The question fields for DeckService (addPoll, updatePoll), each passed
     * on as sent: DeckService checks and normalises them.
     *
     * @return array<string, mixed>
     */
    private function pollParams(): array {
        $data = [];
        foreach (self::POLL_FIELDS as $field) {
            $data[$field] = $this->request->getParam($field);
        }
        return $data;
    }

    /**
     * Load the room, check ownership, map errors uniformly to HTTP.
     * If an action does not fit the room's state (self-paced, see
     * PaceService), it becomes a 409. If the room disappears before the
     * room lock is taken (another tab, cleanup job), it becomes a 404 as when
     * loading.
     *
     * A missing question, or one from another room (PollNotFoundException,
     * DeckService::requirePollInRoom), is a 404 with its message in every
     * action that answers with the message, whether the ID came in the path
     * (updatePoll, deletePoll, the image routes) or in the body (reorder,
     * setCurrent).
     * gradeAnswer catches it itself and stays 400: the run view (PaceRun)
     * reads a 404 on /grade as "room deleted", in every deployed bundle.
     *
     * $invalid is the status with which any other \InvalidArgumentException
     * from $fn answers, carrying its message. Each action states its own:
     * the split between 400 and 404 there is historical, not a rule, and the
     * frontend and cached bundles rely on it. null lets both kinds escape
     * (500) — so a question that disappears after the read results and
     * gradeAnswer answer for stays a 500, as before.
     */
    private function withRoom(string $code, callable $fn, ?int $invalid = null): Response {
        try {
            $room = $this->ownedRoom($code);
        } catch (DoesNotExistException) {
            return $this->roomNotFound();
        }
        try {
            return $fn($room);
        } catch (EditConflictException $e) {
            return new JSONResponse($e->body($this->deckService->ownerPoll($e->current)), Http::STATUS_CONFLICT);
        } catch (ConflictException $e) {
            return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
        } catch (RoomGoneException) {
            return $this->roomNotFound();
        } catch (PollNotFoundException $e) {
            if ($invalid === null) {
                throw $e;
            }
            return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_NOT_FOUND);
        } catch (\InvalidArgumentException $e) {
            if ($invalid === null) {
                throw $e;
            }
            return new JSONResponse(['message' => $e->getMessage()], $invalid);
        }
    }

    /**
     * The one answer for a room this account cannot use — unknown code and
     * someone else's room alike (ownedRoom), so the two cannot be told apart.
     */
    private function roomNotFound(): JSONResponse {
        return new JSONResponse(['message' => $this->l10n->t('Room not found.')], Http::STATUS_NOT_FOUND);
    }

    /**
     * Adaptive polling (results, progress): the client sends the version it
     * has as `?v=`. The same one again -> 204 without a body, otherwise null
     * and the caller answers with the data.
     */
    private function notModified(string $version): ?Response {
        $clientVersion = Input::str($this->request->getParam('v'));
        if ($clientVersion !== '' && $clientVersion === $version) {
            $unchanged = new Response();
            $unchanged->setStatus(Http::STATUS_NO_CONTENT);
            return $unchanged;
        }
        return null;
    }

    /**
     * Rate limit of a creating action (Limits::rate, per account and
     * Limits::RATE_PERIOD): null = go ahead, otherwise the 429 to return.
     * Counted before the room is even loaded, like Nextcloud's own
     * #[UserRateLimit] — which is not used here because its 429 carries no
     * message for the toast.
     */
    private function rateLimited(string $action): ?JSONResponse {
        $user = $this->userSession->getUser();
        if ($user === null) {
            return null; // not reachable without login; nothing to count against
        }
        try {
            $this->limiter->registerUserRequest('pulse-' . $action, $this->limits->rate($action), Limits::RATE_PERIOD, $user);
        } catch (IRateLimitExceededException) {
            return new JSONResponse(['message' => $this->l10n->t('Too many attempts. Please wait a moment.')], Http::STATUS_TOO_MANY_REQUESTS);
        }
        return null;
    }

    /**
     * Deck change (questions, order, images, clearing a question's votes):
     * locked in self-paced mode from the moment it opens — that way the frozen
     * order also stays physically stable.
     */
    private function deckChange(Room $room, callable $fn): mixed {
        return $this->paced($room, fn (Room $r) => $this->paceService->assertDeckEditable($r), $fn);
    }

    /** Cursor control (current question, lock, end, demo): never in self-paced mode. */
    private function liveControl(Room $room, callable $fn): mixed {
        return $this->paced($room, fn (Room $r) => $this->paceService->assertLiveControl($r), $fn);
    }

    /** Empty the room (reset, practice run): in self-paced mode not while the window is open. */
    private function notOpen(Room $room, callable $fn): mixed {
        return $this->paced($room, fn (Room $r) => $this->paceService->assertNotOpen($r), $fn);
    }

    /**
     * Writing moderator action. Moderated: $fn($room) as before, without a
     * transaction. Self-paced: under the room lock; the guard and $fn
     * get the freshly locked row. Every exception rolls back and
     * propagates (the guard's ConflictException -> 409 in withRoom).
     *
     * @param callable(Room): void $guard throws ConflictException
     * @param callable(Room): mixed $fn
     */
    private function paced(Room $room, callable $guard, callable $fn): mixed {
        if (!PaceService::isSelf($room)) {
            return $fn($room);
        }
        return $this->paceService->locked($room, function (Room $r) use ($guard, $fn): mixed {
            $guard($r);
            return $fn($r);
        });
    }

    /**
     * The only place where this controller looks up a room by its code:
     * enforce ownership and record the owner's activity (touch). Every action
     * that names a room goes through here exactly once, so each request
     * counts once — never per question it writes. The room list (index)
     * touches nothing: merely opening the app must not keep every room alive.
     *
     * Someone else's room is reported exactly like an unknown code — the
     * callers cannot even tell the two apart (see the class comment).
     *
     * @throws DoesNotExistException room unknown or someone else's
     */
    private function ownedRoom(string $code): Room {
        try {
            $room = $this->roomService->getOwnedRoom($code, $this->uid());
        } catch (NotOwnerException) {
            throw new DoesNotExistException('Room not found');
        }
        $this->touch($room);
        return $room;
    }

    /**
     * Record owner activity for retention (RoomService::lastActivity), for
     * moderated and self-paced rooms alike: opening the room, reading its
     * results, editing the deck, presenting, running the self-paced window.
     * Without it a deck prepared weeks ahead, or a homework quiz whose owner
     * is still grading, would be deleted by the cleanup job as soon as no
     * participant had shown up for 30 days.
     *
     * At most one write per hour: skipped here when the row just read is
     * fresh enough (so the presenter's polls of results or progress cost no
     * write), and throttled once more in the mapper's WHERE against a
     * parallel tab. `touched_at` is in no payload and no version hash, so a
     * touch changes nothing a client sees.
     */
    private function touch(Room $room): void {
        $now = $this->timeFactory->getTime();
        if ($room->getTouchedAt() >= $now - RoomMapper::TOUCH_INTERVAL) {
            return;
        }
        $this->roomMapper->touch($room->getId(), $now);
    }
}
