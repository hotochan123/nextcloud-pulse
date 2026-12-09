<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Service;

use OCP\IL10N;

/**
 * Moodle XML (Moodle's question bank export): read a file into the bodies of
 * POST …/polls, and write a quiz deck as such a file.
 *
 * Reading: every question of the file, each with its Moodle category (the
 * preview groups by it) and a notice where Pulse shows or scores it more
 * simply than Moodle. The closest Pulse type is taken where one exists; the
 * rest (essay, cloze, drag and drop, calculated …) comes back as not
 * supported. Formatting becomes plain text; the first image embedded in the
 * question text becomes the question's image.
 *
 * The file is untrusted: a document type declaration is refused (no
 * entities, no external loads), libxml never goes to the network, text nodes
 * keep libxml's default size cap, and every failure is a plain message.
 */
class DeckMoodle {
    /** Bytes of a Moodle XML file (images come base64-encoded inside). */
    public const XML_MAX = 16 * 1024 * 1024;
    /** Characters of a category path in the preview. */
    private const CATEGORY_MAX = 200;
    /** Characters of a question's name in the export. */
    private const NAME_MAX = 80;
    /** Answers read per question (Pulse takes at most 8 options anyway). */
    private const ANSWERS_MAX = 64;
    /**
     * "<" and "=" in a file: a bound on its elements and attributes (a real
     * question of Moodle has well under 200; 500 questions fit).
     */
    public const MARKUP_MAX = 300000;

    public function __construct(
        private IL10N $l10n,
    ) {
    }

    /** Whether text (UTF-8, BOM dropped) starts like a Moodle XML file. */
    public static function looksLikeMoodle(string $text): bool {
        $t = ltrim($text);
        if (str_starts_with($t, '<?xml')) {
            $end = strpos($t, '?>');
            $t = $end === false ? '' : ltrim(substr($t, $end + 2));
            // comments before the root
            while (str_starts_with($t, '<!--')) {
                $end = strpos($t, '-->');
                $t = $end === false ? '' : ltrim(substr($t, $end + 3));
            }
            return preg_match('/^<quiz[\s>\/]/', $t) === 1 || str_starts_with($t, '<!DOCTYPE');
        }
        return preg_match('/^<quiz[\s>\/]/', $t) === 1;
    }

    // ── Import ──────────────────────────────────────────────────────────────

