<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\UserMigration;

use OCA\Pulse\Db\Room;
use OCA\Pulse\Db\RoomMapper;
use OCA\Pulse\Service\DeckExchangeService;
use OCA\Pulse\Service\PaceService;
use OCA\Pulse\Service\PaceStateService;
use OCA\Pulse\Service\StateService;
use OCP\IL10N;
use OCP\IUser;
use OCP\UserMigration\IExportDestination;
use OCP\UserMigration\IImportSource;
use OCP\UserMigration\IMigrator;
use OCP\UserMigration\ISizeEstimationMigrator;
use OCP\UserMigration\TMigratorBasicVersionHandling;
use OCP\UserMigration\UserMigrationException;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * An account's Pulse data for Nextcloud's "User migration" app: export and
 * import, so that an owner can take their rooms along or see what Pulse
 * holds about them.
 *
 * Export, below pulse/: rooms.json (code, title, mode, created) and per room
 * rooms/<code>/deck.pulse (the deck file of "Export deck") and the results
 * as CSV (results.csv; self-paced also players.csv and answers.csv), the
 * same files the room's downloads give. Import makes a new room of every
 * deck, under the caps of a hand-made one; results do not come back — a new
 * instance has none of the rounds' participants.
 */
class PulseMigrator implements IMigrator, ISizeEstimationMigrator {
    use TMigratorBasicVersionHandling;

    private const ROOT = 'pulse/';
    private const INDEX = self::ROOT . 'rooms.json';

    public function __construct(
        private RoomMapper $roomMapper,
        private DeckExchangeService $exchange,
        private StateService $stateService,
        private PaceStateService $paceState,
        private IL10N $l10n,
    ) {
    }

    public function getId(): string {
        return 'pulse';
    }

    public function getDisplayName(): string {
        return $this->l10n->t('Pulse');
    }

    public function getDescription(): string {
        return $this->l10n->t('Your Pulse rooms: every deck with its questions, and the results of its rounds as CSV.');
    }

    public function getEstimatedExportSize(IUser $user): int|float {
        // A deck file is a few KB, images make it larger; fast, not exact.
        return count($this->roomMapper->findByOwner($user->getUID())) * 64;
    }

    public function export(IUser $user, IExportDestination $exportDestination, OutputInterface $output): void {
        $output->writeln('Exporting Pulse rooms…');
        $index = [];
        try {
            foreach ($this->roomMapper->findByOwner($user->getUID()) as $room) {
                $index[] = $this->exportRoom($room, $exportDestination, $output);
            }
            $exportDestination->addFileContents(self::INDEX, (string)json_encode($index, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } catch (\Throwable $e) {
            throw new UserMigrationException('Could not export the Pulse rooms', 0, $e);
        }
    }

    /** @return array{code: string, title: string, mode: string, pace: string, createdAt: int, files: list<string>} */
    private function exportRoom(Room $room, IExportDestination $destination, OutputInterface $output): array {
        $dir = self::ROOT . 'rooms/' . $room->getCode() . '/';
        $files = [];
        $add = function (string $name, callable $content) use ($destination, $dir, $room, $output, &$files): void {
            try {
                $destination->addFileContents($dir . $name, $content());
                $files[] = $name;
            } catch (\Throwable $e) {
                // One file that cannot be written (a deck too large to export) costs only itself.
                $output->writeln('<comment>Pulse room ' . $room->getCode() . ': ' . $name . ' left out (' . $e->getMessage() . ')</comment>');
            }
        };
        $add('deck.pulse', fn (): string => $this->exchange->export($room));
        $add('results.csv', fn (): string => $this->stateService->exportCsv($room));
        if (PaceService::isSelf($room)) {
            $add('players.csv', fn (): string => $this->paceState->exportCsv($room, 'players'));
            $add('answers.csv', fn (): string => $this->paceState->exportCsv($room, 'answers'));
        }
        return [
            'code' => $room->getCode(),
            'title' => $room->titleOrEmpty(),
            'mode' => $room->getMode(),
            'pace' => $room->getPace(),
            'createdAt' => $room->getCreatedAt(),
            'files' => $files,
        ];
    }

    public function import(IUser $user, IImportSource $importSource, OutputInterface $output): void {
        if ($importSource->getMigratorVersion($this->getId()) === null) {
            $output->writeln('No Pulse rooms to import.');
            return;
        }
        $output->writeln('Importing Pulse rooms…');
        try {
            $index = json_decode($importSource->getFileContents(self::INDEX), true);
        } catch (\Throwable $e) {
            throw new UserMigrationException('Could not read the Pulse rooms', 0, $e);
        }
        if (!is_array($index)) {
            throw new UserMigrationException('The list of Pulse rooms is unreadable');
        }
        foreach ($index as $entry) {
            $code = is_array($entry) && is_string($entry['code'] ?? null) ? $entry['code'] : '';
            // The code names a folder of the archive: only a real room code.
            if (preg_match('/^[A-Za-z0-9]{6}$/', $code) !== 1) {
                continue;
            }
            $path = self::ROOT . 'rooms/' . $code . '/deck.pulse';
            try {
                if (!$importSource->pathExists($path)) {
                    continue;
                }
                $result = $this->exchange->importAsRoom($importSource->getFileContents($path), null, $user->getUID(), 'deck.pulse');
                $output->writeln('Pulse room ' . $code . ' imported as ' . $result['room']->getCode() . ' (' . $result['added'] . ' questions)');
            } catch (\Throwable $e) {
                // A cap or an unreadable deck costs only that room.
                $output->writeln('<comment>Pulse room ' . $code . ' not imported: ' . $e->getMessage() . '</comment>');
            }
        }
    }
}
