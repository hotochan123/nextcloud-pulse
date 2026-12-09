<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Service;

use OCA\Pulse\Db\Poll;
use OCA\Pulse\Db\Room;
use OCA\Pulse\Db\RoomMapper;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IL10N;

/**
 * Export a room's deck as a deck file (DeckFile) and import one: as a new
 * room or as extra questions of an existing one.
 *
 * The file carries the content and the flow settings of a deck, never what
 * happened in it: no code, votes, players, progress, audience questions,
 * shares, hidden answers, AI switches, window or time stamps, and of the free
 * text keys only the accepted answers (the rejected ones are participants'
 * answers). It does carry the solutions.
 *
 * Import is stateless: the preview reads the file and tells per question
 * whether it would get in; the import reads the file again, checks every
 * picked question again and adds it through DeckService::addPoll, the route
 * of a hand-made question, with all of its checks and caps. An image that
 * does not pass the image checks or the budget is left off; its question
 * still comes in.
 */
class DeckExchangeService {
    public function __construct(
        private DeckService $deckService,
        private RoomService $roomService,
        private RoomMapper $roomMapper,
        private PollImageService $imageService,
        private DeckFile $deckFile,
        private IRootFolder $rootFolder,
        private IL10N $l10n,
        private Limits $limits,
        private ?IConfig $config = null,
    ) {
    }

    // ── Export ──────────────────────────────────────────────────────────────

    /**
     * The deck file of a room: Pulse's own ('pulse') or, for a quiz room,
     * Moodle XML ('moodle').
     *
     * @throws ConflictException the file would be larger than DeckFile::FILE_MAX, or Moodle XML of a poll room
     */
    public function export(Room $room, string $format = 'pulse'): string {
        $quiz = $room->getMode() === 'quiz';
        if ($format === 'moodle') {
            if (!$quiz) {
                throw new ConflictException($this->l10n->t('Moodle XML export is only for quiz rooms.'));
            }
            $items = [];
            foreach ($this->deckService->deck($room) as $poll) {
                $image = $poll->imageOrEmpty() !== '' ? $this->imageService->read($poll) : null;
                $items[] = ['q' => DeckFile::questionOf($poll, true), 'image' => $image !== null ? ['name' => $image['name'], 'content' => $image['content']] : null];
            }
            $bytes = DeckMoodle::write($room->titleOrEmpty(), $items);
            if (strlen($bytes) > DeckFile::FILE_MAX) {
                throw new ConflictException($this->l10n->t('The deck is too large to export. Remove some images.'));
            }
            return $bytes;
        }
        $questions = [];
        $images = [];
        foreach (array_values($this->deckService->deck($room)) as $i => $poll) {
            $q = DeckFile::questionOf($poll, $quiz);
            $image = $poll->imageOrEmpty() !== '' ? $this->imageService->read($poll) : null;
            if ($image !== null) {
                $name = 'images/' . ($i + 1) . (str_ends_with($image['name'], '.jpg') ? '.jpg' : '.png');
                $images[$name] = $image['content'];
                $q['image'] = $name;
            }
            $questions[] = $q;
        }
        $settings = [
            'pace' => $room->getPace(),
            'timed' => (bool)$room->getTimed(),
            'feedback' => $room->getFeedback(),
            'revealAtEnd' => (bool)$room->getRevealAtEnd(),
            'generatedNames' => NicknameGenerator::enabled($this->config, $room),
        ];
        $bytes = DeckFile::pack(DeckFile::deck($room->titleOrEmpty(), $room->getMode(), $settings, $questions), $images);
        if (strlen($bytes) > DeckFile::FILE_MAX) {
            throw new ConflictException($this->l10n->t('The deck is too large to export. Remove some images.'));
        }
        return $bytes;
    }

    // ── Reading the source ──────────────────────────────────────────────────

