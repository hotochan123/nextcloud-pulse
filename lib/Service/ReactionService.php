<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Service;

use OCA\Pulse\AppInfo\Application;
use OCA\Pulse\Db\Poll;
use OCA\Pulse\Db\PollMapper;
use OCA\Pulse\Db\Room;
use OCA\Pulse\Db\Vote;
use OCA\Pulse\Db\VoteMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception;
use OCP\IConfig;
use OCP\IL10N;

/**
 * Live reactions of a moderated room: six fixed reactions the phones send
 * at any time, the projector lets them rise at its edge (unless the
 * moderator switched that off), the desk shows the counts.
 *
 * Storage without a table of its own: one row of `pulse_polls` per room
 * with type PollMapper::RX_TYPE (never part of the deck, see PollMapper),
 * and one row of `pulse_votes` per phone (unique index poll_id, voter_token)
 * whose payload holds that phone's reactions and its rate window:
 *   {"c": {"heart": n, …}, "p": ["heart", …], "w": <start of the window>, "n": <taps in it>}
 * "p" are the kinds the phone has pressed right now: each phone counts once
 * per kind, like a like, and a second tap takes it back. "c" counts how often
 * the phone switched a kind on and never goes down, so the projector lets an
 * emoji rise for each new reaction and none for a take-back. A row written
 * before "p" existed has every kind with a count pressed.
 * The phone's row is changed by compare-and-set (VoteMapper::updatePayloadIf),
 * so parallel taps of one phone never pass the limit and no tap needs the
 * room lock; only creating the room's row takes it.
 *
 * What leaves the server for the audience never holds a voter token; a
 * phone gets only its own pressed kinds, never counts.
 */
class ReactionService {
    /** The reactions in the order of the phone's bar (same list in src/util/reactions.js). */
    public const KINDS = ['heart', 'like', 'question', 'slower', 'laugh', 'clap'];
    /** Reactions per phone within WINDOW seconds. */
    public const PER_PHONE = 10;
    public const WINDOW = 10;
    /** Phones (reaction rows) per room. */
    public const PER_ROOM = 2 * PaceService::MAX_JOINED;
    /** Per address and room within ADDR_PERIOD seconds (PublicVoteController). */
    public const ADDR = 6000;
    public const ADDR_PERIOD = 600;
    /** Owner preference: '1' = reactions off on the projector (default on). */
    public const PREF = 'reactions_off.';
    /** From this many people holding one of HINT_KINDS, the desk shows a hint. */
    public const HINT_AT = 5;
    /** The kinds that ask the moderator for something (a question, a slower pace). */
    public const HINT_KINDS = ['question', 'slower'];

    public function __construct(
        private PollMapper $pollMapper,
        private VoteMapper $voteMapper,
        private PaceService $paceService,
        private ReactionStamp $stamp,
        private ITimeFactory $timeFactory,
        private IL10N $l10n,
        private IConfig $config,
    ) {
    }

    /** Live reactions exist in moderated rooms only (poll and quiz). */
    public static function available(Room $room): bool {
        return !PaceService::isSelf($room);
    }

    public function version(Room $room): string {
        return $this->stamp->stamp($room->getId());
    }

