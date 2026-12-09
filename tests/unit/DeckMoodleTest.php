<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Service\DeckFile;
use OCA\Pulse\Service\DeckMoodle;
use OCA\Pulse\Service\PollImageService;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Moodle XML through DeckFile::read: the test files of Moodle itself
 * (fixtures/moodle, see its README) become the closest Pulse types, the
 * rest is listed as not supported, and hostile XML stays a plain message.
 */
#[CoversClass(DeckMoodle::class)]
class DeckMoodleTest extends TestCase {

    private function read(string $xml, bool $withImages = true): array {
        $l10n = $this->createMock(IL10N::class);
        // like Nextcloud's L10NString: always through vsprintf, so a bare "%" in a text fails here too
        $l10n->method('t')->willReturnCallback(static fn (string $s, array $p = []): string => vsprintf($s, $p));
        return (new DeckFile($l10n))->read($xml, $withImages, 'moodle.xml');
    }

    private function fixture(string $name): string {
        return (string)file_get_contents(__DIR__ . '/fixtures/moodle/' . $name);
    }

    /** @return list<array<string, mixed>> */
    private function datas(array $deck): array {
        return array_map(static fn (array $q): array => $q['data'], $deck['questions']);
    }

    private static function wrap(string $questions, string $head = '<?xml version="1.0" encoding="UTF-8"?>'): string {
        return $head . "\n<quiz>\n" . $questions . "\n</quiz>\n";
    }

    // ── AK2 Moodle's own files ─────────────────────────────────────────────

    public function testEveryTypeOfMoodlesTestFilesBecomesTheClosestType(): void {
        $match = $this->read($this->fixture('qtype_match.xml'));
        $this->assertSame('moodle', $match['format']);
        $this->assertSame('quiz', $match['mode']);
        $this->assertSame('moodle', $match['title']);
        $this->assertSame('Test questions', $match['questions'][0]['category']);
        $this->assertSame([
            'type' => 'match', 'question' => 'Classify the animals.',
            'pairs' => [['left' => 'frog', 'right' => 'amphibian'], ['left' => 'cat', 'right' => 'mammal'], ['left' => 'newt', 'right' => 'amphibian']],
            'partialCredit' => true, 'explanation' => 'General feedback.',
        ], $match['questions'][0]['data']);

        $num = $this->datas($this->read($this->fixture('qtype_numerical.xml')))[0];
        $this->assertSame(['type' => 'number', 'question' => 'What is the average of 4, 5, 6 and 10?', 'target' => 6.25, 'tolerance' => 0.05, 'explanation' => 'The average is 6.25'], $num);

        $short = $this->datas($this->read($this->fixture('qtype_shortanswer.xml')))[0];
        $this->assertSame('text', $short['type']);
        $this->assertNotSame([], $short['answers']);

        $multi = $this->read($this->fixture('qtype_multichoice.xml'))['questions'][0]['data'];
        $this->assertSame('multi', $multi['type']);
        $this->assertSame([2, 4], $multi['correctIndexes']);
        $this->assertTrue($multi['partialCredit']);

        $tf = $this->datas($this->read($this->fixture('qtype_truefalse.xml')))[0];
        $this->assertSame('truefalse', $tf['type']);
        $this->assertContains($tf['correctIndex'], [0, 1]);

        $order = $this->datas($this->read($this->fixture('qtype_ordering.xml')))[0];
        $this->assertSame('rank', $order['type']);
        $this->assertSame(['Modular', 'Object', 'Oriented', 'Dynamic', 'Learning', 'Environment'], $order['options']);
        $this->assertTrue($order['partialCredit']);

        $desc = $this->datas($this->read($this->fixture('qtype_description.xml')))[0];
        $this->assertSame('slide', $desc['type']);
        $this->assertNotSame('', $desc['question']);

        $essay = $this->read($this->fixture('qtype_essay.xml'))['questions'][0];
        $this->assertSame('', $essay['data']['type']);
        $this->assertSame('Moodle questions of type “essay” are not supported in Pulse.', $essay['error']);
    }

