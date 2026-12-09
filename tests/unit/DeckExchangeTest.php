<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Db\Poll;
use OCA\Pulse\Db\PollMapper;
use OCA\Pulse\Db\Room;
use OCA\Pulse\Db\RoomMapper;
use OCA\Pulse\Db\VoteMapper;
use OCA\Pulse\Service\CodeGenerator;
use OCA\Pulse\Service\DeckExchangeService;
use OCA\Pulse\Service\DeckFile;
use OCA\Pulse\Service\DeckService;
use OCA\Pulse\Service\Limits;
use OCA\Pulse\Service\PollImageService;
use OCA\Pulse\Service\RoomService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Deck files end to end, without a database: a real DeckService on an
 * in-memory question table, export, then import as a new room or into a
 * deck. The imported deck must equal the original (texts, options,
 * solutions by position, settings, images), with fresh option ids, and the
 * file must carry nothing of the room's runs.
 */
#[CoversClass(DeckExchangeService::class)]
#[CoversClass(DeckFile::class)]
class DeckExchangeTest extends TestCase {

    /** @var array<int, Poll> the question table */
    private array $polls = [];
    private int $nextId = 1;
    /** @var array<int, Room> */
    private array $rooms = [];
    /** @var array<int, string> image bytes per question id */
    private array $images = [];
    /** @var array<string, string> user config key => value */
    private array $prefs = [];
    private int $ids = 0;
    private array $deleted = [];
    private DeckService $deck;
    private Limits $limits;
    private array $appConfig = [];

    protected function setUp(): void {
        $this->deck = $this->deckService();
    }

    // ── AK1 Round trip ─────────────────────────────────────────────────────

    public function testQuizRoundTripKeepsEveryTypeWithFreshIds(): void {
        $src = $this->room(1, 'quiz', 'Biology');
        $src->setPace('self');
        $src->setTimed(false);
        $src->setFeedback('end');
        $src->setRevealAtEnd(true);
        $this->prefs['nicknames.1'] = '1';
        foreach ($this->quizQuestions() as $q) {
            $this->deck->addPoll($src, $q);
        }
        // grading taught the free-text question a wrong answer
        $text = $this->byType(1, 'text');
        $text->setAnswerKey(json_encode(['accepted' => ['Paris', 'paris city', 'Lutetia'], 'rejected' => ['Lyon']]));
        $this->images[$this->byType(1, 'choice')->getId()] = 'PNGBYTES';
        $this->byType(1, 'choice')->setImage('a.png');

        $bytes = $this->service()->export($src);
        $result = $this->service()->importAsRoom($bytes, null, 'alice');

        $copy = $result['room'];
        $this->assertSame('quiz', $copy->getMode());
        $this->assertSame('Biology', $copy->getTitle());
        $this->assertSame('self', $copy->getPace());
        $this->assertFalse($copy->getTimed());
        $this->assertSame('end', $copy->getFeedback());
        $this->assertTrue($copy->getRevealAtEnd());
        $this->assertSame('1', $this->prefs['nicknames.' . $copy->getId()] ?? null);
        $this->assertSame(count($this->quizQuestions()), $result['added']);
        $this->assertSame([], $result['skipped']);
        $this->assertSame(0, $result['imagesSkipped']);
        $this->assertSameDeck(1, $copy->getId(), true);
        $this->assertSame('PNGBYTES', $this->images[$this->byType($copy->getId(), 'choice')->getId()]);
        $this->assertSame(['accepted' => ['Paris', 'paris city', 'Lutetia'], 'rejected' => []], $this->byType($copy->getId(), 'text')->getAnswerKeyArray());
    }

    public function testPollRoundTripKeepsEveryType(): void {
        $src = $this->room(1, 'poll', 'Feedback');
        foreach ($this->pollQuestions() as $q) {
            $this->deck->addPoll($src, $q);
        }
        $result = $this->service()->importAsRoom($this->service()->export($src), null, 'alice');

        $this->assertSame('poll', $result['room']->getMode());
        $this->assertSame(count($this->pollQuestions()), $result['added']);
        $this->assertSameDeck(1, $result['room']->getId(), false);
    }

