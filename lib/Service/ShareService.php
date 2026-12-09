<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Service;

use OCA\Pulse\Db\Poll;
use OCA\Pulse\Db\PollMapper;
use OCA\Pulse\Db\Room;
use OCA\Pulse\Db\RoomMapper;
use OCA\Pulse\Db\Share;
use OCA\Pulse\Db\ShareMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Collaboration\Collaborators\ISearch;
use OCP\DB\Exception as DbException;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;

/**
 * Sharing a room's deck with colleagues (Nextcloud users and groups).
 *
 * The right of a share is "use" (see the deck, copy it into an own room and
 * run that) or "edit" (also change the questions of the original). A
 * colleague never gets the room's results, players, moderation data or code:
 * the code is the participants' token, and with it the public projector and
 * summary would show the owner's rounds. Shared decks are therefore named by
 * the room id, and every view here leaves the code out.
 *
 * Nextcloud's sharing settings apply, to new shares and to every use of an
 * existing one: sharing switched off for the owner, group sharing off, "only
 * share with members of your groups".
 */
class ShareService {
    public const TYPE_USER = 0;
    public const TYPE_GROUP = 1;
    public const PERM_USE = 'use';
    public const PERM_EDIT = 'edit';
    public const ACCESS_OWNER = 'owner';

    /** Hits of the sharee search. */
    public const SEARCH_LIMIT = 10;

    public function __construct(
        private ShareMapper $shareMapper,
        private RoomMapper $roomMapper,
        private PollMapper $pollMapper,
        private IUserManager $userManager,
        private IGroupManager $groupManager,
        private IShareManager $shareManager,
        private ISearch $search,
        private IL10N $l10n,
        private ITimeFactory $timeFactory,
        private Limits $limits,
    ) {
    }

    // ── Access ──────────────────────────────────────────────────────────────

    /**
     * What $uid may do with $room: 'owner', 'edit', 'use' or null (nothing).
     * Read fresh on every request (group membership included), so removing a
     * share or leaving a group takes effect at once.
     */
    public function access(Room $room, string $uid): ?string {
        if ($uid === '') {
            return null;
        }
        if ($room->getOwnerUid() === $uid) {
            return self::ACCESS_OWNER;
        }
        if ($this->shareManager->sharingDisabledForUser($room->getOwnerUid())) {
            return null;
        }
        $best = null;
        foreach ($this->shareMapper->findByRoom($room->getId()) as $share) {
            if (!$this->reaches($share, $uid) || !$this->honoured($share, $room->getOwnerUid(), $uid)) {
                continue;
            }
            if ($share->getPermission() === self::PERM_EDIT) {
                return self::PERM_EDIT;
            }
            $best = self::PERM_USE;
        }
        return $best;
    }

    private function reaches(Share $share, string $uid): bool {
        if ($share->getShareType() === self::TYPE_USER) {
            return $share->getShareWith() === $uid;
        }
        if ($share->getShareType() === self::TYPE_GROUP) {
            return $this->groupManager->isInGroup($uid, $share->getShareWith());
        }
        return false;
    }

    /**
     * Does the share still fit Nextcloud's sharing settings? They are checked
     * when it is made (assertUserTarget, assertGroupTarget) and again on every
     * use: an admin who switches group sharing off, or on "only share with
     * members of your groups", cuts the shares made before as well.
     */
    private function honoured(Share $share, string $owner, string $uid): bool {
        $membersOnly = $this->shareManager->shareWithGroupMembersOnly();
        if ($share->getShareType() === self::TYPE_GROUP) {
            return $this->shareManager->allowGroupSharing()
                && (!$membersOnly || $this->groupManager->isInGroup($owner, $share->getShareWith()));
        }
        if (!$membersOnly) {
            return true;
        }
        $ownerUser = $this->userManager->get($owner);
        $user = $this->userManager->get($uid);
        return $ownerUser !== null && $user !== null
            && array_intersect($this->groupManager->getUserGroupIds($ownerUser), $this->groupManager->getUserGroupIds($user)) !== [];
    }