    public function testClozeAndOldImagesAndCategories(): void {
        $cloze = $this->read($this->fixture('format_xml_multianswer.xml'));
        $this->assertSame('Default for Test images in backup', $cloze['questions'][0]['category']);
        $this->assertStringContainsString('“cloze”', (string)$cloze['questions'][0]['error']);

        $old = $this->read($this->fixture('format_xml_sample_questions_with_old_image_tag.xml'));
        $types = array_map(static fn (array $q): string => $q['data']['type'], $old['questions']);
        $mcq = $old['questions'][array_search('choice', $types, true)];
        $this->assertStringStartsWith("\x89PNG", (string)$mcq['image']);
        $this->assertSame('wrong answer', $mcq['data']['options'][0]);

        $nested = $this->read($this->fixture('format_xml_nested_categories_with_questions.xml'));
        $cats = array_values(array_unique(array_column($nested['questions'], 'category')));
        $this->assertContains('Iota', $cats);
        $this->assertContains('Iota / Kappa', $cats);
        $this->assertSame('Testing Iota Question', $nested['questions'][0]['data']['question']);

        $mc = $this->read($this->fixture('format_xml_multichoice.xml'));
        $this->assertSame('choice', $mc['questions'][0]['data']['type']);
        $this->assertSame(['English', 'French', 'German', 'Danish'], $mc['questions'][0]['data']['options']);
        $this->assertSame("Listen to this greeting:\n\nWhat language is being spoken?", $mc['questions'][0]['data']['question']);
        // an <a> to an embedded mp3 is no image
        $this->assertNull($mc['questions'][0]['image']);
    }

    public function testPartialAnswersAndSimplifiedDisplayGetANotice(): void {
        $deck = $this->read(self::wrap(<<<'XML'
<question type="multichoice"><name><text>N</text></name>
  <questiontext format="html"><text><![CDATA[<p>Pick</p><table><tr><td>1</td></tr></table>]]></text></questiontext>
  <single>true</single>
  <answer fraction="100"><text>A</text></answer>
  <answer fraction="33.33333"><text>B</text></answer>
  <answer fraction="0.0000000"><text>C</text></answer>
</question>
<question type="numerical"><name><text>N2</text></name>
  <questiontext format="plain_text"><text>How many?</text></questiontext>
  <answer fraction="100"><text>42</text><tolerance>0</tolerance></answer>
  <answer fraction="50"><text>40</text><tolerance>5</tolerance></answer>
</question>
<question type="multichoice"><name><text>Only partials</text></name>
  <questiontext format="html"><text>Best?</text></questiontext>
  <single>1</single>
  <answer fraction="50"><text>A</text></answer>
  <answer fraction="90"><text>B</text></answer>
</question>
<question type="ordering"><name><text>O</text></name>
  <questiontext format="html"><text>Sort</text></questiontext>
  <gradingtype>ALL_OR_NOTHING</gradingtype>
  <answer fraction="2"><text>second</text></answer>
  <answer fraction="1"><text>first</text></answer>
</question>
XML));
        [$choice, $number, $best, $order] = $deck['questions'];
        $this->assertSame(0, $choice['data']['correctIndex']);
        $this->assertStringContainsString('Display simplified.', $choice['notice']);
        $this->assertStringContainsString('Only the full-mark answer counts in Pulse.', $choice['notice']);
        $this->assertSame("Pick\n1", $choice['data']['question']);
        $this->assertSame(42, $number['data']['target']);
        $this->assertSame('Only the full-mark answer counts in Pulse.', $number['notice']);
        $this->assertSame(1, $best['data']['correctIndex']);
        $this->assertSame(['first', 'second'], $order['data']['options']);
        $this->assertArrayNotHasKey('partialCredit', $order['data']);
    }

    public function testFirstEmbeddedImageIsTheQuestionImage(): void {
        $png = base64_encode("\x89PNG\r\n\x1a\nfirst");
        $deck = $this->read(self::wrap(<<<XML
<question type="truefalse"><name><text>T</text></name>
  <questiontext format="html"><text><![CDATA[<p>Look <img src="@@PLUGINFILE@@/my%20pic.png"> and <img src="@@PLUGINFILE@@/b.png"></p>]]></text>
    <file name="my pic.png" path="/" encoding="base64">$png</file>
    <file name="b.png" path="/" encoding="base64">QUJD</file>
  </questiontext>
  <answer fraction="0"><text>true</text></answer>
  <answer fraction="100"><text>false</text></answer>
</question>
XML));
        $q = $deck['questions'][0];
        $this->assertSame("\x89PNG\r\n\x1a\nfirst", $q['image']);
        $this->assertSame(1, $q['data']['correctIndex']);
        $this->assertSame('Look and', $q['data']['question']);
        $this->assertSame('Display simplified.', $q['notice']);
        // the preview reads no image bytes but knows there is one
        $this->assertSame('', $this->read(self::wrap(str_replace('$png', $png, '<question type="description"><name><text>D</text></name><questiontext format="html"><text><![CDATA[<img src="@@PLUGINFILE@@/a.png">]]></text><file name="a.png" encoding="base64">$png</file></questiontext></question>')), false)['questions'][0]['image']);
    }

