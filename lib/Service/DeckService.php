<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Service;

use OCA\Pulse\Db\Poll;
use OCA\Pulse\Db\PollMapper;
use OCA\Pulse\Db\Room;
use OCA\Pulse\Db\RoomMapper;
use OCA\Pulse\Db\VoteMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IUserManager;

/**
 * A room's deck: create, edit, sort and delete questions, set the
 * cursor and build the owner's view of it. Contains the complete
 * input validation per question type (applyPollData + build* helpers) — new
 * question types and new composer fields go here.
 * Raw client values go through Input: lists, objects and non-numbers count as
 * not sent.
 */
class DeckService {
    private const TYPES_POLL = ['choice', 'words', 'scale', 'rank', 'match', 'slide'];
    private const TYPES_QUIZ = ['choice', 'truefalse', 'multi', 'number', 'text', 'rank', 'match', 'slide'];
    /** Characters of a slide's text (below its heading); longer text is cut like an explanation. */
    public const SLIDE_TEXT_MAX = 500;
    /** Free text: upper limit for one answer (characters). AnswerRules (the vote) and VoteService (grading) truncate to it as well. */
    public const TEXT_MAX = 100;
    /**
     * Free-text solution: the accepted answers that are participants' answers
     * graded correct (VoteService::applyGrades), not the author's.
     */
    public const GRADED = 'graded';
    private const MIN_OPTIONS = 2;
    private const MAX_OPTIONS = 8;
    /**
     * Characters of one answer option (choice, multi, rank). Longer labels
     * are cut, like every other label here — a sentence of an answer fits
     * easily, a megabyte of text in the options column does not get in.
     */
    public const OPTION_MAX = 200;
    /**
     * Free text: accepted answers stored with the question. The composer
     * offers eight; grading can add more, and editing the question sends
     * them back — the rest beyond this is dropped.
     */
    public const ACCEPTED_MAX = 50;
    /**
     * Characters of a quiz question's explanation (shown with the reveal).
     * Longer text is cut, like the option labels — the composer stops at the
     * same length, so only a hand-made request ever loses anything.
     */
    public const EXPLANATION_MAX = 500;
    /** Time limit of a quiz question in seconds (lower/upper bound). */
    private const QUIZ_MIN_LIMIT = 5;
    private const QUIZ_MAX_LIMIT = 300;

    public function __construct(
        private RoomMapper $roomMapper,
        private PollMapper $pollMapper,
        private VoteMapper $voteMapper,
        private CodeGenerator $codeGenerator,
        private PollImageService $imageService,
        private ITimeFactory $timeFactory,
        private IL10N $l10n,
        private Limits $limits,
        // the switch "AI help" in the room view
        ?ModerationService $moderation = null,
        // the switch "Reactions on projector" in the room view
        ?ReactionService $reactions = null,
        // the switch "Generated nicknames" in the room view
        ?IConfig $config = null,
        // AI tasks with participants' answers: they go with the question
        ?AiTaskCleanup $aiTasks = null,
        // display names of the edit stamps; null in tests: the account id stands in
        ?IUserManager $users = null,
    ) {
        $this->users = $users;
        $this->moderation = $moderation;
        $this->reactions = $reactions;
        $this->config = $config;
        $this->aiTasks = $aiTasks;
    }

    /** Not promoted, like $moderation. */
    private ?IConfig $config = null;

    /** Not promoted: tests build the service without its constructor, then it stays null. */
    private ?ModerationService $moderation = null;
    private ?ReactionService $reactions = null;
    private ?AiTaskCleanup $aiTasks = null;
    private ?IUserManager $users = null;

    // ── Polls ─────────────────────────────────────────────────────────────────

    /**
     * Append a question to the end of the deck. Does NOT make it active — the presenter
     * navigates via setCurrent(). That way a deck can be built in advance.
     *
     * @param array{type?:string, question?:string, options?:array, maxWords?:int} $data
     * @throws \InvalidArgumentException on invalid input, or when the room
     *                                   already holds Limits::POLLS_PER_ROOM questions
     */
    public function addPoll(Room $room, array $data, ?string $uid = null): Poll {
        $max = $this->limits->get(Limits::POLLS_PER_ROOM);
        if ($this->pollMapper->countByRoom($room->getId()) >= $max) {
            throw $this->tooManyPolls($max);
        }
        $poll = new Poll();
        $poll->setRoomId($room->getId());
        $poll->setStatus('active');
        $poll->setPosition($this->pollMapper->nextPosition($room->getId()));
        $poll->setCreatedAt($this->timeFactory->getTime());
        // Edit stamp: version 0 (column default), written by whoever created it.
        $poll->setUpdatedAt($poll->getCreatedAt());
        if ($uid !== null && $uid !== '') {
            $poll->setUpdatedBy($uid);
        }
        $this->applyPollData($poll, $data, $room->getMode() === 'quiz');
        $poll = $this->pollMapper->insert($poll);
        // Counted again: parallel requests all passed the check above before
        // any of them had written. Over the cap, this one takes its question back.
        if ($this->pollMapper->countByRoom($room->getId()) > $max) {
            $this->pollMapper->delete($poll);
            throw $this->tooManyPolls($max);
        }
        return $poll;
    }