    public function testLegacyDigitIdsExportByPosition(): void {
        $choice = $this->legacy('choice', [['id' => '8423', 'label' => 'A'], ['id' => '17', 'label' => 'B']]);
        $choice->setCorrectOption('17');
        $multi = $this->legacy('multi', [['id' => '8423', 'label' => 'A'], ['id' => '17', 'label' => 'B'], ['id' => 'XY', 'label' => 'C']]);
        $multi->setAnswerKey('{"correct":[8423,"XY"]}');

        $this->assertSame(1, DeckFile::questionOf($choice, true)['correctIndex']);
        $this->assertSame([0, 2], DeckFile::questionOf($multi, true)['correctIndexes']);
    }

    // ── AK2 Nothing private ────────────────────────────────────────────────

    public function testFileCarriesNoCodeNoIdsNoRejectedAnswers(): void {
        $src = $this->room(1, 'quiz', 'Secret run');
        foreach ($this->quizQuestions() as $q) {
            $this->deck->addPoll($src, $q);
        }
        $text = $this->byType(1, 'text');
        $text->setAnswerKey(json_encode(['accepted' => ['Paris'], 'rejected' => ['Lyon-wrong'], 'mod' => ['hidden' => ['x']]]));
        $json = $this->deckJson($this->service()->export($src));

        $this->assertStringNotContainsString('ROOM01', $json);
        $this->assertStringNotContainsString('Lyon-wrong', $json);
        $this->assertStringNotContainsString('rejected', $json);
        $this->assertStringNotContainsString('"mod"', $json);
        foreach ($this->polls as $poll) {
            foreach ($poll->getOptionsArray() as $o) {
                if (is_array($o) && isset($o['id'])) {
                    $this->assertStringNotContainsString('"' . $o['id'] . '"', $json, 'option id in the file');
                }
            }
        }
        $deck = json_decode($json, true);
        $this->assertSame(['format', 'version', 'title', 'mode', 'settings', 'questions'], array_keys($deck));
        $this->assertSame(['pace', 'timed', 'feedback', 'revealAtEnd', 'generatedNames'], array_keys($deck['settings']));
        foreach ($deck['questions'] as $q) {
            $this->assertSame([], array_diff(array_keys($q), array_merge(\OCA\Pulse\Controller\RoomApiController::POLL_FIELDS, ['image'])));
        }
    }

    // ── AK4 Every question checked ─────────────────────────────────────────

    public function testPreviewMarksInvalidQuestionsWithTheComposersReason(): void {
        $bytes = $this->file('quiz', [
            ['type' => 'choice', 'question' => 'Fine?', 'options' => ['a', 'b'], 'correctIndex' => 0],
            ['type' => 'choice', 'question' => 'No options', 'correctIndex' => 0],
            ['type' => 'choice', 'question' => str_repeat('x', 1001), 'options' => ['a', 'b'], 'correctIndex' => 0],
            ['type' => 'choice', 'question' => 'No key', 'options' => ['a', 'b']],
            'not a question',
        ]);
        $preview = $this->service()->preview($bytes, null);

        $this->assertSame([true, false, false, false, false], array_column($preview['questions'], 'valid'));
        $this->assertSame('Please provide between %1$d and %2$d options.', $preview['questions'][1]['reason']);
        $this->assertSame('The question can be at most %d characters long.', $preview['questions'][2]['reason']);
        $this->assertSame('Please mark the correct answer.', $preview['questions'][3]['reason']);
        $this->assertSame('This question cannot be read.', $preview['questions'][4]['reason']);
        $this->assertSame(100, $preview['capacity']);

        $result = $this->service()->importAsRoom($bytes, [0, 1, 3], 'alice');
        $this->assertSame(1, $result['added']);
        $this->assertSame([1, 3], array_column($result['skipped'], 'i'));
    }

