<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Edit stamp per question (DeckService::updatePoll): `version` counts the
 * saved edits, `updated_by` and `updated_at` say who saved last and when.
 * A save that sends an older version is refused with 409, so two people
 * editing the same question of a shared deck no longer overwrite each other
 * unnoticed. Existing questions start at version 0 without an editor.
 *
 * Caution: once this version has run it is recorded in the `migrations`
 * table. Every further column change belongs in a NEW Version… class.
 */
class Version000000Date20261207120000 extends SimpleMigrationStep {

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if (!$schema->hasTable('pulse_polls')) {
            return null;
        }
        $table = $schema->getTable('pulse_polls');
        $changed = false;
        if (!$table->hasColumn('version')) {
            $table->addColumn('version', Types::INTEGER, ['notnull' => true, 'default' => 0]);
            $changed = true;
        }
        if (!$table->hasColumn('updated_by')) {
            $table->addColumn('updated_by', Types::STRING, ['notnull' => false, 'length' => 64]);
            $changed = true;
        }
        if (!$table->hasColumn('updated_at')) {
            $table->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $changed = true;
        }
        return $changed ? $schema : null;
    }
}
