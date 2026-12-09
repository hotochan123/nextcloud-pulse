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
use OCP\IL10N;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\TextToText;
use Psr\Log\LoggerInterface;

/**
 * Audience questions (Q&A) of a moderated room: participants send questions
 * from the tab "Questions" of their phones, the moderator releases them, the
 * others upvote them, one goes on the projector, then it is answered.
 *
 * Storage without a table of its own: a question is a row of `pulse_polls`
 * with type PollMapper::QA_TYPE (never part of the deck, see PollMapper):
 *   question  the text
 *   status    new | live | screen | answered | hidden
 *   options   JSON {name, ai, task, unavailable}: the optional name, the AI
 *             check (pending | held | ok, '' = none) and its task
 * Its rows in `pulse_votes`: the author's {"value":"ask"} and one
 * {"value":"up"} per upvote; the unique index (poll_id, voter_token) makes
 * that one vote per phone, and the author cannot vote for their own.
 *
 * What leaves the server for the audience never holds a voter token, the AI
 * state, or someone else's question that is not released. Every write runs
 * under the room lock (PaceService::locked); afterwards QaStamp::changed.
 */
class QaService {
    public const MAX_TEXT = 280;
    public const MAX_NAME = 32;
    /** Questions per phone (voter token) and room. */
    public const PER_PHONE = 10;
    /**
     * Questions per room that the desk has not hidden: what a flood fills,
     * the desk can make room in again by hiding it.
     */
    public const PER_ROOM = 300;
    /** Questions per room in all, hidden ones included: the rows a room can hold. */
    public const ROWS_MAX = 3 * self::PER_ROOM;
    /**
     * Per address and room within ADDR_PERIOD seconds (PublicVoteController).
     * A hall behind one address asks far fewer; one address alone needs
     * over an hour and a half to fill PER_ROOM.
     */
    public const ADDR_ASKS = 30;
    public const ADDR_VOTES = 1200;
    public const ADDR_PERIOD = 600;
    public const TASK_PREFIX = 'pulse-qa:';
    public const STATES = ['new', 'live', 'screen', 'answered', 'hidden'];
    public const ACTIONS = ['release', 'hide', 'show', 'screen', 'unscreen', 'answer', 'reopen'];

    private const ASK = 'ask';
    private const UP = 'up';

    public function __construct(
        private PollMapper $pollMapper,
        private VoteMapper $voteMapper,
        private PaceService $paceService,
        private QaStamp $stamp,
        private ITimeFactory $timeFactory,
        private IL10N $l10n,
        private IManager $tasks,
        private LoggerInterface $logger,
        private ?ModerationService $moderation = null,
    ) {
    }

    /** Audience questions exist in moderated rooms only (poll and quiz). */
    public static function available(Room $room): bool {
        return !PaceService::isSelf($room);
    }

    public function version(Room $room): string {
        return $this->stamp->stamp($room->getId());
    }

    // ── Participants ────────────────────────────────────────────────────────

