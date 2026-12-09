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
use OCP\IConfig;
use OCP\IL10N;

/**
 * Read views on a room: live results for the moderator, the public
 * participant state, the overall results (internal and public), the
 * CSV export and the cheap change fingerprints for adaptive polling.
 * Writes nothing.
 *
 * Self-paced quiz (PaceService::isSelf): the public views, the
 * moderator results and their versions delegate to PaceStateService in their
 * first line — the moderated code here stays untouched.
 *
 * Section references (§…) point to the design notes of the redesign and of the
 * self-paced quiz, which are not in the public repository (see "References in
 * code comments" in docs/DEVELOPMENT.md).
 */
class StateService {
    public function __construct(
        private PollMapper $pollMapper,
        private VoteMapper $voteMapper,
        private TallyService $tallyService,
        private DeckService $deckService,
        private VoteService $voteService,
        private RoomService $roomService,
        private ITimeFactory $timeFactory,
        private IL10N $l10n,
        private IConfig $config,
        // only touched in self-paced mode:
        private PaceStateService $paceState,
        // filter before the projector (hidden answers, AI check)
        ?ModerationService $moderation = null,
        // "Group with AI" (themes on the desk and, once released, on the projector)
        ?ThemeService $themes = null,
        // AI grading suggestion (desk only)
        ?GradingSuggestionService $grading = null,
        // audience questions (the projector shows the one put on it; CSV)
        ?QaService $qa = null,
        // live reactions (the projector lets them rise unless switched off)
        ?ReactionService $reactions = null,
    ) {
        $this->moderation = $moderation;
        $this->themes = $themes;
        $this->grading = $grading;
        $this->qa = $qa;
        $this->reactions = $reactions;
    }

    /** Not promoted: tests build the service without its constructor, then it stays null. */
    private ?ModerationService $moderation = null;
    private ?ThemeService $themes = null;
    private ?GradingSuggestionService $grading = null;
    private ?QaService $qa = null;
    private ?ReactionService $reactions = null;

    /** The tally the audience sees: without hidden or held back answers. */
    private function audienceTally(Poll $poll): array {
        $votes = $this->voteMapper->findByPoll($poll->getId());
        return $this->moderation !== null
            ? $this->moderation->publicTally($this->tallyService, $poll, $votes)
            : $this->tallyService->tally($poll, $votes);
    }

    /** The moderator's tally of a moderated question, with the filter block. */
    private function deskTally(Room $room, Poll $poll, ?array $votes = null): array {
        $votes ??= $this->voteMapper->findByPoll($poll->getId());
        if ($this->moderation === null) {
            return $this->tallyService->tally($poll, $votes);
        }
        $tally = $this->moderation->moderatorTally($this->tallyService, $room, $poll, $votes);
        if ($this->themes !== null && isset($tally['moderation']) && ThemeService::offered($room)) {
            $tally['moderation']['groups'] = $this->themes->deskView($poll, $votes);
        }
        if ($this->grading !== null) {
            $tally = $this->grading->decorate($poll, $tally);
        }
        return $tally;
    }

    /** The solution for the reveal, without hidden free-text answers. */
    private function audienceAnswerKey(Poll $poll): array {
        return $this->moderation !== null ? $this->moderation->publicAnswerKey($poll) : $poll->getAnswerKeyArray();
    }

    /** Clock-driven part of the versions (answers waiting for the AI check). */
    private function moderationVersion(Poll $poll): string {
        return $poll->getModeration() === [] ? '' : ModerationService::versionPart($poll, $this->timeFactory->getTime());
    }

    /**
     * The deck without its slides: slides take no answers, so no result,
     * export or overview lists them, and the numbering counts questions only.
     *
     * @param ?Poll[] $deck the deck when the caller has it already
     * @return list<Poll>
     */
    private function questions(Room $room, ?array $deck = null): array {
        $deck ??= $this->deckService->deck($room);
        return array_values(array_filter($deck, static fn (Poll $p): bool => !$p->isSlide()));
    }

    /**
     * Overall summary: every question of the deck with its tally.
     *
     * In a quiz every tally also carries `fullyCorrect`: how many answers got
     * full marks (a vote's `correct` flag: with partial credit it is set only
     * at full marks, a free-text answer only once accepted). Self-paced, only
     * final answers count, as on the leaderboard. A poll room has null.
     *
     * @return list<array{poll:array, results:array}>
     */
    public function summary(Room $room): array {
        $quiz = $room->getMode() === 'quiz';
        $final = $quiz && PaceService::isSelf($room) ? $this->paceState->finalVoteFilter($room) : null;
        $out = [];
        foreach ($this->questions($room) as $poll) {
            $votes = $this->voteMapper->findByPoll($poll->getId());
            $results = $this->deskTally($room, $poll, $votes);
            $results['fullyCorrect'] = $quiz ? self::fullyCorrect($votes, $final) : null;
            $out[] = [
                'poll' => $this->deckService->ownerPoll($poll),
                'results' => $results,
            ];
        }
        return $out;
    }

