<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Service;

/**
 * A colleague with the right "use" asked to change a shared deck.
 * Reported as 403 "You may use this deck, but not edit it.", like the
 * colleague's editing routes of ShareApiController.
 */
class NotEditorException extends \RuntimeException {
}
