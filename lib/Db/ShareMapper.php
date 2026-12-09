<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<Share>
 */
class ShareMapper extends QBMapper {
    public function __construct(IDBConnection $db) {
        parent::__construct($db, 'pulse_shares', Share::class);
    }

    /** @return list<Share> the room's shares, oldest first */
    public function findByRoom(int $roomId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('room_id', $qb->createNamedParameter($roomId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC');
        return $this->findEntities($qb);
    }

    /** @throws DoesNotExistException */
    public function findInRoom(int $roomId, int $id): Share {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('room_id', $qb->createNamedParameter($roomId, IQueryBuilder::PARAM_INT)));
        return $this->findEntity($qb);
    }

    /** @throws DoesNotExistException */
    public function findTarget(int $roomId, int $type, string $with): Share {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('room_id', $qb->createNamedParameter($roomId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('share_type', $qb->createNamedParameter($type, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('share_with', $qb->createNamedParameter($with)));
        return $this->findEntity($qb);
    }

    /**
     * Shares that reach one account: to the user itself or to one of its groups.
     *
     * @param list<string> $groupIds
     * @return list<Share>
     */
    public function findForUser(string $uid, array $groupIds): array {
        $qb = $this->db->getQueryBuilder();
        $or = [$qb->expr()->andX(
            $qb->expr()->eq('share_type', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)),
            $qb->expr()->eq('share_with', $qb->createNamedParameter($uid)),
        )];
        foreach (array_chunk($groupIds, 500) as $chunk) {
            $or[] = $qb->expr()->andX(
                $qb->expr()->eq('share_type', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)),
                $qb->expr()->in('share_with', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)),
            );
        }
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->orX(...$or))
            ->orderBy('id', 'ASC');
        return $this->findEntities($qb);
    }

    /**
     * Number of shares per room, for the room list.
     *
     * @param list<int> $roomIds
     * @return array<int, int> room id => count (rooms without shares are missing)
     */
    public function countByRooms(array $roomIds): array {
        $out = [];
        foreach (array_chunk($roomIds, 500) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('room_id')
                ->selectAlias($qb->func()->count('*'), 'c')
                ->from($this->getTableName())
                ->where($qb->expr()->in('room_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                ->groupBy('room_id');
            $res = $qb->executeQuery();
            while ($row = $res->fetch()) {
                $out[(int)$row['room_id']] = (int)$row['c'];
            }
            $res->closeCursor();
        }
        return $out;
    }

    public function deleteByRoom(int $roomId): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete($this->getTableName())
            ->where($qb->expr()->eq('room_id', $qb->createNamedParameter($roomId, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
    }

    /**
     * Every share target, once each.
     *
     * @return list<array{0: int, 1: string}> share type, user or group ID
     */
    public function findTargets(): array {
        $qb = $this->db->getQueryBuilder();
        $qb->selectDistinct(['share_type', 'share_with'])->from($this->getTableName());
        $result = $qb->executeQuery();
        $out = [];
        while ($row = $result->fetch()) {
            $out[] = [(int)$row['share_type'], (string)$row['share_with']];
        }
        $result->closeCursor();
        return $out;
    }

    /** Delete every share to one user (type 0) or one group (type 1). */
    public function deleteTarget(int $type, string $with): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete($this->getTableName())
            ->where($qb->expr()->eq('share_type', $qb->createNamedParameter($type, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('share_with', $qb->createNamedParameter($with)))
            ->executeStatement();
    }
}
