<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Service;

/** Sharing is switched off for the owner's account (Nextcloud's sharing settings); a 403. */
class SharingDisabledException extends \RuntimeException {
}
