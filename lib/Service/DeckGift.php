<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Service;

use OCP\IL10N;

/**
 * Questions from GIFT, Moodle's text format, converted to Pulse's types
 * where they are close:
 *
 *   {T} {FALSE} …              true/false
 *   {=a ~b ~c}, {~%50%a …}     choice (one right) or multiple answers (several)
 *   {=a =b}                    short answer -> free text with these answers
 *   {=a -> 1 =b -> 2}          matching
 *   {#5:0.5} {#1..9}           number guess with tolerance
 *   text {…} more text         missing word: the gap is shown as "_____"
 *   no answer block            description -> slide
 *   {}                         essay: not supported, listed in the preview
 *
 * Escapes are swapped for private-use characters before anything is split,
 * so every search below is a plain strpos (no backtracking pattern on 2 MiB
 * of hostile text). Per-answer feedback is dropped; "####" general feedback
 * becomes the explanation; partial weights count as right.
 */
class DeckGift {
    private const ESCAPES = [
        '\\\\' => "\u{E000}", '\\~' => "\u{E001}", '\\=' => "\u{E002}", '\\#' => "\u{E003}",
        '\\{' => "\u{E004}", '\\}' => "\u{E005}", '\\:' => "\u{E006}",
    ];
    private const PLAIN = ["\u{E000}" => '\\', "\u{E001}" => '~', "\u{E002}" => '=', "\u{E003}" => '#',
        "\u{E004}" => '{', "\u{E005}" => '}', "\u{E006}" => ':'];
    private const GAP = '_____';
    /** Answers read from one block (Pulse takes at most 8 options or pairs). */
    private const ANSWERS_MAX = 64;

    public function __construct(
        private IL10N $l10n,
    ) {
    }

    /** Whether text looks like GIFT: an answer block somewhere. */
    public static function looksLikeGift(string $text): bool {
        $open = strpos($text, '{');
        return $open !== false && strpos($text, '}', $open) !== false;
    }

    /**
     * @return list<array{data: array<string, mixed>, image: null, error: ?string}>
     */
    public function questions(string $text): array {
        $text = strtr(str_replace(["\r\n", "\r"], "\n", $text), self::ESCAPES);
        $text = str_replace('\\n', "\n", $text);
        $lines = [];
        foreach (explode("\n", $text) as $line) {
            $t = ltrim($line);
            if (str_starts_with($t, '//') || str_starts_with($t, '$CATEGORY:')) {
                continue;
            }
            $lines[] = $line;
        }
        $out = [];
        $block = [];
        foreach ([...$lines, ''] as $line) {
            if (trim($line) !== '') {
                $block[] = $line;
                continue;
            }
            if ($block !== []) {
                if (count($out) >= DeckFile::QUESTIONS_MAX) {
                    throw new \InvalidArgumentException($this->l10n->t('The file holds more than %d questions.', [DeckFile::QUESTIONS_MAX]));
                }
                $out[] = $this->question(implode("\n", $block));
                $block = [];
            }
        }
        return $out;
    }

    /** @return array{data: array<string, mixed>, image: null, error: ?string} */
    private function question(string $s): array {
        $s = trim($s);
        $title = '';
        if (str_starts_with($s, '::')) {
            $end = strpos($s, '::', 2);
            if ($end !== false) {
                $title = trim(substr($s, 2, $end - 2));
                $s = trim(substr($s, $end + 2));
            }
        }
        $html = false;
        if (preg_match('/^\[(html|moodle|plain|markdown)\]/i', $s, $m) === 1) {
            $html = strtolower($m[1]) === 'html';
            $s = substr($s, strlen($m[0]));
        }
        $clean = fn (string $t): string => $this->clean($t, $html);
        $open = strpos($s, '{');
        if ($open === false) {
            // description: a slide
            $body = $clean($s);
            $heading = $title !== '' ? $clean($title) : $body;
            return $this->ok(['type' => 'slide', 'question' => $heading, 'text' => $title !== '' ? $body : '']);
        }
        $close = strpos($s, '}', $open);
        if ($close === false) {
            return $this->broken($clean(substr($s, 0, $open)));
        }
        $before = trim(substr($s, 0, $open));
        $after = trim(substr($s, $close + 1));
        $stem = $after !== '' ? trim($before . ' ' . self::GAP . ' ' . $after) : $before;
        $question = $clean($stem);
        $inner = substr($s, $open + 1, $close - $open - 1);
        $explanation = '';
        $general = strpos($inner, '####');
        if ($general !== false) {
            $explanation = $clean(substr($inner, $general + 4));
            $inner = substr($inner, 0, $general);
        }
        $inner = trim($inner);
        $data = $this->answers($inner, $clean);
        if ($data === null) {
            return $this->broken($question);
        }
        if ($data === []) {
            return ['data' => ['type' => '', 'question' => $question], 'image' => null,
                'error' => $this->l10n->t('Essay questions are not supported in Pulse.')];
        }
        $data = ['question' => $question] + $data;
        if ($explanation !== '') {
            $data['explanation'] = $explanation;
        }
        return $this->ok($data);
    }

