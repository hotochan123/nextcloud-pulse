<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Service;

use OCA\Pulse\Db\Poll;

/**
 * A save of a question sent the version it loaded, and someone saved the
 * question since (DeckService::updatePoll). Nothing was written. The
 * controllers answer 409 with the current question, who saved it and when,
 * and the field groups in which it differs from the refused save; the
 * composer lets the user pick one of the two versions (no merging).
 */
class EditConflictException extends ConflictException {
    /**
     * @param list<string> $fields DeckService::EDIT_FIELDS that differ
     */
    public function __construct(
        string $message,
        public readonly Poll $current,
        public readonly ?string $updatedBy,
        public readonly array $fields,
    ) {
        parent::__construct($message);
    }

    /** @param array<string,mixed> $view the current question as the caller sees it */
    public function body(array $view): array {
        return [
            'conflict' => true,
            'message' => $this->getMessage(),
            'current' => $view,
            'updatedBy' => $this->updatedBy,
            'updatedAt' => $this->current->getUpdatedAt(),
            'fields' => $this->fields,
        ];
    }
}
