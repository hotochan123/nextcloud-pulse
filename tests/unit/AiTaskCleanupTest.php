<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Db\Room;
use OCA\Pulse\Service\AiDraftService;
use OCA\Pulse\Service\AiSummaryService;
use OCA\Pulse\Service\AiTaskCleanup;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Deleting a room left its AI tasks in Nextcloud's task table, participants'
 * answers included, and a waiting one still went to the provider (security
 * audit 2026-12, L12). AiTaskCleanup deletes the tasks of the questions and
 * rooms that are gone, and nothing else.
 */
#[CoversClass(AiTaskCleanup::class)]
class AiTaskCleanupTest extends TestCase {
    /** @var list<string> custom IDs of the deleted tasks */
    private array $deleted = [];

    public function testTheTasksOfTheQuestionsAndTheRoomGoOthersStay(): void {
        $room = $this->room();
        $manager = $this->manager([
            'pulse-mod:7', 'pulse-group:7', 'pulse-grade:7', 'pulse-qa:40',
            AiDraftService::customId($room), AiSummaryService::customId($room),
            'pulse-mod:8',          // a question of another room
            'pulse-mod:70',         // not a prefix match of 7
        ]);

        (new AiTaskCleanup($manager, $this->createMock(LoggerInterface::class)))->forget('alice', [7, 40], $room);

        $this->assertEqualsCanonicalizing([
            'pulse-mod:7', 'pulse-group:7', 'pulse-grade:7', 'pulse-qa:40',
            AiDraftService::customId($room), AiSummaryService::customId($room),
        ], $this->deleted);
    }

    public function testWithoutTheRoomItsDraftAndSummaryStay(): void {
        // A reset forgets the run's answers, not the deck's AI draft.
        $room = $this->room();
        $manager = $this->manager(['pulse-mod:7', AiDraftService::customId($room)]);

        (new AiTaskCleanup($manager, $this->createMock(LoggerInterface::class)))->forget('alice', [7]);

        $this->assertSame(['pulse-mod:7'], $this->deleted);
    }

    public function testAFailingTaskStoreNeverStopsTheDeletion(): void {
        $manager = $this->createMock(IManager::class);
        $manager->method('getUserTasksByApp')->willThrowException(new \RuntimeException('db down'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');

        (new AiTaskCleanup($manager, $logger))->forget('alice', [7]);
    }

    /** @param list<string> $customIds */
    private function manager(array $customIds): IManager {
        $tasks = [];
        foreach ($customIds as $i => $customId) {
            $task = new Task('core:text2text', ['input' => 'x'], 'pulse', 'alice', $customId);
            $task->setId($i + 1);
            $tasks[] = $task;
        }
        $manager = $this->createMock(IManager::class);
        $manager->method('getUserTasksByApp')->with('alice', 'pulse')->willReturn($tasks);
        $manager->method('deleteTask')->willReturnCallback(function (Task $t): void {
            $this->deleted[] = (string)$t->getCustomId();
        });
        return $manager;
    }

    private function room(): Room {
        $room = new Room();
        $room->setId(5);
        $room->setCode('ABCDEF');
        $room->setOwnerUid('alice');
        return $room;
    }
}