    private function tooManyPolls(int $max): \InvalidArgumentException {
        return new \InvalidArgumentException($this->l10n->t('A room can hold at most %d questions.', [$max]));
    }

    /**
     * Edit an existing question. Since choice options get new IDs, the
     * existing votes of this question are discarded (otherwise they would point nowhere).
     *
     * Edit stamp: $version is the version the composer loaded. When it is
     * sent and someone saved the question since, nothing is written and an
     * EditConflictException (409) carries the current question. Without it
     * (older clients) the last save wins, as before. Either way a save counts
     * the version up and records $uid and the time.
     *
     * @throws PollNotFoundException the question is missing or belongs to another room
     * @throws \InvalidArgumentException invalid input
     * @throws EditConflictException
     */
    public function updatePoll(Room $room, int $pollId, array $data, ?string $uid = null, ?int $version = null): Poll {
        $poll = $this->requirePollInRoom($room, $pollId);
        $quiz = $room->getMode() === 'quiz';
        if ($version !== null && $version !== $poll->getVersion()) {
            throw $this->editConflict($poll, $data, $quiz);
        }
        $base = $poll->getVersion();
        // Hidden answers stay hidden when the question is only reworded; a new
        // type has other answers, so its state starts empty.
        $oldType = $poll->getType();
        $mod = $poll->getModeration();
        $wasGraded = [];
        foreach ((array)($poll->getAnswerKeyArray()[self::GRADED] ?? []) as $g) {
            $wasGraded[TallyService::normalizeText((string)$g)] = true;
        }
        $this->applyPollData($poll, $data, $room->getMode() === 'quiz');
        // An edit keeps which accepted answers participants gave (authoredKey).
        if ($wasGraded !== [] && $poll->getType() === 'text') {
            $key = $poll->getAnswerKeyArray();
            $graded = array_values(array_filter((array)($key['accepted'] ?? []),
                static fn ($a): bool => is_string($a) && isset($wasGraded[TallyService::normalizeText($a)])));
            if ($graded !== []) {
                $poll->setAnswerKey(json_encode($key + [self::GRADED => $graded]));
            }
        }
        if ($mod !== [] && $poll->getType() === $oldType) {
            $poll->setModeration($mod);
        }
        // New content, votes gone — then the old progress state no longer
        // applies either. If 'locked'/startedAt stayed, the edited question
        // and its solution would show up as "revealed" in the overall summary at once.
        // Exceptions, so that fixing a typo does not upset anything in the room:
        //  · 'ended' stays — the quiz stays over, the room stays on the final standings.
        //    (The votes of this question are lost as with every edit,
        //    and so are their points in the final standings.)
        //  · the running question stays as it is; only a running
        //    quiz timer restarts (the votes are gone, after all).
        //  · a revealed quiz question on screen runs again: every vote is
        //    gone, so everybody answers anew on the same footing (quiz
        //    questions have no "Open again").
        $current = $room->getActivePollId() === $poll->getId();
        if (!$current && $poll->getStatus() !== 'ended') {
            $poll->setStatus('active');
            $poll->setStartedAt(0);
        } elseif ($current && $room->getMode() === 'quiz' && $poll->getStatus() !== 'ended') {
            $poll->setStatus('active');
            $poll->setStartedAt($this->timeFactory->getTime());
        }
        $poll->setVersion($base + 1);
        $poll->setUpdatedBy($uid !== null && $uid !== '' ? $uid : null);
        $poll->setUpdatedAt($this->timeFactory->getTime());
        if ($version === null) {
            $poll = $this->pollMapper->update($poll);
        } else {
            // Version and content in one transaction: of two saves that loaded
            // the same version, the second writes nothing (its votes stay as
            // well) and reports the first one's content.
            $saved = $this->pollMapper->updateAtVersion($poll, $base);
            if ($saved === null) {
                throw $this->editConflict($this->requirePollInRoom($room, $pollId), $data, $quiz);
            }
            $poll = $saved;
        }
        $this->voteMapper->deleteByPoll($poll->getId());
        return $poll;
    }

    /**
     * Reorder the deck: position = index in the given ID list.
     * All IDs must belong to the room (otherwise aborting before any change would be nicer,
     * but requirePollInRoom throws per foreign ID -> the caller sends the real deck).
     *
     * @param array<mixed> $pollIds
     * @throws PollNotFoundException a missing or foreign ID
     * @throws \InvalidArgumentException a non-number in the deck
     */
    public function reorder(Room $room, array $pollIds): void {
        // Check all first, then write -> no partial change on a foreign ID.
        // array_values: if a JSON object arrives instead of the list, the keys would be
        // text, and setPosition(int, int) would break with a TypeError (500).
        $ids = [];
        foreach (array_values($pollIds) as $raw) {
            $id = Input::int($raw);
            if ($id === null) {
                throw new \InvalidArgumentException($this->l10n->t('Invalid order.'));
            }
            $ids[] = $id;
        }
        foreach ($ids as $id) {
            $this->requirePollInRoom($room, $id);
        }
        foreach ($ids as $pos => $id) {
            $this->pollMapper->setPosition($id, $pos);
        }
    }

