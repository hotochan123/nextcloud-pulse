<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Service;

use OCA\Pulse\AppInfo\Application;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Config\IUserConfig;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IL10N;

/**
 * The admin's rules for AI in Pulse, in one place:
 *
 * - the switch "Allow AI in Pulse" (app config ai_enabled, default on): off
 *   means no AI anywhere in Pulse, every feature asks enabled() through
 *   AiDraftService::available, ModerationService::aiAvailable and aiHelp;
 * - a daily limit per account (app config ai_daily_limit, default 30,
 *   0–1000) for the AI tasks a moderator starts; the automatic check of
 *   answers for the projector is not counted. Counted in the user value
 *   ai_day = "YYYY-MM-DD:n" (server time zone). claimDaily checks and counts
 *   in one step under a short lock in the locking cache, so starts at the
 *   same moment cannot all pass; without a locking cache it is approximate
 *   like the other limits;
 * - the notice an account confirms once before its first AI use (user
 *   value ai_notice = '1').
 */
class AiPolicy {
    public const KEY_ENABLED = 'ai_enabled';
    public const KEY_DAILY = 'ai_daily_limit';
    public const PREF_NOTICE = 'ai_notice';
    public const PREF_DAY = 'ai_day';
    public const DAILY_DEFAULT = 30;
    public const DAILY_MAX = 1000;

    public function __construct(
        private IAppConfig $appConfig,
        private IConfig $config,
        private ITimeFactory $timeFactory,
        private IL10N $l10n,
        private ?ICacheFactory $cacheFactory = null,
        private ?IUserConfig $userConfig = null,
    ) {
    }

    /** The admin allows AI in Pulse. */
    public function enabled(): bool {
        try {
            return $this->appConfig->getValueString(Application::APP_ID, self::KEY_ENABLED, '1') !== '0';
        } catch (\Throwable) {
            return true;
        }
    }

    /** AI tasks per account and day, 0–1000. */
    public function dailyLimit(): int {
        try {
            $raw = $this->appConfig->getValueString(Application::APP_ID, self::KEY_DAILY, '');
        } catch (\Throwable) {
            return self::DAILY_DEFAULT;
        }
        $n = self::wholeNumber($raw);
        if ($n === null) {
            return self::DAILY_DEFAULT;
        }
        return max(0, min(self::DAILY_MAX, $n));
    }

    /**
     * @param mixed $limit an integer 0–1000 (a digit string counts)
     * @throws \InvalidArgumentException anything else; nothing is stored then
     */
    public function setSettings(bool $enabled, mixed $limit): void {
        $n = self::wholeNumber($limit);
        if ($n === null || $n < 0 || $n > self::DAILY_MAX) {
            throw new \InvalidArgumentException($this->l10n->t('Enter a whole number from 0 to %d.', [self::DAILY_MAX]));
        }
        $this->appConfig->setValueString(Application::APP_ID, self::KEY_ENABLED, $enabled ? '1' : '0');
        $this->appConfig->setValueString(Application::APP_ID, self::KEY_DAILY, (string)$n);
    }

    public function noticeConfirmed(string $uid): bool {
        return $uid !== '' && $this->config->getUserValue($uid, Application::APP_ID, self::PREF_NOTICE, '') === '1';
    }

    public function confirmNotice(string $uid): void {
        if ($uid !== '') {
            $this->config->setUserValue($uid, Application::APP_ID, self::PREF_NOTICE, '1');
        }
    }

    /** @throws AiDraftException 409 (notice: true) while the notice is not confirmed */
    public function assertNotice(string $uid): void {
        if (!$this->noticeConfirmed($uid)) {
            throw new AiDraftException($this->l10n->t('Please confirm the AI notice first.'), 409, ['notice' => true]);
        }
    }

    /** AI tasks this account started today. */
    public function usedToday(string $uid): int {
        $raw = $this->config->getUserValue($uid, Application::APP_ID, self::PREF_DAY, '');
        if (!is_string($raw) || !preg_match('/^(\d{4}-\d{2}-\d{2}):(\d{1,9})$/', $raw, $m) || $m[1] !== $this->today()) {
            return 0;
        }
        return (int)$m[2];
    }

    /** @throws AiDraftException 429 once today's tasks reached the limit */
    public function assertDaily(string $uid): void {
        $limit = $this->dailyLimit();
        if ($this->usedToday($uid) >= $limit) {
            throw new AiDraftException($this->l10n->n(
                'You have used all %n AI request for today. The limit resets tomorrow.',
                'You have used all %n AI requests for today. The limit resets tomorrow.',
                $limit,
            ), 429);
        }
    }

    /** One more AI task started by this account today. */
    public function countDaily(string $uid): void {
        $this->config->setUserValue($uid, Application::APP_ID, self::PREF_DAY, $this->today() . ':' . ($this->usedToday($uid) + 1));
    }

    /**
     * Count one AI task against today's limit, or refuse: checked and counted
     * in one step, so parallel starts cannot all pass a check that read the
     * same count. Before scheduling; refundDaily when it never got scheduled.
     *
     * @throws AiDraftException 429 once today's tasks reached the limit
     */
    public function claimDaily(string $uid): void {
        $this->locked($uid, function () use ($uid): void {
            $this->assertDaily($uid);
            $this->countDaily($uid);
        });
    }

    /** Give back a claimed task that never reached the provider. */
    public function refundDaily(string $uid): void {
        $this->locked($uid, function () use ($uid): void {
            $used = $this->usedToday($uid);
            if ($used > 1) {
                $this->config->setUserValue($uid, Application::APP_ID, self::PREF_DAY, $this->today() . ':' . ($used - 1));
            } elseif ($used === 1) {
                $this->config->deleteUserValue($uid, Application::APP_ID, self::PREF_DAY);
            }
        });
    }

    /**
     * Run $fn alone for this account: a short lock in the locking cache, and
     * the count read fresh (the user config keeps what it read earlier in the
     * request). Without a locking cache Nextcloud hands out one that always
     * grants the lock.
     *
     * @throws AiDraftException 429 when the lock stays taken
     */
    private function locked(string $uid, callable $fn): void {
        $cache = $this->cacheFactory?->createLocking('pulse-ai-day');
        $key = md5($uid);
        for ($try = 0; $cache !== null && !$cache->add($key, 1, 10); $try++) {
            if ($try >= 100) {
                throw new AiDraftException($this->l10n->t('Please try again in a moment.'), 429);
            }
            usleep(20_000);
        }
        try {
            $this->userConfig?->clearCache($uid);
            $fn();
        } finally {
            $cache?->remove($key);
        }
    }

    /** An int, or a string of digits; anything else (decimals, "", bool) null. */
    private static function wholeNumber(mixed $v): ?int {
        if (is_int($v)) {
            return $v;
        }
        if (is_string($v) && preg_match('/^\s*(-?\d{1,9})\s*$/', $v, $m)) {
            return (int)$m[1];
        }
        return null;
    }

    private function today(): string {
        return date('Y-m-d', $this->timeFactory->getTime());
    }
}
