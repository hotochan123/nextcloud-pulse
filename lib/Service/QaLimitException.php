<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Service;

/**
 * An audience question refused because a cap is reached: the phone's
 * questions in this room (QaService::PER_PHONE) or the room's
 * (QaService::PER_ROOM). The public endpoint answers 429.
 */
class QaLimitException extends \InvalidArgumentException {
}
