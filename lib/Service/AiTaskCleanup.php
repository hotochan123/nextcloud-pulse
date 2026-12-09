<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Service;

use OCA\Pulse\AppInfo\Application;
use OCA\Pulse\Db\Room;
use OCP\TaskProcessing\IManager;
use Psr\Log\LoggerInterface;

/**
 * Deletes the AI tasks of questions and rooms that are gone. A task keeps
 * its input — participants' answers and questions — and its output in
 * Nextcloud's task table, and one still waiting would go to the provider
 * after the room was deleted. Every Pulse task runs as the room owner and
 * names its question or room in its custom ID.
 */
class AiTaskCleanup {
    /** Custom ID prefixes of the tasks that belong to one question. */
    private const POLL_PREFIXES = [
        ModerationService::TASK_PREFIX,
        ThemeService::TASK_PREFIX,
        GradingSuggestionService::TASK_PREFIX,
        QaService::TASK_PREFIX,
    ];

    public function __construct(
        private IManager $tasks,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Delete the tasks of these questions, and with $room also the room's
     * own (AI draft, AI summary). Never throws: a failing task store must
     * not stop a deletion.
     *
     * @param list<int> $pollIds
     */
    public function forget(string $ownerUid, array $pollIds, ?Room $room = null): void {
        $ids = [];
        foreach ($pollIds as $pollId) {
            foreach (self::POLL_PREFIXES as $prefix) {
                $ids[$prefix . $pollId] = true;
            }
        }
        if ($room !== null) {
            $ids[AiDraftService::customId($room)] = true;
            $ids[AiSummaryService::customId($room)] = true;
        }
        if ($ids === [] || $ownerUid === '') {
            return;
        }
        try {
            $tasks = $this->tasks->getUserTasksByApp($ownerUid, Application::APP_ID);
        } catch (\Throwable $e) {
            $this->logger->warning('Pulse: could not list the AI tasks to delete', ['exception' => $e]);
            return;
        }
        foreach ($tasks as $task) {
            if (!isset($ids[(string)$task->getCustomId()])) {
                continue;
            }
            try {
                $this->tasks->deleteTask($task);
            } catch (\Throwable $e) {
                $this->logger->warning('Pulse: could not delete an AI task', ['exception' => $e]);
            }
        }
    }
}