    // ── AK3 Hostile files ──────────────────────────────────────────────────

    public function testDoctypeAndEntitiesAreRefused(): void {
        foreach ([
            "<?xml version=\"1.0\"?>\n<!DOCTYPE quiz [<!ENTITY x SYSTEM \"file:///etc/passwd\">]>\n<quiz><question type=\"description\"><name><text>&x;</text></name></question></quiz>",
            "<?xml version=\"1.0\"?><!DOCTYPE quiz [<!ENTITY a \"aaaaaaaaaa\"><!ENTITY b \"&a;&a;&a;&a;&a;&a;&a;&a;&a;&a;\">]><quiz>&b;</quiz>",
            "<?xml version=\"1.0\"?><quiz><!-- --><!DOCTYPE x></quiz>",
        ] as $xml) {
            try {
                $this->read($xml);
                $this->fail('a DTD must be refused');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringStartsWith('Pulse cannot read this file.', $e->getMessage());
            }
        }
    }

    public function testADeclaredEncodingCannotHideMarkupFromTheChecks(): void {
        $utf7 = static fn (string $s): string => (string)mb_convert_encoding($s, 'UTF-7', 'UTF-8');
        // a DTD hidden in UTF-7 inside a comment: never decoded, never expanded
        $hidden = '<?xml version="1.0" encoding="UTF-7"?><!--' . $utf7('--><!DOCTYPE quiz [<!ENTITY e "BOOMBOOM">]><!--')
            . '--><quiz>' . $utf7('<question type="description"><name><text>&e;</text></name></question>') . '</quiz>';
        try {
            $deck = $this->read($hidden);
            $this->assertStringNotContainsString('BOOMBOOM', (string)json_encode($deck));
            $this->assertSame([], $deck['questions']);
        } catch (\InvalidArgumentException $e) {
            $this->assertStringNotContainsString('BOOMBOOM', $e->getMessage());
        }
        // a flood of elements in UTF-7: stays one text node, fast
        $start = microtime(true);
        $flood = '<?xml version="1.0" encoding="UTF-7"?><quiz>' . $utf7(str_repeat('<x/>', 1000000)) . '</quiz>';
        $this->assertLessThan(DeckMoodle::XML_MAX, strlen($flood));
        $this->assertSame([], $this->read($flood)['questions']);
        $this->assertLessThan(1.0, microtime(true) - $start, 'a UTF-7 flood is no tree');
        // a file in Latin-1 as it declares still reads
        $latin = (string)mb_convert_encoding('<?xml version="1.0" encoding="ISO-8859-1"?><quiz><question type="truefalse"><name><text>T</text></name>'
            . '<questiontext format="plain_text"><text>Größe?</text></questiontext><answer fraction="100"><text>true</text></answer></question></quiz>', 'ISO-8859-1', 'UTF-8');
        $this->assertSame('Größe?', $this->read($latin)['questions'][0]['data']['question']);
    }

    public function testBrokenAndOversizedFilesAreAPlainMessage(): void {
        $cases = [
            // built one at a time (closures): the oldest PHP of the checks runs with 128 MB
            'broken' => [static fn (): string => '<?xml version="1.0"?><quiz><question type="truefalse"><name>', 'This Moodle XML file cannot be read.'],
            'too large' => [static fn (): string => '<?xml version="1.0"?><quiz>' . str_repeat(' ', DeckMoodle::XML_MAX) . '</quiz>', 'The file is too large (max. 16 MB).'],
            // libxml's tree is outside PHP's memory limit: refused before parsing
            'element flood' => [static fn (): string => '<?xml version="1.0"?><quiz>' . str_repeat('<x/>', intdiv(DeckMoodle::XML_MAX - 100, 4)) . '</quiz>', 'The file holds too many XML elements.'],
            'attribute flood' => [static fn (): string => '<?xml version="1.0"?><quiz ' . implode(' ', array_map(static fn (int $i): string => 'a' . $i . '=""', range(1, DeckMoodle::MARKUP_MAX + 1))) . '/>', 'The file holds too many XML elements.'],
            'too many' => [static fn (): string => self::wrap(str_repeat('<question type="description"><name><text>x</text></name><questiontext><text>y</text></questiontext></question>', DeckFile::QUESTIONS_MAX + 1)), 'The file holds more than 500 questions.'],
        ];
        foreach ($cases as $label => [$make, $message]) {
            $xml = $make();
            $start = microtime(true);
            try {
                $this->read($xml);
                $this->fail($label . ' must be refused');
            } catch (\InvalidArgumentException $e) {
                $this->assertSame($message, $e->getMessage(), $label);
                $this->assertLessThan(1.0, microtime(true) - $start, $label . ' is refused fast');
            }
        }
        // categories do not count against the cap
        $many = str_repeat('<question type="category"><category><text>$course$/top/c</text></category></question>', 600);
        $this->assertSame([], $this->read(self::wrap($many))['questions']);
        $this->assertSame([], $this->read('<quiz></quiz>')['questions']);
    }