    /**
     * One tap of a phone: sets the kind to $on (pressed or not); without $on
     * it switches the kind over. A tap that asks for the state the kind has
     * already changes nothing but still counts towards the limit. The phone
     * sends the state it shows, so two taps that reach the server in the
     * wrong order cannot leave it in the opposite state.
     *
     * @return list<string> the kinds the phone has pressed afterwards, in the order of KINDS
     * @throws \InvalidArgumentException  not available, unknown kind
     * @throws QaLimitException           the phone's or the room's limit
     * @throws RoomGoneException
     */
    public function react(Room $room, #[\SensitiveParameter] string $voterToken, string $kind, ?bool $on = null): array {
        if (!self::available($room)) {
            throw new \InvalidArgumentException($this->l10n->t('Not available while the quiz runs at its own pace.'));
        }
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException($this->l10n->t('Invalid request.'));
        }
        $rx = $this->roomRow($room);
        // A new row: insert; a unique violation means a parallel first tap of
        // the same phone, then it is the update path. An update that loses the
        // race reads again once; losing twice counts as too fast.
        for ($try = 0; $try < 3; $try++) {
            $row = null;
            try {
                $row = $this->voteMapper->findByPollAndToken($rx->getId(), $voterToken);
            } catch (DoesNotExistException) {
            }
            $now = $this->timeFactory->getTime();
            if ($row === null && $on === false) {
                // nothing pressed yet: nothing to take back, no row needed
                return [];
            }
            if ($row === null) {
                if ($this->voteMapper->countByPoll($rx->getId()) >= self::PER_ROOM) {
                    throw new QaLimitException($this->l10n->t('This room has reached the maximum number of participants.'));
                }
                $vote = new Vote();
                $vote->setPollId($rx->getId());
                $vote->setVoterToken($voterToken);
                $vote->setPayload(self::encode([$kind => 1], [$kind], $now, 1));
                $vote->setCreatedAt($now);
                try {
                    $this->voteMapper->insert($vote);
                    $this->stamp->changed($room->getId());
                    return [$kind];
                } catch (Exception $e) {
                    if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                        throw $e;
                    }
                    continue;
                }
            }
            $old = $row->getPayload();
            [$counts, $window, $taps, $pressed] = self::decode($old);
            if ($now >= $window + self::WINDOW) {
                $window = $now;
                $taps = 0;
            }
            if ($taps >= self::PER_PHONE) {
                throw new QaLimitException($this->l10n->t('Slow down a little.'));
            }
            $was = in_array($kind, $pressed, true);
            if ($was && $on !== true) {
                $pressed = array_values(array_diff($pressed, [$kind]));
            } elseif (!$was && $on !== false) {
                $pressed = self::ordered([...$pressed, $kind]);
                $counts[$kind] = ($counts[$kind] ?? 0) + 1;
            }
            if ($this->voteMapper->updatePayloadIf($row->getId(), $old, self::encode($counts, $pressed, $window, $taps + 1))) {
                $this->stamp->changed($room->getId());
                return $pressed;
            }
        }
        throw new QaLimitException($this->l10n->t('Slow down a little.'));
    }

    /**
     * The desk: how many phones have each kind pressed right now.
     *
     * @return array<string, int> every kind of KINDS, in that order
     */
    public function counts(Room $room): array {
        $out = array_fill_keys(self::KINDS, 0);
        foreach ($this->rows($room) as $vote) {
            foreach (self::decode($vote->getPayload())[3] as $kind) {
                $out[$kind]++;
            }
        }
        return $out;
    }

    /**
     * The projector: how often each kind was switched on over all phones
     * (never goes down, so a take-back lets nothing rise).
     *
     * @return array<string, int> every kind of KINDS, in that order
     */
    public function rises(Room $room): array {
        $out = array_fill_keys(self::KINDS, 0);
        foreach ($this->rows($room) as $vote) {
            foreach (self::decode($vote->getPayload())[0] as $kind => $n) {
                $out[$kind] += $n;
            }
        }
        return $out;
    }

    /**
     * The kinds one phone has pressed, in the order of KINDS; none in a
     * self-paced room or before its first tap.
     *
     * @return list<string>
     */
    public function mine(Room $room, #[\SensitiveParameter] string $voterToken): array {
        if (!self::available($room)) {
            return [];
        }
        $ids = array_map(static fn (Poll $p): int => $p->getId(), $this->pollMapper->findRx($room->getId()));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($this->voteMapper->findByPolls($ids, $voterToken) as $vote) {
            $out = [...$out, ...self::decode($vote->getPayload())[3]];
        }
        return self::ordered($out);
    }

    /** @return list<Vote> every phone row of the room */
    private function rows(Room $room): array {
        $ids = array_map(static fn (Poll $p): int => $p->getId(), $this->pollMapper->findRx($room->getId()));
        return $this->voteMapper->findByPolls($ids);
    }

    /** The desk: counts, the switch and the version. */
    public function desk(Room $room): array {
        if (!self::available($room)) {
            return ['available' => false, 'counts' => array_fill_keys(self::KINDS, 0), 'onScreen' => $this->onScreen($room), 'version' => '', 'hints' => []];
        }
        // version first: a reaction landing in between changes the next one
        $version = $this->version($room);
        $counts = $this->counts($room);
        return ['available' => true, 'counts' => $counts, 'onScreen' => $this->onScreen($room), 'version' => $version, 'hints' => self::hints($counts)];
    }

    /**
     * The desk's hints: each kind of HINT_KINDS that at least HINT_AT people
     * hold right now, in the order of HINT_KINDS. Only for the desk, never
     * for the projector.
     *
     * @param array<string, mixed> $counts people per kind (counts())
     * @return list<array{kind: string, count: int}>
     */
    public static function hints(array $counts): array {
        $out = [];
        foreach (self::HINT_KINDS as $kind) {
            $n = $counts[$kind] ?? 0;
            if (is_int($n) && $n >= self::HINT_AT) {
                $out[] = ['kind' => $kind, 'count' => $n];
            }
        }
        return $out;
    }

    /**
     * What the projector gets: the counts while the switch is on in a
     * moderated room, else null.
     *
     * @return ?array{counts: array<string, int>}
     */
    public function screenItem(Room $room): ?array {
        if (!self::available($room) || !$this->onScreen($room)) {
            return null;
        }
        return ['counts' => $this->rises($room)];
    }

    /** Part of the projector's state version: empty while the projector shows none. */
    public function screenVersion(Room $room): string {
        if (!self::available($room) || !$this->onScreen($room)) {
            return '';
        }
        return ':x' . $this->version($room);
    }

    public function onScreen(Room $room): bool {
        return $this->config->getUserValue($room->getOwnerUid(), Application::APP_ID, self::PREF . $room->getId(), '') !== '1';
    }

    /** @throws \InvalidArgumentException in a self-paced room */
    public function setOnScreen(Room $room, bool $on): void {
        if (!self::available($room)) {
            throw new \InvalidArgumentException($this->l10n->t('Not available while the quiz runs at its own pace.'));
        }
        if ($on) {
            $this->config->deleteUserValue($room->getOwnerUid(), Application::APP_ID, self::PREF . $room->getId());
        } else {
            $this->config->setUserValue($room->getOwnerUid(), Application::APP_ID, self::PREF . $room->getId(), '1');
        }
        $this->stamp->changed($room->getId());
    }

    /** The room's reaction row; created under the room lock on the first reaction. */
    private function roomRow(Room $room): Poll {
        $rows = $this->pollMapper->findRx($room->getId());
        if ($rows !== []) {
            return $rows[0];
        }
        return $this->paceService->locked($room, function (Room $r): Poll {
            $rows = $this->pollMapper->findRx($r->getId());
            if ($rows !== []) {
                return $rows[0];
            }
            $poll = new Poll();
            $poll->setRoomId($r->getId());
            $poll->setType(PollMapper::RX_TYPE);
            // a fixed text: NOT NULL, and an unchanged default is not written by the entity
            $poll->setQuestion('reactions');
            $poll->setOptions('[]');
            $poll->setStatus('rx');
            $poll->setPosition(0);
            $poll->setCreatedAt($this->timeFactory->getTime());
            return $this->pollMapper->insert($poll);
        });
    }

    /**
     * @param array<string, int> $counts
     * @param list<string> $pressed
     */
    private static function encode(array $counts, array $pressed, int $window, int $taps): string {
        return (string)json_encode(['c' => (object)$counts, 'p' => $pressed, 'w' => $window, 'n' => $taps]);
    }

    /**
     * Known kinds without repeats, in the order of KINDS.
     *
     * @param array<mixed> $kinds
     * @return list<string>
     */
    private static function ordered(array $kinds): array {
        return array_values(array_filter(self::KINDS, static fn (string $k): bool => in_array($k, $kinds, true)));
    }

    /**
     * A phone's row: switched-on counts, rate window, taps in it and the
     * pressed kinds; anything broken counts as empty.
     *
     * @return array{0: array<string, int>, 1: int, 2: int, 3: list<string>}
     */
    public static function decode(string $payload): array {
        $data = json_decode($payload, true);
        $counts = [];
        if (is_array($data) && is_array($data['c'] ?? null)) {
            foreach ($data['c'] as $kind => $n) {
                if (in_array($kind, self::KINDS, true) && is_int($n) && $n > 0) {
                    $counts[$kind] = $n;
                }
            }
        }
        $window = is_array($data) && is_int($data['w'] ?? null) ? $data['w'] : 0;
        $taps = is_array($data) && is_int($data['n'] ?? null) ? $data['n'] : 0;
        // a row from before "p": every kind it has a count for is pressed
        $pressed = is_array($data) && array_key_exists('p', $data)
            ? (is_array($data['p']) ? self::ordered($data['p']) : [])
            : self::ordered(array_keys($counts));
        return [$counts, $window, $taps, $pressed];
    }
}
