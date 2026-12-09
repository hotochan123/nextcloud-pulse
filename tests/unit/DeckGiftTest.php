<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Service\DeckFile;
use OCA\Pulse\Service\DeckGift;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * GIFT (Moodle's text format) through DeckFile::read: each GIFT question
 * kind becomes the closest Pulse type, essays are listed as not supported,
 * and hostile text stays a fast plain result.
 */
#[CoversClass(DeckGift::class)]
class DeckGiftTest extends TestCase {

    private function read(string $gift): array {
        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnArgument(0);
        return (new DeckFile($l10n))->read($gift, true, 'unit 3.gift');
    }

    public function testEveryKindBecomesTheClosestType(): void {
        $gift = <<<'GIFT'
// a comment
$CATEGORY: $course$/Unit 3

::TF:: The sun is a star. {T}

Grant is buried in Grant's tomb. {FALSE#No one is.}

::Capital:: What is the capital of France? {=Paris#Right ~London#No ~Rome}

Which are primes? {~%50%2 ~%50%3 ~%-100%4}

Two plus two is? {=four =4}

Match the capitals. {=France -> Paris =Italy -> Rome =Spain -> Madrid}

How many sides has a hexagon? {#6}

Pi to two places? {#3.14:0.01}

Pick a year between 1990 and 2000. {#1990..2000}

Moodle costs {~lots of money =nothing ~a small amount} to download.

::Intro:: Welcome to the quiz.

Write about your holidays. {}

[html]<p>What is <b>bold</b>&amp;strong?</p> {=Bold ~Thin ####Bold is <i>thick</i>.}

Escapes: 1\:2 \{x\} a\=b? {=a\~b ~c\#d}
GIFT;
        $deck = $this->read($gift);
        $this->assertSame('gift', $deck['format']);
        $this->assertSame('quiz', $deck['mode']);
        $this->assertSame('unit 3', $deck['title']);
        $q = array_map(static fn (array $x): array => $x['data'], $deck['questions']);
        $this->assertCount(14, $q);
        $this->assertSame(['question' => 'The sun is a star.', 'type' => 'truefalse', 'correctIndex' => 0], $q[0]);
        $this->assertSame(['question' => "Grant is buried in Grant's tomb.", 'type' => 'truefalse', 'correctIndex' => 1], $q[1]);
        $this->assertSame(['question' => 'What is the capital of France?', 'type' => 'choice', 'options' => ['Paris', 'London', 'Rome'], 'correctIndex' => 0], $q[2]);
        $this->assertSame(['question' => 'Which are primes?', 'type' => 'multi', 'options' => ['2', '3', '4'], 'correctIndexes' => [0, 1]], $q[3]);
        $this->assertSame(['question' => 'Two plus two is?', 'type' => 'text', 'answers' => ['four', '4']], $q[4]);
        $this->assertSame(['question' => 'Match the capitals.', 'type' => 'match', 'pairs' => [
            ['left' => 'France', 'right' => 'Paris'], ['left' => 'Italy', 'right' => 'Rome'], ['left' => 'Spain', 'right' => 'Madrid'],
        ]], $q[5]);
        $this->assertSame(['question' => 'How many sides has a hexagon?', 'type' => 'number', 'target' => 6, 'tolerance' => 0], $q[6]);
        $this->assertSame(['question' => 'Pi to two places?', 'type' => 'number', 'target' => 3.14, 'tolerance' => 0.01], $q[7]);
        $this->assertSame(['question' => 'Pick a year between 1990 and 2000.', 'type' => 'number', 'target' => 1995, 'tolerance' => 5], $q[8]);
        $this->assertSame(['question' => 'Moodle costs _____ to download.', 'type' => 'choice', 'options' => ['lots of money', 'nothing', 'a small amount'], 'correctIndex' => 1], $q[9]);
        $this->assertSame(['type' => 'slide', 'question' => 'Intro', 'text' => 'Welcome to the quiz.'], $q[10]);
        $this->assertSame('', $q[11]['type']);
        $this->assertSame('Essay questions are not supported in Pulse.', $deck['questions'][11]['error']);
        $this->assertSame(['question' => 'What is bold&strong?', 'type' => 'choice', 'options' => ['Bold', 'Thin'], 'correctIndex' => 0, 'explanation' => 'Bold is thick.'], $q[12]);
        $this->assertSame(['question' => 'Escapes: 1:2 {x} a=b?', 'type' => 'choice', 'options' => ['a~b', 'c#d'], 'correctIndex' => 0], $q[13]);
        foreach ($deck['questions'] as $i => $x) {
            if ($i !== 11) {
                $this->assertNull($x['error'], (string)$i);
            }
        }
    }

    public function testAFileStartingWithAFormatOrABlockIsStillGift(): void {
        $md = $this->read("[markdown]Is **this** true? {T}\n\n[html]<p>Pick</p> {=a ~b}\n");
        $this->assertSame('gift', $md['format']);
        $this->assertSame(['question' => 'Is **this** true?', 'type' => 'truefalse', 'correctIndex' => 0], $md['questions'][0]['data']);
        $this->assertSame('choice', $md['questions'][1]['data']['type']);
        $block = $this->read("  {=a ~b}\n\nNext? {F}\n");
        $this->assertSame('gift', $block['format']);
        $this->assertSame(['question' => '', 'type' => 'choice', 'options' => ['a', 'b'], 'correctIndex' => 0], $block['questions'][0]['data']);
    }

    public function testUnreadableBlocksAreListedNotFatal(): void {
        $deck = $this->read("Broken {=a -> b ~c}\n\nOpen brace {=a ~b\n\nGood? {T}\n");
        $this->assertSame('This question cannot be read.', $deck['questions'][0]['error']);
        $this->assertSame('This question cannot be read.', $deck['questions'][1]['error']);
        $this->assertNull($deck['questions'][2]['error']);
    }

    public function testHostileTextIsFast(): void {
        foreach ([str_repeat('{', 10000) . '}', str_repeat('\\', 2000000) . '{}', str_repeat("{=a ~b}\n\n", 400), str_repeat('{~', 500000) . '}'] as $text) {
            $t = microtime(true);
            try {
                $this->read($text);
            } catch (\InvalidArgumentException) {
                // a cap is fine as well
            }
            $this->assertLessThan(1.0, microtime(true) - $t);
        }
        // a block with half a million answers is unreadable, not a memory hog (the suite runs with 128 MB)
        $this->assertSame('This question cannot be read.', $this->read(str_repeat('{~', 500000) . '}')['questions'][0]['error']);
        $this->expectException(\InvalidArgumentException::class);
        $this->read(str_repeat("Q? {T}\n\n", DeckFile::QUESTIONS_MAX + 1));
    }
}
