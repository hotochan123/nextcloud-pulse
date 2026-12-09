<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\AppFramework\Db\TTransactional;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<Poll>
 */
class PollMapper extends QBMapper {
    use TTransactional;

    /**
     * Type of the rows that hold audience questions (QaService). They share
     * this table with the deck but are never part of it: find, findForUpdate,
     * findByRoom, countByRoom and nextPosition leave them out, only the *Qa*
     * methods read them. So no deck route can reach one by its id.
     */
    public const QA_TYPE = 'qa';

    /**
     * Type of the one row per room that holds the live reactions
     * (ReactionService); its votes are one row per phone with the counts.
     * Left out of every deck query like QA_TYPE; only findRx reads it.
     */
    public const RX_TYPE = 'rx';

    public function __construct(IDBConnection $db) {
        parent::__construct($db, 'pulse_polls', Poll::class);
    }

    /** WHERE part that keeps audience questions and the reaction row out of a deck query. */
    private function deckOnly(IQueryBuilder $qb): string {
        return (string)$qb->expr()->notIn('type', $qb->createNamedParameter([self::QA_TYPE, self::RX_TYPE], IQueryBuilder::PARAM_STR_ARRAY));
    }

    /**
     * The room's reaction rows, oldest first. ReactionService keeps it at one;
     * a list, so that the cleanup also removes any second one.
     *
     * @return Poll[]
     */
    public function findRx(int $roomId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('room_id', $qb->createNamedParameter($roomId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('type', $qb->createNamedParameter(self::RX_TYPE)))
            ->orderBy('id', 'ASC');
        return $this->findEntities($qb);
    }

    /**
     * One audience question by id.
     *
     * @throws DoesNotExistException also for a deck question
     */
    public function findQa(int $id): Poll {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('type', $qb->createNamedParameter(self::QA_TYPE)));
        return $this->findEntity($qb);
    }

    /**
     * A room's audience questions, oldest first.
     *
     * @return Poll[]
     */
    public function findQaByRoom(int $roomId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('room_id', $qb->createNamedParameter($roomId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('type', $qb->createNamedParameter(self::QA_TYPE)))
            ->orderBy('id', 'ASC');
        return $this->findEntities($qb);
    }

    /**
     * QBMapper offers no generic find($id) (only the old, deprecated
     * Mapper did) — hence spelled out here.
     *
     * @throws DoesNotExistException
     */
    public function find(int $id): Poll {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($this->deckOnly($qb));
        return $this->findEntity($qb);
    }

    /**
     * Like find(), but read with a lock (SELECT … FOR UPDATE): if the moderator
     * is grading right now (VoteService::gradeTextAnswer holds the row until the
     * commit), the query waits and then sees their answer key.
     * Without a transaction the lock only applies to this one query. SQLite: without
     * FOR UPDATE (like RoomMapper::lockForUpdate).
     *
     * @throws DoesNotExistException
     */
    public function findForUpdate(int $id): Poll {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($this->deckOnly($qb));
        if ($this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
            $qb->forUpdate();
        }
        return $this->findEntity($qb);
    }

    /**
     * A room's deck in order (position, then ID as tiebreaker).
     *
     * @return Poll[]
     */
    public function findByRoom(int $roomId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('room_id', $qb->createNamedParameter($roomId, IQueryBuilder::PARAM_INT)))
            ->andWhere($this->deckOnly($qb))
            ->orderBy('position', 'ASC')
            ->addOrderBy('id', 'ASC');
        return $this->findEntities($qb);
    }

    public function countByRoom(int $roomId): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('*', 'c'))
            ->from($this->getTableName())
            ->where($qb->expr()->eq('room_id', $qb->createNamedParameter($roomId, IQueryBuilder::PARAM_INT)))
            ->andWhere($this->deckOnly($qb));
        $result = $qb->executeQuery();
        $count = (int)$result->fetchOne();
        $result->closeCursor();
        return $count;
    }

    public function setPosition(int $pollId, int $position): void {
        $qb = $this->db->getQueryBuilder();
        $qb->update($this->getTableName())
            ->set('position', $qb->createNamedParameter($position, IQueryBuilder::PARAM_INT))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($pollId, IQueryBuilder::PARAM_INT)));
        $qb->executeStatement();
    }

    /** Next free position in the deck (max+1, safe against gaps from deletions). */
    public function nextPosition(int $roomId): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->max('position'))
            ->from($this->getTableName())
            ->where($qb->expr()->eq('room_id', $qb->createNamedParameter($roomId, IQueryBuilder::PARAM_INT)))
            ->andWhere($this->deckOnly($qb));
        $result = $qb->executeQuery();
        $max = $result->fetchOne();
        $result->closeCursor();
        return $max === null ? 0 : ((int)$max + 1);
    }

    public function markEnded(int $pollId): void {
        $this->setStatus($pollId, 'ended');
    }

    /**
     * Undo the quiz end: every other 'ended' question of the room becomes
     * a revealed one ('locked') again. Once a question starts anew, the
     * earlier final standings are over.
     */
    public function unmarkEnded(int $roomId, int $exceptPollId): void {
        $qb = $this->db->getQueryBuilder();
        $qb->update($this->getTableName())
            ->set('status', $qb->createNamedParameter('locked'))
            ->where($qb->expr()->eq('room_id', $qb->createNamedParameter($roomId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('ended')))
            ->andWhere($qb->expr()->neq('id', $qb->createNamedParameter($exceptPollId, IQueryBuilder::PARAM_INT)));
        $qb->executeStatement();
    }

    /** 'active' | 'locked' | 'ended' */
    public function setStatus(int $pollId, string $status): void {
        $qb = $this->db->getQueryBuilder();
        $qb->update($this->getTableName())
            ->set('status', $qb->createNamedParameter($status))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($pollId, IQueryBuilder::PARAM_INT)));
        $qb->executeStatement();
    }

    /**
     * Save an edit of a question only if it still has version $base, and
     * give it $base + 1 (DeckService::updatePoll; the caller has set it on
     * $poll). Taking the version and writing the content are one transaction:
     * of two saves that loaded the same version exactly one gets it, and the
     * other one, waiting on the row, reads the winner's content afterwards,
     * never the old one. null = someone else saved in between (or the
     * question is gone); nothing written.
     */
    public function updateAtVersion(Poll $poll, int $base): ?Poll {
        return $this->atomic(function () use ($poll, $base): ?Poll {
            if (!$this->claimVersion($poll->getId(), $base)) {
                return null;
            }
            return $this->update($poll);
        }, $this->db);
    }

    /**
     * Take the next edit version of a question, but only if it still has
     * $version: one statement (updateAtVersion). false = someone else saved
     * in between (or the question is gone).
     */
    public function claimVersion(int $pollId, int $version): bool {
        $qb = $this->db->getQueryBuilder();
        $qb->update($this->getTableName())
            ->set('version', $qb->createNamedParameter($version + 1, IQueryBuilder::PARAM_INT))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($pollId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('version', $qb->createNamedParameter($version, IQueryBuilder::PARAM_INT)));
        return $qb->executeStatement() === 1;
    }

    /** A deleted account leaves no id behind in the edit stamps. */
    public function forgetEditor(string $uid): void {
        $qb = $this->db->getQueryBuilder();
        $qb->update($this->getTableName())
            ->set('updated_by', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
            ->where($qb->expr()->eq('updated_by', $qb->createNamedParameter($uid)));
        $qb->executeStatement();
    }
}
