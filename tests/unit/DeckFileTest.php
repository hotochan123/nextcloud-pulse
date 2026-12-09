<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Service\DeckFile;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A deck file is untrusted input: every broken, hostile or oversized file is
 * a plain message (InvalidArgumentException), never a PHP error, and nothing
 * outside the ZIP is ever read.
 */
#[CoversClass(DeckFile::class)]
class DeckFileTest extends TestCase {

    private function file(): DeckFile {
        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnArgument(0);
        return new DeckFile($l10n);
    }

    private static function json(array $override = []): string {
        return (string)json_encode($override + DeckFile::deck('T', 'quiz', [], [['type' => 'slide', 'question' => 'S']]));
    }

    /** A ZIP of raw entries (name => bytes). */
    private static function zip(array $entries, int $method = \ZipArchive::CM_DEFLATE): string {
        $tmp = tempnam(sys_get_temp_dir(), 't');
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        foreach ($entries as $name => $bytes) {
            $zip->addFromString((string)$name, $bytes);
            $zip->setCompressionName((string)$name, $method);
        }
        $zip->close();
        $out = (string)file_get_contents($tmp);
        unlink($tmp);
        return $out;
    }

    public static function refused(): array {
        return [
            'nothing' => ['', 'Pulse cannot read this file.'],
            'text' => ['hello', 'Pulse cannot read this file.'],
            'json list' => ['[1,2]', 'This is not a Pulse deck file.'],
            'other format' => [self::json(['format' => 'kahoot']), 'This is not a Pulse deck file.'],
            'version as text' => [self::json(['version' => '1']), 'This is not a Pulse deck file.'],
            'version 0' => [self::json(['version' => 0]), 'This is not a Pulse deck file.'],
            'newer version' => [self::json(['version' => 2]), 'This deck was made by a newer version of Pulse. Update Pulse to import it.'],
            'unknown mode' => [self::json(['mode' => 'race']), 'This is not a Pulse deck file.'],
            'questions as object' => [self::json(['questions' => ['a' => 1]]), 'This is not a Pulse deck file.'],
            'deep nesting' => [str_repeat('[', 100) . str_repeat(']', 100), 'This is not a Pulse deck file.'],
            'zip without deck.json' => [self::zip(['other.json' => self::json()]), 'Pulse cannot read this file.'],
            'broken zip' => ["PK\x03\x04garbage", 'This is not a Pulse deck file.'],
        ];
    }

    #[DataProvider('refused')]
    public function testRefusedWithAMessage(string $bytes, string $message): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        $this->file()->read($bytes);
    }

    public function testTooManyQuestions(): void {
        $this->expectExceptionMessage('The file holds more than %d questions.');
        $this->file()->read(self::json(['questions' => array_fill(0, DeckFile::QUESTIONS_MAX + 1, ['type' => 'slide', 'question' => 'S'])]));
    }

    public function testTooManyEntries(): void {
        $entries = ['deck.json' => self::json()];
        for ($i = 0; $i < DeckFile::ENTRIES_MAX; $i++) {
            $entries['x' . $i] = 'x';
        }
        $this->expectExceptionMessage('The file has too many entries.');
        $this->file()->read(self::zip($entries));
    }

    public function testZipBombDeckJsonStopsAtItsCap(): void {
        // 3 MB of blanks compress to a few KB; the cap is on what is unpacked.
        $bomb = self::zip(['deck.json' => self::json() . str_repeat(' ', 3 * 1024 * 1024)]);
        $this->assertLessThan(100_000, strlen($bomb));
        $this->expectExceptionMessage('The file is too large (max. %d MB).');
        $this->file()->read($bomb);
    }

    public function testBareJsonOverItsCapIsRefused(): void {
        $this->expectExceptionMessage('The file is too large (max. %d MB).');
        $this->file()->read(self::json() . str_repeat(' ', DeckFile::JSON_MAX));
    }

    public function testImageReferencesNeverLeaveTheZip(): void {
        $deck = DeckFile::deck('T', 'poll', [], [
            ['type' => 'slide', 'question' => 'ok', 'image' => 'images/1.png'],
            ['type' => 'slide', 'question' => 'traversal', 'image' => 'images/../deck.json'],
            ['type' => 'slide', 'question' => 'absolute', 'image' => '/etc/passwd'],
            ['type' => 'slide', 'question' => 'sub folder', 'image' => 'images/a/b.png'],
            ['type' => 'slide', 'question' => 'missing', 'image' => 'images/9.png'],
            ['type' => 'slide', 'question' => 'as list', 'image' => ['images/1.png']],
            ['type' => 'slide', 'question' => 'none'],
        ]);
        $bytes = self::zip(['deck.json' => json_encode($deck), 'images/1.png' => 'IMG', 'images/a/b.png' => 'NESTED']);
        $read = $this->file()->read($bytes);

        $this->assertSame(['IMG', false, false, false, false, false, null], array_column($read['questions'], 'image'));
    }

    public function testBareJsonHasNoImages(): void {
        $read = $this->file()->read((string)json_encode(DeckFile::deck('T', 'poll', [], [['type' => 'slide', 'question' => 'x', 'image' => 'images/1.png']])));
        $this->assertFalse($read['questions'][0]['image']);
    }

    public function testOversizedImageIsLeftOff(): void {
        $deck = DeckFile::deck('T', 'poll', [], [['type' => 'slide', 'question' => 'x', 'image' => 'images/1.png']]);
        $bytes = self::zip(['deck.json' => json_encode($deck), 'images/1.png' => str_repeat("\0", 5 * 1024 * 1024 + 1)]);
        $this->assertFalse($this->file()->read($bytes)['questions'][0]['image']);
    }

    public function testHostileFieldsReachTheServiceOnlyAsComposerFields(): void {
        $read = $this->file()->read(self::json(['questions' => [
            ['type' => ['choice'], 'question' => ['x' => 1], 'options' => 'abc', 'roomId' => 9, 'id' => 4, 'status' => 'ended'],
            ['a', 'b'],
            42,
        ], 'settings' => ['pace' => ['self'], 'timed' => 'yes', 'feedback' => 'end', 'revealAtEnd' => 1, 'generatedNames' => true]]));

        $this->assertSame(['type', 'question', 'options'], array_keys($read['questions'][0]['data']));
        $this->assertNull($read['questions'][0]['error']);
        $this->assertSame('This question cannot be read.', $read['questions'][1]['error']);
        $this->assertSame('This question cannot be read.', $read['questions'][2]['error']);
        $this->assertSame(['pace' => 'live', 'timed' => true, 'feedback' => 'end', 'revealAtEnd' => false, 'generatedNames' => true], $read['settings']);
    }

    public function testPackThenReadGivesTheDeckBack(): void {
        $deck = DeckFile::deck('Größe 🎉', 'quiz', ['pace' => 'self', 'timed' => false, 'feedback' => 'end', 'revealAtEnd' => true, 'generatedNames' => false], [
            ['type' => 'choice', 'question' => 'Q', 'options' => ['a', 'b'], 'correctIndex' => 1, 'image' => 'images/1.jpg'],
        ]);
        $read = $this->file()->read(DeckFile::pack($deck, ['images/1.jpg' => 'JPEG']));

        $this->assertSame('Größe 🎉', $read['title']);
        $this->assertSame('quiz', $read['mode']);
        $this->assertSame($deck['settings'], $read['settings']);
        $this->assertSame(['type' => 'choice', 'question' => 'Q', 'options' => ['a', 'b'], 'correctIndex' => 1], $read['questions'][0]['data']);
        $this->assertSame('JPEG', $read['questions'][0]['image']);
    }
}
