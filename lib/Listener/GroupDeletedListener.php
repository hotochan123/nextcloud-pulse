<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Listener;

use OCA\Pulse\Service\ShareService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Group\Events\GroupDeletedEvent;
use Psr\Log\LoggerInterface;

/**
 * A deleted group takes its room shares with it. Otherwise a new group with
 * the same id would inherit the decks shared with the old one.
 *
 * @template-implements IEventListener<GroupDeletedEvent>
 */
class GroupDeletedListener implements IEventListener {
    public function __construct(
        private ShareService $shares,
        private LoggerInterface $logger,
    ) {
    }

    public function handle(Event $event): void {
        if (!($event instanceof GroupDeletedEvent)) {
            return;
        }
        $gid = $event->getGroup()->getGID();
        try {
            $this->shares->deleteForGroup($gid);
        } catch (\Throwable $e) {
            $this->logger->warning('Pulse: could not remove the shares to deleted group {gid}.', [
                'gid' => $gid,
                'exception' => $e,
            ]);
        }
    }
}