    /**
     * Would addPoll accept this question? The message it would refuse it
     * with, or null. Nothing is written (the checks run on a throwaway entity).
     */
    public function check(array $data, bool $quiz): ?string {
        try {
            $this->applyPollData(new Poll(), $data, $quiz);
            return null;
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }
    }

    /**
     * The question types of a room mode.
     *
     * @return list<string>
     */
    public static function types(bool $quiz): array {
        return $quiz ? self::TYPES_QUIZ : self::TYPES_POLL;
    }

    /**
     * The quiz switch "Partial credit" of a multiple-answer, ordering or
     * matching question as a part of its answer key: only when on, so a key
     * without it stays exactly as before. Anything but a clear yes is off.
     *
     * @return array{partial?: true}
     */
    private function partialFlag(array $data, bool $quiz): array {
        return $quiz && Input::flag($data['partialCredit'] ?? null) === true ? ['partial' => true] : [];
    }

    /**
     * Validates type/question/options and writes them into the entity (without persisting).
     *
     * @throws \InvalidArgumentException
     */
    private function applyPollData(Poll $poll, array $data, bool $quiz = false): void {
        $type = Input::str($data['type'] ?? null);
        $allowed = $quiz ? self::TYPES_QUIZ : self::TYPES_POLL;
        if (!in_array($type, $allowed, true)) {
            throw new \InvalidArgumentException($quiz ? $this->l10n->t('Unknown quiz question type.') : $this->l10n->t('Unknown question type.'));
        }
        $question = trim(Input::str($data['question'] ?? null));
        if ($question === '') {
            throw new \InvalidArgumentException($type === 'slide'
                ? $this->l10n->t('The heading must not be empty.')
                : $this->l10n->t('The question must not be empty.'));
        }
        // Rejected rather than cut: the composer keeps the text open, and a
        // question silently losing its end would change what it asks.
        $maxLength = $this->limits->get(Limits::QUESTION_LENGTH);
        if (mb_strlen($question) > $maxLength) {
            throw new \InvalidArgumentException($this->l10n->t('The question can be at most %d characters long.', [$maxLength]));
        }
        $poll->setType($type);
        $poll->setQuestion($question);
        // Reset the type fields first, then set them per type.
        $poll->setCorrectOption('');
        $poll->setAnswerKey(null);
        $poll->setMaxWords(0);
        $poll->setOptions('[]');
        $poll->setTimeLimit(0);
        $poll->setExplanation(null);

        switch ($type) {
            case 'choice':
                $options = $this->buildOptions($data['options'] ?? []);
                $poll->setOptions(json_encode($options));
                if ($quiz) {
                    $idx = Input::int($data['correctIndex'] ?? null);
                    if ($idx === null || !isset($options[$idx])) {
                        throw new \InvalidArgumentException($this->l10n->t('Please mark the correct answer.'));
                    }
                    $poll->setCorrectOption($options[$idx]['id']);
                }
                break;
            case 'truefalse':
                // The labels are stored as well — they are in the language
                // in which the question was created.
                $options = $this->buildOptions([$this->l10n->t('True'), $this->l10n->t('False')]);
                $poll->setOptions(json_encode($options));
                $idx = Input::int($data['correctIndex'] ?? null);
                if ($idx !== 0 && $idx !== 1) {
                    throw new \InvalidArgumentException($this->l10n->t('Please mark either True or False as correct.'));
                }
                $poll->setCorrectOption($options[$idx]['id']);
                break;
            case 'multi':
                $options = $this->buildOptions($data['options'] ?? []);
                $poll->setOptions(json_encode($options));
                $correct = $this->pickCorrectIds($options, $data['correctIndexes'] ?? []);
                $poll->setAnswerKey(json_encode(['correct' => $correct] + $this->partialFlag($data, $quiz)));
                break;
            case 'rank':
                // Ordering: the same options as for choice — in the quiz the input
                // order in the composer IS the correct solution, so no extra
                // field is needed. A poll has no solution; there only the
                // audience's order counts.
                $options = $this->buildOptions($data['options'] ?? []);
                $poll->setOptions(json_encode($options));
                if ($quiz) {
                    $poll->setAnswerKey(json_encode(['order' => array_column($options, 'id')] + $this->partialFlag($data, $quiz)));
                }
                break;
            case 'match':
                // Matching: the pairs from the composer are split into two lists
                // (items on the left, targets on the right). In the quiz the pairing
                // is the solution; in a poll it only shows how the audience
                // matches — no answerKey is stored there.
                [$config, $map] = $this->buildMatch($data['pairs'] ?? []);
                $poll->setOptions(json_encode($config));
                if ($quiz) {
                    $poll->setAnswerKey(json_encode(['map' => $map] + $this->partialFlag($data, $quiz)));
                }
                break;
            case 'number':
                [$target, $tol] = $this->buildNumberKey($data);
                $poll->setAnswerKey(json_encode(['target' => $target, 'tolerance' => $tol]));
                break;
            case 'text':
                $accepted = $this->buildAcceptedAnswers($data['answers'] ?? []);
                $poll->setAnswerKey(json_encode(['accepted' => $accepted, 'rejected' => []]));
                break;
            case 'scale':
                $poll->setOptions(json_encode($this->buildScale($data)));
                break;
            case 'words':
                $poll->setMaxWords(max(1, min(5, Input::int($data['maxWords'] ?? null) ?? 3)));
                break;
            case 'slide':
                // A slide only shows: heading (the question field), text and image.
                // No answers, no time limit, no solution: in a quiz as well.
                $poll->setOptions(json_encode(['text' => $this->buildSlideText($data['text'] ?? null)]));
                return;
        }

        if ($quiz) {
            $limit = Input::int($data['timeLimit'] ?? null) ?? 30;
            $poll->setTimeLimit(max(self::QUIZ_MIN_LIMIT, min(self::QUIZ_MAX_LIMIT, $limit)));
            // Only a quiz has a reveal; a poll ignores the field (stays NULL).
            $poll->setExplanation($this->buildExplanation($data['explanation'] ?? null));
        }
    }

