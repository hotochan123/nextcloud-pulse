<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Service;

use OCA\Pulse\Controller\RoomApiController;
use OCA\Pulse\Db\Poll;
use OCP\IL10N;

/**
 * Pulse's own deck file: a ZIP (`.pulse`) with `deck.json` and `images/`, or a
 * bare `deck.json`. This class only converts and checks: stored question ->
 * file entry, file bytes -> a checked structure. Writing questions is
 * DeckExchangeService's job, through DeckService like a hand-made question.
 *
 * A question in the file is exactly the body of POST …/polls (the fields of
 * RoomApiController::POLL_FIELDS that its type uses), plus `image`. Answer
 * keys are option positions, never the stored option ids: the file must not
 * carry internal ids (older questions even have digits-only ids), and an
 * import gets fresh ones through DeckService.
 *
 * The file is untrusted. Nothing is unpacked to disk: entries are read by
 * name into memory with a length cap (a declared size can lie), image
 * references must match IMAGE_REF and name an entry of the same ZIP, and
 * every limit below is a plain message, never an error page.
 */
class DeckFile {
    public const FORMAT = 'pulse-deck';
    public const VERSION = 1;
    /** Bytes of the whole file (upload, file in Files, and an export). */
    public const FILE_MAX = 64 * 1024 * 1024;
    /** Entries in the ZIP. */
    public const ENTRIES_MAX = 256;
    /** Bytes of deck.json once unpacked. */
    public const JSON_MAX = 2 * 1024 * 1024;
    /** Bytes of all entries read, once unpacked. */
    public const UNPACKED_MAX = 96 * 1024 * 1024;
    /** Questions in one file. */
    public const QUESTIONS_MAX = 500;
    public const IMAGE_REF = '/^images\/[A-Za-z0-9_-]{1,40}\.(png|jpg)$/';
    private const JSON_NAME = 'deck.json';
    private const PACES = ['live', 'self'];
    private const FEEDBACKS = ['each', 'end'];

    private DeckSheet $sheet;
    private DeckGift $gift;
    private DeckMoodle $moodle;

    public function __construct(
        private IL10N $l10n,
        ?DeckSheet $sheet = null,
        ?DeckGift $gift = null,
        ?DeckMoodle $moodle = null,
    ) {
        $this->sheet = $sheet ?? new DeckSheet($l10n);
        $this->gift = $gift ?? new DeckGift($l10n);
        $this->moodle = $moodle ?? new DeckMoodle($l10n);
    }

    // ── Export ──────────────────────────────────────────────────────────────