    public function testRoomCapacityIsKept(): void {
        $room = $this->room(1, 'quiz', 'Full');
        for ($i = 0; $i < 99; $i++) {
            $this->deck->addPoll($room, ['type' => 'slide', 'question' => 'S' . $i]);
        }
        $bytes = $this->file('quiz', [
            ['type' => 'slide', 'question' => 'A'],
            ['type' => 'slide', 'question' => 'B'],
            ['type' => 'slide', 'question' => 'C'],
        ]);
        $this->assertSame(1, $this->service()->preview($bytes, $room)['capacity']);

        $result = $this->service()->importInto($room, $bytes, null);

        $this->assertSame(1, $result['added']);
        $this->assertSame(['The room is full.', 'The room is full.'], array_column($result['skipped'], 'reason'));
        $this->assertCount(100, $this->deck->deck($room));
    }

    public function testNothingValidCreatesNoRoom(): void {
        $bytes = $this->file('quiz', [['type' => 'choice', 'question' => 'No key', 'options' => ['a', 'b']]]);
        try {
            $this->service()->importAsRoom($bytes, null, 'alice');
            $this->fail('no exception');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Nothing to import.', $e->getMessage());
        }
        $this->assertSame([], $this->rooms);
    }

    // ── AK5 Poll room ──────────────────────────────────────────────────────

    public function testQuizOnlyTypesAreMarkedAndSkippedInAPollRoom(): void {
        $room = $this->room(1, 'poll', 'Poll');
        $bytes = $this->file('quiz', $this->quizQuestions());
        $preview = $this->service()->preview($bytes, $room);

        $quizOnly = [];
        foreach ($preview['questions'] as $q) {
            if ($q['quizOnly']) {
                $quizOnly[] = $q['type'];
                $this->assertFalse($q['valid']);
                $this->assertSame('Only in quiz rooms.', $q['reason']);
            }
        }
        sort($quizOnly);
        $this->assertSame(['multi', 'number', 'number', 'text', 'truefalse'], $quizOnly);

        $result = $this->service()->importInto($room, $bytes, null);
        $this->assertSame(['choice', 'rank', 'match', 'slide'], array_map(static fn (Poll $p): string => $p->getType(), $result['polls']));
        $this->assertCount(5, $result['skipped']);
    }

    // ── Images ─────────────────────────────────────────────────────────────

    public function testAnImageThatDoesNotPassLeavesTheQuestionWithoutIt(): void {
        $bytes = DeckFile::pack(DeckFile::deck('T', 'poll', [], [
            ['type' => 'slide', 'question' => 'Refused image', 'image' => 'images/1.png'],
            ['type' => 'slide', 'question' => 'Missing entry', 'image' => 'images/2.png'],
            ['type' => 'slide', 'question' => 'Traversal', 'image' => '../images/1.png'],
        ]), ['images/1.png' => 'REFUSE']);
        $result = $this->service()->importAsRoom($bytes, null, 'alice');

        $this->assertSame(3, $result['added']);
        $this->assertSame(3, $result['imagesSkipped']);
        $this->assertSame([], array_filter($this->images));
    }

    // ── Source ─────────────────────────────────────────────────────────────

    public function testSourceFromFilesIsResolvedInTheOwnAccountOnly(): void {
        $file = $this->createMock(File::class);
        $file->method('isReadable')->willReturn(true);
        $file->method('getSize')->willReturn(4);
        $file->method('getContent')->willReturn('DECK');
        $home = $this->createMock(Folder::class);
        $home->method('get')->willReturnCallback(function (string $p) use ($file) {
            if ($p === '/Pulse/a.pulse') {
                return $file;
            }
            throw new NotFoundException($p);
        });
        $root = $this->createMock(IRootFolder::class);
        $root->method('getUserFolder')->willReturnCallback(function (string $uid) use ($home): Folder {
            $this->assertSame('alice', $uid);
            return $home;
        });
        $service = $this->service($root);

        $this->assertSame('DECK', $service->source(null, '/Pulse/a.pulse', 'alice'));
        $this->expectException(\OCA\Pulse\Service\PollNotFoundException::class);
        $service->source(null, '/../bob/files/x.pulse', 'alice');
    }

