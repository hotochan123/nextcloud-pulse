<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Service;

use OCP\IL10N;

/**
 * Questions from a spreadsheet: CSV or XLSX, Pulse's own template or Kahoot's
 * quiz template (one rule for both), and the template itself.
 *
 * The columns are found by their header, never by position: the header row
 * is the first of the first HEADER_ROWS rows with a cell starting with
 * "question" and at least one option column ("Option A" … "Option H",
 * "Answer 1" … "Answer 8"). "Correct …" holds the solution as letters or
 * numbers, "Time …" the time limit in seconds; every other column (Kahoot's
 * row numbers, notes) is ignored. Each row becomes the body of POST …/polls,
 * checked later like a hand-made question (DeckService::check).
 *
 * XLSX is a ZIP of XML: only workbook, its relations, the shared strings and
 * the first sheet are read, each with a length cap, never with a DOCTYPE
 * (no entities, no external loads).
 */
class DeckSheet {
    /** Rows searched for the header. */
    public const HEADER_ROWS = 30;
    /** Rows read in all (CSV and XLSX), blank ones included (500 questions plus notes and gaps). */
    public const ROWS_MAX = 5000;
    /** Cells kept per row (CSV and XLSX; the roles sit in the first columns). */
    private const COLS_MAX = 40;
    /** Characters of one CSV line; a longer one is split (no question is that long). */
    private const LINE_MAX = 65536;
    /** Characters kept of one XLSX cell; far above any cap of a question or an option. */
    public const CELL_MAX = 4096;
    /** Bytes of one XML part of an XLSX once unpacked. */
    public const XML_MAX = 8 * 1024 * 1024;
    /**
     * "<" plus "=" in one XML part. libxml's tree lives outside PHP's memory
     * limit: 8 MB of empty cells deflate to a few KB and take ~290 MB once
     * parsed. A sheet of 500 questions has well under 100,000.
     */
    public const MARKUP_MAX = DeckMoodle::MARKUP_MAX;
    public const TEMPLATE_HEADER = ['Question', 'Option A', 'Option B', 'Option C', 'Option D', 'Correct', 'Time (s)'];
    private const NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const NS_MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const SHEET_PATH = '/^xl\/worksheets\/[A-Za-z0-9_.-]{1,60}\.xml$/';
    private const DELIMITERS = [';', ',', "\t"];

    public function __construct(
        private IL10N $l10n,
    ) {
    }

    // ── Reading ─────────────────────────────────────────────────────────────

    /**
     * The questions of CSV text; null when no header row is found (not a
     * spreadsheet). The delimiter is the one under which the header has the
     * most recognised columns.
     *
     * @return array{mode: string, questions: list<array{data: array<string, mixed>, image: null, error: ?string}>}|null
     */
    public function fromCsv(string $text): ?array {
        $best = null;
        $bestScore = 0;
        // the header is looked for in the first rows only; the whole file is
        // read once, with the delimiter found, and with caps on rows and cells
        foreach (self::DELIMITERS as $delimiter) {
            $header = self::header(self::csvRows($text, $delimiter, self::HEADER_ROWS));
            if ($header !== null && $header['score'] > $bestScore) {
                $best = [$delimiter, $header];
                $bestScore = $header['score'];
            }
        }
        if ($best === null) {
            return null;
        }
        $rows = self::csvRows($text, $best[0], self::ROWS_MAX + 1);
        if (count($rows) > self::ROWS_MAX) {
            throw $this->tooManyRows();
        }
        return $this->questions($rows, $best[1]);
    }

    /**
     * The questions of an XLSX (an open ZIP that has xl/workbook.xml).
     *
     * @param callable(string, int): ?string $entry reads an entry by name with a byte cap (null = missing)
     * @return array{mode: string, questions: list<array{data: array<string, mixed>, image: null, error: ?string}>}|null null = no header row
     * @throws \InvalidArgumentException an XML part is unreadable, too large or carries a DOCTYPE
     */
    public function fromXlsx(callable $entry): ?array {
        $shared = [];
        $sst = $entry('xl/sharedStrings.xml', self::XML_MAX);
        if ($sst !== null) {
            foreach ($this->xml($sst)->children(self::NS_MAIN)->si as $si) {
                $shared[] = self::stringItem($si);
            }
        }
        $sheet = $entry($this->firstSheet($entry), self::XML_MAX);
        if ($sheet === null) {
            throw $this->unreadable();
        }
        $rows = [];
        $count = 0;
        $data = $this->xml($sheet)->children(self::NS_MAIN)->sheetData;
        foreach ($data->row ?? [] as $row) {
            // every <row> counts, empty ones too, as blank lines do in a CSV
            if (++$count > self::ROWS_MAX) {
                throw $this->tooManyRows();
            }
            $cells = [];
            $next = 0;
            foreach ($row->children(self::NS_MAIN)->c as $c) {
                $ref = (string)($c->attributes()['r'] ?? '');
                $col = $ref !== '' ? self::column($ref) : $next;
                if ($col === null) {
                    continue;
                }
                $next = $col + 1;
                if ($col >= self::COLS_MAX) {
                    continue;
                }
                $value = self::cellValue($c, $shared);
                if ($value !== '') {
                    $cells[$col] = $value;
                }
            }
            if ($cells !== []) {
                $list = array_fill(0, max(array_keys($cells)) + 1, '');
                foreach ($cells as $i => $v) {
                    $list[$i] = $v;
                }
                $rows[] = $list;
            }
        }
        $header = self::header($rows);
        return $header === null ? null : $this->questions($rows, $header);
    }