    /**
     * Quiz explanation: plain text, line breaks kept (normalised to \n),
     * trimmed, cut to EXPLANATION_MAX characters. Empty -> null (none).
     */
    private function buildExplanation(mixed $raw): ?string {
        $text = str_replace(["\r\n", "\r"], "\n", Input::str($raw));
        $text = trim(mb_substr(trim($text), 0, self::EXPLANATION_MAX));
        return $text === '' ? null : $text;
    }

    /**
     * Slide text: plain text like the explanation (line breaks kept as \n,
     * trimmed), cut to SLIDE_TEXT_MAX characters; empty is allowed.
     */
    private function buildSlideText(mixed $raw): string {
        $text = str_replace(["\r\n", "\r"], "\n", Input::str($raw));
        return trim(mb_substr(trim($text), 0, self::SLIDE_TEXT_MAX));
    }

    /**
     * Multi: take the matching option IDs from a list of option indexes
     * (at least one, all within the valid range).
     *
     * @param list<array{id:string,label:string}> $options
     * @return list<string>
     * @throws \InvalidArgumentException
     */
    private function pickCorrectIds(array $options, mixed $rawIndexes): array {
        if (!is_array($rawIndexes)) {
            $rawIndexes = [];
        }
        $ids = [];
        foreach ($rawIndexes as $raw) {
            $i = Input::int($raw);
            if ($i !== null && isset($options[$i])) {
                $ids[$options[$i]['id']] = true;
            }
        }
        $ids = array_map('strval', array_keys($ids)); // a digits-only ID would be an int key
        if (count($ids) === 0) {
            throw new \InvalidArgumentException($this->l10n->t('Please mark at least one correct answer.'));
        }
        sort($ids);
        return $ids;
    }

    /**
     * Estimation question: target number (required) + tolerance (≥ 0). Both stored as numbers.
     *
     * @return array{0: int|float, 1: int|float}
     * @throws \InvalidArgumentException
     */
    private function buildNumberKey(array $data): array {
        // Finite: "1e999" would be INF, and json_encode fails on that.
        $target = Input::number($data['target'] ?? null);
        if ($target === null) {
            throw new \InvalidArgumentException($this->l10n->t('Please enter a target number.'));
        }
        $tol = Input::number($data['tolerance'] ?? null);
        if ($tol === null || $tol < 0) {
            $tol = 0;
        }
        return [$target, abs($tol)];
    }

    /**
     * Free text: the accepted answers given by the author. Stored raw
     * (for a nice display), deduplicated via the normal form. At least one.
     *
     * @return list<string>
     * @throws \InvalidArgumentException
     */
    private function buildAcceptedAnswers(mixed $raw): array {
        if (is_string($raw)) {
            $raw = [$raw];
        }
        if (!is_array($raw)) {
            $raw = [];
        }
        $seen = [];
        $out = [];
        foreach ($raw as $entry) {
            $val = trim(Input::str($entry));
            if ($val === '') {
                continue;
            }
            $val = mb_substr($val, 0, self::TEXT_MAX);
            $norm = TallyService::normalizeText($val);
            if (isset($seen[$norm])) {
                continue;
            }
            $seen[$norm] = true;
            $out[] = $val;
            if (count($out) >= self::ACCEPTED_MAX) {
                break;
            }
        }
        if (count($out) === 0) {
            throw new \InvalidArgumentException($this->l10n->t('Please provide at least one correct answer.'));
        }
        return $out;
    }