    /**
     * Send a question.
     *
     * @throws \InvalidArgumentException  not available, empty or too long
     * @throws QaLimitException           a cap is reached
     * @throws RoomGoneException
     */
    public function ask(Room $room, #[\SensitiveParameter] string $voterToken, string $text, string $name): void {
        $this->assertAvailable($room);
        $text = self::clean($text, self::MAX_TEXT);
        if ($text === '') {
            throw new \InvalidArgumentException($this->l10n->t('Please enter a question.'));
        }
        if (mb_strlen($text) > self::MAX_TEXT) {
            throw new \InvalidArgumentException($this->l10n->t('Your question is too long (at most %d characters).', [self::MAX_TEXT]));
        }
        $name = self::clean($name, self::MAX_NAME);
        if (mb_strlen($name) > self::MAX_NAME) {
            throw new \InvalidArgumentException($this->l10n->t('The name is too long (at most %d characters).', [self::MAX_NAME]));
        }
        $poll = $this->paceService->locked($room, function (Room $r) use ($voterToken, $text, $name): Poll {
            $this->assertAvailable($r);
            $polls = $this->pollMapper->findQaByRoom($r->getId());
            $shown = array_filter($polls, static fn (Poll $p): bool => $p->getStatus() !== 'hidden');
            if (count($shown) >= self::PER_ROOM || count($polls) >= self::ROWS_MAX) {
                throw new QaLimitException($this->l10n->t('This room has reached the maximum number of questions.'));
            }
            $mine = 0;
            foreach ($this->voteMapper->findByPolls(array_map(static fn (Poll $p): int => $p->getId(), $polls), $voterToken) as $vote) {
                if ($vote->getValue() === self::ASK) {
                    $mine++;
                }
            }
            if ($mine >= self::PER_PHONE) {
                throw new QaLimitException($this->l10n->t('You have sent the maximum number of questions.'));
            }
            $now = $this->timeFactory->getTime();
            $poll = new Poll();
            $poll->setRoomId($r->getId());
            $poll->setType(PollMapper::QA_TYPE);
            $poll->setQuestion($text);
            $poll->setOptions((string)json_encode(['name' => $name], JSON_UNESCAPED_UNICODE));
            $poll->setStatus('new');
            $poll->setPosition(0);
            $poll->setCreatedAt($now);
            $poll = $this->pollMapper->insert($poll);
            $this->insertRow($poll->getId(), $voterToken, self::ASK, $now);
            return $poll;
        });
        $this->stamp->changed($room->getId());
        $this->checkWithAi($room, $poll);
    }

    /**
     * Upvote a released question ($up) or take the vote back.
     *
     * @throws PollNotFoundException      unknown, from another room, or not released
     * @throws \InvalidArgumentException  not available, own or answered question
     * @throws RoomGoneException
     */
    public function vote(Room $room, #[\SensitiveParameter] string $voterToken, int $id, bool $up): void {
        $this->assertAvailable($room);
        $this->paceService->locked($room, function (Room $r) use ($voterToken, $id, $up): void {
            $this->assertAvailable($r);
            $poll = $this->questionInRoom($r, $id);
            $state = $poll->getStatus();
            if ($state === 'answered') {
                throw new \InvalidArgumentException($this->l10n->t('This question has been answered.'));
            }
            if ($state !== 'live' && $state !== 'screen') {
                throw new PollNotFoundException($this->l10n->t('Question not found.'));
            }
            $row = null;
            try {
                $row = $this->voteMapper->findByPollAndToken($poll->getId(), $voterToken);
            } catch (DoesNotExistException) {
            }
            if ($row !== null && $row->getValue() === self::ASK) {
                throw new \InvalidArgumentException($this->l10n->t('You cannot vote for your own question.'));
            }
            if ($up && $row === null) {
                $this->insertRow($poll->getId(), $voterToken, self::UP, $this->timeFactory->getTime());
            } elseif (!$up && $row !== null) {
                $this->voteMapper->delete($row);
            }
        });
        $this->stamp->changed($room->getId());
    }

    /**
     * The phone's list: released and answered questions, plus the phone's
     * own in every state. Sorted: open ones by votes (then older first),
     * answered ones after them.
     *
     * @return array{items: list<array<string, mixed>>, available: bool, mineLeft: int}
     */
    public function publicList(Room $room, #[\SensitiveParameter] ?string $voterToken): array {
        if (!self::available($room)) {
            return ['available' => false, 'items' => [], 'mineLeft' => 0];
        }
        [$polls, $counts, $rows] = $this->load($room, $voterToken);
        $items = [];
        $mine = 0;
        foreach ($polls as $poll) {
            $row = $rows[$poll->getId()] ?? null;
            $isMine = $row === self::ASK;
            $mine += $isMine ? 1 : 0;
            $state = self::stateOf($poll);
            if (!$isMine && !in_array($state, ['live', 'screen', 'answered'], true)) {
                continue;
            }
            $items[] = [
                'id' => $poll->getId(),
                'text' => $poll->getQuestion(),
                'name' => self::nameOf($poll),
                'votes' => self::votes($counts, $poll),
                'voted' => $row === self::UP,
                'mine' => $isMine,
                'state' => $state,
                'createdAt' => $poll->getCreatedAt(),
            ];
        }
        return ['available' => true, 'items' => self::sorted($items), 'mineLeft' => max(0, self::PER_PHONE - $mine)];
    }