    /**
     * A stored question as the body the composer would send for it.
     *
     * @return array<string, mixed>
     */
    public static function questionOf(Poll $poll, bool $quiz): array {
        $type = $poll->getType();
        $q = ['type' => $type, 'question' => $poll->getQuestion()];
        $key = $poll->getAnswerKeyArray();
        $options = $poll->getOptionsArray();
        $labels = static fn (array $list): array => array_values(array_map(
            static fn ($o): string => is_array($o) ? (string)($o['label'] ?? '') : '',
            $list,
        ));
        $indexOf = static function (array $list, string $id): ?int {
            foreach (array_values($list) as $i => $o) {
                if (is_array($o) && (string)($o['id'] ?? '') === $id) {
                    return $i;
                }
            }
            return null;
        };
        switch ($type) {
            case 'choice':
            case 'truefalse':
                if ($type === 'choice') {
                    $q['options'] = $labels($options);
                }
                $idx = $indexOf($options, $poll->getCorrectOption());
                if ($quiz && $idx !== null) {
                    $q['correctIndex'] = $idx;
                }
                break;
            case 'multi':
                $q['options'] = $labels($options);
                $q['correctIndexes'] = [];
                foreach (Poll::idList((array)($key['correct'] ?? [])) as $id) {
                    $idx = $indexOf($options, $id);
                    if ($idx !== null) {
                        $q['correctIndexes'][] = $idx;
                    }
                }
                sort($q['correctIndexes']);
                break;
            case 'rank':
                // The composer's order is the solution: write the options in
                // the order of the key when it is a full permutation.
                $order = Poll::idList((array)($key['order'] ?? []));
                $byId = [];
                foreach ($options as $o) {
                    if (is_array($o)) {
                        $byId[(string)($o['id'] ?? '')] = $o;
                    }
                }
                $sorted = [];
                foreach ($order as $id) {
                    if (isset($byId[$id])) {
                        $sorted[] = $byId[$id];
                        unset($byId[$id]);
                    }
                }
                $q['options'] = $labels($byId === [] && $sorted !== [] ? $sorted : $options);
                break;
            case 'match':
                $cfg = $poll->getMatchConfig();
                $map = is_array($key['map'] ?? null) ? $key['map'] : [];
                $targets = [];
                foreach ($cfg['targets'] as $t) {
                    $targets[$t['id']] = $t['label'];
                }
                $q['pairs'] = [];
                foreach ($cfg['items'] as $i => $item) {
                    $tid = isset($map[$item['id']]) ? (string)$map[$item['id']] : null;
                    $right = $tid !== null && isset($targets[$tid]) ? $targets[$tid] : ($cfg['targets'][$i]['label'] ?? '');
                    $q['pairs'][] = ['left' => $item['label'], 'right' => $right];
                }
                break;
            case 'number':
                $q['target'] = $key['target'] ?? null;
                $q['tolerance'] = $key['tolerance'] ?? 0;
                break;
            case 'text':
                // the author's answers, none of the owner's participants
                $q['answers'] = array_values(array_filter((array)(DeckService::authoredKey($key)['accepted'] ?? []), 'is_string'));
                break;
            case 'scale':
                $cfg = $poll->getScaleConfig();
                $q['scaleMode'] = $cfg['mode'];
                if ($cfg['mode'] === 'compass') {
                    $q['range'] = $cfg['range'];
                    $q['axisX'] = $cfg['axisX'];
                    $q['axisY'] = $cfg['axisY'];
                    $q['cornerLabels'] = $cfg['cornerLabels'];
                    $q['heatmapThreshold'] = $cfg['heatmapThreshold'];
                } elseif ($cfg['mode'] === 'spectrum') {
                    $q['scaleMax'] = $cfg['max'];
                    $q['aspects'] = array_map(static fn (array $a): array => [
                        'label' => $a['label'], 'poleLow' => $a['poleLow'], 'poleHigh' => $a['poleHigh'],
                    ], $cfg['aspects'] ?? []);
                } else {
                    $q['scaleMax'] = $cfg['max'];
                    $q['minLabel'] = $cfg['minLabel'];
                    $q['maxLabel'] = $cfg['maxLabel'];
                }
                break;
            case 'words':
                $q['maxWords'] = $poll->getMaxWords();
                break;
            case 'slide':
                $q['text'] = $poll->getSlideText();
                return $q;
        }
        if ($quiz) {
            if ($poll->hasPartialCredit()) {
                $q['partialCredit'] = true;
            }
            $q['timeLimit'] = $poll->getTimeLimit();
            $explanation = $poll->explanationOrEmpty();
            if ($explanation !== '') {
                $q['explanation'] = $explanation;
            }
        }
        return $q;
    }

