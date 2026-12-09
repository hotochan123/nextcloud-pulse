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
use OCA\Pulse\Service\DeckService;
use OCA\Pulse\Service\EditConflictException;
use OCA\Pulse\Service\Input;
use OCA\Pulse\Service\Limits;
use OCA\Pulse\Service\NotOwnerException;
use OCA\Pulse\Service\PaceService;
use OCA\Pulse\Service\PollImageService;
use OCA\Pulse\Service\PollNotFoundException;
use OCA\Pulse\Service\RoomGoneException;
use OCA\Pulse\Service\RoomService;
use OCA\Pulse\Service\SharingDisabledException;
use OCA\Pulse\Service\ShareService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Security\RateLimiting\ILimiter;
use OCP\Security\RateLimiting\IRateLimitExceededException;

/**
 * Sharing a deck with colleagues (ShareService). Login required, CSRF
 * protection on, like RoomApiController.
 *
 * The owner's routes name the room by its code and check ownership; someone
 * else's room answers like an unknown one (404). The colleague's routes
 * (/shared/{id}) name the room by its id and never return its code: with
 * the code, the public projector and summary would show the owner's rounds.
 * No access answers 404 as well, so ids cannot be probed; a colleague with
 * the right "use" gets 403 on the editing routes.
 *
 * A colleague edits only the deck (questions, order, images), with the same
 * checks as the owner: the self-paced lock, the owner's image budget, the
 * rate limits. Results, run control, settings, AI and the shares themselves
 * stay with the owner (RoomApiController) — so a colleague changes or
 * deletes no question that is running or has answers in the owner's room
 * (409, DeckService::assertColleagueMayChange): that would take them along.
 *
 * Every request that names a room records activity for retention (touch):
 * a deck that only colleagues still use must not be cleaned up.
 */
class ShareApiController extends Controller {
    public function __construct(
        IRequest $request,
        private IUserSession $userSession,
        private ShareService $shares,
        private RoomService $roomService,
        private DeckService $deckService,
        private PollImageService $imageService,
        private PaceService $paceService,
        private RoomMapper $roomMapper,
        private ITimeFactory $timeFactory,
        private ILimiter $limiter,
        private Limits $limits,
        private IL10N $l10n,
    ) {
        parent::__construct(Application::APP_ID, $request);
    }

    // ── The owner's side ────────────────────────────────────────────────────

    #[NoAdminRequired]
    public function index(string $code): JSONResponse {
        return $this->owned($code, fn (Room $room): JSONResponse => new JSONResponse($this->shares->listForRoom($room)));
    }

    /** Body: { type: "user"|"group", with: <id>, permission: "use"|"edit" }. */
    #[NoAdminRequired]
    public function create(string $code): JSONResponse {
        if ($limited = $this->rateLimited(Limits::RATE_SHARE)) {
            return $limited;
        }
        return $this->owned($code, function (Room $room): JSONResponse {
            try {
                [$share, $new] = $this->shares->add(
                    $room,
                    Input::str($this->request->getParam('type')),
                    Input::str($this->request->getParam('with')),
                    Input::str($this->request->getParam('permission'), ShareService::PERM_USE),
                );
            } catch (SharingDisabledException $e) {
                return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
            } catch (\InvalidArgumentException $e) {
                return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
            }
            return new JSONResponse($share, $new ? Http::STATUS_CREATED : Http::STATUS_OK);
        });
    }

    /** Body: { permission: "use"|"edit" }. */
    #[NoAdminRequired]
    public function update(string $code, int $id): JSONResponse {
        return $this->owned($code, function (Room $room) use ($id): JSONResponse {
            try {
                return new JSONResponse($this->shares->setPermission($room, $id, Input::str($this->request->getParam('permission'))));
            } catch (DoesNotExistException) {
                return $this->notFound();
            } catch (\InvalidArgumentException $e) {
                return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
            }
        });
    }

    #[NoAdminRequired]
    public function destroy(string $code, int $id): JSONResponse {
        return $this->owned($code, function (Room $room) use ($id): JSONResponse {
            try {
                $this->shares->remove($room, $id);
            } catch (DoesNotExistException) {
                return $this->notFound();
            }
            return new JSONResponse([]);
        });
    }