    /**
     * The question on the projector, null when none (projector state).
     *
     * @return ?array{id: int, text: string, name: string, votes: int}
     */
    public function screenItem(Room $room): ?array {
        if (!self::available($room)) {
            return null;
        }
        foreach ($this->pollMapper->findQaByRoom($room->getId()) as $poll) {
            if ($poll->getStatus() === 'screen') {
                $counts = $this->voteMapper->countByPolls([$poll->getId()]);
                return ['id' => $poll->getId(), 'text' => $poll->getQuestion(), 'name' => self::nameOf($poll), 'votes' => self::votes($counts, $poll)];
            }
        }
        return null;
    }

    // ── Moderator ───────────────────────────────────────────────────────────

    /**
     * The desk's list: every question with its state and AI check.
     *
     * @return array{available: bool, items: list<array<string, mixed>>, aiUnavailable: bool}
     */
    public function deskList(Room $room): array {
        if (!self::available($room)) {
            return ['available' => false, 'items' => [], 'aiUnavailable' => false];
        }
        [$polls, $counts] = $this->load($room, null);
        $now = $this->timeFactory->getTime();
        $items = [];
        $down = false;
        foreach ($polls as $poll) {
            $opt = self::optionsOf($poll);
            $down = $down || (isset($opt['unavailable']) && $now - (int)$opt['unavailable'] < ModerationService::NOTICE);
            $items[] = [
                'id' => $poll->getId(),
                'text' => $poll->getQuestion(),
                'name' => self::nameOf($poll),
                'votes' => self::votes($counts, $poll),
                'state' => self::stateOf($poll),
                'ai' => in_array($opt['ai'] ?? '', ['pending', 'held', 'ok'], true) ? $opt['ai'] : '',
                'createdAt' => $poll->getCreatedAt(),
            ];
        }
        return ['available' => true, 'items' => self::sorted($items), 'aiUnavailable' => $down];
    }

    /**
     * A moderator action on one question (ACTIONS).
     *
     * @throws PollNotFoundException      unknown or from another room
     * @throws \InvalidArgumentException  unknown action, not in a state it fits, not available
     * @throws RoomGoneException
     */
    public function act(Room $room, int $id, string $action): void {
        if (!in_array($action, self::ACTIONS, true)) {
            throw new \InvalidArgumentException($this->l10n->t('Invalid request.'));
        }
        $this->assertAvailable($room);
        $this->paceService->locked($room, function (Room $r) use ($id, $action): void {
            $this->assertAvailable($r);
            $poll = $this->questionInRoom($r, $id);
            $from = self::stateOf($poll);
            $to = match ($action) {
                'release' => $from === 'new' ? 'live' : null,
                'hide' => $from !== 'hidden' ? 'hidden' : null,
                'show' => $from === 'hidden' ? 'live' : null,
                'screen' => in_array($from, ['live', 'answered'], true) ? 'screen' : null,
                'unscreen' => $from === 'screen' ? 'live' : null,
                'answer' => in_array($from, ['live', 'screen'], true) ? 'answered' : null,
                'reopen' => $from === 'answered' ? 'live' : null,
            };
            if ($to === null) {
                throw new \InvalidArgumentException($this->l10n->t('This is not possible for this question right now.'));
            }
            if ($to === 'screen') {
                foreach ($this->pollMapper->findQaByRoom($r->getId()) as $other) {
                    if ($other->getStatus() === 'screen' && $other->getId() !== $poll->getId()) {
                        $this->pollMapper->setStatus($other->getId(), 'live');
                    }
                }
            }
            $this->pollMapper->setStatus($poll->getId(), $to);
        });
        $this->stamp->changed($room->getId());
    }