    public function testNoSourceIsAMessage(): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('No file received.');
        $this->service()->source(['error' => [0], 'tmp_name' => 'x'], null, 'alice');
    }

    // ── Other tools (spreadsheet, GIFT) ────────────────────────────────────

    public function testSpreadsheetBecomesAQuizRoomNamedAfterTheFile(): void {
        $csv = "Question;Option A;Option B;Correct;Time (s)\nOne?;x;y;A;20\nNo key?;x;y;;\nTwo?;x;y;B;\n";
        $preview = $this->service()->preview($csv, null, 'Biologie 7b.csv');
        $this->assertSame(['sheet', 'Biologie 7b', 'quiz'], [$preview['format'], $preview['title'], $preview['mode']]);
        $this->assertSame([true, false, true], array_column($preview['questions'], 'valid'));

        $result = $this->service()->importAsRoom($csv, null, 'alice', 'Biologie 7b.csv');
        $this->assertSame('Biologie 7b', $result['room']->getTitle());
        $this->assertSame('quiz', $result['room']->getMode());
        $this->assertSame(2, $result['added']);
        $this->assertSame(1, $result['skipped'][0]['i']);
        $first = $this->roomPolls($result['room']->getId())[0];
        $this->assertSame(20, $first->getTimeLimit());
    }

    public function testGiftEssayIsSkippedAndQuizTypesStayOutOfAPollRoom(): void {
        $gift = "Pick one {=a ~b}\n\nWrite an essay. {}\n\nShort {=yes}\n\nHow many? {#3}\n";
        $quizRoom = $this->room(1, 'quiz', 'Quiz');
        $result = $this->service()->importInto($quizRoom, $gift, null, 'u.gift');
        $this->assertSame(['choice', 'text', 'number'], array_map(static fn (Poll $p): string => $p->getType(), $result['polls']));
        $this->assertSame([['i' => 1, 'reason' => 'Essay questions are not supported in Pulse.']], $result['skipped']);

        $pollRoom = $this->room(2, 'poll', 'Poll');
        $preview = $this->service()->preview($gift, $pollRoom, 'u.gift');
        $this->assertSame(['', 'text', 'number'], [$preview['questions'][1]['type'], $preview['questions'][2]['type'], $preview['questions'][3]['type']]);
        $this->assertSame([false, false, true, true], array_column($preview['questions'], 'quizOnly'));
        $this->assertTrue($preview['questions'][0]['valid']);
    }

    public function testSourceNameIsTheLastPathPart(): void {
        $this->assertSame('fragen.xlsx', DeckExchangeService::sourceName(null, '/Schule/fragen.xlsx'));
        $this->assertSame('quiz.csv', DeckExchangeService::sourceName(['name' => 'C:\\Users\\a\\quiz.csv'], '/x'));
        $this->assertSame('', DeckExchangeService::sourceName(null, null));
        $csv = "Question,Option A,Option B\nQ,x,y\n";
        $this->assertSame('fragen', $this->service()->preview($csv, null, DeckExchangeService::sourceName(null, '/Schule/fragen.xlsx'))['title']);
        $this->assertSame('Imported deck', $this->service()->preview($csv, null, '')['title']);
    }

    // ── Helpers ────────────────────────────────────────────────────────────

    // ── Moodle XML ───────────────────────────────────────────────────────

    public function testMoodleRoundTripKeepsEveryQuizType(): void {
        $src = $this->room(1, 'quiz', 'Bio / Chemie & <Physik>');
        $questions = $this->quizQuestions();
        $questions[] = ['type' => 'rank', 'question' => 'Order with credit', 'options' => ['a', 'b', 'c'], 'partialCredit' => true];
        $questions[] = ['type' => 'multi', 'question' => "Line one\nline <two> & ]]> 🎉", 'options' => ['x & y', '<b>', 'z'], 'correctIndexes' => [1], 'partialCredit' => true];
        foreach ($questions as $q) {
            $this->deck->addPoll($src, $q);
        }
        $this->images[$this->byType(1, 'choice')->getId()] = 'PNGBYTES';
        $this->byType(1, 'choice')->setImage('a.png');

        $xml = $this->service()->export($src, 'moodle');
        $doc = simplexml_load_string($xml);
        $this->assertNotFalse($doc, 'well-formed XML');
        $this->assertSame('$course$/top/Bio // Chemie & <Physik>', (string)$doc->question[0]->category->text);
        $this->assertCount(count($questions) + 1, $doc->question);

        $preview = $this->service()->preview($xml, null, 'Bio.xml');
        $this->assertSame('moodle', $preview['format']);
        $this->assertSame(['Bio / Chemie & <Physik>'], array_values(array_unique(array_column($preview['questions'], 'category'))));

        $result = $this->service()->importAsRoom($xml, null, 'alice', 'Bio.xml');
        $copy = $result['room'];
        $this->assertSame('quiz', $copy->getMode());
        $this->assertSame('Bio', $copy->getTitle());
        $this->assertSame(count($questions), $result['added']);
        $this->assertSame('PNGBYTES', $this->images[$this->byType($copy->getId(), 'choice')->getId()]);
        $a = $this->roomPolls(1);
        $b = $this->roomPolls($copy->getId());
        foreach ($a as $i => $p) {
            $before = DeckFile::questionOf($p, true);
            $after = DeckFile::questionOf($b[$i], true);
            unset($before['timeLimit'], $after['timeLimit']);
            if (in_array($p->getType(), ['multi', 'match'], true)) {
                $this->assertTrue($after['partialCredit'] ?? false, 'Moodle grades ' . $p->getType() . ' in parts');
                unset($after['partialCredit'], $before['partialCredit']);
            }
            $this->assertSame($before, $after, 'question ' . $i . ' (' . $p->getType() . ')');
        }
    }

    public function testMoodleExportOfAPollRoomIsRefused(): void {
        $room = $this->room(1, 'poll', 'Feedback');
        $this->deck->addPoll($room, ['type' => 'choice', 'question' => 'Lunch?', 'options' => ['Pizza', 'Salad']]);
        $this->expectException(\OCA\Pulse\Service\ConflictException::class);
        $this->service()->export($room, 'moodle');
    }

    public function testMoodlePreviewGroupsByCategoryAndAPickTakesOneCategory(): void {
        $xml = (string)file_get_contents(__DIR__ . '/fixtures/moodle/format_xml_nested_categories_with_questions.xml');
        $preview = $this->service()->preview($xml, null, 'Moodle export.xml');
        $this->assertSame('moodle', $preview['format']);
        $this->assertSame('quiz', $preview['mode']);
        $this->assertSame('Moodle export', $preview['title']);
        $cats = array_column($preview['questions'], 'category');
        $this->assertContains('Iota', $cats);
        $this->assertContains('Iota / Kappa', $cats);
        foreach ($preview['questions'] as $q) {
            $this->assertArrayHasKey('notice', $q);
        }
        $iota = array_values(array_filter($preview['questions'], static fn (array $q): bool => $q['category'] === 'Iota' && $q['valid']));
        $this->assertNotSame([], $iota);
        $result = $this->service()->importAsRoom($xml, array_column($iota, 'i'), 'alice', 'Moodle export.xml');
        $this->assertSame(count($iota), $result['added']);
        $this->assertSame(array_column($iota, 'question'), array_map(static fn (Poll $p): string => $p->getQuestion(), $this->roomPolls($result['room']->getId())));
    }

    public function testMoodleImageIsStoredWithTheQuestion(): void {
        $xml = (string)file_get_contents(__DIR__ . '/fixtures/moodle/format_xml_sample_questions_with_old_image_tag.xml');
        $preview = $this->service()->preview($xml, null, 'img.xml');
        $mcq = array_values(array_filter($preview['questions'], static fn (array $q): bool => $q['type'] === 'choice'))[0];
        $this->assertTrue($mcq['image']);
        $result = $this->service()->importAsRoom($xml, [$mcq['i']], 'alice', 'img.xml');
        $this->assertSame(1, $result['added']);
        $poll = $this->byType($result['room']->getId(), 'choice');
        $this->assertStringStartsWith("\x89PNG", $this->images[$poll->getId()]);
    }

    private function assertSameDeck(int $from, int $to, bool $quiz): void {
        $a = $this->roomPolls($from);
        $b = $this->roomPolls($to);
        $this->assertCount(count($a), $b);
        foreach ($a as $i => $p) {
            $q = $b[$i];
            $this->assertNotSame($p->getId(), $q->getId());
            $this->assertSame(DeckFile::questionOf($p, $quiz), DeckFile::questionOf($q, $quiz), 'question ' . $i . ' (' . $p->getType() . ')');
            $old = array_column($p->getOptionsArray(), 'id');
            $new = array_column($q->getOptionsArray(), 'id');
            if ($old !== []) {
                $this->assertSame([], array_intersect($old, $new), 'fresh option ids');
            }
        }
    }

    private function quizQuestions(): array {
        return [
            ['type' => 'choice', 'question' => 'Capital of France?', 'options' => ['Berlin', 'Paris', 'Rome'], 'correctIndex' => 1, 'timeLimit' => 20, 'explanation' => "Paris is.\nSince 987."],
            ['type' => 'truefalse', 'question' => 'The earth is flat.', 'correctIndex' => 1, 'timeLimit' => 10],
            ['type' => 'multi', 'question' => 'Primes?', 'options' => ['2', '4', '5', '9'], 'correctIndexes' => [0, 2], 'timeLimit' => 30],
            ['type' => 'number', 'question' => 'Moon landing?', 'target' => 1969, 'tolerance' => 2, 'timeLimit' => 45],
            ['type' => 'number', 'question' => 'Pi?', 'target' => 3.14, 'tolerance' => 0.01],
            ['type' => 'text', 'question' => 'Capital?', 'answers' => ['Paris', 'paris city', 'Lutetia']],
            ['type' => 'rank', 'question' => 'Order by size', 'options' => ['Mouse', 'Cat', 'Horse']],
            ['type' => 'match', 'question' => 'Match', 'pairs' => [['left' => 'DE', 'right' => 'Berlin'], ['left' => 'FR', 'right' => 'Paris'], ['left' => 'AT', 'right' => 'Berlin']]],
            ['type' => 'slide', 'question' => 'Break', 'text' => "Coffee\nTen minutes"],
        ];
    }

    private function pollQuestions(): array {
        return [
            ['type' => 'choice', 'question' => 'Lunch?', 'options' => ['Pizza', 'Salad']],
            ['type' => 'words', 'question' => 'One word', 'maxWords' => 2],
            ['type' => 'scale', 'question' => 'How good?', 'scaleMode' => 'single', 'scaleMax' => 7, 'minLabel' => 'bad', 'maxLabel' => 'great'],
            ['type' => 'scale', 'question' => 'Spectrum', 'scaleMode' => 'spectrum', 'scaleMax' => 4, 'aspects' => [['label' => 'A', 'poleLow' => 'lo', 'poleHigh' => 'hi'], ['label' => 'B'], ['label' => 'C']]],
            ['type' => 'scale', 'question' => 'Compass', 'scaleMode' => 'compass', 'range' => 3, 'axisX' => ['title' => 'X', 'poleLow' => 'l', 'poleHigh' => 'r'], 'axisY' => ['title' => 'Y', 'poleLow' => 'd', 'poleHigh' => 'u'], 'cornerLabels' => ['a', 'b', 'c', 'd'], 'heatmapThreshold' => 12],
            ['type' => 'rank', 'question' => 'Rank', 'options' => ['x', 'y']],
            ['type' => 'match', 'question' => 'Pairs', 'pairs' => [['left' => 'a', 'right' => '1'], ['left' => 'b', 'right' => '2']]],
            ['type' => 'slide', 'question' => 'Hello'],
        ];
    }

    private function file(string $mode, array $questions): string {
        return (string)json_encode(DeckFile::deck('Imported', $mode, [], $questions));
    }

    private function deckJson(string $zipBytes): string {
        $tmp = tempnam(sys_get_temp_dir(), 't');
        file_put_contents($tmp, $zipBytes);
        $zip = new \ZipArchive();
        $zip->open($tmp);
        $json = (string)$zip->getFromName('deck.json');
        $zip->close();
        unlink($tmp);
        return $json;
    }

    private function legacy(string $type, array $options): Poll {
        $p = new Poll();
        $p->setType($type);
        $p->setQuestion('Q');
        $p->setOptions(json_encode($options));
        return $p;
    }

    private function room(int $id, string $mode, string $title): Room {
        $room = new Room();
        $room->setId($id);
        $room->setCode(sprintf('ROOM%02d', $id));
        $room->setOwnerUid('alice');
        $room->setMode($mode);
        $room->setTitle($title);
        $this->rooms[$id] = $room;
        return $room;
    }

    private function byType(int $roomId, string $type): Poll {
        foreach ($this->roomPolls($roomId) as $p) {
            if ($p->getType() === $type) {
                return $p;
            }
        }
        $this->fail('no ' . $type);
    }

    /** @return list<Poll> */
    private function roomPolls(int $roomId): array {
        $out = array_values(array_filter($this->polls, static fn (Poll $p): bool => $p->getRoomId() === $roomId));
        usort($out, static fn (Poll $a, Poll $b): int => $a->getPosition() <=> $b->getPosition());
        return $out;
    }

    private function l10n(): IL10N {
        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnArgument(0);
        return $l10n;
    }

    private function deckService(): DeckService {
        $mapper = $this->createMock(PollMapper::class);
        $mapper->method('insert')->willReturnCallback(function (Poll $p): Poll {
            $p->setId($this->nextId++);
            $this->polls[$p->getId()] = $p;
            return $p;
        });
        $mapper->method('countByRoom')->willReturnCallback(fn (int $r): int => count($this->roomPolls($r)));
        $mapper->method('nextPosition')->willReturnCallback(fn (int $r): int => count($this->roomPolls($r)));
        $mapper->method('findByRoom')->willReturnCallback(fn (int $r): array => $this->roomPolls($r));
        $mapper->method('delete')->willReturnCallback(function (Poll $p): Poll {
            unset($this->polls[$p->getId()]);
            return $p;
        });

        $codes = $this->createMock(CodeGenerator::class);
        $codes->method('optionId')->willReturnCallback(fn (): string => sprintf('O%03d', ++$this->ids));
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(1000);
        $this->limits = new Limits($this->createMock(IAppConfig::class));

        $deck = (new \ReflectionClass(DeckService::class))->newInstanceWithoutConstructor();
        foreach ([
            'pollMapper' => $mapper,
            'voteMapper' => $this->createMock(VoteMapper::class),
            'codeGenerator' => $codes,
            'timeFactory' => $time,
            'l10n' => $this->l10n(),
            'limits' => $this->limits,
        ] as $name => $value) {
            (new \ReflectionProperty(DeckService::class, $name))->setValue($deck, $value);
        }
        return $deck;
    }

    private function service(?IRootFolder $root = null): DeckExchangeService {
        $rooms = $this->createMock(RoomService::class);
        $rooms->method('createRoom')->willReturnCallback(function (string $uid, string $mode, string $title): Room {
            return $this->room(count($this->rooms) + 10, $mode, $title);
        });
        $rooms->method('deleteRoom')->willReturnCallback(function (Room $r): void {
            unset($this->rooms[$r->getId()]);
        });

        $images = $this->createMock(PollImageService::class);
        $images->method('read')->willReturnCallback(fn (Poll $p): ?array => isset($this->images[$p->getId()])
            ? ['content' => $this->images[$p->getId()], 'mime' => 'image/png', 'name' => 'x.png'] : null);
        $images->method('storeBytes')->willReturnCallback(function (Poll $p, string $raw): Poll {
            if ($raw === 'REFUSE') {
                throw new \InvalidArgumentException('Only PNG, JPEG, GIF or WebP.');
            }
            $this->images[$p->getId()] = $raw;
            $p->setImage('n.png');
            return $p;
        });

        $config = $this->createMock(IConfig::class);
        $config->method('getUserValue')->willReturnCallback(fn (string $u, string $a, string $k, $d = '') => $this->prefs[$k] ?? $d);
        $config->method('setUserValue')->willReturnCallback(function (string $u, string $a, string $k, $v): void {
            $this->prefs[$k] = (string)$v;
        });

        return new DeckExchangeService(
            $this->deck,
            $rooms,
            $this->createMock(RoomMapper::class),
            $images,
            new DeckFile($this->l10n()),
            $root ?? $this->createMock(IRootFolder::class),
            $this->l10n(),
            $this->limits,
            $config,
        );
    }
}