    /**
     * Text of an untrusted file as UTF-8: BOM dropped, UTF-16 with BOM
     * converted, anything that is not UTF-8 read as Windows-1252 (Excel's
     * "CSV" on Windows).
     */
    public static function text(string $bytes): string {
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            $bytes = substr($bytes, 3);
        } elseif (str_starts_with($bytes, "\xFF\xFE")) {
            $bytes = (string)mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($bytes, "\xFE\xFF")) {
            $bytes = (string)mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE');
        }
        if (!mb_check_encoding($bytes, 'UTF-8')) {
            $bytes = (string)mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
        }
        return $bytes;
    }

    /**
     * At most $limit rows (a blank line is an empty row, so it counts), each
     * with its first COLS_MAX cells.
     *
     * @return list<list<string>>
     */
    private static function csvRows(string $text, string $delimiter, int $limit): array {
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $text);
        rewind($fh);
        $rows = [];
        while (count($rows) < $limit && ($row = fgetcsv($fh, self::LINE_MAX, $delimiter, '"', '')) !== false) {
            $rows[] = $row === [null] ? [] : array_map(static fn ($v): string => (string)$v, array_slice($row, 0, self::COLS_MAX));
        }
        fclose($fh);
        return $rows;
    }

    /**
     * The header row and the role of each column.
     *
     * @param list<list<string>> $rows
     * @return array{row: int, question: int, options: array<string, int>, correct: ?int, time: ?int, score: int}|null options: letter A–H => column
     */
    private static function header(array $rows): ?array {
        foreach (array_slice($rows, 0, self::HEADER_ROWS, true) as $r => $row) {
            $h = ['row' => $r, 'question' => null, 'options' => [], 'correct' => null, 'time' => null];
            foreach ($row as $col => $cell) {
                $label = mb_strtolower(trim($cell));
                if ($h['question'] === null && str_starts_with($label, 'question')) {
                    $h['question'] = $col;
                } elseif (preg_match('/^(?:option|answer)\s*([a-h]|[1-8])\b/', $label, $m) === 1) {
                    $letter = ctype_digit($m[1]) ? chr(ord('a') + (int)$m[1] - 1) : $m[1];
                    $h['options'][$letter] ??= $col;
                } elseif ($h['correct'] === null && str_starts_with($label, 'correct')) {
                    $h['correct'] = $col;
                } elseif ($h['time'] === null && str_starts_with($label, 'time')) {
                    $h['time'] = $col;
                }
            }
            if ($h['question'] !== null && $h['options'] !== []) {
                ksort($h['options']);
                $h['score'] = 1 + count($h['options']) + ($h['correct'] !== null ? 1 : 0) + ($h['time'] !== null ? 1 : 0);
                return $h;
            }
        }
        return null;
    }

    /**
     * @param list<list<string>> $rows
     * @param array{row: int, question: int, options: array<string, int>, correct: ?int, time: ?int, score: int} $h
     * @return array{mode: string, questions: list<array{data: array<string, mixed>, image: null, error: ?string}>}
     */
    private function questions(array $rows, array $h): array {
        $quiz = false;
        $questions = [];
        $letters = array_keys($h['options']);
        foreach (array_slice($rows, $h['row'] + 1) as $row) {
            $cell = static fn (?int $col): string => $col !== null ? trim((string)($row[$col] ?? '')) : '';
            $question = $cell($h['question']);
            // option position (0…) in the question by letter of its column
            $options = [];
            $position = [];
            foreach ($h['options'] as $letter => $col) {
                $label = $cell($col);
                if ($label !== '') {
                    $position[$letter] = count($options);
                    $options[] = $label;
                }
            }
            if ($question === '' && $options === []) {
                continue;
            }
            if (count($questions) >= DeckFile::QUESTIONS_MAX) {
                throw new \InvalidArgumentException($this->l10n->t('The file holds more than %d questions.', [DeckFile::QUESTIONS_MAX]));
            }
            $correct = $cell($h['correct']);
            $indexes = [];
            $error = null;
            if ($correct !== '') {
                $quiz = true;
                foreach (preg_split('/[\s,;\/]+/', mb_strtolower($correct), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
                    $letter = null;
                    if (preg_match('/^[a-h]$/', $token) === 1) {
                        $letter = $token;
                    } elseif (preg_match('/^[1-8]$/', $token) === 1) {
                        $letter = $letters[(int)$token - 1] ?? null;
                    }
                    if ($letter === null || !isset($position[$letter])) {
                        $error = $this->l10n->t('The correct answer “%s” names no option.', [mb_substr($token, 0, 20)]);
                        break;
                    }
                    $indexes[$position[$letter]] = true;
                }
            }
            $indexes = array_keys($indexes);
            sort($indexes);
            $data = ['question' => $question, 'options' => $options];
            if (count($indexes) > 1) {
                $data['type'] = 'multi';
                $data['correctIndexes'] = $indexes;
            } else {
                $data['type'] = 'choice';
                if ($indexes !== []) {
                    $data['correctIndex'] = $indexes[0];
                }
            }
            $time = $cell($h['time']);
            if (preg_match('/^\d{1,5}(?:[.,]0+)?$/', $time) === 1) {
                $data['timeLimit'] = (int)$time;
            }
            $questions[] = ['data' => $data, 'image' => null, 'error' => $error];
        }
        return ['mode' => $quiz ? 'quiz' : 'poll', 'questions' => $questions];
    }

    /** @param callable(string, int): ?string $entry */
    private function firstSheet(callable $entry): string {
        $fallback = 'xl/worksheets/sheet1.xml';
        $workbook = $entry('xl/workbook.xml', self::XML_MAX);
        $rels = $entry('xl/_rels/workbook.xml.rels', self::XML_MAX);
        if ($workbook === null || $rels === null) {
            return $fallback;
        }
        $sheets = $this->xml($workbook)->children(self::NS_MAIN)->sheets;
        $first = $sheets !== null ? ($sheets->children(self::NS_MAIN)->sheet[0] ?? null) : null;
        if ($first === null) {
            return $fallback;
        }
        $id = (string)($first->attributes(self::NS_REL)['id'] ?? '');
        foreach ($this->xml($rels)->children() as $rel) {
            $a = $rel->attributes();
            if ((string)($a['Id'] ?? '') !== $id) {
                continue;
            }
            $target = (string)($a['Target'] ?? '');
            $path = str_starts_with($target, '/') ? substr($target, 1) : 'xl/' . $target;
            return preg_match(self::SHEET_PATH, $path) === 1 ? $path : $fallback;
        }
        return $fallback;
    }

    /** @throws \InvalidArgumentException not well-formed, or a DOCTYPE (entities) */
    private function xml(string $xml): \SimpleXMLElement {
        if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            throw $this->unreadable();
        }
        // libxml would decode the bytes in the encoding the declaration names
        // or the first bytes suggest (UTF-7, or UTF-16 and UCS-4 without a BOM,
        // hide "<!DOCTYPE" from the check above): it parses the part as UTF-8
        // text, checked once more, under a UTF-8 declaration of its own. A NUL
        // byte is never valid XML and marks UTF-16 or UCS-4 without a BOM.
        $text = self::text($xml);
        if (str_contains($text, "\0") || stripos($text, '<!DOCTYPE') !== false || stripos($text, '<!ENTITY') !== false) {
            throw $this->unreadable();
        }
        if (substr_count($text, '<') + substr_count($text, '=') > self::MARKUP_MAX) {
            throw new \InvalidArgumentException($this->l10n->t('The file holds too many XML elements.'));
        }
        $text = '<?xml version="1.0" encoding="UTF-8"?>' . (string)preg_replace('/^\s*<\?xml\b[^>]*\?>/', '', $text, 1);
        $previous = libxml_use_internal_errors(true);
        try {
            $doc = simplexml_load_string($text, \SimpleXMLElement::class, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if ($doc === false) {
            throw $this->unreadable();
        }
        return $doc;
    }

    /** Text of a shared string or inline string: plain, or every run of rich text (phonetic runs left out). */
    private static function stringItem(\SimpleXMLElement $si): string {
        $node = $si->children(self::NS_MAIN);
        $text = isset($node->t) ? (string)$node->t : '';
        foreach ($node->r as $run) {
            if (strlen($text) > 4 * self::CELL_MAX) {
                break;
            }
            $text .= (string)$run->children(self::NS_MAIN)->t;
        }
        return self::cut($text);
    }

    /** @param list<string> $shared */
    private static function cellValue(\SimpleXMLElement $c, array $shared): string {
        $type = (string)($c->attributes()['t'] ?? '');
        $node = $c->children(self::NS_MAIN);
        if ($type === 'inlineStr') {
            return isset($node->is) ? self::stringItem($node->is) : '';
        }
        $v = isset($node->v) ? (string)$node->v : '';
        if ($type === 's') {
            return ctype_digit($v) ? ($shared[(int)$v] ?? '') : '';
        }
        return self::cut($v);
    }

    /** A cell value cut to CELL_MAX characters (one shared string may fill many cells). */
    private static function cut(string $text): string {
        return strlen($text) > self::CELL_MAX ? mb_substr($text, 0, self::CELL_MAX) : $text;
    }

    /** Column index (0 = A) of a cell reference like "AB12"; null when none. */
    private static function column(string $ref): ?int {
        if (preg_match('/^([A-Z]{1,3})\d*$/', strtoupper($ref), $m) !== 1) {
            return null;
        }
        $n = 0;
        foreach (str_split($m[1]) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }
        return $n - 1;
    }

    private function tooManyRows(): \InvalidArgumentException {
        return new \InvalidArgumentException($this->l10n->t('The spreadsheet has more than %d rows.', [self::ROWS_MAX]));
    }

    private function unreadable(): \InvalidArgumentException {
        return new \InvalidArgumentException(DeckFile::unknownMessage($this->l10n));
    }

    // ── Template ────────────────────────────────────────────────────────────

    /** @return list<list<int|string>> */
    public static function templateRows(): array {
        return [
            self::TEMPLATE_HEADER,
            ['Which planet is closest to the sun?', 'Mercury', 'Venus', 'Earth', 'Mars', 'A', 20],
            ['Which of these are prime numbers?', '2', '4', '7', '9', 'A, C', 30],
        ];
    }

    public static function templateCsv(): string {
        return CsvFormat::document(self::templateRows());
    }

    /**
     * The template as a minimal XLSX: one sheet "Questions" with inline
     * strings, a bold header and column widths.
     *
     * @throws \RuntimeException the ZIP could not be written
     */
    public static function templateXlsx(): string {
        $esc = static fn (string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $rowsXml = '';
        foreach (self::templateRows() as $r => $row) {
            $rowsXml .= '<row r="' . ($r + 1) . '">';
            foreach ($row as $c => $value) {
                $ref = chr(65 + $c) . ($r + 1);
                $style = $r === 0 ? ' s="1"' : '';
                $rowsXml .= is_int($value)
                    ? '<c r="' . $ref . '"' . $style . '><v>' . $value . '</v></c>'
                    : '<c r="' . $ref . '" t="inlineStr"' . $style . '><is><t>' . $esc($value) . '</t></is></c>';
            }
            $rowsXml .= '</row>';
        }
        $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $ct = 'application/vnd.openxmlformats-officedocument.spreadsheetml.';
        $parts = [
            '[Content_Types].xml' => $head . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="' . $ct . 'sheet.main+xml"/>'
                . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="' . $ct . 'worksheet+xml"/>'
                . '<Override PartName="/xl/styles.xml" ContentType="' . $ct . 'styles+xml"/>'
                . '</Types>',
            '_rels/.rels' => $head . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="' . $rel . '/officeDocument" Target="xl/workbook.xml"/>'
                . '</Relationships>',
            'xl/workbook.xml' => $head . '<workbook xmlns="' . self::NS_MAIN . '" xmlns:r="' . $rel . '">'
                . '<sheets><sheet name="Questions" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => $head . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="' . $rel . '/worksheet" Target="worksheets/sheet1.xml"/>'
                . '<Relationship Id="rId2" Type="' . $rel . '/styles" Target="styles.xml"/>'
                . '</Relationships>',
            'xl/styles.xml' => $head . '<styleSheet xmlns="' . self::NS_MAIN . '">'
                . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
                . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
                . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
                . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
                . '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
                . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
                . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
                . '</styleSheet>',
            'xl/worksheets/sheet1.xml' => $head . '<worksheet xmlns="' . self::NS_MAIN . '">'
                . '<cols><col min="1" max="1" width="48" customWidth="1"/><col min="2" max="5" width="18" customWidth="1"/>'
                . '<col min="6" max="7" width="10" customWidth="1"/></cols>'
                . '<sheetData>' . $rowsXml . '</sheetData></worksheet>',
        ];
        $tmp = tempnam(sys_get_temp_dir(), 'pulse-sheet');
        if ($tmp === false) {
            throw new \RuntimeException('no temporary file');
        }
        try {
            $zip = new \ZipArchive();
            if ($zip->open($tmp, \ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('cannot write the template');
            }
            foreach ($parts as $name => $xml) {
                $zip->addFromString($name, $xml);
            }
            if (!$zip->close()) {
                throw new \RuntimeException('cannot write the template');
            }
            return (string)file_get_contents($tmp);
        } finally {
            @unlink($tmp);
        }
    }
}