    /**
     * A room shared with $uid (not their own), with their right.
     *
     * @return array{0: Room, 1: string}
     * @throws DoesNotExistException unknown, own or not shared with $uid — one answer for all
     */
    public function sharedRoom(int $roomId, string $uid): array {
        $room = $this->roomMapper->findById($roomId);
        $access = $this->access($room, $uid);
        if ($access !== self::PERM_USE && $access !== self::PERM_EDIT) {
            throw new DoesNotExistException('Room not found');
        }
        return [$room, $access];
    }

    // ── The owner's side ────────────────────────────────────────────────────

    /** @return list<array{id:int, type:string, with:string, displayName:string, permission:string}> */
    public function listForRoom(Room $room): array {
        return array_map(fn (Share $s): array => $this->shareView($s), $this->shareMapper->findByRoom($room->getId()));
    }

    /**
     * Share the room with a user or group, or change the right of an
     * existing share to the same target.
     *
     * @return array{0: array, 1: bool} the share, and whether it is new
     * @throws \InvalidArgumentException a target Nextcloud's settings do not allow, or the cap
     * @throws SharingDisabledException sharing is switched off for the owner
     */
    public function add(Room $room, string $type, string $with, string $permission): array {
        $owner = $room->getOwnerUid();
        if ($this->shareManager->sharingDisabledForUser($owner)) {
            throw new SharingDisabledException($this->l10n->t('Sharing is switched off for your account.'));
        }
        $perm = $this->permission($permission);
        $shareType = match ($type) {
            'user' => self::TYPE_USER,
            'group' => self::TYPE_GROUP,
            default => throw new \InvalidArgumentException($this->l10n->t('Invalid request.')),
        };
        $with = trim($with);
        if ($shareType === self::TYPE_USER) {
            $this->assertUserTarget($owner, $with);
        } else {
            $this->assertGroupTarget($owner, $with);
        }
        try {
            $existing = $this->shareMapper->findTarget($room->getId(), $shareType, $with);
            if ($existing->getPermission() !== $perm) {
                $existing->setPermission($perm);
                $existing = $this->shareMapper->update($existing);
            }
            return [$this->shareView($existing), false];
        } catch (DoesNotExistException) {
            // a new target, below
        }
        $max = $this->limits->get(Limits::SHARES_PER_ROOM);
        if (count($this->shareMapper->findByRoom($room->getId())) >= $max) {
            throw new \InvalidArgumentException($this->l10n->t('A room can be shared at most %d times.', [$max]));
        }
        $share = new Share();
        $share->setRoomId($room->getId());
        $share->setShareType($shareType);
        $share->setShareWith($with);
        $share->setPermission($perm);
        $share->setCreatedAt($this->timeFactory->getTime());
        try {
            $share = $this->shareMapper->insert($share);
        } catch (DbException $e) {
            if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw $e;
            }
            // A parallel request shared with the same target first: set the right there.
            $share = $this->shareMapper->findTarget($room->getId(), $shareType, $with);
            $share->setPermission($perm);
            return [$this->shareView($this->shareMapper->update($share)), false];
        }
        return [$this->shareView($share), true];
    }

    /**
     * @throws DoesNotExistException no such share in this room
     * @throws \InvalidArgumentException unknown right
     */
    public function setPermission(Room $room, int $id, string $permission): array {
        $perm = $this->permission($permission);
        $share = $this->shareMapper->findInRoom($room->getId(), $id);
        if ($share->getPermission() !== $perm) {
            $share->setPermission($perm);
            $share = $this->shareMapper->update($share);
        }
        return $this->shareView($share);
    }

    /** @throws DoesNotExistException no such share in this room */
    public function remove(Room $room, int $id): void {
        $this->shareMapper->delete($this->shareMapper->findInRoom($room->getId(), $id));
    }

    /**
     * Users and groups the owner may share with, matching $term (Nextcloud's
     * own sharee search: its rules on listing accounts apply). Never the owner.
     *
     * @return list<array{type:string, with:string, displayName:string}>
     */
    public function searchSharees(string $owner, string $term): array {
        $term = trim($term);
        if ($term === '' || $this->shareManager->sharingDisabledForUser($owner)) {
            return [];
        }
        $types = [IShare::TYPE_USER];
        if ($this->shareManager->allowGroupSharing()) {
            $types[] = IShare::TYPE_GROUP;
        }
        [$result] = $this->search->search(mb_substr($term, 0, 64), $types, false, self::SEARCH_LIMIT, 0);
        $out = [];
        $seen = [];
        foreach ([['exact', 'users'], ['users'], ['exact', 'groups'], ['groups']] as $path) {
            $list = $result;
            foreach ($path as $key) {
                $list = is_array($list) ? ($list[$key] ?? []) : [];
            }
            foreach (is_array($list) ? $list : [] as $hit) {
                $value = $hit['value'] ?? [];
                $shareType = (int)($value['shareType'] ?? -1);
                $with = (string)($value['shareWith'] ?? '');
                $type = match ($shareType) {
                    IShare::TYPE_USER => 'user',
                    IShare::TYPE_GROUP => 'group',
                    default => null,
                };
                if ($type === null || $with === '' || ($type === 'user' && $with === $owner)) {
                    continue;
                }
                if (isset($seen[$type . ':' . $with])) {
                    continue;
                }
                $seen[$type . ':' . $with] = true;
                $out[] = ['type' => $type, 'with' => $with, 'displayName' => (string)($hit['label'] ?? $with)];
                if (count($out) >= self::SEARCH_LIMIT) {
                    return $out;
                }
            }
        }
        return $out;
    }

    // ── The colleague's side ────────────────────────────────────────────────

    /**
     * Rooms shared with $uid (not their own), each once with the best right.
     *
     * @return list<array{id:int, title:string, mode:string, pollCount:int, ownerName:string, permission:string}>
     */
    public function sharedWithMe(string $uid): array {
        $user = $this->userManager->get($uid);
        if ($user === null) {
            return [];
        }
        $groups = $this->groupManager->getUserGroupIds($user);
        $roomIds = [];
        foreach ($this->shareMapper->findForUser($uid, $groups) as $share) {
            $roomIds[$share->getRoomId()] = true;
        }
        $out = [];
        foreach (array_keys($roomIds) as $roomId) {
            try {
                $room = $this->roomMapper->findById($roomId);
            } catch (DoesNotExistException) {
                continue;
            }
            // The same rules as every use of the room (access()).
            $perm = $this->access($room, $uid);
            if ($perm !== self::PERM_USE && $perm !== self::PERM_EDIT) {
                continue;
            }
            $out[] = [
                'id' => $room->getId(),
                'title' => $room->titleOrEmpty(),
                'mode' => $room->getMode(),
                'pollCount' => $this->pollMapper->countByRoom($room->getId()),
                'ownerName' => $this->displayName($room->getOwnerUid()),
                'permission' => $perm,
                'createdAt' => $room->getCreatedAt(),
            ];
        }
        usort($out, static fn (array $a, array $b): int => $b['createdAt'] <=> $a['createdAt']);
        return $out;
    }

    /**
     * The shared deck as a colleague sees it: the questions with their
     * solutions and the flow settings a copy takes along — no code, no
     * cursor, no run state, no results. Who last edited a question is for
     * those who edit along (the edit conflict names them); a colleague who
     * may only use and copy the deck does not learn other colleagues' names.
     *
     * @param list<Poll> $polls the room's deck (DeckService::deck)
     * @param callable(Poll): array $ownerPoll DeckService::ownerPoll
     */
    public function sharedView(Room $room, string $access, array $polls, callable $ownerPoll): array {
        $poll = function (Poll $p) use ($access, $ownerPoll): array {
            $data = self::sharedPoll($ownerPoll($p));
            if ($access !== self::PERM_EDIT) {
                unset($data['updatedBy']);
            }
            return $data;
        };
        return [
            'id' => $room->getId(),
            'title' => $room->titleOrEmpty(),
            'mode' => $room->getMode(),
            'pace' => $room->getPace(),
            'timed' => $room->getTimed(),
            'feedback' => $room->getFeedback(),
            'revealAtEnd' => $room->getRevealAtEnd(),
            'ownerName' => $this->displayName($room->getOwnerUid()),
            'access' => $access,
            'polls' => array_map($poll, $polls),
        ];
    }

    /**
     * A question for a colleague: like the owner's view, but neutral (not
     * running, not revealed) and without the free-text answers the owner's
     * participants gave, whether graded wrong or correct.
     */
    public static function sharedPoll(array $data): array {
        $data['status'] = 'active';
        $data['startedAt'] = 0;
        if (is_array($data['answerKey'] ?? null)) {
            $data['answerKey'] = DeckService::authoredKey($data['answerKey']);
            unset($data['answerKey']['rejected']);
        }
        return $data;
    }

    // ── Cleanup ─────────────────────────────────────────────────────────────

    public function deleteForUser(string $uid): void {
        $this->shareMapper->deleteTarget(self::TYPE_USER, $uid);
    }

    public function deleteForGroup(string $gid): void {
        $this->shareMapper->deleteTarget(self::TYPE_GROUP, $gid);
    }

    /**
     * Every user and group some room is shared with, once each.
     *
     * @return list<array{0: int, 1: string}> share type, user or group ID
     */
    public function targets(): array {
        return $this->shareMapper->findTargets();
    }

    // ── internal ────────────────────────────────────────────────────────────

    /** @throws \InvalidArgumentException */
    private function permission(string $permission): string {
        if ($permission !== self::PERM_USE && $permission !== self::PERM_EDIT) {
            throw new \InvalidArgumentException($this->l10n->t('Invalid request.'));
        }
        return $permission;
    }

    /** @throws \InvalidArgumentException */
    private function assertUserTarget(string $owner, string $uid): void {
        if ($uid === $owner) {
            throw new \InvalidArgumentException($this->l10n->t('You cannot share a room with yourself.'));
        }
        $target = $uid === '' ? null : $this->userManager->get($uid);
        if ($target === null) {
            throw new \InvalidArgumentException($this->l10n->t('This account does not exist.'));
        }
        if ($this->shareManager->shareWithGroupMembersOnly()) {
            $ownerUser = $this->userManager->get($owner);
            $mine = $ownerUser === null ? [] : $this->groupManager->getUserGroupIds($ownerUser);
            if (array_intersect($mine, $this->groupManager->getUserGroupIds($target)) === []) {
                throw new \InvalidArgumentException($this->l10n->t('You can only share with members of your groups.'));
            }
        }
    }

    /** @throws \InvalidArgumentException */
    private function assertGroupTarget(string $owner, string $gid): void {
        if (!$this->shareManager->allowGroupSharing()) {
            throw new \InvalidArgumentException($this->l10n->t('Sharing with groups is switched off.'));
        }
        if ($gid === '' || !$this->groupManager->groupExists($gid)) {
            throw new \InvalidArgumentException($this->l10n->t('This group does not exist.'));
        }
        if ($this->shareManager->shareWithGroupMembersOnly() && !$this->groupManager->isInGroup($owner, $gid)) {
            throw new \InvalidArgumentException($this->l10n->t('You can only share with members of your groups.'));
        }
    }

    private function shareView(Share $share): array {
        $isUser = $share->getShareType() === self::TYPE_USER;
        $with = $share->getShareWith();
        $name = $isUser
            ? $this->displayName($with)
            : ($this->groupManager->get($with)?->getDisplayName() ?? $with);
        return [
            'id' => $share->getId(),
            'type' => $isUser ? 'user' : 'group',
            'with' => $with,
            'displayName' => $name,
            'permission' => $share->getPermission(),
        ];
    }

    private function displayName(string $uid): string {
        $name = $this->userManager->getDisplayName($uid);
        return $name === null || $name === '' ? $uid : $name;
    }
}