    /**
     * @param string $bytes the file as sent (only its size and a raw DOCTYPE are checked)
     * @param string $text the same file as UTF-8 text: the checks and the parser read this one
     * @return list<array{data: array<string, mixed>, image: string|false|null, error: ?string, category: string, notice: string}>
     * @throws \InvalidArgumentException too large, a DTD, unreadable XML, too many questions
     */
    public function questions(string $bytes, string $text, bool $withImages): array {
        if (strlen($bytes) > self::XML_MAX) {
            throw new \InvalidArgumentException($this->l10n->t('The file is too large (max. %d MB).', [(int)(self::XML_MAX / (1024 * 1024))]));
        }
        if (stripos($bytes, '<!DOCTYPE') !== false || stripos($text, '<!DOCTYPE') !== false || stripos($text, '<!ENTITY') !== false) {
            throw new \InvalidArgumentException(DeckFile::unknownMessage($this->l10n));
        }
        // libxml's tree lives outside PHP's memory limit: millions of tiny
        // elements or attributes in 16 MB would take hundreds of MB. Every
        // node needs a "<" or an "=", so their count caps the tree.
        if (substr_count($text, '<') + substr_count($text, '=') > self::MARKUP_MAX) {
            throw new \InvalidArgumentException($this->l10n->t('The file holds too many XML elements.'));
        }
        // libxml would decode the bytes in the encoding the declaration names
        // (UTF-7 hides "<!DOCTYPE" and "<" from the checks above): it parses
        // the UTF-8 text the checks saw, without the declaration.
        $xml = (string)preg_replace('/^\s*<\?xml\b[^>]*\?>/', '', $text, 1);
        $previous = libxml_use_internal_errors(true);
        try {
            $root = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
        } catch (\Throwable) {
            $root = false;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if ($root === false || $root->getName() !== 'quiz') {
            throw new \InvalidArgumentException($this->l10n->t('This Moodle XML file cannot be read.'));
        }
        $out = [];
        $category = '';
        foreach ($root->question as $q) {
            $type = (string)($q['type'] ?? '');
            if ($type === 'category') {
                $category = self::category((string)($q->category->text ?? ''));
                continue;
            }
            if (count($out) >= DeckFile::QUESTIONS_MAX) {
                throw new \InvalidArgumentException($this->l10n->t('The file holds more than %d questions.', [DeckFile::QUESTIONS_MAX]));
            }
            try {
                $entry = $this->question($q, $type, $withImages);
            } catch (\Throwable) {
                $entry = $this->broken(self::plain((string)($q->name->text ?? ''), 'plain_text'));
            }
            $out[] = $entry + ['category' => $category];
        }
        return $out;
    }

    /** "$course$/top/Unit 1/Week 2" → "Unit 1 / Week 2"; Moodle writes a "/" inside a name as "//". */
    public static function category(string $path): string {
        $path = trim($path);
        $path = (string)preg_replace('/^\$[a-z0-9_]+\$\//i', '', $path);
        $parts = explode("\u{E000}", str_replace('/', "\u{E000}", str_replace('//', "\u{E001}", $path)));
        $parts = array_map(static fn (string $p): string => trim(str_replace("\u{E001}", '/', $p)), $parts);
        $parts = array_values(array_filter($parts, static fn (string $p): bool => $p !== ''));
        if ($parts !== [] && $parts[0] === 'top') {
            array_shift($parts);
        }
        $out = implode(' / ', $parts);
        return mb_strlen($out) > self::CATEGORY_MAX ? mb_substr($out, 0, self::CATEGORY_MAX) : $out;
    }

    /** @return array{data: array<string, mixed>, image: string|false|null, error: ?string, notice: string} */
    private function question(\SimpleXMLElement $q, string $type, bool $withImages): array {
        $name = self::plain((string)($q->name->text ?? ''), 'plain_text');
        $qt = $q->questiontext[0] ?? null;
        $rawText = $qt !== null ? (string)($qt->text ?? '') : '';
        $format = $qt !== null ? (string)($qt['format'] ?? 'html') : 'html';
        $text = self::plain($rawText, $format);
        $question = $text !== '' ? $text : $name;
        $notices = [];
        if (preg_match('/<table|<math|\$\$|\\\\\(|\\\\\[/i', $rawText) === 1 || substr_count(strtolower($rawText), '<img') > 1) {
            $notices[] = $this->l10n->t('Display simplified.');
        }
        $partialNotice = $this->l10n->t('Only the full-mark answer counts in Pulse.');
        $answers = [];
        foreach ($q->answer as $a) {
            if (count($answers) >= self::ANSWERS_MAX) {
                break;
            }
            $answers[] = [
                'text' => self::plain((string)($a->text ?? ''), (string)($a['format'] ?? 'html')),
                'raw' => trim((string)($a->text ?? '')),
                'fraction' => is_numeric(trim((string)($a['fraction'] ?? ''))) ? (float)trim((string)$a['fraction']) : 0.0,
                'tolerance' => trim((string)($a->tolerance ?? '')),
            ];
        }
        $data = null;
        switch ($type) {
            case 'multichoice':
                $single = strtolower(trim((string)($q->single ?? 'true')));
                $options = array_column($answers, 'text');
                if ($single === 'true' || $single === '1') {
                    $best = null;
                    foreach ($answers as $i => $a) {
                        if ($a['fraction'] > 0 && ($best === null || $a['fraction'] > $answers[$best]['fraction'])) {
                            $best = $i;
                        }
                    }
                    $data = ['type' => 'choice', 'question' => $question, 'options' => $options];
                    if ($best !== null) {
                        $data['correctIndex'] = $best;
                    }
                    foreach ($answers as $i => $a) {
                        if ($i !== $best && $a['fraction'] > 0) {
                            $notices[] = $partialNotice;
                            break;
                        }
                    }
                } else {
                    $correct = [];
                    foreach ($answers as $i => $a) {
                        if ($a['fraction'] > 0) {
                            $correct[] = $i;
                        }
                    }
                    $data = ['type' => 'multi', 'question' => $question, 'options' => $options, 'correctIndexes' => $correct, 'partialCredit' => true];
                }
                break;
            case 'truefalse':
                $idx = null;
                foreach ($answers as $a) {
                    if ($a['fraction'] >= 100) {
                        $idx = strtolower($a['text']) === 'true' ? 0 : 1;
                        break;
                    }
                }
                if ($idx === null) {
                    return $this->broken($question);
                }
                $data = ['type' => 'truefalse', 'question' => $question, 'correctIndex' => $idx];
                break;
            case 'shortanswer':
                $accepted = [];
                $other = false;
                foreach ($answers as $a) {
                    if ($a['fraction'] >= 100) {
                        $accepted[] = $a['text'];
                    } elseif ($a['fraction'] > 0) {
                        $other = true;
                    }
                }
                if ($other) {
                    $notices[] = $partialNotice;
                }
                $data = ['type' => 'text', 'question' => $question, 'answers' => $accepted];
                break;
            case 'numerical':
                $full = null;
                $other = false;
                foreach ($answers as $a) {
                    if ($a['fraction'] >= 100 && $full === null) {
                        $full = $a;
                    } elseif ($a['fraction'] > 0) {
                        $other = true;
                    }
                }
                if ($full === null || !is_numeric($full['raw'])) {
                    return $this->broken($question);
                }
                $tolerance = is_numeric($full['tolerance']) ? abs((float)$full['tolerance']) : 0.0;
                if ($other) {
                    $notices[] = $partialNotice;
                }
                $data = ['type' => 'number', 'question' => $question, 'target' => self::num((float)$full['raw']), 'tolerance' => self::num($tolerance)];
                break;
            case 'matching':
                $pairs = [];
                foreach ($q->subquestion as $sub) {
                    if (count($pairs) >= self::ANSWERS_MAX) {
                        break;
                    }
                    $left = self::plain((string)($sub->text ?? ''), (string)($sub['format'] ?? 'html'));
                    if ($left === '') {
                        continue; // a distractor: Pulse has no extra targets
                    }
                    $pairs[] = ['left' => $left, 'right' => self::plain((string)($sub->answer->text ?? ''), 'plain_text')];
                }
                $data = ['type' => 'match', 'question' => $question, 'pairs' => $pairs, 'partialCredit' => true];
                break;
            case 'ordering':
                $ordered = $answers;
                $positions = array_column($answers, 'fraction');
                if (count(array_unique(array_map('strval', $positions))) === count($positions)) {
                    usort($ordered, static fn (array $a, array $b): int => $a['fraction'] <=> $b['fraction']);
                }
                $grading = strtoupper(trim((string)($q->gradingtype ?? '')));
                $data = ['type' => 'rank', 'question' => $question, 'options' => array_column($ordered, 'text')];
                if ($grading !== 'ALL_OR_NOTHING' && $grading !== '-1') {
                    $data['partialCredit'] = true;
                }
                break;
            case 'description':
                $data = ['type' => 'slide', 'question' => $name !== '' ? $name : $text, 'text' => $name !== '' ? $text : ''];
                break;
            default:
                $label = substr((string)preg_replace('/[^a-z0-9_]/i', '', $type), 0, 40);
                return ['data' => ['type' => '', 'question' => $question], 'image' => null, 'notice' => '',
                    'error' => $this->l10n->t('Moodle questions of type “%s” are not supported in Pulse.', [$label !== '' ? $label : '?'])];
        }
        if ($type !== 'description') {
            $feedback = $q->generalfeedback[0] ?? null;
            $explanation = $feedback !== null ? self::plain((string)($feedback->text ?? ''), (string)($feedback['format'] ?? 'html')) : '';
            if ($explanation !== '') {
                $data['explanation'] = $explanation;
            }
        }
        return [
            'data' => $data,
            'image' => $this->image($q, $qt, $rawText, $withImages),
            'error' => null,
            'notice' => implode(' ', array_values(array_unique($notices))),
        ];
    }

    /**
     * The first image of the question text: an <img> pointing at an embedded
     * file of the same element, else Moodle 1.9's <image_base64>.
     *
     * @return string|false|null bytes; '' = there is one (preview reads no images); false = broken or too large; null = none
     */
    private function image(\SimpleXMLElement $q, ?\SimpleXMLElement $qt, string $rawText, bool $withImages): string|false|null {
        $encoded = null;
        if ($qt !== null && preg_match('/<img\b[^>]*\bsrc\s*=\s*["\']@@PLUGINFILE@@\/([^"\']+)["\']/i', $rawText, $m) === 1) {
            $wanted = rawurldecode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            foreach ($qt->file as $file) {
                if ((string)($file['name'] ?? '') === $wanted && strtolower((string)($file['encoding'] ?? '')) === 'base64') {
                    $encoded = (string)$file;
                    break;
                }
            }
            if ($encoded === null) {
                return false;
            }
        } elseif (isset($q->image_base64)) {
            $encoded = (string)$q->image_base64;
        }
        if ($encoded === null) {
            return null;
        }
        $encoded = (string)preg_replace('/\s+/', '', $encoded);
        if ($encoded === '') {
            return null;
        }
        if (strlen($encoded) > intdiv(PollImageService::MAX_BYTES * 4, 3) + 4) {
            return false;
        }
        if (!$withImages) {
            return '';
        }
        $bytes = base64_decode($encoded, true);
        return $bytes === false || $bytes === '' ? false : $bytes;
    }

    /** Moodle text of a format as plain text: tags gone, line breaks kept. */
    public static function plain(string $text, string $format): string {
        if ($format !== 'plain_text') {
            if ($format === 'html') {
                // a line break in HTML source is a space
                $text = str_replace(["\r\n", "\r", "\n"], ' ', $text);
            }
            $text = (string)preg_replace('/<br\s*\/?>|<\/(p|div|li|tr|h[1-6])\s*>/i', "\n", $text);
            $text = strip_tags($text);
            $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $lines = array_map(static fn (string $l): string => trim((string)preg_replace('/[ \t\x{00A0}]+/u', ' ', $l)), explode("\n", $text));
        $out = (string)preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines));
        return trim($out);
    }