    /** Users and groups to share with: ?search=<text>. */
    #[NoAdminRequired]
    public function sharees(): JSONResponse {
        $term = Input::str($this->request->getParam('search'));
        if (trim($term) === '') {
            return new JSONResponse([]);
        }
        if ($limited = $this->rateLimited(Limits::RATE_SHARE)) {
            return $limited;
        }
        return new JSONResponse($this->shares->searchSharees($this->uid(), $term));
    }

    // ── The colleague's side ────────────────────────────────────────────────

    #[NoAdminRequired]
    public function shared(): JSONResponse {
        return new JSONResponse($this->shares->sharedWithMe($this->uid()));
    }

    #[NoAdminRequired]
    public function show(int $id): JSONResponse {
        return $this->colleague($id, false, fn (Room $room, string $access): JSONResponse => new JSONResponse(
            $this->shares->sharedView($room, $access, $this->deckService->deck($room), fn (Poll $p): array => $this->deckService->ownerPoll($p)),
        ));
    }

    /** "Run as my own room": a copy of the deck in the colleague's account. */
    #[NoAdminRequired]
    public function copy(int $id): JSONResponse {
        if ($limited = $this->rateLimited(Limits::RATE_DUPLICATE)) {
            return $limited;
        }
        return $this->colleague($id, false, function (Room $room): JSONResponse {
            $copy = $this->roomService->duplicateRoom($room, $this->uid(), true);
            return new JSONResponse($this->deckService->roomView($copy), Http::STATUS_CREATED);
        });
    }

    #[NoAdminRequired]
    public function addPoll(int $id): JSONResponse {
        if ($limited = $this->rateLimited(Limits::RATE_ADD_POLL)) {
            return $limited;
        }
        return $this->colleague($id, true, function (Room $room): JSONResponse {
            $poll = $this->deckChange($room, fn (Room $r): Poll => $this->deckService->addPoll($r, $this->pollParams(), $this->uid()));
            return new JSONResponse($this->pollView($poll), Http::STATUS_CREATED);
        });
    }

    #[NoAdminRequired]
    public function updatePoll(int $id, int $pollId): JSONResponse {
        return $this->colleague($id, true, function (Room $room) use ($pollId): JSONResponse {
            $version = $this->editVersion();
            $poll = $this->deckChange($room, function (Room $r) use ($pollId, $version): Poll {
                $this->deckService->assertColleagueMayChange($r, $pollId);
                return $this->deckService->updatePoll($r, $pollId, $this->pollParams(), $this->uid(), $version);
            });
            return new JSONResponse($this->pollView($poll));
        });
    }

    #[NoAdminRequired]
    public function deletePoll(int $id, int $pollId): JSONResponse {
        return $this->colleague($id, true, function (Room $room) use ($pollId): JSONResponse {
            $this->deckChange($room, function (Room $r) use ($pollId): void {
                $this->deckService->assertColleagueMayChange($r, $pollId);
                $this->deckService->deletePoll($r, $pollId);
            });
            return new JSONResponse([]);
        }, Http::STATUS_NOT_FOUND);
    }

    /** Body: { order: [pollId, …] }. */
    #[NoAdminRequired]
    public function reorder(int $id): JSONResponse {
        return $this->colleague($id, true, function (Room $room): JSONResponse {
            $order = $this->request->getParam('order', []);
            if (!is_array($order)) {
                return new JSONResponse(['message' => $this->l10n->t('Invalid order.')], Http::STATUS_BAD_REQUEST);
            }
            $this->deckChange($room, fn (Room $r) => $this->deckService->reorder($r, $order));
            return new JSONResponse([]);
        });
    }

    #[NoAdminRequired]
    public function uploadImage(int $id, int $pollId): JSONResponse {
        if ($limited = $this->rateLimited(Limits::RATE_UPLOAD_IMAGE)) {
            return $limited;
        }
        return $this->colleague($id, true, function (Room $room) use ($pollId): JSONResponse {
            $poll = $this->deckChange($room, function (Room $r) use ($pollId): ?Poll {
                $poll = $this->deckService->requirePollInRoom($r, $pollId);
                $upload = $this->request->getUploadedFile('image');
                // the image counts towards the budget of the room's owner (PollImageService)
                return is_array($upload) ? $this->imageService->store($poll, $upload) : null;
            });
            if ($poll === null) {
                return new JSONResponse(['message' => $this->l10n->t('No image received.')], Http::STATUS_BAD_REQUEST);
            }
            return new JSONResponse($this->pollView($poll));
        });
    }