    /**
     * Number of answers with full marks among $votes; with $final only those
     * it accepts (self-paced: an answer still in its correction window does
     * not count yet).
     *
     * @param Vote[] $votes
     * @param ?callable(Vote): bool $final
     */
    public static function fullyCorrect(array $votes, ?callable $final = null): int {
        $n = 0;
        foreach ($votes as $vote) {
            $d = json_decode($vote->getPayload(), true);
            if (is_array($d) && ($d['correct'] ?? false) === true && ($final === null || $final($vote))) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * The numbers on top of the summary that its question list does not
     * carry: how many took part (distinct voters on the deck's questions,
     * demo votes not counted; the meaning of the room list's "last round")
     * and how many slides the deck has.
     *
     * @return array{participants:int, slides:int}
     */
    public function summaryOverview(Room $room): array {
        $deck = $this->deckService->deck($room);
        $questions = $this->questions($room, $deck);
        $ids = array_map(static fn (Poll $p): int => $p->getId(), $questions);
        $round = $ids === [] ? null : $this->voteMapper->lastRound($ids);
        return [
            'participants' => $round['participants'] ?? 0,
            'slides' => count($deck) - count($questions),
        ];
    }

    /**
     * Results of all questions as CSV (long format, one row per answer).
     * Numbers in the export's language (see num()); separator, quoting and
     * BOM as in the self-paced export (CsvFormat::document).
     */
    public function exportCsv(Room $room): string {
        $rows = [[
            $this->l10n->t('No.'),
            $this->l10n->t('Question'),
            $this->l10n->t('Type'),
            $this->l10n->t('Answer'),
            $this->l10n->t('Votes'),
            $this->l10n->t('Share'),
        ]];

        $nr = 0;
        foreach ($this->questions($room) as $poll) {
            $nr++;
            $tally = $this->tallyService->tally($poll, $this->voteMapper->findByPoll($poll->getId()));
            // Hidden answers stay in the export, marked.
            if ($this->moderation !== null) {
                $tally = $this->moderation->markForCsv($room, $poll, $tally);
            }
            array_push($rows, ...$this->csvRows($nr, $poll, $tally));
        }
        // Audience questions after the deck, with their votes and state.
        if ($this->qa !== null) {
            array_push($rows, ...$this->qa->csvRows($room));
        }
        return CsvFormat::document($rows);
    }

    /**
     * Every question of the deck with the tally the audience sees (hidden and
     * held back answers left out) and its result rows as in the CSV (answer,
     * votes, share), but as plain text: no formula guard, the caller escapes
     * for its own format. For the AI summary (AiSummaryService).
     *
     * @return list<array{poll: Poll, tally: array, rows: list<array{0:string, 1:int|string, 2:int|string}>}>
     */
    public function resultRows(Room $room): array {
        $out = [];
        foreach ($this->questions($room) as $poll) {
            $tally = $this->audienceTally($poll);
            $out[] = ['poll' => $poll, 'tally' => $tally, 'rows' => $this->cells($poll, $tally, false)];
        }
        return $out;
    }

    /**
     * The rows of one question: number, question and type, followed by
     * answer, votes and share from the row builder for its type (the same
     * split as TallyService::tally). Every builder returns those last three
     * cells per row.
     *
     * @param array $tally result of TallyService::tally
     * @return list<list<int|string>>
     */
    private function csvRows(int $nr, Poll $poll, array $tally): array {
        $lead = [$nr, $poll->getQuestion(), $this->typeLabel($poll->getType())];
        $cells = $this->cells($poll, $tally, true);
        // Partial credit: how many answers were fully and partly right (this
        // export has no row per person).
        if (is_array($tally['credit'] ?? null)) {
            $total = (int)$tally['total'];
            foreach ([[$this->l10n->t('Fully right'), (int)$tally['credit']['full']], [$this->l10n->t('Partly right'), (int)$tally['credit']['partial']]] as [$label, $count]) {
                $cells[] = [$label, $count, $total > 0 ? round($count / $total * 100) . '%' : ''];
            }
        }
        return array_map(static fn (array $row): array => [...$lead, ...$row], $cells);
    }

    /**
     * Answer, votes and share per row from the row builder of the question's
     * type. $csv: audience text goes through the CSV formula guard.
     *
     * @return list<array{0:string, 1:int|string, 2:int|string}>
     */
    private function cells(Poll $poll, array $tally, bool $csv): array {
        $type = $poll->getType();
        $mode = $tally['mode'] ?? 'single';
        return match (true) {
            $type === 'scale' && $mode === 'spectrum' => $this->spectrumRows($tally),
            $type === 'scale' && $mode === 'compass' => $this->compassRows($tally),
            $type === 'match' => $this->matchRows($tally),
            $type === 'rank' => $this->rankRows($tally),
            $type === 'text' => $this->textRows($tally, $csv),
            default => $this->defaultRows($type, $tally, $csv),
        };
    }

    /**
     * Spectrum: one row per aspect (mean + answer count) instead of
     * value/share.
     *
     * @return list<array{0:string, 1:int|string, 2:int|string}>
     */
    private function spectrumRows(array $tally): array {
        $rows = [];
        foreach ($tally['results'] as $row) {
            $avg = $this->num($row['average']);
            $label = $this->l10n->t('%s · average', [$row['label']]);
            $rows[] = [$label, $avg, $row['n']];
        }
        if (count($tally['results']) === 0) {
            $rows[] = [$this->l10n->t('(no aspects)'), 0, ''];
        }
        return $rows;
    }

    /**
     * Compass: centre of gravity + one point (X / Y) per vote.
     *
     * @return list<array{0:string, 1:int|string, 2:int|string}>
     */
    private function compassRows(array $tally): array {
        $c = $tally['centroid'] ?? null;
        $ct = $c
            ? $this->num($c['x']) . ' / ' . $this->num($c['y'])
            : '—';
        $rows = [[$this->l10n->t('Centre of gravity (X / Y)'), $ct, $tally['total']]];
        foreach ($tally['points'] as $p) {
            $rows[] = [$this->l10n->t('Point (X / Y)'), $p['x'] . ' / ' . $p['y'], ''];
        }
        return $rows;
    }

    /**
     * Matching: one row per pairing "item → target" that was actually chosen.
     * All combinations would be 64 rows of noise with eight pairs.
     *
     * @return list<array{0:string, 1:int|string, 2:int|string}>
     */
    private function matchRows(array $tally): array {
        if ((int)$tally['total'] === 0) {
            return [[$this->l10n->t('(no answers)'), 0, '']];
        }
        $rows = [];
        foreach ($tally['results'] as $row) {
            foreach ($row['targets'] as $target) {
                if ($target['count'] === 0) {
                    continue;
                }
                $share = $row['n'] > 0 ? round($target['count'] / $row['n'] * 100) . '%' : '';
                $label = $this->l10n->t('%1$s → %2$s', [$row['label'], $target['label']]);
                $rows[] = [$label, $target['count'], $share];
            }
        }
        return $rows;
    }

    /**
     * Ranking: one row per option with the mean place and the number of
     * first places.
     *
     * @return list<array{0:string, 1:int|string, 2:int|string}>
     */
    private function rankRows(array $tally): array {
        $rows = [];
        foreach ($tally['results'] as $rank => $row) {
            $avg = $this->num($row['average']);
            $rows[] = [
                $this->l10n->t('%1$s. %2$s · average place %3$s', [$rank + 1, $row['label'], $avg]),
                $row['first'], $row['n'],
            ];
        }
        if (count($tally['results']) === 0) {
            $rows[] = [$this->l10n->t('(no answers)'), 0, ''];
        }
        return $rows;
    }

    /**
     * Free text: one row per answer group (same normal form) in the
     * spelling of the first answer, as in grading, defused against formulas
     * (CsvFormat::cell). The tally is called `answers` here,
     * not `results` — which is why the generic rows (defaultRows) ran into a
     * TypeError (500).
     *
     * @return list<array{0:string, 1:int|string, 2:int|string}>
     */
    private function textRows(array $tally, bool $csv = true): array {
        $total = (int)$tally['total'];
        $rows = [];
        foreach ($tally['answers'] as $row) {
            $count = (int)$row['count'];
            $share = $total > 0 ? round($count / $total * 100) . '%' : '';
            $sample = (string)$row['sample'];
            $rows[] = [$csv ? CsvFormat::cell($sample) : $sample, $count, $share];
        }
        if (count($tally['answers']) === 0) {
            $rows[] = [$this->l10n->t('(no answers)'), 0, ''];
        }
        return $rows;
    }

    /**
     * Every other type (choice, true/false, multiple answers, word cloud,
     * number guess, single scale): one row per result with its share of
     * all votes; a scale adds its average.
     *
     * @return list<array{0:string, 1:int|string, 2:int|string}>
     */
    private function defaultRows(string $type, array $tally, bool $csv = true): array {
        $total = (int)$tally['total'];
        $rows = [];
        foreach ($tally['results'] as $row) {
            $count = (int)$row['count'];
            $share = $total > 0 ? round($count / $total * 100) . '%' : '';
            $rows[] = [$this->answerLabel($type, $row, $csv), $count, $share];
        }
        if ($type === 'scale') {
            $rows[] = [$this->l10n->t('Average'), $this->num($tally['average']), ''];
        }
        if (count($tally['results']) === 0) {
            // Word cloud without answers -> the question is still visible in the export.
            $rows[] = [$this->l10n->t('(no answers)'), 0, ''];
        }
        return $rows;
    }

    /** A number in the export's language (rule in CsvFormat::number). */
    private function num(float|int|string $value): string {
        return CsvFormat::number($value, $this->l10n->getLocaleCode());
    }

    /** Type label (rule in CsvFormat::typeLabel, also used by the self-paced export). */
    private function typeLabel(string $type): string {
        return CsvFormat::typeLabel($type, $this->l10n);
    }

    /**
     * Words come from the audience and go through CsvFormat::cell; a
     * guess carries its number in `value` (no `label` — the column stayed empty).
     *
     * @param array $row result row from TallyService
     */
    private function answerLabel(string $type, array $row, bool $csv = true): string {
        return match ($type) {
            'words' => $csv ? CsvFormat::cell((string)($row['word'] ?? '')) : (string)($row['word'] ?? ''),
            'scale' => (string)($row['value'] ?? ''),
            'number' => $this->num($row['value'] ?? 0),
            default => (string)($row['label'] ?? ''),
        };
    }

    /**
     * @return array{type:string, total:int, results:array, present:int}
     * @throws \InvalidArgumentException question does not belong to the room
     */
    public function results(Room $room, int $pollId): array {
        if (PaceService::isSelf($room)) {
            $data = $this->paceState->results($room, $pollId);
            // Free text: each answer with its hidden state, as on the results
            // overview (summary), so grading or hiding there keeps the buttons.
            $poll = $this->deckService->requirePollInRoom($room, $pollId);
            if ($this->moderation !== null && ModerationService::hideable($room, $poll)) {
                $data = array_merge($data, $this->moderation->moderatorTally($this->tallyService, $room, $poll, $this->voteMapper->findByPoll($pollId)));
            }
            return $data;
        }
        $poll = $this->deckService->requirePollInRoom($room, $pollId);
        $tally = $this->deskTally($room, $poll);
        // Live participant count for the moderator badge, piggybacked on the poll (2.5 s),
        // with the server time it was counted at: the desk passes both on to its
        // projector preview, so header and preview show one number.
        $tally['present'] = $this->roomService->presentCount($room);
        $tally['serverNow'] = $this->timeFactory->getTime();
        if ($room->getMode() === 'quiz') {
            // Question timing for the countdown, status + live leaderboard.
            $tally['startedAt'] = $poll->getStartedAt();
            $tally['timeLimit'] = $poll->getTimeLimit();
            $tally['questionEndsAt'] = self::questionEndsAt($poll);
            $tally['status'] = $poll->getStatus();
            $tally['practice'] = $room->getPractice();
            // No running leaderboard in a practice run (no scoring) or with
            // "Reveal at the end" (that only exists with the final standings).
            $tally['leaderboard'] = ($room->getPractice() || $room->getRevealAtEnd())
                ? [] : $this->voteService->leaderboardFor($room, null);
        }
        return $tally;
    }

    // ── Change version (adaptive polling) ─────────────────────────────────

    /**
     * Cheap fingerprint of the participant state: changes exactly when
     * something visible to participants changes (question switched, locked/
     * revealed, timer restarted, new vote). The client polls with
     * `?v=<version>`; if it matches, the controller answers with 204 (tiny),
     * otherwise with the full state.
     *
     * Cost during a question: the poll row plus the vote stamp
     * (VoteMapper::changeStamp: two reads from the shared cache — no vote is
     * read, no tally built), plus one presence COUNT for the audience view.
     * In the lobby two COUNTs (presence, players). Only without a shared cache,
     * or for two minutes after a vote was written inside a transaction, does
     * the stamp read every vote payload of the question.
     *
     * Callers must build the version BEFORE the state they send along with
     * it (see VoteMapper::changeStamp): a vote committed in between then
     * changes the next version instead of hiding behind a 204.
     *
     * Deliberately WITHOUT presence (only the moderator counts that; otherwise every
     * heartbeat would bump the version → everyone would poll in full all the time).
     *
     * In self-paced mode there is no cheap fingerprint: the version is
     * a hash over the fully built state for this token (selfVersion).
     * $voterToken only matters there; when moderated, the version is the same for everyone.
     */
    public function stateVersion(Room $room, bool $withPresence = false, #[\SensitiveParameter] ?string $voterToken = null): string {
        if (PaceService::isSelf($room)) {
            return $this->selfVersion($this->paceState->publicState($room, $voterToken, $withPresence));
        }
        // The projector shows an audience question put on it: its part of the
        // version. Phones (no presence) never pay for it.
        $qaPart = $withPresence && $this->qa !== null ? ':q' . $this->qa->version($room) : '';
        // Live reactions rise on the projector while its switch is on: their part, too.
        if ($withPresence && $this->reactions !== null) {
            $qaPart .= $this->reactions->screenVersion($room);
        }
        $activeId = $room->getActivePollId();
        if ($activeId === 0) {
            // Lobby: the "N here" counter should be live -> presence count goes into the
            // fingerprint, otherwise the 204 cache swallows every change.
            // Plus what else the lobby shows: title, practice-run banner and whether
            // one's own name still stands — a reset and the practice-run
            // switch delete all players, and without the count a
            // phone would hold on to "Ready, Anna" until the first question is already running.
            // Lobby only: the switch "Generated nicknames" (the name form). During a
            // question it would cost a read on the hot voting path; a phone still on
            // the name form gets it with the next state change, or after a refused join.
            return $this->opaque('idle:' . $this->roomService->presentCount($room)
                . ':' . $this->roomFlags($room) . ':' . $this->voteService->playerCount($room) . $qaPart
                . ':' . ($this->generatedNames($room) ? 'g' : '-'));
        }
        try {
            $poll = $this->pollMapper->find($activeId);
        } catch (DoesNotExistException) {
            return $this->opaque('idle' . $qaPart);
        }
        // Change stamp instead of a plain count: a CHANGED poll
        // answer (upsert) leaves the count unchanged, so it would be answered with 204
        // "unchanged" and the projector/live view would not update.
        // Grading free text, in turn, changes answerKey.
        $stamp = $this->voteMapper->changeStamp($activeId);
        // For the audience view, presence belongs in the fingerprint:
        // its incoming-answers display shows "12 of 24", and without the number in the
        // fingerprint the 204 cache swallows a newly joined person
        // until someone happens to vote. For voters it stays out
        // — there every heartbeat would force everyone into a full poll.
        $presence = $withPresence ? ':p' . $this->roomService->presentCount($room) : '';
        // Revealed yes/no and the practice run belong in it: toggling "Reveal at the end"
        // afterwards changes no status, but it changes what phone and
        // projector may show — otherwise the 204 would hold on to the old reveal.
        // Plus the content of the question: an edited poll question without
        // votes otherwise changes neither status nor start time nor stamp — the
        // phones would keep the old option IDs, and every vote would fail.
        $flags = ':' . ($this->isRevealed($room, $poll) ? 'r' : 'h') . ':' . $this->roomFlags($room)
            . ':' . crc32((string)json_encode($poll->jsonSerialize()))
            // The explanation is not in jsonSerialize (it waits for the reveal),
            // but an edit of it on a revealed question must reach the screens.
            . ':' . crc32((string)$poll->getExplanation());
        return $this->opaque($activeId . ':' . $poll->getStatus() . ':' . $poll->getStartedAt() . ':' . $stamp
            . ':' . crc32((string)$poll->getAnswerKey()) . $this->moderationVersion($poll) . $flags . $presence . $qaPart);
    }

    /**
     * Version of a fully built self-paced state (without serverNow).
     * The controller builds the state once and derives the version from it —
     * everything time-driven (deadline, finality, time running out) is contained in it.
     */
    public function selfVersion(array $state): string {
        return $this->paceState->version($state);
    }

    /** Room settings the audience sees: practice-run banner and title. */
    private function roomFlags(Room $room): string {
        return ($room->getPractice() ? 'p' : '-') . crc32($room->titleOrEmpty());
    }

    /** Fingerprint as an opaque keyed hash (why: PublicView::opaque). */
    private function opaque(string $raw): string {
        return PublicView::opaque($raw, $this->config->getSystemValueString('secret', ''));
    }

    /**
     * Like stateVersion, but for the moderator, including the presence count (which it displays).
     *
     * @throws \InvalidArgumentException question does not belong to the room
     */
    public function resultsVersion(Room $room, int $pollId): string {
        if (PaceService::isSelf($room)) {
            // Builds twice when something changed — only one moderator, accepted.
            return $this->paceState->version($this->paceState->results($room, $pollId));
        }
        $poll = $this->deckService->requirePollInRoom($room, $pollId);
        $stamp = $this->voteMapper->changeStamp($pollId);
        $present = $this->roomService->presentCount($room);
        return $pollId . ':' . $poll->getStatus() . ':' . $poll->getStartedAt() . ':' . $stamp . ':' . $present
            . ':' . crc32((string)$poll->getAnswerKey()) . $this->moderationVersion($poll)
            . ':' . (int)$room->getRevealAtEnd() . (int)$room->getPractice();
    }

    // ── Public participant view ──────────────────────────────────────────

    /**
     * May an image of this question be served publicly? Only if the
     * question is running right now or has been revealed — otherwise it would give away
     * the next question in the deck. The same reveal rule as publicState/publicSummary.
     *
     * In self-paced mode only for people who have reached the question
     * ($voterToken from the cookie that the <img> sends along same-site).
     */
    public function imageVisible(Room $room, Poll $poll, #[\SensitiveParameter] ?string $voterToken = null): bool {
        if (PaceService::isSelf($room)) {
            return $this->paceState->imageVisible($room, $poll, $voterToken);
        }
        if ($room->getActivePollId() === $poll->getId()) {
            return true;
        }
        return $this->isRevealed($room, $poll);
    }

    /**
     * Is this question revealed to the audience? Quiz with "Reveal at the end":
     * only once it has ended; otherwise as soon as it is locked or ended.
     */
    private function isRevealed(Room $room, Poll $poll): bool {
        return $this->quizRevealAtEnd($room)
            ? $poll->getStatus() === 'ended'
            : in_array($poll->getStatus(), ['locked', 'ended'], true);
    }

    /**
     * IDs of all questions of the room that are not yet revealed to the audience.
     * Their points belong in no public leaderboard: if the moderator skipped a
     * question without revealing it, the score would otherwise give away whether
     * one's own answer was right — and the question can be opened again.
     *
     * @return list<int>
     */
    private function hiddenPollIds(Room $room): array {
        $ids = [];
        foreach ($this->pollMapper->findByRoom($room->getId()) as $poll) {
            if (!$this->isRevealed($room, $poll)) {
                $ids[] = $poll->getId();
            }
        }
        return $ids;
    }

    /**
     * "Reveal at the end" only applies to quizzes. The moderator UI only offers the
     * switch there, but it can be saved for any room —
     * a poll must not be hidden by it.
     */
    private function quizRevealAtEnd(Room $room): bool {
        return $room->getMode() === 'quiz' && $room->getRevealAtEnd();
    }

    /**
     * State for the participant page: the active question (if any),
     * live results and whether this cookie has already voted.
     *
     * `$withPresence` adds the presence count during a running question
     * as well — the incoming-answers display of the projector stage puts the answers
     * received in relation to it ("12 of 24"). Only the audience view
     * asks for it; on the voting path the COUNT would be pure load.
     *
     * Public tallies are capped (PublicPayload::tally), and in a quiz the
     * leaderboard is the top 10 plus the viewer's own row in extra fields
     * (PublicPayload::withLeaderboard) — every phone refetches this after
     * each vote.
     *
     * @return array{protocol:int, room:array{code:string}, poll:?array, results:?array, hasVoted:bool, myValue:mixed}
     */
    public function publicState(Room $room, #[\SensitiveParameter] ?string $voterToken, bool $withPresence = false): array {
        if (PaceService::isSelf($room)) {
            return $this->paceState->publicState($room, $voterToken, $withPresence);
        }
        $quiz = $room->getMode() === 'quiz';
        $base = [
            // If the bundle in the tab no longer matches the server, it reloads itself
            // once (src/util/protocol.js).
            'protocol' => Application::PROTOCOL,
            'room' => ['code' => $room->getCode(), 'title' => $room->titleOrEmpty(), 'mode' => $room->getMode()],
            'poll' => null,
            'results' => null,
            'hasVoted' => false,
            'myValue' => null,
            'serverNow' => $this->timeFactory->getTime(),
            // 'present' (lobby momentum, §3) is set ONLY in the lobby branch —
            // during a running question nobody renders it, and the COUNT would be
            // pure load on the hot voting path.
            'present' => 0,
            // Switch "AI help": the phone says that free-text answers are evaluated with AI.
            'aiHelp' => $this->moderation?->aiHelp($room) ?? false,
        ];
        // The projector (spectator) shows an audience question put on it instead of the stage.
        if ($withPresence && $this->qa !== null) {
            $base['qa'] = $this->qa->screenItem($room);
        }
        if ($withPresence && $this->reactions !== null) {
            $base['reactions'] = $this->reactions->screenItem($room);
        }
        if ($quiz) {
            $base['nickname'] = $this->voteService->playerNickname($room, $voterToken);
            $base['myResult'] = null;
            // leaderboard plus leaderboardTotal/Me/Around (PublicPayload::withLeaderboard)
            $base = PublicPayload::withLeaderboard($base, null);
            $base['practice'] = $room->getPractice();
            // "Generated nicknames": the name form offers generated names only.
            $base['generatedNames'] = $this->generatedNames($room);
        }

        $activeId = $room->getActivePollId();
        if ($activeId === 0) {
            // Lobby: here — and only here — the live participant count for the momentum.
            $base['present'] = $this->roomService->presentCount($room);
            return $base;
        }
        try {
            $poll = $this->pollMapper->find($activeId);
        } catch (DoesNotExistException) {
            $base['present'] = $this->roomService->presentCount($room);
            return $base;
        }

        // "Reveal at the end": individual questions stay hidden — only when the
        // quiz is ended (question marked 'ended') are there results +
        // leaderboard. Otherwise every paused/ended question reveals right away.
        $revealed = $this->isRevealed($room, $poll);

        $hasVoted = false;
        $myValue = null;
        $myVote = null;
        if ($voterToken !== null && $voterToken !== '') {
            try {
                $myVote = $this->voteMapper->findByPollAndToken($poll->getId(), $voterToken);
                $hasVoted = true;
                $myValue = $myVote->getValueFor($poll->getType());
            } catch (DoesNotExistException) {
                // not voted yet
            }
        }

        $pollData = $this->publicPoll($room, $poll, $revealed);
        // The end of the countdown as a server time (no spoiler: only when it ends).
        $pollData['questionEndsAt'] = $quiz ? self::questionEndsAt($poll) : null;
        if ($quiz && $revealed) {
            // Disclose the right answer(s) only on reveal: choice/truefalse
            // via correctOption, the other types via the answerKey (correct set /
            // target number + tolerance / accepted free-text answers).
            $pollData['correctOption'] = $poll->getCorrectOption();
            $pollData['answerKey'] = $this->audienceAnswerKey($poll);
            // Why it is correct — part of the solution, so the same gate.
            $pollData['explanation'] = $poll->explanationOrEmpty();
        }
        // "Group with AI": the themes the moderator released, only in polls
        // (themes stored in a quiz room earlier are shown nowhere).
        if ($this->themes !== null && ThemeService::offered($room) && $poll->getModeration() !== []
            && ModerationService::moderatable($room, $poll)) {
            $themes = ThemeService::released($poll, $this->timeFactory->getTime())
                ? $this->themes->publicThemes($poll, $this->voteMapper->findByPoll($poll->getId())) : null;
            if ($themes !== null) {
                $pollData['themes'] = $themes;
            }
        }
        $base['poll'] = $pollData;
        $base['hasVoted'] = $hasVoted;
        $base['myValue'] = $myValue;
        // Presence belongs in the answer, not in the fingerprint: after submitting, the phone
        // shows "18 of 24 have answered" (§8.5), and the
        // number is fresh because every new vote triggers a full poll
        // anyway. In the fingerprint it would only be there for the audience view —
        // otherwise every heartbeat would drive all voters to a full poll.
        $base['present'] = $this->roomService->presentCount($room);
        // Plain answer count (no distribution) — for the live counter on the
        // projector view; no spoiler, matches the counter in stateVersion.
        $base['answered'] = $this->voteMapper->countByPoll($poll->getId());

        if ($quiz) {
            // Live bars only on reveal — before that the distribution would be a spoiler.
            // Public tallies are capped (PublicPayload::tally); the moderator's stay full.
            $base['results'] = $revealed
                ? PublicPayload::tally($this->audienceTally($poll))
                : null;
            if ($hasVoted) {
                $d = json_decode($myVote->getPayload(), true) ?: [];
                // Before the reveal only confirm "submitted", not yet right/points.
                $base['myResult'] = $revealed
                    ? ['answered' => true, 'correct' => !empty($d['correct']), 'points' => (int)($d['points'] ?? 0)] + self::shareField($d)
                    : ['answered' => true, 'correct' => null, 'points' => null];
            }
            // Practice run: no leaderboard (the individual right/wrong feedback
            // stays, so the questions can be checked while testing).
            // Without questions that are still hidden (e.g. skipped ones) — except at the end:
            // the final standings count everything, just as for the moderator.
            // Top 10 plus the viewer's own row (PublicPayload::withLeaderboard).
            if ($revealed && !$room->getPractice()) {
                $base = PublicPayload::withLeaderboard($base, $this->voteService->leaderboardFor(
                    $room,
                    $voterToken,
                    $poll->getStatus() === 'ended' ? [] : $this->hiddenPollIds($room),
                ));
            }
        } else {
            $base['results'] = PublicPayload::tally($this->audienceTally($poll));
        }

        return $base;
    }

    /**
     * Overall results for participants ("All results"): every question of the
     * deck with its tally, one's own answer and — in a quiz — the reveal.
     * Closes the gap that at the end of a quiz only the LAST question could be seen
     * revealed; the overall view used to exist only in the moderator `summary`.
     *
     * Release rules (the same logic as publicState, just across the whole deck):
     * - Poll: results are live and public anyway -> everything visible.
     * - Quiz "after each question": every question that was paused/ended (locked|ended).
     * - Quiz "Reveal at the end": nothing until `endQuiz` has run (one question
     *   is at 'ended') — then the whole deck.
     *
     * Questions that were never shown (wasShown) are left out entirely — their text
     * would otherwise be a preview of the rest of the deck.
     *
     * `available` tells the client whether there is anything to show at all;
     * questions that are not released come out without results and without a solution.
     *
     * The leaderboard is capped like in publicState (PublicPayload::withLeaderboard).
     *
     * @return array{available:bool, mode:string, practice:bool, title:string, leaderboard:?list<array>, leaderboardTotal:int, leaderboardMe:?array, leaderboardAround:list<array>, items:list<array{poll:array, revealed:bool, results:?array, mine:?array}>}
     */
    public function publicSummary(Room $room, #[\SensitiveParameter] ?string $voterToken): array {
        if (PaceService::isSelf($room)) {
            return $this->paceState->publicSummary($room, $voterToken);
        }
        $quiz = $room->getMode() === 'quiz';
        // Slides: never listed (no answers). The end check below runs on the
        // whole deck: a quiz can be ended while a slide is on the screen.
        $deck = $this->pollMapper->findByRoom($room->getId());
        $endDeck = $deck;
        $deck = $this->questions($room, $deck);

        // "Reveal at the end": only after endQuiz is there anything to see at all.
        // The end only counts as long as nothing new is running: if the cursor is on
        // a question, EXACTLY that one must be ended. A leftover
        // 'ended' question from an earlier run would otherwise release every
        // solution from the first question on (setCurrent clears it away too; this is the
        // second safeguard for rooms that were left in that state before).
        $activeId = $room->getActivePollId();
        $endReached = false;
        foreach ($endDeck as $poll) {
            if ($poll->getStatus() === 'ended' && ($activeId === 0 || $poll->getId() === $activeId)) {
                $endReached = true;
                break;
            }
        }
        $revealAll = !$quiz || ($room->getRevealAtEnd() && $endReached);

        $items = [];
        $anyRevealed = false;
        $hidden = [];
        foreach ($deck as $poll) {
            $revealed = $revealAll
                || (!$room->getRevealAtEnd() && in_array($poll->getStatus(), ['locked', 'ended'], true));
            if (!$revealed) {
                $hidden[] = $poll->getId();
            }
            // Questions never shown do not belong in here — not even as text:
            // otherwise the whole deck would be on every phone in advance (in a quiz including
            // the answer options). The same barrier as for the question image.
            if (!$this->wasShown($room, $poll)) {
                continue;
            }
            $anyRevealed = $anyRevealed || $revealed;

            $pollData = $this->publicPoll($room, $poll, $revealed);
            if ($quiz && $revealed) {
                $pollData['correctOption'] = $poll->getCorrectOption();
                $pollData['answerKey'] = $this->audienceAnswerKey($poll);
                $pollData['explanation'] = $poll->explanationOrEmpty();
            }

            $items[] = [
                'poll' => $pollData,
                'revealed' => $revealed,
                'results' => $revealed
                    ? PublicPayload::tally($this->audienceTally($poll))
                    : null,
                'mine' => $this->myAnswer($poll, $voterToken, $quiz, $revealed),
            ];
        }

        // Leaderboard only when there is something to see and it is not a practice run —
        // and without any question that is still hidden (the running one as well as a
        // skipped one): otherwise the score would show whether the answer
        // was right before the question is revealed. At the end everything counts,
        // so that phone, projector and moderator show the same final standings.
        $leaderboard = ($quiz && $anyRevealed && !$room->getPractice())
            ? $this->voteService->leaderboardFor($room, $voterToken, $endReached ? [] : $hidden)
            : null;

        // Top 10 plus the viewer's own row, like publicState.
        return PublicPayload::withLeaderboard([
            'available' => $anyRevealed,
            'mode' => $room->getMode(),
            'practice' => $room->getPractice(),
            'title' => $room->titleOrEmpty(),
            'leaderboard' => null,
            'items' => $items,
        ], $leaderboard);
    }

    /**
     * Has this question already been shown to the audience? It is running right now, has
     * a start time (setCurrent sets it in both modes) or it has been
     * revealed. Polls only set the start time since v0.18.x; their
     * questions shown earlier are recognised by their votes (voting is only possible
     * on the running question). In a quiz that is not enough as evidence — there
     * setCurrent has always set the time.
     */
    private function wasShown(Room $room, Poll $poll): bool {
        return $poll->getId() === $room->getActivePollId()
            || $poll->getStartedAt() > 0
            || in_array($poll->getStatus(), ['locked', 'ended'], true)
            || ($room->getMode() !== 'quiz' && $this->voteMapper->countByPoll($poll->getId()) > 0);
    }

    /**
     * Question for the public view, shuffled spoiler-free before the reveal
     * (rules and reasoning: PublicView::poll).
     */
    /**
     * When the countdown of a quiz question ends, in Unix seconds of the server;
     * null without a time limit or before the question was started. Desk,
     * projector and preview count the remaining time from this one value and
     * `serverNow`.
     */
    public static function questionEndsAt(Poll $poll): ?int {
        $limit = $poll->getTimeLimit();
        $started = $poll->getStartedAt();
        return $limit > 0 && $started > 0 ? $started + $limit : null;
    }

    private function publicPoll(Room $room, Poll $poll, bool $revealed): array {
        return PublicView::poll($room, $poll, $revealed, $this->config->getSystemValueString('secret', ''));
    }

    /**
     * One's own answer to a question — right/points only once the question
     * has been revealed (otherwise the feedback would give away the solution).
     *
     * @return ?array{value:mixed, correct:?bool, points:?int, share?:float}
     */
    private function myAnswer(Poll $poll, #[\SensitiveParameter] ?string $voterToken, bool $quiz, bool $revealed): ?array {
        if ($voterToken === null || $voterToken === '') {
            return null;
        }
        try {
            $vote = $this->voteMapper->findByPollAndToken($poll->getId(), $voterToken);
        } catch (DoesNotExistException) {
            return null;
        }
        $d = json_decode($vote->getPayload(), true) ?: [];
        return [
            'value' => $vote->getValueFor($poll->getType()),
            'correct' => ($quiz && $revealed) ? !empty($d['correct']) : null,
            'points' => ($quiz && $revealed) ? (int)($d['points'] ?? 0) : null,
        ] + (($quiz && $revealed) ? self::shareField($d) : []);
    }

    /**
     * The credit of a graded quiz answer in whole percent: 100 when right, the
     * share of a partly right one kept within 1…99 (so it never reads as all or
     * nothing), else 0.
     */
    public static function creditPercent(array $d): int {
        if (!empty($d['correct'])) {
            return 100;
        }
        $share = self::shareOf($d) ?? 0.0;
        return $share > 0 ? max(1, min(99, (int)round($share * 100))) : 0;
    }

    /**
     * ['share' => …] of a partial-credit answer, [] for every other one: the
     * field exists only where a share does, so other answers look as before.
     *
     * @return array{share?: float}
     */
    public static function shareField(array $d): array {
        $share = self::shareOf($d);
        return $share === null ? [] : ['share' => $share];
    }

    /**
     * The share of a partial-credit answer (0…1) from its stored payload;
     * null for an answer without one (switch off, or given before it was on).
     */
    public static function shareOf(array $d): ?float {
        return isset($d['share']) && is_numeric($d['share']) ? max(0.0, min(1.0, (float)$d['share'])) : null;
    }

    /** The room's switch "Generated nicknames" (isset: tests build this class without its constructor). */
    private function generatedNames(Room $room): bool {
        return NicknameGenerator::enabled(isset($this->config) ? $this->config : null, $room);
    }
}