    /**
     * Scale config. Mode 'single' (min fixed at 1, scaleMax 2–20, histogram) or
     * 'spectrum' (min fixed at 0, 3–8 aspects each 0..X, radar).
     *
     * @return array
     */
    private function buildScale(array $data): array {
        $max = Input::int($data['scaleMax'] ?? null) ?? 5;
        $max = max(2, min(20, $max));
        $mode = $data['scaleMode'] ?? 'single';
        if (!in_array($mode, ['single', 'spectrum', 'compass'], true)) {
            $mode = 'single';
        }
        if ($mode === 'spectrum') {
            return [
                'mode' => 'spectrum',
                'min' => 0,
                'max' => $max,
                'aspects' => $this->buildAspects($data['aspects'] ?? []),
            ];
        }
        if ($mode === 'compass') {
            $range = max(2, min(20, Input::int($data['range'] ?? null) ?? 5));
            return [
                'mode' => 'compass',
                'range' => $range,
                'axisX' => $this->buildAxis($data['axisX'] ?? []),
                'axisY' => $this->buildAxis($data['axisY'] ?? []),
                'cornerLabels' => $this->buildCorners($data['cornerLabels'] ?? []),
                'heatmapThreshold' => max(2, min(9999, Input::int($data['heatmapThreshold'] ?? null) ?? 45)),
            ];
        }
        return [
            'mode' => 'single',
            'min' => 1,
            'max' => $max,
            'minLabel' => mb_substr(trim(Input::str($data['minLabel'] ?? null)), 0, 40),
            'maxLabel' => mb_substr(trim(Input::str($data['maxLabel'] ?? null)), 0, 40),
        ];
    }

    /**
     * Spectrum aspects: 3–8 entries, each with a stable ID, a name (required) and
     * optional pole labels. Empty names are dropped; > 8 is capped.
     *
     * @return list<array{id:string,label:string,poleLow:string,poleHigh:string}>
     * @throws \InvalidArgumentException
     */
    private function buildAspects(mixed $raw): array {
        if (!is_array($raw)) {
            $raw = [];
        }
        $out = [];
        foreach ($raw as $a) {
            if (!is_array($a)) {
                continue;
            }
            $label = mb_substr(trim(Input::str($a['label'] ?? null)), 0, 40);
            if ($label === '') {
                continue;
            }
            $out[] = [
                'id' => $this->codeGenerator->optionId(),
                'label' => $label,
                'poleLow' => mb_substr(trim(Input::str($a['poleLow'] ?? null)), 0, 40),
                'poleHigh' => mb_substr(trim(Input::str($a['poleHigh'] ?? null)), 0, 40),
            ];
            if (count($out) >= 8) {
                break;
            }
        }
        if (count($out) < 3) {
            throw new \InvalidArgumentException($this->l10n->t('Please name at least three aspects.'));
        }
        return $out;
    }

    /**
     * Compass axis: title + two pole labels, all three required.
     *
     * @return array{title:string,poleLow:string,poleHigh:string}
     * @throws \InvalidArgumentException
     */
    private function buildAxis(mixed $a): array {
        $a = is_array($a) ? $a : [];
        $title = mb_substr(trim(Input::str($a['title'] ?? null)), 0, 40);
        $lo = mb_substr(trim(Input::str($a['poleLow'] ?? null)), 0, 40);
        $hi = mb_substr(trim(Input::str($a['poleHigh'] ?? null)), 0, 40);
        if ($title === '' || $lo === '' || $hi === '') {
            throw new \InvalidArgumentException($this->l10n->t('Please give both axes a title and two pole labels each.'));
        }
        return ['title' => $title, 'poleLow' => $lo, 'poleHigh' => $hi];
    }

