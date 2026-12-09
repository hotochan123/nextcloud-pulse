<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Service\DeckFile;
use OCA\Pulse\Service\DeckSheet;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Spreadsheets (CSV and XLSX; Pulse's template and Kahoot's) read through
 * DeckFile::read: columns by their header, the solution by letter or number,
 * and hostile files as plain messages.
 */
#[CoversClass(DeckSheet::class)]
#[CoversClass(DeckFile::class)]
class DeckSheetTest extends TestCase {
    private const MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private function file(): DeckFile {
        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnCallback(fn (string $s, array $p = []): string => $p === [] ? $s : vsprintf($s, $p));
        return new DeckFile($l10n);
    }

    /** @return list<array<string, mixed>> the bodies of the questions */
    private function bodies(array $deck): array {
        return array_map(static fn (array $q): array => $q['data'], $deck['questions']);
    }

    /** A ZIP of raw entries (name => bytes). */
    private static function zip(array $entries): string {
        $tmp = tempnam(sys_get_temp_dir(), 't');
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        foreach ($entries as $name => $bytes) {
            $zip->addFromString((string)$name, $bytes);
        }
        $zip->close();
        $out = (string)file_get_contents($tmp);
        unlink($tmp);
        return $out;
    }

    /**
     * An XLSX like Kahoot's quiz template: instructions above, the row
     * number in column A, headers with hints, shared strings with rich text,
     * numbers as plain values.
     */
    private static function kahoot(): string {
        $strings = ['Quiz template', 'Add questions, at least two answer alternatives, time limit and choose correct answers.',
            'Question - max 120 characters', 'Answer 1 - max 75 characters', 'Answer 2 - max 75 characters',
            'Answer 3 - max 75 characters', 'Answer 4 - max 75 characters',
            'Time limit (sec) – 5, 10, 20, 30, 60, 90, 120, or 240 secs', 'Correct answer(s) - choose at least one',
            'Capital of Austria?', 'Vienna', 'Graz', 'Linz', 'Salzburg', 'Even numbers?', '2', '3', '4', '1,3'];
        $si = '';
        foreach ($strings as $i => $s) {
            // one rich-text item: "Capital of " + "Austria?"
            $si .= $s === 'Capital of Austria?'
                ? '<si><r><t xml:space="preserve">Capital of </t></r><r><rPr><b/></rPr><t>Austria?</t></r></si>'
                : '<si><t>' . htmlspecialchars($s, ENT_XML1) . '</t></si>';
        }
        $s = static fn (string $ref, int $i): string => '<c r="' . $ref . '" t="s"><v>' . $i . '</v></c>';
        $n = static fn (string $ref, int $v): string => '<c r="' . $ref . '"><v>' . $v . '</v></c>';
        $sheet = '<worksheet xmlns="' . self::MAIN . '"><sheetData>'
            . '<row r="1">' . $s('B1', 0) . '</row>'
            . '<row r="3">' . $s('B3', 1) . '</row>'
            . '<row r="8">' . $s('B8', 2) . $s('C8', 3) . $s('D8', 4) . $s('E8', 5) . $s('F8', 6) . $s('G8', 7) . $s('H8', 8) . '</row>'
            . '<row r="9">' . $n('A9', 1) . $s('B9', 9) . $s('C9', 10) . $s('D9', 11) . $s('E9', 12) . $s('F9', 13) . $n('G9', 20) . $n('H9', 1) . '</row>'
            . '<row r="10">' . $n('A10', 2) . $s('B10', 14) . $s('C10', 15) . $s('D10', 16) . $s('E10', 17) . $n('G10', 240) . $s('H10', 18) . '</row>'
            . '<row r="11">' . $n('A11', 3) . '</row>'
            . '</sheetData></worksheet>';
        return self::zip([
            'xl/workbook.xml' => '<workbook xmlns="' . self::MAIN . '" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Sheet1" sheetId="1" r:id="rId3"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId3" Type="x" Target="worksheets/quiz.xml"/></Relationships>',
            'xl/sharedStrings.xml' => '<sst xmlns="' . self::MAIN . '">' . $si . '</sst>',
            'xl/worksheets/quiz.xml' => $sheet,
            'xl/worksheets/sheet1.xml' => '<worksheet xmlns="' . self::MAIN . '"><sheetData/></worksheet>',
        ]);
    }