    public function testBrokenQuestionsAndImagesStayInTheList(): void {
        $big = str_repeat('A', intdiv(PollImageService::MAX_BYTES * 4, 3) + 100);
        $deck = $this->read(self::wrap(<<<XML
<question type="truefalse"><name><text>No key</text></name><questiontext><text>T?</text></questiontext></question>
<question type="numerical"><name><text>Any</text></name><questiontext><text>N?</text></questiontext><answer fraction="100"><text>*</text></answer></question>
<question type="description"><name><text>Bad image</text></name><questiontext format="html"><text><![CDATA[<img src="@@PLUGINFILE@@/x.png">]]></text><file name="x.png" encoding="base64">!!!not base64!!!</file></questiontext></question>
<question type="description"><name><text>Huge image</text></name><questiontext format="html"><text><![CDATA[<img src="@@PLUGINFILE@@/x.png">]]></text><file name="x.png" encoding="base64">$big</file></questiontext></question>
<question type="description"><name><text>Missing image</text></name><questiontext format="html"><text><![CDATA[<img src="@@PLUGINFILE@@/gone.png">]]></text></questiontext></question>
<question type="ddwtos"><name><text>&lt;script&gt;alert(1)&lt;/script&gt;</text></name></question>
XML));
        $q = $deck['questions'];
        $this->assertSame('This question cannot be read.', $q[0]['error']);
        $this->assertSame('This question cannot be read.', $q[1]['error']);
        $this->assertFalse($q[2]['image']);
        $this->assertFalse($q[3]['image']);
        $this->assertFalse($q[4]['image']);
        $this->assertSame('Moodle questions of type “ddwtos” are not supported in Pulse.', $q[5]['error']);
        $this->assertSame('<script>alert(1)</script>', $q[5]['data']['question']);
    }

    public function testCategoryPaths(): void {
        $this->assertSame('Unit 1 / Week 2', DeckMoodle::category('$course$/top/Unit 1/Week 2'));
        $this->assertSame('Default for C1', DeckMoodle::category('$course$/Default for C1'));
        $this->assertSame('A/B', DeckMoodle::category('$system$/top/A//B'));
        $this->assertSame('', DeckMoodle::category('$course$/top'));
        $this->assertSame(200, mb_strlen(DeckMoodle::category(str_repeat('ä', 300))));
    }

    public function testExportWritesFractionsMoodleKnows(): void {
        $xml = DeckMoodle::write('Room', [
            ['q' => ['type' => 'multi', 'question' => 'M', 'options' => ['a', 'b', 'c', 'd'], 'correctIndexes' => [0, 1, 2]], 'image' => null],
            ['q' => ['type' => 'rank', 'question' => 'R', 'options' => ['x', 'y'], 'partialCredit' => true], 'image' => null],
            ['q' => ['type' => 'rank', 'question' => 'R2', 'options' => ['x', 'y']], 'image' => null],
            ['q' => ['type' => 'number', 'question' => 'N', 'target' => 3.14, 'tolerance' => 0.01], 'image' => null],
        ]);
        $doc = simplexml_load_string($xml);
        $this->assertNotFalse($doc);
        $fr = array_map(static fn ($a): string => (string)$a['fraction'], iterator_to_array($doc->question[1]->answer, false));
        $this->assertSame(['33.33333', '33.33333', '33.33333', '-33.33333'], $fr);
        $this->assertSame('ABSOLUTE_POSITION', (string)$doc->question[2]->gradingtype);
        $this->assertSame('ALL_OR_NOTHING', (string)$doc->question[3]->gradingtype);
        $this->assertSame('3.14', (string)$doc->question[4]->answer->text);
        $this->assertSame('0.01', (string)$doc->question[4]->answer->tolerance);
    }
}
