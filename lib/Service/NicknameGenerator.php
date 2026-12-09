<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Service;

use OCA\Pulse\AppInfo\Application;
use OCA\Pulse\Db\Room;
use OCP\IConfig;

/**
 * Generated nicknames: the quiz room's switch "Generated nicknames" and the
 * names it allows ("Eiche 42", "Otter 17", "Maple 63").
 *
 * With the switch on, a phone no longer types its own name: it picks one of
 * three names drawn from the word lists in nickname-words.json (the phone's
 * bundle imports the same file, src/util/nicknames.js) and the server only
 * accepts such names. That keeps offensive names off the leaderboard, which
 * the AI check of answers does not look at.
 *
 * A name is "<word> <number>": a word that names no person (elements and
 * stones, weather, trees, animals; no adjective, so no German gender ending)
 * and a two-digit number, leaving out numbers used as hate codes (88, 18 …).
 * Names only have to be unique within one room.
 *
 * The switch is a preference of the room's owner (like "AI help",
 * ModerationService::PREF), so it needs no column: '1' = on, missing = off.
 */
class NicknameGenerator {

    /** Owner preference key prefix; the room id follows. */
    public const PREF = 'nicknames.';

    /** Languages of the word lists; any other phone language gets English. */
    public const LANGUAGES = ['de', 'en'];

    /** @var ?array<string, list<string>> */
    private static ?array $words = null;

    /** @var ?list<string> */
    private static ?array $numbers = null;

    /** Is the switch on for this room? Polls have no names, so never. */
    public static function enabled(?IConfig $config, Room $room): bool {
        return $config !== null && $room->getMode() === 'quiz'
            && $config->getUserValue($room->getOwnerUid(), Application::APP_ID, self::PREF . $room->getId(), '') === '1';
    }

    public static function set(IConfig $config, Room $room, bool $on): void {
        if ($on) {
            $config->setUserValue($room->getOwnerUid(), Application::APP_ID, self::PREF . $room->getId(), '1');
        } else {
            $config->deleteUserValue($room->getOwnerUid(), Application::APP_ID, self::PREF . $room->getId());
        }
    }

    /**
     * The words of each language (no word is in both lists).
     *
     * @return array<string, list<string>>
     */
    public static function words(): array {
        return self::load()[0];
    }

    /**
     * The numbers a name may end in, as strings ("10" … "99" without the skipped ones).
     *
     * @return list<string>
     */
    public static function numbers(): array {
        return self::load()[1];
    }

    /** @return array{array<string, list<string>>, list<string>} */
    private static function load(): array {
        if (self::$words === null || self::$numbers === null) {
            $data = json_decode((string)file_get_contents(__DIR__ . '/nickname-words.json'), true, 4, JSON_THROW_ON_ERROR);
            $words = [];
            foreach (self::LANGUAGES as $lang) {
                $words[$lang] = array_values(array_map('strval', $data[$lang]['words']));
            }
            $skip = array_map('intval', $data['numbers']['skip']);
            $numbers = [];
            for ($i = (int)$data['numbers']['min']; $i <= (int)$data['numbers']['max']; $i++) {
                if (!in_array($i, $skip, true)) {
                    $numbers[] = (string)$i;
                }
            }
            self::$words = $words;
            self::$numbers = $numbers;
        }
        return [self::$words, self::$numbers];
    }

    /**
     * Is $name exactly "<word> <number>" of the lists? Exact spelling: no
     * folding, so neither a lookalike, a leading zero nor an invisible
     * character gets through (the join cleans the name before it asks).
     */
    public static function isGenerated(#[\SensitiveParameter] string $name): bool {
        $parts = explode(' ', $name);
        if (count($parts) !== 2 || !in_array($parts[1], self::numbers(), true)) {
            return false;
        }
        foreach (self::words() as $list) {
            if (in_array($parts[0], $list, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * $n different names of one language (unknown language: English).
     *
     * @param ?callable(int, int): int $rand random int in [min, max]; default random_int
     * @return list<string>
     */
    public static function suggest(string $lang, int $n = 3, ?callable $rand = null): array {
        $rand ??= random_int(...);
        $words = self::words()[in_array($lang, self::LANGUAGES, true) ? $lang : 'en'];
        $numbers = self::numbers();
        $n = max(0, min($n, count($words) * count($numbers)));
        $out = [];
        while (count($out) < $n) {
            $name = $words[$rand(0, count($words) - 1)] . ' ' . $numbers[$rand(0, count($numbers) - 1)];
            $out[$name] = true;
        }
        return array_keys($out);
    }
}