    /**
     * The type fields of an answer block; [] = essay, null = unreadable.
     *
     * @param callable(string): string $clean
     * @return array<string, mixed>|null
     */
    private function answers(string $inner, callable $clean): ?array {
        if ($inner === '') {
            return [];
        }
        if (preg_match('/^(T|TRUE|F|FALSE)\s*(#.*)?$/is', $inner, $m) === 1) {
            return ['type' => 'truefalse', 'correctIndex' => strtoupper($m[1])[0] === 'T' ? 0 : 1];
        }
        if ($inner[0] === '#') {
            return $this->number(substr($inner, 1));
        }
        $answers = self::split($inner);
        if ($answers === null || $answers === []) {
            return null;
        }
        $hasWrong = false;
        $pairs = 0;
        foreach ($answers as $a) {
            $hasWrong = $hasWrong || $a['marker'] === '~';
            $pairs += str_contains($a['text'], '->') ? 1 : 0;
        }
        if ($pairs > 0) {
            if ($pairs !== count($answers) || $hasWrong) {
                return null;
            }
            $list = [];
            foreach ($answers as $a) {
                [$left, $right] = explode('->', $a['text'], 2);
                $list[] = ['left' => $clean($left), 'right' => $clean($right)];
            }
            return ['type' => 'match', 'pairs' => $list];
        }
        if (!$hasWrong) {
            $accepted = [];
            foreach ($answers as $a) {
                if ($a['weight'] === null || $a['weight'] >= 100) {
                    $accepted[] = $clean($a['text']);
                }
            }
            return ['type' => 'text', 'answers' => $accepted];
        }
        $options = [];
        $right = [];
        foreach ($answers as $i => $a) {
            $options[] = $clean($a['text']);
            if ($a['weight'] !== null ? $a['weight'] > 0 : $a['marker'] === '=') {
                $right[] = $i;
            }
        }
        if (count($right) > 1) {
            return ['type' => 'multi', 'options' => $options, 'correctIndexes' => $right];
        }
        $data = ['type' => 'choice', 'options' => $options];
        if ($right !== []) {
            $data['correctIndex'] = $right[0];
        }
        return $data;
    }

    /**
     * The answers of a block: marker (= or ~), text without feedback, weight
     * (%n%) or null. Null when text stands before the first marker.
     *
     * @return list<array{marker: string, text: string, weight: ?float}>|null
     */
    private static function split(string $inner): ?array {
        $out = [];
        $len = strlen($inner);
        $start = null;
        for ($i = 0; $i <= $len; $i++) {
            $ch = $i < $len ? $inner[$i] : null;
            $isMarker = $ch === '~' || ($ch === '=' && !($i + 1 < $len && $inner[$i + 1] === '>'));
            // "->" inside a match pair is no marker; "=" right after "-" neither
            if ($ch !== null && !$isMarker) {
                if ($start === null && trim($ch) !== '') {
                    return null;
                }
                continue;
            }
            if ($start !== null) {
                if (count($out) >= self::ANSWERS_MAX) {
                    return null; // far more than any question type takes: unreadable, not a memory hog
                }
                $out[] = self::answer($inner[$start], substr($inner, $start + 1, $i - $start - 1));
            }
            $start = $i;
        }
        return $out;
    }

    /** @return array{marker: string, text: string, weight: ?float} */
    private static function answer(string $marker, string $text): array {
        $hash = strpos($text, '#');
        if ($hash !== false) {
            $text = substr($text, 0, $hash);
        }
        $text = trim($text);
        $weight = null;
        if (preg_match('/^%(-?\d{1,3}(?:\.\d{1,5})?)%/', $text, $m) === 1) {
            $weight = (float)$m[1];
            $text = trim(substr($text, strlen($m[0])));
        }
        return ['marker' => $marker, 'text' => $text, 'weight' => $weight];
    }

    /** @return array<string, mixed>|null */
    private function number(string $body): ?array {
        $body = trim($body);
        if (str_starts_with($body, '=')) {
            $first = null;
            foreach (explode('=', substr($body, 1)) as $part) {
                $a = self::answer('=', $part);
                if ($a['weight'] === null || $a['weight'] >= 100) {
                    $first = $a['text'];
                    break;
                }
            }
            if ($first === null) {
                return null;
            }
            $body = $first;
        } else {
            $hash = strpos($body, '#');
            if ($hash !== false) {
                $body = trim(substr($body, 0, $hash));
            }
        }
        $range = explode('..', $body, 2);
        if (count($range) === 2 && is_numeric(trim($range[0])) && is_numeric(trim($range[1]))) {
            $lo = (float)trim($range[0]);
            $hi = (float)trim($range[1]);
            if ($hi < $lo) {
                [$lo, $hi] = [$hi, $lo];
            }
            return ['type' => 'number', 'target' => self::num(($lo + $hi) / 2), 'tolerance' => self::num(($hi - $lo) / 2)];
        }
        $parts = explode(':', $body, 2);
        $target = trim($parts[0]);
        $tolerance = isset($parts[1]) ? trim($parts[1]) : '0';
        if (!is_numeric($target) || !is_numeric($tolerance)) {
            return null;
        }
        return ['type' => 'number', 'target' => self::num((float)$target), 'tolerance' => self::num(abs((float)$tolerance))];
    }

    private static function num(float $v): int|float {
        return floor($v) === $v && abs($v) < 1e15 ? (int)$v : $v;
    }

    private function clean(string $text, bool $html): string {
        $text = strtr($text, self::PLAIN);
        if ($html) {
            $text = html_entity_decode(strip_tags(str_ireplace(['<br>', '<br/>', '<br />'], "\n", $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return trim((string)preg_replace('/[ \t]+/', ' ', $text));
    }

    /** @param array<string, mixed> $data */
    private function ok(array $data): array {
        return ['data' => $data, 'image' => null, 'error' => null];
    }

    private function broken(string $question): array {
        return ['data' => ['type' => '', 'question' => $question], 'image' => null,
            'error' => $this->l10n->t('This question cannot be read.')];
    }
}
