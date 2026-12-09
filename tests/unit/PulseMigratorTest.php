<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Db\Room;
use OCA\Pulse\Db\RoomMapper;
use OCA\Pulse\Service\ConflictException;
use OCA\Pulse\Service\DeckExchangeService;
use OCA\Pulse\Service\PaceStateService;
use OCA\Pulse\Service\StateService;
use OCA\Pulse\UserMigration\PulseMigrator;
use OCP\IL10N;
use OCP\IUser;
use OCP\UserMigration\IExportDestination;
use OCP\UserMigration\IImportSource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Pulse had no way to hand an account its data (security audit 2026-12, I4):
 * the migrator of Nextcloud's "User migration" exports every room's deck and
 * results and imports the decks as new rooms.
 */
#[CoversClass(PulseMigrator::class)]
class PulseMigratorTest extends TestCase {
    /** @var array<string, string> path => content of the archive */
    private array $archive = [];
    /** @var list<array{0: string, 1: string}> importAsRoom calls: bytes, uid */
    private array $imported = [];
    private bool $deckTooLarge = false;
    /** @var list<string> what the migration reported */
    private array $lines = [];

    public function testExportWritesEveryRoomsDeckAndResults(): void {
        $this->migrator()->export($this->user(), $this->destination(), $this->console());

        $this->assertSame('DECK:LIVE01', $this->archive['pulse/rooms/LIVE01/deck.pulse']);
        $this->assertSame('CSV:LIVE01', $this->archive['pulse/rooms/LIVE01/results.csv']);
        $this->assertSame('players:SELF01', $this->archive['pulse/rooms/SELF01/players.csv']);
        $this->assertSame('answers:SELF01', $this->archive['pulse/rooms/SELF01/answers.csv']);
        $index = json_decode($this->archive['pulse/rooms.json'], true);
        $this->assertSame(['LIVE01', 'SELF01'], array_column($index, 'code'));
        $this->assertSame('Biology', $index[0]['title']);
        $this->assertSame(['deck.pulse', 'results.csv'], $index[0]['files']);
    }

    public function testADeckTooLargeCostsOnlyItsFile(): void {
        $this->deckTooLarge = true;
        $out = $this->console();

        $this->migrator()->export($this->user(), $this->destination(), $out);

        $this->assertArrayNotHasKey('pulse/rooms/LIVE01/deck.pulse', $this->archive);
        $this->assertArrayHasKey('pulse/rooms/LIVE01/results.csv', $this->archive);
        $this->assertStringContainsString('deck.pulse left out', implode("\n", $this->lines));
    }

    public function testImportMakesARoomOfEveryDeckForTheNewAccount(): void {
        $this->migrator()->export($this->user(), $this->destination(), $this->console());

        $this->migrator()->import($this->user('alice2'), $this->source(), $this->console());

        $this->assertSame([['DECK:LIVE01', 'alice2'], ['DECK:SELF01', 'alice2']], $this->imported);
    }

    public function testAnArchiveCannotPointOutsideItsRoomFolders(): void {
        $this->archive = [
            'pulse/rooms.json' => (string)json_encode([['code' => '../../x'], ['code' => 'ABCDEF']]),
            'pulse/rooms/ABCDEF/deck.pulse' => 'DECK:ABCDEF',
        ];

        $this->migrator()->import($this->user(), $this->source(), $this->console());

        $this->assertSame([['DECK:ABCDEF', 'alice']], $this->imported);
    }

    public function testNothingExportedNothingImported(): void {
        $source = $this->createMock(IImportSource::class);
        $source->method('getMigratorVersion')->willReturn(null);
        $source->expects($this->never())->method('getFileContents');

        $this->migrator()->import($this->user(), $source, $this->console());
    }

    private function migrator(): PulseMigrator {
        $live = $this->room('LIVE01', 'quiz', 'live', 'Biology');
        $self = $this->room('SELF01', 'quiz', 'self', 'Homework');
        $rooms = $this->createMock(RoomMapper::class);
        $rooms->method('findByOwner')->willReturn([$live, $self]);
        $exchange = $this->createMock(DeckExchangeService::class);
        $exchange->method('export')->willReturnCallback(function (Room $r): string {
            if ($this->deckTooLarge && $r->getCode() === 'LIVE01') {
                throw new ConflictException('The deck is too large to export.');
            }
            return 'DECK:' . $r->getCode();
        });
        $exchange->method('importAsRoom')->willReturnCallback(function (string $bytes, mixed $pick, string $uid): array {
            $this->imported[] = [$bytes, $uid];
            return ['room' => $this->room('NEW' . count($this->imported) . 'XY', 'quiz', 'live', ''), 'added' => 1, 'skipped' => [], 'imagesSkipped' => 0];
        });
        $state = $this->createMock(StateService::class);
        $state->method('exportCsv')->willReturnCallback(fn (Room $r): string => 'CSV:' . $r->getCode());
        $pace = $this->createMock(PaceStateService::class);
        $pace->method('exportCsv')->willReturnCallback(fn (Room $r, string $view): string => $view . ':' . $r->getCode());
        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnArgument(0);
        return new PulseMigrator($rooms, $exchange, $state, $pace, $l10n);
    }

    private function console(): OutputInterface {
        $out = $this->createMock(OutputInterface::class);
        $out->method('writeln')->willReturnCallback(function (string|iterable $m): void {
            $this->lines[] = (string)$m;
        });
        return $out;
    }

    private function destination(): IExportDestination {
        $dest = $this->createMock(IExportDestination::class);
        $dest->method('addFileContents')->willReturnCallback(function (string $path, string $content): void {
            $this->archive[$path] = $content;
        });
        return $dest;
    }

    private function source(): IImportSource {
        $source = $this->createMock(IImportSource::class);
        $source->method('getMigratorVersion')->willReturn(1);
        $source->method('pathExists')->willReturnCallback(fn (string $p): bool => isset($this->archive[$p]));
        $source->method('getFileContents')->willReturnCallback(fn (string $p): string => $this->archive[$p] ?? throw new \RuntimeException('missing ' . $p));
        return $source;
    }

    private function user(string $uid = 'alice'): IUser {
        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturn($uid);
        return $user;
    }

    private function room(string $code, string $mode, string $pace, string $title): Room {
        $room = new Room();
        $room->setCode($code);
        $room->setMode($mode);
        $room->setPace($pace);
        $room->setTitle($title);
        $room->setOwnerUid('alice');
        return $room;
    }
}