    private static function num(float $v): int|float {
        return floor($v) === $v && abs($v) < 1e15 ? (int)$v : $v;
    }

    /** @return array{data: array<string, mixed>, image: null, error: string, notice: string} */
    private function broken(string $question): array {
        return ['data' => ['type' => '', 'question' => $question], 'image' => null, 'notice' => '',
            'error' => $this->l10n->t('This question cannot be read.')];
    }

    // ── Export ──────────────────────────────────────────────────────────────

    /**
     * A quiz deck as Moodle XML: one category named after the room, each
     * question as the closest Moodle type. Time limits and speed points have
     * no place in Moodle and are left out.
     *
     * @param list<array{q: array<string, mixed>, image: ?array{name: string, content: string}}> $items
     *        q = the body of a question (DeckFile::questionOf), image = its image
     */
    public static function write(string $title, array $items): string {
        $w = new \XMLWriter();
        $w->openMemory();
        $w->setIndent(true);
        $w->setIndentString('  ');
        $w->startDocument('1.0', 'UTF-8');
        $w->startElement('quiz');

        $w->startElement('question');
        $w->writeAttribute('type', 'category');
        $w->startElement('category');
        $w->writeElement('text', '$course$/top/' . str_replace('/', '//', trim($title) !== '' ? trim($title) : 'Pulse'));
        $w->endElement();
        $w->endElement();

        foreach ($items as $item) {
            self::writeQuestion($w, $item['q'], $item['image']);
        }
        $w->endElement();
        $w->endDocument();
        return $w->outputMemory();
    }