    /**
     * CSV rows after the deck: No. "Q<n>", question, type, name, votes, state.
     * Audience text goes through the formula guard.
     *
     * @return list<list<int|string>>
     */
    public function csvRows(Room $room): array {
        if (!self::available($room)) {
            return [];
        }
        [$polls, $counts] = $this->load($room, null);
        $rows = [];
        $nr = 0;
        foreach ($polls as $poll) {
            $nr++;
            $rows[] = [
                'Q' . $nr,
                CsvFormat::cell($poll->getQuestion()),
                $this->l10n->t('Audience question'),
                CsvFormat::cell(self::nameOf($poll)),
                self::votes($counts, $poll),
                $this->stateLabel(self::stateOf($poll)),
            ];
        }
        return $rows;
    }

    // ── AI check ────────────────────────────────────────────────────────────

    /** A new question while "AI help" is on: schedule its check. Never throws. */
    private function checkWithAi(Room $room, Poll $poll): void {
        try {
            if ($this->moderation === null || !$this->moderation->aiHelp($room) || !$this->moderation->aiAvailable($room->getOwnerUid())) {
                return;
            }
            $opt = self::optionsOf($poll);
            try {
                $task = new Task(TextToText::ID, ['input' => ModerationService::prompt([$poll->getQuestion()])],
                    Application::APP_ID, $room->getOwnerUid(), self::TASK_PREFIX . $poll->getId());
                $this->tasks->scheduleTask($task);
                $opt['ai'] = 'pending';
                $opt['task'] = (int)$task->getId();
            } catch (\Throwable $e) {
                $this->logger->warning('Pulse: could not schedule the AI check of an audience question', ['exception' => $e]);
                $opt['ai'] = 'ok';
                $opt['unavailable'] = $this->timeFactory->getTime();
            }
            $this->paceService->locked($room, function (Room $r) use ($poll, $opt): void {
                try {
                    $fresh = $this->pollMapper->findQa($poll->getId());
                } catch (DoesNotExistException) {
                    return;
                }
                $fresh->setOptions((string)json_encode($opt + self::optionsOf($fresh), JSON_UNESCAPED_UNICODE));
                $this->pollMapper->update($fresh);
            });
            $this->stamp->changed($room->getId());
        } catch (\Throwable $e) {
            $this->logger->warning('Pulse: AI check of an audience question failed', ['exception' => $e]);
        }
    }

    /** Result of a check (ModerationTaskListener): flagged → held, else ok. */
    public function onTaskResult(Task $task, bool $success): void {
        $customId = (string)$task->getCustomId();
        if ($task->getAppId() !== Application::APP_ID || !str_starts_with($customId, self::TASK_PREFIX)) {
            return;
        }
        $id = (int)substr($customId, strlen(self::TASK_PREFIX));
        try {
            $poll = $this->pollMapper->findQa($id);
        } catch (DoesNotExistException) {
            return;
        }
        $room = new Room();
        $room->setId($poll->getRoomId());
        $output = $success ? (string)(($task->getOutput() ?? [])['output'] ?? '') : '';
        $flagged = $success ? ModerationService::parse($output, 1) : null;
        try {
            $changed = $this->paceService->locked($room, function (Room $r) use ($id, $task, $flagged): bool {
                try {
                    $fresh = $this->pollMapper->findQa($id);
                } catch (DoesNotExistException) {
                    return false;
                }
                $opt = self::optionsOf($fresh);
                if (($opt['ai'] ?? '') !== 'pending' || (int)($opt['task'] ?? 0) !== (int)$task->getId()) {
                    return false;
                }
                unset($opt['task']);
                if ($flagged === null) {
                    $opt['ai'] = 'ok';
                    $opt['unavailable'] = $this->timeFactory->getTime();
                } else {
                    $opt['ai'] = in_array(0, $flagged, true) ? 'held' : 'ok';
                }
                $fresh->setOptions((string)json_encode($opt, JSON_UNESCAPED_UNICODE));
                $this->pollMapper->update($fresh);
                return true;
            });
            if ($changed) {
                $this->stamp->changed($poll->getRoomId());
            }
        } catch (RoomGoneException) {
            // the room was deleted meanwhile
        }
    }

