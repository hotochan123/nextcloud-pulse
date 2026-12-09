<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Service;

use OCA\Pulse\Db\PollMapper;
use OCA\Pulse\Db\VoteMapper;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IMemcache;

/**
 * Change stamp of a room's audience questions (QaService), for the adaptive
 * polling of the phones' tab "Questions", the desk and the projector.
 *
 * Works like VoteMapper::changeStamp: a random generation per room in the
 * shared cache; every write removes it after its commit (changed()), the
 * next poll seeds a new one. A write inside a transaction that is still open
 * sets a marker that hands the stamp to the exact fingerprint (exact())
 * until well after the commit. Without a shared cache it is always the exact
 * fingerprint.
 */
class QaStamp {
    private const GEN_KEY = 'gen:';
    private const TX_KEY = 'tx:';
    private const GEN_TTL = 86400;
    private const TX_TTL = 120;

    private IMemcache|false|null $cache = null;

    public function __construct(
        private PollMapper $pollMapper,
        private VoteMapper $voteMapper,
        private ICacheFactory $cacheFactory,
        private IDBConnection $db,
    ) {
    }

    public function stamp(int $roomId): string {
        $cache = $this->cache();
        if ($cache !== null) {
            try {
                $gen = $cache->get(self::GEN_KEY . $roomId);
                if (!is_string($gen) || $gen === '') {
                    $seed = bin2hex(random_bytes(8));
                    $gen = $cache->add(self::GEN_KEY . $roomId, $seed, self::GEN_TTL)
                        ? $seed
                        : $cache->get(self::GEN_KEY . $roomId);
                }
                if (is_string($gen) && $gen !== '' && $cache->get(self::TX_KEY . $roomId) === null) {
                    return 'g' . $gen;
                }
            } catch (\Throwable) {
                // exact stamp below
            }
        }
        return $this->exact($roomId);
    }

    /** Exact fingerprint over the questions and their row counts. */
    public function exact(int $roomId): string {
        $polls = $this->pollMapper->findQaByRoom($roomId);
        $counts = $this->voteMapper->countByPolls(array_map(static fn ($p): int => $p->getId(), $polls));
        $buf = '';
        foreach ($polls as $p) {
            $buf .= $p->getId() . ':' . $p->getStatus() . ':' . crc32($p->getQuestion()) . ':' . crc32($p->getOptions())
                . ':' . ($counts[$p->getId()] ?? 0) . "\n";
        }
        return 'c' . crc32($buf);
    }

    /**
     * After a write to the room's audience questions or their votes. Inside
     * a transaction: the exact stamp takes over until after the commit.
     */
    public function changed(int $roomId): void {
        $cache = $this->cache();
        if ($cache === null) {
            return;
        }
        try {
            if ($this->db->inTransaction()) {
                $cache->set(self::TX_KEY . $roomId, 1, self::TX_TTL);
            }
            $cache->remove(self::GEN_KEY . $roomId);
        } catch (\Throwable) {
            // a cache outage: pollers fall back to the exact stamp
        }
    }

    private function cache(): ?IMemcache {
        if ($this->cache === null) {
            $this->cache = false;
            try {
                if ($this->cacheFactory->isAvailable()) {
                    $cache = $this->cacheFactory->createDistributed('pulse-qa/');
                    if ($cache instanceof IMemcache) {
                        $this->cache = $cache;
                    }
                }
            } catch (\Throwable) {
                // stays false
            }
        }
        return $this->cache === false ? null : $this->cache;
    }
}
