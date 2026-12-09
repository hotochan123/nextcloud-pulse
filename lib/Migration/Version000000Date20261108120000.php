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
 * Sharing a deck with colleagues (ShareService): one row per room and
 * target (a user or a group) with its right, "use" or "edit".
 * UNIQUE(room_id, share_type, share_with): sharing again only changes the
 * right. The second index serves "shared with me" (WHERE share_type = ?
 * AND share_with IN (…)) and the cleanup of a deleted account or group.
 *
 * Caution: once this version has run it is recorded in the `migrations`
 * table. Every further column change belongs in a NEW Version… class.
 */
class Version000000Date20261108120000 extends SimpleMigrationStep {

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();

        if ($schema->hasTable('pulse_shares')) {
            return null;
        }
        $table = $schema->createTable('pulse_shares');
        $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
        $table->addColumn('room_id', Types::BIGINT, ['notnull' => true]);
        $table->addColumn('share_type', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
        $table->addColumn('share_with', Types::STRING, ['notnull' => true, 'length' => 64]);
        $table->addColumn('permission', Types::STRING, ['notnull' => true, 'length' => 8, 'default' => 'use']);
        $table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['room_id', 'share_type', 'share_with'], 'pulse_shares_unique_idx');
        $table->addIndex(['share_type', 'share_with'], 'pulse_shares_with_idx');
        return $schema;
    }
}