    // ── internal ────────────────────────────────────────────────────────────

    /**
     * One line of audience text: cut before the regexes run, control
     * characters to spaces, invisible ones out, whitespace collapsed. One
     * character past $max is kept, so the caller can refuse an overlong text
     * instead of cutting it silently.
     */
    public static function clean(string $raw, int $max): string {
        $s = Input::clip(Input::str($raw), 4 * $max);
        $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s) ?? '';
        $s = preg_replace('/[\s\p{Z}]+/u', ' ', TallyService::cleanText($s)) ?? '';
        return TallyService::cleanText(mb_substr($s, 0, $max + 1));
    }

    /** @return array{0: Poll[], 1: array<int, int>, 2: array<int, string>} */
    private function load(Room $room, #[\SensitiveParameter] ?string $voterToken): array {
        $polls = $this->pollMapper->findQaByRoom($room->getId());
        $ids = array_map(static fn (Poll $p): int => $p->getId(), $polls);
        $rows = [];
        if ($voterToken !== null && $ids !== []) {
            foreach ($this->voteMapper->findByPolls($ids, $voterToken) as $vote) {
                $rows[$vote->getPollId()] = (string)$vote->getValue();
            }
        }
        return [$polls, $ids === [] ? [] : $this->voteMapper->countByPolls($ids), $rows];
    }

    /** Upvotes: every row but the author's. */
    private static function votes(array $counts, Poll $poll): int {
        return max(0, ($counts[$poll->getId()] ?? 0) - 1);
    }

    /**
     * Open ones (new, live, screen) by votes, then older first; answered and
     * hidden ones after them, older first.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private static function sorted(array $items): array {
        usort($items, static function (array $a, array $b): int {
            $da = in_array($a['state'], ['answered', 'hidden'], true) ? 1 : 0;
            $db = in_array($b['state'], ['answered', 'hidden'], true) ? 1 : 0;
            return [$da, $da ? 0 : -$a['votes'], $a['createdAt'], $a['id']] <=> [$db, $db ? 0 : -$b['votes'], $b['createdAt'], $b['id']];
        });
        return array_values($items);
    }

    private static function stateOf(Poll $poll): string {
        return in_array($poll->getStatus(), self::STATES, true) ? $poll->getStatus() : 'new';
    }

    private static function optionsOf(Poll $poll): array {
        $d = json_decode($poll->getOptions(), true);
        return is_array($d) ? $d : [];
    }

    private static function nameOf(Poll $poll): string {
        $name = self::optionsOf($poll)['name'] ?? '';
        return is_string($name) ? $name : '';
    }

    private function stateLabel(string $state): string {
        return match ($state) {
            'live' => $this->l10n->t('Released'),
            'screen' => $this->l10n->t('On the projector'),
            'answered' => $this->l10n->t('Answered'),
            'hidden' => $this->l10n->t('Hidden'),
            default => $this->l10n->t('New'),
        };
    }

    private function insertRow(int $pollId, #[\SensitiveParameter] string $voterToken, string $value, int $now): void {
        $vote = new Vote();
        $vote->setPollId($pollId);
        $vote->setVoterToken($voterToken);
        $vote->setPayload((string)json_encode(['value' => $value]));
        $vote->setCreatedAt($now);
        $this->voteMapper->insert($vote);
    }

    /** @throws PollNotFoundException */
    private function questionInRoom(Room $room, int $id): Poll {
        try {
            $poll = $this->pollMapper->findQa($id);
        } catch (DoesNotExistException) {
            throw new PollNotFoundException($this->l10n->t('Question not found.'));
        }
        if ($poll->getRoomId() !== $room->getId()) {
            throw new PollNotFoundException($this->l10n->t('Question not found.'));
        }
        return $poll;
    }

    /** @throws \InvalidArgumentException */
    private function assertAvailable(Room $room): void {
        if (!self::available($room)) {
            throw new \InvalidArgumentException($this->l10n->t('Audience questions are not available while the quiz runs at its own pace.'));
        }
    }
}