    #[NoAdminRequired]
    public function deleteImage(int $id, int $pollId): JSONResponse {
        return $this->colleague($id, true, function (Room $room) use ($pollId): JSONResponse {
            $poll = $this->deckChange($room, fn (Room $r): Poll => $this->imageService->remove(
                $this->deckService->requirePollInRoom($r, $pollId),
            ));
            return new JSONResponse($this->pollView($poll));
        }, Http::STATUS_NOT_FOUND);
    }

    /**
     * The image of a shared question. NoCSRFRequired for the same reason as
     * RoomApiController::showImage: it sits in an <img src>. Only reads, and
     * checks the share.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function showImage(int $id, int $pollId): Response {
        return $this->colleague($id, false, function (Room $room) use ($pollId): Response {
            $poll = $this->deckService->requirePollInRoom($room, $pollId);
            $img = $this->imageService->read($poll);
            if ($img === null) {
                return new JSONResponse(['message' => $this->l10n->t('No image.')], Http::STATUS_NOT_FOUND);
            }
            return new DataDisplayResponse($img['content'], Http::STATUS_OK, ['Content-Type' => $img['mime']]);
        }, Http::STATUS_NOT_FOUND);
    }

    // ── internal ────────────────────────────────────────────────────────────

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

    /** @param callable(Room): JSONResponse $fn */
    private function owned(string $code, callable $fn): JSONResponse {
        try {
            $room = $this->roomService->getOwnedRoom($code, $this->uid());
        } catch (DoesNotExistException|NotOwnerException) {
            return $this->roomNotFound();
        }
        $this->touch($room);
        return $fn($room);
    }

    /**
     * Load a room shared with this account and map errors to HTTP like
     * RoomApiController::withRoom: 409 for the self-paced lock, 404 for a
     * room or question that is gone, $invalid for any other invalid input.
     *
     * @param callable(Room, string): Response $fn
     */
    private function colleague(int $id, bool $edit, callable $fn, int $invalid = Http::STATUS_BAD_REQUEST): Response {
        try {
            [$room, $access] = $this->shares->sharedRoom($id, $this->uid());
        } catch (DoesNotExistException) {
            return $this->roomNotFound();
        }
        if ($edit && $access !== ShareService::PERM_EDIT) {
            return new JSONResponse(['message' => $this->l10n->t('You may use this deck, but not edit it.')], Http::STATUS_FORBIDDEN);
        }
        $this->touch($room);
        try {
            return $fn($room, $access);
        } catch (EditConflictException $e) {
            return new JSONResponse($e->body($this->pollView($e->current)), Http::STATUS_CONFLICT);
        } catch (ConflictException $e) {
            return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
        } catch (RoomGoneException) {
            return $this->roomNotFound();
        } catch (PollNotFoundException $e) {
            return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_NOT_FOUND);
        } catch (\InvalidArgumentException $e) {
            return new JSONResponse(['message' => $e->getMessage()], $invalid);
        }
    }

    /** Deck change: locked in self-paced mode from the moment it opens (as for the owner). */
    private function deckChange(Room $room, callable $fn): mixed {
        if (!PaceService::isSelf($room)) {
            return $fn($room);
        }
        return $this->paceService->locked($room, function (Room $r) use ($fn): mixed {
            $this->paceService->assertDeckEditable($r);
            return $fn($r);
        });
    }

    private function pollView(Poll $poll): array {
        return ShareService::sharedPoll($this->deckService->ownerPoll($poll));
    }

    /** @return array<string, mixed> */
    private function pollParams(): array {
        $data = [];
        foreach (RoomApiController::POLL_FIELDS as $field) {
            $data[$field] = $this->request->getParam($field);
        }
        return $data;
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

    /** Activity for retention, at most one write per RoomMapper::TOUCH_INTERVAL. */
    private function touch(Room $room): void {
        $now = $this->timeFactory->getTime();
        if ($room->getTouchedAt() >= $now - RoomMapper::TOUCH_INTERVAL) {
            return;
        }
        $this->roomMapper->touch($room->getId(), $now);
    }

    private function roomNotFound(): JSONResponse {
        return new JSONResponse(['message' => $this->l10n->t('Room not found.')], Http::STATUS_NOT_FOUND);
    }

    private function notFound(): JSONResponse {
        return new JSONResponse(['message' => $this->l10n->t('Not found.')], Http::STATUS_NOT_FOUND);
    }
}
