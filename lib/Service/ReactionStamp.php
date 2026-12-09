<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Service;

use OCA\Pulse\Db\PollMapper;
use OCA\Pulse\Db\VoteMapper;
use OCP\ICacheFactory;
use OCP\IMemcache;

/**
 * Change stamp of a room's live reactions (ReactionService), for the
 * adaptive polling of the projector and the desk.
 *
 * Works like QaStamp: a random generation per room in the shared cache;
 * every reaction removes it (changed()), the next poll seeds a new one.
 * Reactions are written outside a transaction, so no marker for an open
 * one is needed. Without a shared cache it is the exact fingerprint of
 * the reaction rows.
 */
class ReactionStamp {
    private const GEN_KEY = 'gen:';
    private const GEN_TTL = 86400;

    private IMemcache|false|null $cache = null;

    public function __construct(
        private PollMapper $pollMapper,
        private VoteMapper $voteMapper,
        private ICacheFactory $cacheFactory,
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
                if (is_string($gen) && $gen !== '') {
                    return 'g' . $gen;
                }
            } catch (\Throwable) {
                // exact stamp below
            }
        }
        return $this->exact($roomId);
    }

    /** Exact fingerprint over the reaction rows of the room. */
    public function exact(int $roomId): string {
        $ids = array_map(static fn ($p): int => $p->getId(), $this->pollMapper->findRx($roomId));
        $buf = '';
        foreach ($this->voteMapper->findByPolls($ids) as $vote) {
            $buf .= $vote->getId() . ':' . crc32($vote->getPayload()) . "\n";
        }
        return 'c' . crc32(implode(',', $ids) . "\n" . $buf);
    }

    /** After a reaction, or after the room's reactions were deleted. */
    public function changed(int $roomId): void {
        $cache = $this->cache();
        if ($cache === null) {
            return;
        }
        try {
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
                    $cache = $this->cacheFactory->createDistributed('pulse-rx/');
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