    /**
     * The bytes of the file to import: an upload ($_FILES entry) or a path in
     * the account's Files.
     *
     * @throws \InvalidArgumentException no file, unreadable, too large
     * @throws PollNotFoundException the path names no readable file of the account
     */
    public function source(mixed $upload, mixed $path, string $uid): string {
        if (is_array($upload)) {
            if (!is_int($upload['error'] ?? UPLOAD_ERR_NO_FILE) || !is_string($upload['tmp_name'] ?? '')) {
                throw new \InvalidArgumentException($this->l10n->t('No file received.'));
            }
            $error = (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
                throw $this->deckFile->tooLarge();
            }
            if ($error !== UPLOAD_ERR_OK || empty($upload['tmp_name'])) {
                throw new \InvalidArgumentException($this->l10n->t('No file received.'));
            }
            $size = (int)($upload['size'] ?? 0);
            if ($size > DeckFile::FILE_MAX) {
                throw $this->deckFile->tooLarge();
            }
            $bytes = @file_get_contents((string)$upload['tmp_name'], false, null, 0, DeckFile::FILE_MAX + 1);
            if ($bytes === false || $bytes === '') {
                throw new \InvalidArgumentException($this->l10n->t('No file received.'));
            }
            return $bytes;
        }
        $path = is_string($path) ? trim($path) : '';
        if ($path === '') {
            throw new \InvalidArgumentException($this->l10n->t('No file received.'));
        }
        try {
            $node = $this->rootFolder->getUserFolder($uid)->get($path);
            $ok = $node instanceof File && $node->isReadable();
        } catch (\Throwable) {
            $ok = false;
        }
        if (!$ok) {
            throw new PollNotFoundException($this->l10n->t('File not found.'));
        }
        /** @var File $node */
        if ($node->getSize() > DeckFile::FILE_MAX) {
            throw $this->deckFile->tooLarge();
        }
        try {
            $bytes = (string)$node->getContent();
        } catch (\Throwable) {
            throw new PollNotFoundException($this->l10n->t('File not found.'));
        }
        if (strlen($bytes) > DeckFile::FILE_MAX) {
            throw $this->deckFile->tooLarge();
        }
        return $bytes;
    }

    /**
     * The name of the file to import (the title of a spreadsheet or GIFT
     * deck): the upload's name, else the last part of the path in Files.
     */
    public static function sourceName(mixed $upload, mixed $path): string {
        $name = is_array($upload) && is_string($upload['name'] ?? null) ? $upload['name'] : (is_string($path) ? $path : '');
        $parts = array_values(array_filter(explode('/', str_replace('\\', '/', $name)), static fn (string $p): bool => $p !== ''));
        return $parts === [] ? '' : mb_substr($parts[count($parts) - 1], 0, 200);
    }

    // ── Preview ─────────────────────────────────────────────────────────────

    /**
     * What an import would do with each question. $target = the room the
     * questions would go into (composer); null = a new room of the file's mode.
     *
     * @return array{format: string, title: string, mode: string, settings: array, capacity: int, questions: list<array{i: int, type: string, question: string, valid: bool, reason: string, quizOnly: bool, image: bool, category: string, notice: string}>}
     * @throws \InvalidArgumentException not a deck file
     */
    public function preview(string $bytes, ?Room $target, string $name = ''): array {
        $deck = $this->deckFile->read($bytes, false, $name);
        $quiz = ($target !== null ? $target->getMode() : $deck['mode']) === 'quiz';
        $out = [];
        foreach ($deck['questions'] as $i => $q) {
            [$reason, $quizOnly] = $this->verdict($q, $quiz);
            $out[] = [
                'i' => $i,
                'type' => Input::str($q['data']['type'] ?? null),
                'question' => mb_substr(Input::str($q['data']['question'] ?? null), 0, $this->limits->get(Limits::QUESTION_LENGTH)),
                'valid' => $reason === null,
                'reason' => $reason ?? '',
                'quizOnly' => $quizOnly,
                'image' => is_string($q['image']),
                'category' => $q['category'],
                'notice' => $q['notice'],
            ];
        }
        return [
            'format' => $deck['format'],
            'title' => $deck['title'],
            'mode' => $deck['mode'],
            'settings' => $deck['settings'],
            'capacity' => $this->capacity($target),
            'questions' => $out,
        ];
    }

    // ── Import ──────────────────────────────────────────────────────────────

    /**
     * Import as a new room of the file's mode, with its title and settings.
     *
     * @param mixed $pick indexes of the questions to take; not a list = all
     * @return array{room: Room, added: int, skipped: list<array{i: int, reason: string}>, imagesSkipped: int}
     * @throws \InvalidArgumentException not a deck file, nothing to import, a cap (rooms)
     */
    public function importAsRoom(string $bytes, mixed $pick, string $uid, string $name = ''): array {
        $deck = $this->deckFile->read($bytes, true, $name);
        $quiz = $deck['mode'] === 'quiz';
        $picked = $this->picked($pick, count($deck['questions']));
        $any = false;
        foreach ($deck['questions'] as $i => $q) {
            if (isset($picked[$i]) && $this->verdict($q, $quiz)[0] === null) {
                $any = true;
                break;
            }
        }
        if (!$any) {
            throw new \InvalidArgumentException($this->l10n->t('Nothing to import.'));
        }
        $room = $this->roomService->createRoom($uid, $deck['mode'], $deck['title']);
        try {
            $this->applySettings($room, $deck['settings']);
            $result = $this->fill($room, $deck['questions'], $picked, $quiz);
            if ($result['added'] === 0) {
                throw new \InvalidArgumentException($this->l10n->t('Nothing to import.'));
            }
        } catch (\Throwable $e) {
            try {
                $this->roomService->deleteRoom($room);
            } catch (\Throwable) {
                // the original error is the one worth reporting
            }
            throw $e;
        }
        return ['room' => $room] + $result;
    }

