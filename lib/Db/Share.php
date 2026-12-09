<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A room shared with a Nextcloud user or group (ShareService): the
 * colleague may use and copy its deck, or also edit the questions. Never
 * the room's results, players or code.
 *
 * @method int getRoomId()
 * @method void setRoomId(int $roomId)
 * @method int getShareType()
 * @method void setShareType(int $shareType)
 * @method string getShareWith()
 * @method void setShareWith(string $shareWith)
 * @method string getPermission()
 * @method void setPermission(string $permission)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class Share extends Entity {
    protected $roomId = 0;
    protected $shareType = 0;      // ShareService::TYPE_USER | TYPE_GROUP
    protected $shareWith = '';     // user id or group id
    protected $permission = 'use'; // ShareService::PERM_USE | PERM_EDIT
    protected $createdAt = 0;

    public function __construct() {
        $this->addType('roomId', 'integer');
        $this->addType('shareType', 'integer');
        $this->addType('createdAt', 'integer');
    }
}
