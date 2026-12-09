<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Service;

/**
 * Vote refused because the running question has used up its AI checks for
 * this minute (Limits::AI_CHECKS_PER_MINUTE, ModerationService::admit).
 *
 * An InvalidArgumentException, so a caller that only knows those still
 * answers 400 with the message; the vote endpoint answers 429.
 */
class AiBusyException extends \InvalidArgumentException {
}