    public function testTemplateCsvReadsBackAsItsTwoQuestions(): void {
        $deck = $this->file()->read(DeckSheet::templateCsv(), true, 'pulse-questions.csv');
        $this->assertSame('sheet', $deck['format']);
        $this->assertSame('quiz', $deck['mode']);
        $this->assertSame('pulse-questions', $deck['title']);
        $this->assertSame([
            ['question' => 'Which planet is closest to the sun?', 'options' => ['Mercury', 'Venus', 'Earth', 'Mars'], 'type' => 'choice', 'correctIndex' => 0, 'timeLimit' => 20],
            ['question' => 'Which of these are prime numbers?', 'options' => ['2', '4', '7', '9'], 'type' => 'multi', 'correctIndexes' => [0, 2], 'timeLimit' => 30],
        ], $this->bodies($deck));
    }

    public function testTemplateXlsxIsValidAndReadsBackAsItsTwoQuestions(): void {
        $bytes = DeckSheet::templateXlsx();
        $tmp = tempnam(sys_get_temp_dir(), 't');
        file_put_contents($tmp, $bytes);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($tmp));
        foreach (['[Content_Types].xml', '_rels/.rels', 'xl/workbook.xml', 'xl/_rels/workbook.xml.rels', 'xl/styles.xml', 'xl/worksheets/sheet1.xml'] as $part) {
            $xml = $zip->getFromName($part);
            $this->assertIsString($xml, $part);
            $this->assertNotFalse(simplexml_load_string($xml), $part);
        }
        $zip->close();
        unlink($tmp);
        $deck = $this->file()->read($bytes, true, 'pulse-questions.xlsx');
        $this->assertSame('quiz', $deck['mode']);
        $this->assertSame($this->bodies($this->file()->read(DeckSheet::templateCsv())), $this->bodies($deck));
    }

    public function testKahootTemplateIsReadByItsHeaders(): void {
        $deck = $this->file()->read(self::kahoot(), true, 'Kahoot quiz.xlsx');
        $this->assertSame('Kahoot quiz', $deck['title']);
        $this->assertSame('quiz', $deck['mode']);
        $this->assertSame([
            ['question' => 'Capital of Austria?', 'options' => ['Vienna', 'Graz', 'Linz', 'Salzburg'], 'type' => 'choice', 'correctIndex' => 0, 'timeLimit' => 20],
            ['question' => 'Even numbers?', 'options' => ['2', '3', '4'], 'type' => 'multi', 'correctIndexes' => [0, 2], 'timeLimit' => 240],
        ], $this->bodies($deck));
    }

    public function testDelimitersEncodingsAndCells(): void {
        $f = $this->file();
        foreach ([',', ';', "\t"] as $d) {
            $csv = implode($d, ['Question', 'Option A', 'Option B', 'Correct']) . "\n" . implode($d, ['Q', 'x', 'y', 'B']) . "\n";
            $this->assertSame(['question' => 'Q', 'options' => ['x', 'y'], 'type' => 'choice', 'correctIndex' => 1], $this->bodies($f->read($csv))[0], json_encode($d));
        }
        // Windows-1252 umlaut, multi-line cell, blank lines
        $cp = "Question;Option A;Option B\n\n\"Gr\xF6\xDFe\nzweite Zeile\";gro\xDF;klein\n\n";
        $q = $this->bodies($f->read($cp))[0];
        $this->assertSame("Größe\nzweite Zeile", $q['question']);
        $this->assertSame(['groß', 'klein'], $q['options']);
        // UTF-16 LE with BOM (Excel's "Unicode text")
        $u16 = "\xFF\xFE" . mb_convert_encoding("Question\tAnswer 1\tAnswer 2\nÄpfel?\tja\tnein\n", 'UTF-16LE', 'UTF-8');
        $this->assertSame('Äpfel?', $this->bodies($f->read($u16))[0]['question']);
    }

    public function testCorrectByLetterAfterAGapAndTimeRules(): void {
        $f = $this->file();
        $deck = $f->read("Question;Option A;Option B;Option C;Correct;Time\nGap;x;;z;C;abc\nNo B;x;;z;B;15\nNone;x;y;;;\n");
        $this->assertSame('quiz', $deck['mode']);
        [$gap, $noB, $none] = $deck['questions'];
        $this->assertSame(['x', 'z'], $gap['data']['options']);
        $this->assertSame(1, $gap['data']['correctIndex']);
        $this->assertArrayNotHasKey('timeLimit', $gap['data']);
        $this->assertNull($gap['error']);
        $this->assertSame('The correct answer “b” names no option.', $noB['error']);
        $this->assertSame(['question' => 'None', 'options' => ['x', 'y'], 'type' => 'choice'], $none['data']);
        $this->assertSame('poll', $f->read("Question,Option A,Option B\nQ,x,y\n")['mode']);
    }

    public function testAVeryLongLineStaysSmall(): void {
        // one line of 2 million delimiters: split into lines of 64K characters, 40 cells kept each (the suite runs with 128 MB on the oldest PHP)
        $deck = $this->file()->read("Question;Option A\n" . str_repeat(';', 2000000) . "\n");
        $this->assertSame([], $deck['questions']);
    }

    public function testTooManyRowsIsAMessage(): void {
        $csv = "Question;Option A;Option B\n" . str_repeat("Q;x;y\n", DeckFile::QUESTIONS_MAX + 100);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('more than 500 questions');
        $this->file()->read($csv);
    }

    public static function hostile(): array {
        $wb = ['xl/workbook.xml' => '<workbook xmlns="' . self::MAIN . '"/>'];
        $doctype = '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY a "aaaaaaaaaa"><!ENTITY b "&a;&a;&a;&a;&a;&a;">]><sst xmlns="' . self::MAIN . '"><si><t>&b;</t></si></sst>';
        return [
            'entities' => [self::zip($wb + ['xl/sharedStrings.xml' => $doctype, 'xl/worksheets/sheet1.xml' => '<worksheet xmlns="' . self::MAIN . '"/>']), 'Pulse cannot read this file.'],
            'xxe' => [self::zip($wb + ['xl/worksheets/sheet1.xml' => '<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><worksheet xmlns="' . self::MAIN . '"><sheetData><row><c t="inlineStr"><is><t>&e;</t></is></c></row></sheetData></worksheet>']), 'Pulse cannot read this file.'],
            'sheet bomb' => [self::zip($wb + ['xl/worksheets/sheet1.xml' => '<worksheet>' . str_repeat(' ', DeckSheet::XML_MAX + 10) . '</worksheet>']), 'The file is too large'],
            'broken xml' => [self::zip($wb + ['xl/worksheets/sheet1.xml' => '<worksheet><row>']), 'Pulse cannot read this file.'],
            'no sheet' => [self::zip($wb), 'Pulse cannot read this file.'],
            'no header' => [self::zip($wb + ['xl/worksheets/sheet1.xml' => '<worksheet xmlns="' . self::MAIN . '"><sheetData><row><c t="inlineStr"><is><t>hello</t></is></c></row></sheetData></worksheet>']), 'Pulse cannot read this file.'],
            'zip of something else' => [self::zip(['readme.txt' => 'hi']), 'Pulse cannot read this file.'],
            'binary' => [str_repeat("\x00\x01\x02\xFF\x80", 1000), 'Pulse cannot read this file.'],
            'text 3 MiB' => [str_repeat("Question;Option A\n", 200000), 'The file is too large'],
            'blank rows' => ["Question;Option A\n" . str_repeat(";;\n", 600000), 'The spreadsheet has more than 5000 rows.'],
            // round 4: one empty cell far right per row used to pad every row to 200 columns
            // (4 markup characters per row: stays under DeckSheet::MARKUP_MAX)
            'xlsx wide blank rows' => [self::sheet(str_repeat('<row><c r="GR1"/></row>', 70000)),'The spreadsheet has more than 5000 rows.'],
            'xlsx empty rows' => [self::sheet(str_repeat('<row/>', DeckSheet::ROWS_MAX + 1)), 'The spreadsheet has more than 5000 rows.'],
        ];
    }

    /** An XLSX whose sheet has a header row (Question, Option A, Option B) and then $rows. */
    private static function sheet(string $rows): string {
        $is = static fn (string $ref, string $t): string => '<c r="' . $ref . '" t="inlineStr"><is><t>' . $t . '</t></is></c>';
        return self::zip([
            'xl/workbook.xml' => '<workbook xmlns="' . self::MAIN . '"/>',
            'xl/worksheets/sheet1.xml' => '<worksheet xmlns="' . self::MAIN . '"><sheetData>'
                . '<row>' . $is('A1', 'Question') . $is('B1', 'Option A') . $is('C1', 'Option B') . '</row>'
                . $rows . '</sheetData></worksheet>',
        ]);
    }

    public function testXlsxCellsFarRightAreDropped(): void {
        $is = static fn (string $ref, string $t): string => '<c r="' . $ref . '" t="inlineStr"><is><t>' . $t . '</t></is></c>';
        $deck = $this->file()->read(self::sheet(
            '<row>' . $is('A2', 'Q1') . $is('B2', 'x') . $is('C2', 'y') . $is('GR2', 'note') . '</row>'
            . str_repeat('<row><c r="GR1"/><c r="ZZ1"><v>1</v></c></row>', 1000)
        ));
        $bodies = $this->bodies($deck);
        $this->assertCount(1, $bodies);
        $this->assertSame('Q1', $bodies[0]['question']);
    }

    public function testAFloodOfEmptyCellsIsRefusedBeforeParsing(): void {
        // A few KB zipped, ~290 MB of libxml tree outside PHP's memory limit once parsed.
        $flood = self::sheet('<row>' . str_repeat('<c/>', DeckSheet::MARKUP_MAX) . '</row>');
        $this->assertLessThan(64 * 1024, strlen($flood));
        $start = microtime(true);
        try {
            $this->file()->read($flood);
            $this->fail('no exception');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('The file holds too many XML elements.', $e->getMessage());
        }
        $this->assertLessThan(1.0, microtime(true) - $start, 'counted, never parsed');
    }

    public function testOneHugeSharedStringInManyCellsIsCut(): void {
        // round 5: trim() copied the 7 MiB string once per cell and filled the memory
        $rows = '';
        for ($i = 2; $i <= 400; $i++) {
            $rows .= '<row><c r="A' . $i . '" t="s"><v>0</v></c><c r="B' . $i . '" t="s"><v>0</v></c></row>';
        }
        $is = static fn (string $ref, string $t): string => '<c r="' . $ref . '" t="inlineStr"><is><t>' . $t . '</t></is></c>';
        $deck = $this->file()->read(self::zip([
            'xl/workbook.xml' => '<workbook xmlns="' . self::MAIN . '"/>',
            'xl/sharedStrings.xml' => '<sst xmlns="' . self::MAIN . '"><si><t xml:space="preserve"> ' . str_repeat('a', 7 * 1024 * 1024) . '</t></si></sst>',
            'xl/worksheets/sheet1.xml' => '<worksheet xmlns="' . self::MAIN . '"><sheetData>'
                . '<row>' . $is('A1', 'Question') . $is('B1', 'Option A') . '</row>' . $rows . '</sheetData></worksheet>',
        ]));
        $bodies = $this->bodies($deck);
        $this->assertCount(399, $bodies);
        $this->assertSame(DeckSheet::CELL_MAX - 1, strlen($bodies[0]['question']));
        $this->assertSame(DeckSheet::CELL_MAX - 1, strlen($bodies[398]['options'][0]));
    }

    public function testADeclaredEncodingCannotHideMarkupFromTheChecks(): void {
        $utf7 = static fn (string $s): string => (string)mb_convert_encoding($s, 'UTF-7', 'UTF-8');
        $wb = ['xl/workbook.xml' => '<workbook xmlns="' . self::MAIN . '"/>'];
        $is = static fn (string $ref, string $t): string => '<c r="' . $ref . '" t="inlineStr"><is><t>' . $t . '</t></is></c>';
        $header = '<row>' . $is('A1', 'Question') . $is('B1', 'Option A') . $is('C1', 'Option B') . '</row>';
        // a DTD hidden in UTF-7 inside a comment: never decoded, never expanded
        $decl = '<?xml version="1.0" encoding="UTF-7"?><!--' . $utf7('--><!DOCTYPE x [<!ENTITY e "BOOMBOOM">]><!--') . '-->';
        $cases = [
            'shared strings' => $wb + [
                'xl/sharedStrings.xml' => $decl . '<sst xmlns="' . self::MAIN . '">' . $utf7('<si><t>&e;</t></si>') . '</sst>',
                'xl/worksheets/sheet1.xml' => '<worksheet xmlns="' . self::MAIN . '"><sheetData>' . $header
                    . '<row><c r="A2" t="s"><v>0</v></c>' . $is('B2', 'x') . $is('C2', 'y') . '</row></sheetData></worksheet>',
            ],
            'sheet' => $wb + [
                'xl/worksheets/sheet1.xml' => $decl . '<worksheet xmlns="' . self::MAIN . '"><sheetData>'
                    . $utf7($header . '<row>' . $is('A2', '&e;') . $is('B2', 'x') . $is('C2', 'y') . '</row>') . '</sheetData></worksheet>',
            ],
        ];
        // UTF-16 and UCS-4 without a BOM: libxml would guess them from the first bytes
        $dtd = '<!DOCTYPE x [<!ENTITY e "BOOMBOOM">]><worksheet xmlns="' . self::MAIN . '"><sheetData>'
            . $header . '<row>' . $is('A2', '&e;') . $is('B2', 'x') . $is('C2', 'y') . '</row></sheetData></worksheet>';
        foreach (['UTF-16LE' => 'UTF-16', 'UTF-16BE' => 'UTF-16', 'UCS-4BE' => 'UCS-4', 'UCS-4LE' => 'UCS-4'] as $enc => $label) {
            foreach (['decl' => '<?xml version="1.0" encoding="' . $label . '"?>', 'bare' => ''] as $kind => $head) {
                $cases[$enc . ' ' . $kind] = $wb + ['xl/worksheets/sheet1.xml' => (string)mb_convert_encoding($head . $dtd, $enc, 'UTF-8')];
            }
        }
        foreach ($cases as $name => $entries) {
            try {
                $deck = $this->file()->read(self::zip($entries));
                $this->assertStringNotContainsString('BOOMBOOM', (string)json_encode($deck), $name);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringNotContainsString('BOOMBOOM', $e->getMessage(), $name);
            }
        }
        // a flood of rows in UTF-7: stays one text node, fast, no row count
        $start = microtime(true);
        $flood = '<?xml version="1.0" encoding="UTF-7"?><worksheet xmlns="' . self::MAIN . '"><sheetData>'
            . $utf7(str_repeat('<row/>', DeckSheet::ROWS_MAX * 20)) . '</sheetData></worksheet>';
        $this->assertLessThan(DeckSheet::XML_MAX, strlen($flood));
        try {
            $this->file()->read(self::zip($wb + ['xl/worksheets/sheet1.xml' => $flood]));
            $this->fail('no exception');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Pulse cannot read this file.', $e->getMessage());
        }
        $this->assertLessThan(1.0, microtime(true) - $start, 'a UTF-7 flood is no tree');
        // a sheet in Latin-1 as it declares, and one in UTF-8 with a BOM, still read
        $rows = '<worksheet xmlns="' . self::MAIN . '"><sheetData>' . $header
            . '<row>' . $is('A2', 'Größe?') . $is('B2', 'klein') . $is('C2', 'groß') . '</row></sheetData></worksheet>';
        $latin = (string)mb_convert_encoding('<?xml version="1.0" encoding="ISO-8859-1"?>' . $rows, 'ISO-8859-1', 'UTF-8');
        $bom = "\xEF\xBB\xBF" . '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n" . $rows;
        foreach (['latin-1' => $latin, 'bom' => $bom] as $name => $sheet) {
            $bodies = $this->bodies($this->file()->read(self::zip($wb + ['xl/worksheets/sheet1.xml' => $sheet])));
            $this->assertSame('Größe?', $bodies[0]['question'], $name);
            $this->assertSame(['klein', 'groß'], $bodies[0]['options'], $name);
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('hostile')]
    public function testHostileFilesAreMessages(string $bytes, string $message): void {
        try {
            $this->file()->read($bytes);
            $this->fail('no exception');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }
}