    /**
     * Compass corner labels: up to four, optional. Order
     * [bottom-left, bottom-right, top-left, top-right].
     *
     * @return list<string>
     */
    private function buildCorners(mixed $raw): array {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $c) {
            $out[] = mb_substr(trim(Input::str($c)), 0, 40);
            if (count($out) >= 4) {
                break;
            }
        }
        return $out;
    }

    /**
     * Set the cursor: which question is on right now (0 = none / presentation at rest).
     * Only the current question accepts votes (recordVote resolves via active_poll_id).
     *
     * @throws PollNotFoundException the question is missing or belongs to another room
     */
    public function setCurrent(Room $room, int $pollId): void {
        if ($pollId !== 0) {
            $poll = $this->requirePollInRoom($room, $pollId);
            if ($room->getMode() === 'quiz') {
                // (Re)start the timer and open the question — unless every
                // phone has had its solution in this run: opening it again
                // would give whoever had not answered full points for copying
                // it. Going back to such a question only shows it, revealed as
                // it was. After the final standings a jump starts a new run.
                if (!$this->solutionShown($room, $poll)) {
                    $poll->setStartedAt($this->timeFactory->getTime());
                    $poll->setStatus('active');
                    $this->pollMapper->update($poll);
                    // Opening a question after the final standings (one that
                    // was skipped) ends the end: a leftover 'ended' question
                    // would otherwise still mean "quiz over".
                    $this->pollMapper->unmarkEnded($room->getId(), $poll->getId());
                }
            } elseif ($poll->getStartedAt() === 0) {
                // Poll: no timer, but the timestamp marks "has been shown".
                // The overall summary for the phone only includes questions that were shown
                // (StateService::wasShown) — otherwise the whole deck would be in it in advance.
                $poll->setStartedAt($this->timeFactory->getTime());
                $this->pollMapper->update($poll);
            }
        }
        $room->setActivePollId($pollId);
        $this->roomMapper->update($room);
    }

    /**
     * A solution as its author wrote it, for what leaves the owner's room —
     * copies for colleagues, their view of the deck, deck files: no answer of
     * the owner's participants, neither those graded correct nor those
     * graded wrong. Other question types pass unchanged.
     */
    public static function authoredKey(array $key): array {
        $graded = [];
        foreach ((array)($key[self::GRADED] ?? []) as $g) {
            $graded[TallyService::normalizeText((string)$g)] = true;
        }
        if (isset($key['accepted']) && is_array($key['accepted'])) {
            $key['accepted'] = array_values(array_filter(
                $key['accepted'],
                static fn ($a): bool => is_string($a) && !isset($graded[TallyService::normalizeText($a)]),
            ));
        }
        if (array_key_exists('rejected', $key)) {
            $key['rejected'] = [];
        }
        unset($key[self::GRADED]);
        return $key;
    }

    /**
     * Field groups of a question as the composer edits them, in the order the
     * 409 of a refused save lists the differences (EditConflictException).
     */
    public const EDIT_FIELDS = ['type', 'question', 'text', 'answers', 'solution', 'time', 'explanation', 'settings'];

    private function editConflict(Poll $current, array $data, bool $quiz): EditConflictException {
        $mine = clone $current;
        $this->applyPollData($mine, $data, $quiz);
        // Answers participants gave and the owner graded are not part of what
        // an author writes (authoredKey): left out on both sides.
        $graded = [];
        foreach ((array)($current->getAnswerKeyArray()[self::GRADED] ?? []) as $g) {
            $graded[TallyService::normalizeText((string)$g)] = true;
        }
        $a = self::editView($current, $graded);
        $b = self::editView($mine, $graded);
        $fields = array_values(array_filter(self::EDIT_FIELDS,
            static fn (string $f): bool => json_encode($a[$f]) !== json_encode($b[$f])));
        return new EditConflictException(
            $this->l10n->t('Someone else saved this question while you were editing it.'),
            $current,
            $this->displayName($current->getUpdatedBy()),
            $fields,
        );
    }

    /**
     * A question's content by field group, comparable across saves: option
     * ids are new on every save, so labels count and a solution points at
     * positions instead of ids.
     *
     * @param array<string,true> $graded normalised participant answers to leave out
     * @return array<string,mixed>
     */
    private static function editView(Poll $p, array $graded): array {
        $type = $p->getType();
        $ids = [];
        $answers = null;
        $settings = null;
        $text = null;
        if ($type === 'scale') {
            $settings = self::withoutIds($p->getScaleConfig());
        } elseif ($type === 'slide') {
            $text = $p->getSlideText();
        } elseif ($type === 'match') {
            $cfg = $p->getMatchConfig();
            foreach ($cfg['items'] as $k => $o) {
                $ids[$o['id']] = 'i' . $k;
            }
            foreach ($cfg['targets'] as $k => $o) {
                $ids[$o['id']] = 't' . $k;
            }
            $answers = [array_column($cfg['items'], 'label'), array_column($cfg['targets'], 'label')];
        } else {
            $options = $p->getOptionsArray();
            foreach ($options as $k => $o) {
                if (is_array($o)) {
                    $ids[(string)($o['id'] ?? '')] = '#' . $k;
                }
            }
            $answers = $options === [] ? null : array_map(static fn ($o): string => is_array($o) ? (string)($o['label'] ?? '') : '', $options);
        }
        if ($type === 'words') {
            $settings = $p->getMaxWords();
        }
        $key = $p->getAnswerKeyArray();
        unset($key[self::GRADED], $key['rejected']);
        if (isset($key['accepted']) && is_array($key['accepted'])) {
            $key['accepted'] = array_values(array_filter($key['accepted'],
                static fn ($a): bool => is_string($a) && !isset($graded[TallyService::normalizeText($a)])));
        }
        return [
            'type' => $type,
            'question' => $p->getQuestion(),
            'text' => $text,
            'answers' => $answers,
            'solution' => self::mapIds([$p->getCorrectOption(), $key], $ids),
            'time' => $p->getTimeLimit(),
            'explanation' => $p->explanationOrEmpty(),
            'settings' => $settings,
        ];
    }

    private static function withoutIds(mixed $v): mixed {
        if (!is_array($v)) {
            return $v;
        }
        unset($v['id']);
        return array_map([self::class, 'withoutIds'], $v);
    }

    /** @param array<string,string> $ids */
    private static function mapIds(mixed $v, array $ids): mixed {
        if (is_string($v)) {
            return $ids[$v] ?? $v;
        }
        if (is_array($v)) {
            $out = [];
            foreach ($v as $k => $x) {
                $out[is_string($k) && isset($ids[$k]) ? $ids[$k] : $k] = self::mapIds($x, $ids);
            }
            return $out;
        }
        return $v;
    }

    /**
     * Display name of an edit stamp's account; null for none and for an
     * account that no longer exists: its raw id is not shown to colleagues
     * (the client says "Someone").
     */
    private function displayName(?string $uid): ?string {
        if ($uid === null || $uid === '') {
            return null;
        }
        $name = $this->users?->getDisplayName($uid);
        return $name !== null && $name !== '' ? $name : null;
    }

    /**
     * May a colleague with "edit" change or delete this question? Not while
     * the owner runs it, nor once it has answers in the owner's room: an edit
     * or a delete takes those along (updatePoll, deletePoll), and results and
     * run control stay with the owner.
     *
     * @throws PollNotFoundException the question is missing or belongs to another room
     * @throws ConflictException
     */
    public function assertColleagueMayChange(Room $room, int $pollId): void {
        $poll = $this->requirePollInRoom($room, $pollId);
        if ($room->getActivePollId() === $poll->getId()) {
            throw new ConflictException($this->l10n->t('The owner is presenting this question right now.'));
        }
        if ($this->voteMapper->countByPoll($poll->getId()) > 0) {
            throw new ConflictException($this->l10n->t('This question already has answers in the owner\'s room. Copy the deck to change it.'));
        }
    }

    public function deletePoll(Room $room, int $pollId): void {
        $poll = $this->requirePollInRoom($room, $pollId);
        // The question first, then its votes: a vote written in between finds
        // its question gone and takes itself back (VoteService::assertSameRun).
        $this->pollMapper->delete($poll);
        if ($room->getActivePollId() === $pollId) {
            $room->setActivePollId(0);
            $this->roomMapper->update($room);
        }
        $this->voteMapper->deleteByPoll($poll->getId());
        $this->imageService->discard($poll);
        $this->aiTasks?->forget($room->getOwnerUid(), [$poll->getId()]);
    }

    /** @return Poll[] ordered deck */
    public function deck(Room $room): array {
        return $this->pollMapper->findByRoom($room->getId());
    }

    /**
     * Question including the correct answer — only for owner views (deck editor,
     * presentation, summary). Participants only get correctOption
     * (and answerKey, explanation) at the reveal (see publicState).
     */
    public function ownerPoll(Poll $poll): array {
        $data = $poll->jsonSerialize();
        $data['correctOption'] = $poll->getCorrectOption();
        $data['answerKey'] = $poll->getAnswerKeyArray();
        $data['explanation'] = $poll->explanationOrEmpty();
        // The edit stamp: the composer sends the version back when it saves.
        $data['version'] = $poll->getVersion();
        $data['updatedBy'] = $this->displayName($poll->getUpdatedBy());
        $data['updatedAt'] = $poll->getUpdatedAt();
        return $data;
    }

    /**
     * Room including its deck as a serialisable array (for GET /rooms/{code}). In
     * self-paced mode including the window (state, deadline, question count), otherwise
     * `window: null`.
     */
    public function roomView(Room $room): array {
        $polls = $this->deck($room);
        $data = $room->jsonSerialize();
        $data['window'] = PaceService::isSelf($room)
            // in the draft the count the window will freeze: questions only, no slides
            ? PaceService::windowView($room, $this->timeFactory->getTime(), count(array_filter($polls, static fn (Poll $p): bool => !$p->isSlide())))
            : null;
        // The composer warns "Saving resets the n votes of this question" only when
        // there are some: the answers saved per question, one query for the deck.
        // Owner view only; a colleague's sharedView does not carry it.
        $votes = $polls === [] ? [] : $this->voteMapper->countByPolls(array_map(static fn (Poll $p): int => $p->getId(), $polls));
        $data['polls'] = array_map(
            fn (Poll $p) => $this->ownerPoll($p) + ['votes' => $votes[$p->getId()] ?? 0],
            $polls,
        );
        // Switch "AI help": its menu item only shows with a provider set up.
        return $data + [
            'aiHelp' => $this->moderation?->aiHelp($room) ?? false,
            'aiAvailable' => $this->moderation?->aiAvailable($room->getOwnerUid()) ?? false,
            'reactionsOnScreen' => $this->reactions?->onScreen($room) ?? true,
            'generatedNames' => NicknameGenerator::enabled($this->config, $room),
            // The deck's card "Last round": when and with how many (owner only;
            // a colleague's sharedView and the room list do not carry it).
            'lastRound' => $polls === [] ? null : $this->voteMapper->lastRound(array_map(static fn (Poll $p): int => $p->getId(), $polls)),
        ];
    }

    public function resetPoll(Room $room, int $pollId): void {
        $poll = $this->requirePollInRoom($room, $pollId);
        $this->voteMapper->deleteByPoll($poll->getId());
        // A fresh start of the question: nothing hidden, nothing held back.
        if ($poll->getModeration() !== []) {
            $poll->setModeration([]);
            $this->pollMapper->update($poll);
        }
    }

    /** Pause voting (no new votes), results are kept. */
    /** @throws ConflictException a slide (nothing to pause or reveal) */
    public function lockPoll(Room $room, int $pollId): void {
        $poll = $this->requirePollInRoom($room, $pollId);
        $this->assertNotSlide($poll);
        if ($poll->getStatus() === 'active') {
            $this->pollMapper->setStatus($poll->getId(), 'locked');
        }
    }

    /** @throws ConflictException a slide */
    public function unlockPoll(Room $room, int $pollId): void {
        $poll = $this->requirePollInRoom($room, $pollId);
        $this->assertNotSlide($poll);
        if ($poll->getStatus() === 'locked') {
            $this->pollMapper->setStatus($poll->getId(), 'active');
        }
    }

    // ── internal ────────────────────────────────────────────────────────────

    /**
     * Has the audience had this quiz question's solution in the running run?
     * Revealed after the question ('locked'); with "Reveal at the end"
     * 'locked' only means the time is up, nobody has seen a solution yet.
     * Once the quiz is over (a question 'ended', the final standings), a jump
     * to a question starts a new run on purpose: it opens again and the old
     * final standings end (unmarkEnded). A practice run counts no points and
     * ends in the lobby, not in final standings: its questions always open.
     */
    private function solutionShown(Room $room, Poll $poll): bool {
        if ($room->getPractice()) {
            return false;
        }
        foreach ($this->pollMapper->findByRoom($room->getId()) as $p) {
            if ($p->getStatus() === 'ended') {
                return false;
            }
        }
        return !$room->getRevealAtEnd() && $poll->getStatus() === 'locked';
    }

    /** @throws ConflictException */
    private function assertNotSlide(Poll $poll): void {
        if ($poll->isSlide()) {
            throw new ConflictException($this->l10n->t('A slide has nothing to reveal.'));
        }
    }

    /** @throws PollNotFoundException */
    public function requirePollInRoom(Room $room, int $pollId): Poll {
        try {
            $poll = $this->pollMapper->find($pollId);
        } catch (DoesNotExistException) {
            throw new PollNotFoundException($this->l10n->t('Question not found.'));
        }
        if ($poll->getRoomId() !== $room->getId()) {
            throw new PollNotFoundException($this->l10n->t('This question does not belong to this room.'));
        }
        return $poll;
    }

    /**
     * Matching: build the two lists from the composer's pairs [{left, right}, …].
     * Both sides get their own IDs; the solution is the
     * mapping item ID -> target ID. Identical target labels are NOT
     * merged: two items may point to the same target, in which case the
     * target simply appears twice in the choice — otherwise the shorter list
     * would give the duplicate away.
     *
     * @param mixed $raw list of {left, right}
     * @return array{0: array{items:list<array{id:string,label:string}>, targets:list<array{id:string,label:string}>}, 1: array<string,string>}
     * @throws \InvalidArgumentException
     */
    private function buildMatch(mixed $raw): array {
        if (!is_array($raw)) {
            throw new \InvalidArgumentException($this->l10n->t('Please provide at least two pairs.'));
        }
        $pairs = [];
        foreach ($raw as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $left = trim(Input::str($entry['left'] ?? null));
            $right = trim(Input::str($entry['right'] ?? null));
            // Half-filled rows are a trap: "left without right" could not be
            // matched, "right without left" would be a target without a purpose.
            if ($left === '' xor $right === '') {
                throw new \InvalidArgumentException($this->l10n->t('Please fill in both sides of every pair.'));
            }
            if ($left !== '') {
                $pairs[] = [mb_substr($left, 0, self::TEXT_MAX), mb_substr($right, 0, self::TEXT_MAX)];
            }
        }
        if (count($pairs) < self::MIN_OPTIONS || count($pairs) > self::MAX_OPTIONS) {
            throw new \InvalidArgumentException($this->l10n->t('Please provide between %1$d and %2$d pairs.', [self::MIN_OPTIONS, self::MAX_OPTIONS]));
        }
        $items = [];
        $targets = [];
        $map = [];
        foreach ($pairs as [$left, $right]) {
            $itemId = $this->codeGenerator->optionId();
            $targetId = $this->codeGenerator->optionId();
            $items[] = ['id' => $itemId, 'label' => $left];
            $targets[] = ['id' => $targetId, 'label' => $right];
            $map[$itemId] = $targetId;
        }
        return [['items' => $items, 'targets' => $targets], $map];
    }

    /**
     * @param mixed $raw list of labels (strings)
     * @return list<array{id:string,label:string}>
     */
    private function buildOptions(mixed $raw): array {
        if (!is_array($raw)) {
            throw new \InvalidArgumentException($this->l10n->t('Options are missing.'));
        }
        $labels = [];
        foreach ($raw as $entry) {
            // accepts both ["A","B"] and [{"label":"A"}, …]
            $label = trim(Input::str(is_array($entry) ? ($entry['label'] ?? null) : $entry));
            if ($label !== '') {
                $labels[] = mb_substr($label, 0, self::OPTION_MAX);
            }
        }
        if (count($labels) < self::MIN_OPTIONS || count($labels) > self::MAX_OPTIONS) {
            throw new \InvalidArgumentException($this->l10n->t('Please provide between %1$d and %2$d options.', [self::MIN_OPTIONS, self::MAX_OPTIONS]));
        }
        $options = [];
        foreach ($labels as $label) {
            $options[] = ['id' => $this->codeGenerator->optionId(), 'label' => $label];
        }
        return $options;
    }
}