    /**
     * @param array<string, mixed> $q
     * @param ?array{name: string, content: string} $image
     */
    private static function writeQuestion(\XMLWriter $w, array $q, ?array $image): void {
        $type = (string)($q['type'] ?? '');
        $question = (string)($q['question'] ?? '');
        $moodle = match ($type) {
            'choice', 'multi' => 'multichoice',
            'truefalse' => 'truefalse',
            'number' => 'numerical',
            'text' => 'shortanswer',
            'match' => 'matching',
            'rank' => 'ordering',
            'slide' => 'description',
            default => null,
        };
        if ($moodle === null) {
            return;
        }
        $w->startElement('question');
        $w->writeAttribute('type', $moodle);
        $w->startElement('name');
        $w->writeElement('text', mb_substr(trim((string)preg_replace('/\s+/u', ' ', $question)), 0, self::NAME_MAX));
        $w->endElement();

        $body = $type === 'slide' ? (string)($q['text'] ?? '') : $question;
        $html = self::html($body);
        $file = null;
        if ($image !== null) {
            $file = 'image.' . (str_ends_with($image['name'], '.jpg') ? 'jpg' : 'png');
            $html = '<p><img src="@@PLUGINFILE@@/' . $file . '" alt=""></p>' . $html;
        }
        $w->startElement('questiontext');
        $w->writeAttribute('format', 'html');
        $w->writeElement('text', $html);
        if ($file !== null && $image !== null) {
            $w->startElement('file');
            $w->writeAttribute('name', $file);
            $w->writeAttribute('path', '/');
            $w->writeAttribute('encoding', 'base64');
            $w->text(base64_encode($image['content']));
            $w->endElement();
        }
        $w->endElement();

        $w->startElement('generalfeedback');
        $w->writeAttribute('format', 'html');
        $w->writeElement('text', self::html((string)($q['explanation'] ?? '')));
        $w->endElement();
        $w->writeElement('defaultgrade', $type === 'slide' ? '0' : '1');
        $w->writeElement('penalty', '0');
        $w->writeElement('hidden', '0');

        $options = array_values(array_map('strval', (array)($q['options'] ?? [])));
        switch ($type) {
            case 'choice':
                $w->writeElement('single', 'true');
                $w->writeElement('shuffleanswers', 'true');
                $w->writeElement('answernumbering', 'abc');
                foreach ($options as $i => $label) {
                    self::answer($w, $i === ($q['correctIndex'] ?? null) ? 100.0 : 0.0, $label);
                }
                break;
            case 'multi':
                $correct = array_map('intval', (array)($q['correctIndexes'] ?? []));
                $share = $correct === [] ? 0.0 : 100 / count($correct);
                $w->writeElement('single', 'false');
                $w->writeElement('shuffleanswers', 'true');
                $w->writeElement('answernumbering', 'abc');
                foreach ($options as $i => $label) {
                    self::answer($w, in_array($i, $correct, true) ? $share : -$share, $label);
                }
                break;
            case 'truefalse':
                $true = ($q['correctIndex'] ?? 0) === 0;
                self::answer($w, $true ? 100.0 : 0.0, 'true', 'moodle_auto_format');
                self::answer($w, $true ? 0.0 : 100.0, 'false', 'moodle_auto_format');
                break;
            case 'number':
                $w->startElement('answer');
                $w->writeAttribute('fraction', '100');
                $w->writeAttribute('format', 'moodle_auto_format');
                $w->writeElement('text', self::number($q['target'] ?? 0));
                $w->startElement('feedback');
                $w->writeAttribute('format', 'html');
                $w->writeElement('text', '');
                $w->endElement();
                $w->writeElement('tolerance', self::number($q['tolerance'] ?? 0));
                $w->endElement();
                break;
            case 'text':
                $w->writeElement('usecase', '0');
                foreach ((array)($q['answers'] ?? []) as $answer) {
                    self::answer($w, 100.0, (string)$answer, 'moodle_auto_format');
                }
                break;
            case 'match':
                $w->writeElement('shuffleanswers', 'true');
                foreach ((array)($q['pairs'] ?? []) as $pair) {
                    $w->startElement('subquestion');
                    $w->writeAttribute('format', 'html');
                    $w->writeElement('text', self::html((string)($pair['left'] ?? '')));
                    $w->startElement('answer');
                    $w->writeElement('text', (string)($pair['right'] ?? ''));
                    $w->endElement();
                    $w->endElement();
                }
                break;
            case 'rank':
                $w->writeElement('layouttype', 'VERTICAL');
                $w->writeElement('selecttype', 'ALL');
                $w->writeElement('selectcount', '0');
                $w->writeElement('gradingtype', ($q['partialCredit'] ?? false) === true ? 'ABSOLUTE_POSITION' : 'ALL_OR_NOTHING');
                $w->writeElement('showgrading', 'SHOW');
                $w->writeElement('numberingstyle', 'none');
                foreach ($options as $i => $label) {
                    self::answer($w, (float)($i + 1), $label);
                }
                break;
        }
        $w->endElement();
    }

    private static function answer(\XMLWriter $w, float $fraction, string $text, string $format = 'html'): void {
        $w->startElement('answer');
        $w->writeAttribute('fraction', self::number(round($fraction, 5)));
        $w->writeAttribute('format', $format);
        $w->writeElement('text', $format === 'html' ? self::html($text) : $text);
        $w->startElement('feedback');
        $w->writeAttribute('format', 'html');
        $w->writeElement('text', '');
        $w->endElement();
        $w->endElement();
    }

    /** Plain text as HTML: escaped, line breaks as <br>. */
    private static function html(string $text): string {
        return str_replace(["\r\n", "\n"], '<br>', htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** A number as Moodle writes it: no exponent, no trailing zeros. */
    private static function number(mixed $v): string {
        $f = is_numeric($v) ? (float)$v : 0.0;
        if (floor($f) === $f && abs($f) < 1e15) {
            return (string)(int)$f;
        }
        return rtrim(rtrim(number_format($f, 10, '.', ''), '0'), '.');
    }
}