    /**
     * Add the picked questions of a file to the end of a room's deck. The
     * caller holds the deck-change guard (self-paced: not while open).
     *
     * @return array{polls: list<Poll>, added: int, skipped: list<array{i: int, reason: string}>, imagesSkipped: int}
     * @throws \InvalidArgumentException not a deck file
     */
    public function importInto(Room $room, string $bytes, mixed $pick, string $name = ''): array {
        $deck = $this->deckFile->read($bytes, true, $name);
        return $this->fill($room, $deck['questions'], $this->picked($pick, count($deck['questions'])), $room->getMode() === 'quiz');
    }

    /**
     * @param list<array{data: array, image: string|false|null, error: ?string}> $questions
     * @param array<int, true> $picked
     * @return array{polls: list<Poll>, added: int, skipped: list<array{i: int, reason: string}>, imagesSkipped: int}
     */
    private function fill(Room $room, array $questions, array $picked, bool $quiz): array {
        $capacity = $this->capacity($room);
        $polls = [];
        $skipped = [];
        $imagesSkipped = 0;
        foreach ($questions as $i => $q) {
            if (!isset($picked[$i])) {
                continue;
            }
            $reason = $this->verdict($q, $quiz)[0];
            if ($reason === null && count($polls) >= $capacity) {
                $reason = $this->l10n->t('The room is full.');
            }
            if ($reason !== null) {
                $skipped[] = ['i' => $i, 'reason' => $reason];
                continue;
            }
            try {
                $poll = $this->deckService->addPoll($room, $q['data']);
            } catch (\InvalidArgumentException $e) {
                $skipped[] = ['i' => $i, 'reason' => $e->getMessage()];
                continue;
            }
            if ($q['image'] === false) {
                $imagesSkipped++;
            } elseif (is_string($q['image'])) {
                try {
                    $poll = $this->imageService->storeBytes($poll, $q['image']);
                } catch (\InvalidArgumentException|ConflictException) {
                    $imagesSkipped++;
                }
            }
            $polls[] = $poll;
        }
        return ['polls' => $polls, 'added' => count($polls), 'skipped' => $skipped, 'imagesSkipped' => $imagesSkipped];
    }

    /**
     * Why a question cannot go into a room of this mode (null = it can), and
     * whether that is because it is a quiz type and the room a poll.
     *
     * @param array{data: array, image: mixed, error: ?string} $q
     * @return array{0: ?string, 1: bool}
     */
    private function verdict(array $q, bool $quiz): array {
        if ($q['error'] !== null) {
            return [$q['error'], false];
        }
        $type = Input::str($q['data']['type'] ?? null);
        if (!$quiz && !in_array($type, DeckService::types(false), true) && in_array($type, DeckService::types(true), true)) {
            return [$this->l10n->t('Only in quiz rooms.'), true];
        }
        return [$this->deckService->check($q['data'], $quiz), false];
    }

    /** Questions a room can still take (a new room: the whole cap). */
    private function capacity(?Room $room): int {
        $max = $this->limits->get(Limits::POLLS_PER_ROOM);
        if ($room === null) {
            return $max;
        }
        return max(0, $max - count($this->deckService->deck($room)));
    }

    /** @return array<int, true> */
    private function picked(mixed $pick, int $count): array {
        if (!is_array($pick)) {
            return $count > 0 ? array_fill_keys(range(0, $count - 1), true) : [];
        }
        $out = [];
        foreach ($pick as $raw) {
            $i = Input::int($raw);
            if ($i !== null && $i >= 0 && $i < $count) {
                $out[$i] = true;
            }
        }
        return $out;
    }

    /**
     * The flow settings of the file on a fresh room (only what differs from
     * the defaults is written). Generated nicknames only in a quiz.
     *
     * @param array{pace: string, timed: bool, feedback: string, revealAtEnd: bool, generatedNames: bool} $s
     */
    private function applySettings(Room $room, array $s): void {
        $reveal = $room->getMode() === 'quiz' && $s['revealAtEnd'];
        if ($reveal !== (bool)$room->getRevealAtEnd() || $s['pace'] !== $room->getPace()
            || $s['timed'] !== (bool)$room->getTimed() || $s['feedback'] !== $room->getFeedback()) {
            $room->setRevealAtEnd($reveal);
            $room->setPace($s['pace']);
            $room->setTimed($s['timed']);
            $room->setFeedback($s['feedback']);
            $this->roomMapper->update($room);
        }
        if ($s['generatedNames'] && $room->getMode() === 'quiz' && $this->config !== null) {
            NicknameGenerator::set($this->config, $room, true);
        }
    }
}