    /**
     * Pack a deck: the deck.json content and the images by entry name.
     *
     * @param array<string, mixed> $deck
     * @param array<string, string> $images entry name ("images/1.png") => bytes
     * @throws \RuntimeException the ZIP could not be written
     */
    public static function pack(array $deck, array $images): string {
        $tmp = tempnam(sys_get_temp_dir(), 'pulse-deck');
        if ($tmp === false) {
            throw new \RuntimeException('no temporary file');
        }
        try {
            $zip = new \ZipArchive();
            if ($zip->open($tmp, \ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('cannot write the deck file');
            }
            $zip->addFromString(self::JSON_NAME, (string)json_encode($deck, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            foreach ($images as $name => $bytes) {
                $zip->addFromString($name, $bytes);
                // already compressed: storing them saves the CPU for nothing
                $zip->setCompressionName($name, \ZipArchive::CM_STORE);
            }
            if (!$zip->close()) {
                throw new \RuntimeException('cannot write the deck file');
            }
            return (string)file_get_contents($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    // ── Import ──────────────────────────────────────────────────────────────

    /**
     * Read and check a deck file: Pulse's own (ZIP or bare JSON), a
     * spreadsheet (CSV or XLSX: DeckSheet), GIFT text (DeckGift) or Moodle
     * XML (DeckMoodle), told
     * apart by the content, never by the file name (phones often send none).
     *
     * Each question comes back as {data, image, error}: data = the body for
     * DeckService (only the composer's fields), image = the image bytes, null
     * when none, false when the file names one that is missing or unreadable;
     * error = a reason the question cannot be read at all (null = readable);
     * category = its Moodle category ('' elsewhere); notice = where Pulse
     * shows or scores it more simply than the source ('' = nothing).
     * A deck of another tool has no images and default settings; its title
     * is the file name without its extension.
     *
     * @param string $name the file's name (title of a spreadsheet or GIFT deck)
     * @return array{format: string, title: string, mode: string, settings: array{pace: string, timed: bool, feedback: string, revealAtEnd: bool, generatedNames: bool}, questions: list<array{data: array<string, mixed>, image: string|false|null, error: ?string}>}
     * @throws \InvalidArgumentException a file that is no deck, too large or too new
     */
    public function read(string $bytes, bool $withImages = true, string $name = ''): array {
        if (strlen($bytes) > self::FILE_MAX) {
            throw $this->tooLarge();
        }
        $images = null;
        if (str_starts_with($bytes, "PK\x03\x04") || str_starts_with($bytes, "PK\x05\x06")) {
            $unzipped = $this->unzip($bytes, $withImages);
            if ($unzipped[0] === 'sheet') {
                return $this->foreign('sheet', $unzipped[1], $name);
            }
            [, $json, $images] = $unzipped;
        } else {
            if (DeckMoodle::looksLikeMoodle(DeckSheet::text(substr($bytes, 0, 4096)))) {
                $text = strlen($bytes) <= DeckMoodle::XML_MAX ? DeckSheet::text($bytes) : '';
                return $this->foreign('moodle', ['mode' => 'quiz', 'questions' => $this->moodle->questions($bytes, $text, $withImages)], $name);
            }
            if (strlen($bytes) > self::JSON_MAX) {
                throw $this->tooLarge();
            }
            $json = DeckSheet::text($bytes);
            // GIFT may start with "[html]" or "{=a ~b}" too: an object ({" or {})
            // is JSON, a list only when it parses
            $trimmed = ltrim($json);
            $object = preg_match('/^\{\s*["}]/', $trimmed) === 1;
            $jsonLike = $object || str_starts_with($trimmed, '[');
            if (!$object && (!$jsonLike || json_decode($json, true, 64) === null)) {
                $sheet = $this->sheet->fromCsv($json);
                if ($sheet !== null) {
                    return $this->foreign('sheet', $sheet, $name);
                }
                if (DeckGift::looksLikeGift($json)) {
                    return $this->foreign('gift', ['mode' => 'quiz', 'questions' => $this->gift->questions($json)], $name);
                }
                throw $jsonLike ? $this->notADeck() : $this->unknown();
            }
        }
        try {
            $deck = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw $this->notADeck();
        }
        if (!is_array($deck) || ($deck['format'] ?? null) !== self::FORMAT) {
            throw $this->notADeck();
        }
        $version = $deck['version'] ?? null;
        if (!is_int($version) || $version < 1) {
            throw $this->notADeck();
        }
        if ($version > self::VERSION) {
            throw new \InvalidArgumentException($this->l10n->t('This deck was made by a newer version of Pulse. Update Pulse to import it.'));
        }
        $mode = $deck['mode'] ?? null;
        if ($mode !== 'poll' && $mode !== 'quiz') {
            throw $this->notADeck();
        }
        $raw = $deck['questions'] ?? [];
        if (!is_array($raw) || !array_is_list($raw)) {
            throw $this->notADeck();
        }
        if (count($raw) > self::QUESTIONS_MAX) {
            throw new \InvalidArgumentException($this->l10n->t('The file holds more than %d questions.', [self::QUESTIONS_MAX]));
        }
        $questions = [];
        foreach ($raw as $entry) {
            $questions[] = $this->question($entry, $images);
        }
        $s = is_array($deck['settings'] ?? null) ? $deck['settings'] : [];
        return [
            'format' => 'pulse',
            'title' => is_string($deck['title'] ?? null) ? $deck['title'] : '',
            'mode' => $mode,
            'settings' => [
                'pace' => in_array($s['pace'] ?? null, self::PACES, true) ? $s['pace'] : 'live',
                'timed' => is_bool($s['timed'] ?? null) ? $s['timed'] : true,
                'feedback' => in_array($s['feedback'] ?? null, self::FEEDBACKS, true) ? $s['feedback'] : 'each',
                'revealAtEnd' => ($s['revealAtEnd'] ?? null) === true,
                'generatedNames' => ($s['generatedNames'] ?? null) === true,
            ],
            'questions' => $questions,
        ];
    }

    /**
     * A deck of another tool: default settings, the file name as its title.
     *
     * @param array{mode: string, questions: list<array{data: array<string, mixed>, image: null, error: ?string}>} $parsed
     * @return array{format: string, title: string, mode: string, settings: array{pace: string, timed: bool, feedback: string, revealAtEnd: bool, generatedNames: bool}, questions: list<array{data: array<string, mixed>, image: null, error: ?string}>}
     */
    private function foreign(string $format, array $parsed, string $name): array {
        $base = basename(str_replace('\\', '/', $name));
        $dot = strrpos($base, '.');
        $title = trim($dot !== false && $dot > 0 ? substr($base, 0, $dot) : $base);
        return [
            'format' => $format,
            'title' => $title !== '' ? $title : $this->l10n->t('Imported deck'),
            'mode' => $parsed['mode'],
            'settings' => ['pace' => 'live', 'timed' => true, 'feedback' => 'each', 'revealAtEnd' => false, 'generatedNames' => false],
            'questions' => array_map(static fn (array $q): array => $q + ['category' => '', 'notice' => ''], $parsed['questions']),
        ];
    }

    /**
     * @param array<string, string>|null $images entry name => bytes; null = no ZIP (bare JSON)
     * @return array{data: array<string, mixed>, image: string|false|null, error: ?string}
     */
    private function question(mixed $entry, ?array $images): array {
        if (!is_array($entry) || array_is_list($entry)) {
            return ['data' => [], 'image' => null, 'error' => $this->l10n->t('This question cannot be read.'), 'category' => '', 'notice' => ''];
        }
        $data = [];
        foreach (RoomApiController::POLL_FIELDS as $field) {
            if (array_key_exists($field, $entry)) {
                $data[$field] = $entry[$field];
            }
        }
        $image = null;
        if (array_key_exists('image', $entry) && $entry['image'] !== null && $entry['image'] !== '') {
            $ref = $entry['image'];
            $image = is_string($ref) && preg_match(self::IMAGE_REF, $ref) === 1 && isset($images[$ref])
                ? $images[$ref]
                : false;
        }
        return ['data' => $data, 'image' => $image, 'error' => null, 'category' => '', 'notice' => ''];
    }

    /**
     * deck.json and the referenced-looking image entries of a ZIP, read with
     * length caps ('pulse'); for an XLSX the questions of its first sheet
     * ('sheet').
     *
     * @return array{0: 'pulse', 1: string, 2: array<string, string>}|array{0: 'sheet', 1: array{mode: string, questions: list<array{data: array<string, mixed>, image: null, error: ?string}>}}
     */
    private function unzip(string $bytes, bool $withImages): array {
        $tmp = tempnam(sys_get_temp_dir(), 'pulse-deck');
        if ($tmp === false) {
            throw new \RuntimeException('no temporary file');
        }
        try {
            file_put_contents($tmp, $bytes);
            $zip = new \ZipArchive();
            if ($zip->open($tmp, \ZipArchive::RDONLY) !== true) {
                throw $this->notADeck();
            }
            try {
                if ($zip->numFiles > self::ENTRIES_MAX) {
                    throw new \InvalidArgumentException($this->l10n->t('The file has too many entries.'));
                }
                $index = $zip->locateName(self::JSON_NAME);
                if ($index === false && $zip->locateName('xl/workbook.xml') !== false) {
                    $sheet = $this->sheet->fromXlsx(function (string $name, int $max) use ($zip): ?string {
                        $i = $zip->locateName($name);
                        return $i === false ? null : $this->entry($zip, $i, $max);
                    });
                    if ($sheet === null) {
                        throw $this->unknown();
                    }
                    return ['sheet', $sheet];
                }
                if ($index === false) {
                    throw $this->unknown();
                }
                $json = $this->entry($zip, $index, self::JSON_MAX);
                $total = strlen($json);
                $images = [];
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $name = $zip->getNameIndex($i);
                    if (!is_string($name) || preg_match(self::IMAGE_REF, $name) !== 1 || isset($images[$name])) {
                        continue;
                    }
                    if (!$withImages) {
                        $images[$name] = '';
                        continue;
                    }
                    $data = $this->entry($zip, $i, PollImageService::MAX_BYTES, false);
                    if ($data === null) {
                        continue; // too large: the question goes without its image
                    }
                    $total += strlen($data);
                    if ($total > self::UNPACKED_MAX) {
                        throw $this->tooLarge();
                    }
                    $images[$name] = $data;
                }
                return ['pulse', $json, $images];
            } finally {
                $zip->close();
            }
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * One entry, at most $max bytes unpacked (read with a cap, whatever its
     * header declares).
     *
     * @return ($strict is true ? string : ?string) null when larger and not strict
     */
    private function entry(\ZipArchive $zip, int $index, int $max, bool $strict = true): ?string {
        $data = $zip->getFromIndex($index, $max + 1);
        if ($data === false) {
            if ($strict) {
                throw $this->notADeck();
            }
            return null;
        }
        if (strlen($data) > $max) {
            if ($strict) {
                throw $this->tooLarge();
            }
            return null;
        }
        return $data;
    }

    /**
     * The deck.json of an export.
     *
     * @param array{pace: string, timed: bool, feedback: string, revealAtEnd: bool, generatedNames: bool} $settings
     * @param list<array<string, mixed>> $questions
     * @return array<string, mixed>
     */
    public static function deck(string $title, string $mode, array $settings, array $questions): array {
        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'title' => $title,
            'mode' => $mode,
            'settings' => $settings,
            'questions' => $questions,
        ];
    }

    public function tooLarge(): \InvalidArgumentException {
        return new \InvalidArgumentException($this->l10n->t('The file is too large (max. %d MB).', [(int)(self::FILE_MAX / (1024 * 1024))]));
    }

    /** The message for a file of no format Pulse reads. */
    public static function unknownMessage(IL10N $l10n): string {
        return $l10n->t('Pulse cannot read this file. It reads Pulse deck files, the Pulse spreadsheet template (CSV or XLSX), Kahoot spreadsheets, GIFT text files and Moodle XML files.');
    }

    private function unknown(): \InvalidArgumentException {
        return new \InvalidArgumentException(self::unknownMessage($this->l10n));
    }

    private function notADeck(): \InvalidArgumentException {
        return new \InvalidArgumentException($this->l10n->t('This is not a Pulse deck file.'));
    }
}
