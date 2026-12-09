<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Service;

use OCP\IL10N;

/**
 * Formatting for the CSV exports. Static, so that the moderated and the
 * self-paced export write the same file format, numbers and labels.
 */
class CsvFormat {
    /**
     * The CSV file of an export, one line per row. `;`-separated + UTF-8
     * BOM → opens correctly in Excel, umlauts included. Quotes doubled as
     * per RFC 4180, without backslash escaping (the way Excel reads it; PHP
     * 8.4 wants the escape character stated explicitly).
     *
     * Every text cell is defused against formulas here (cell()), not only
     * the audience's: question and option texts come from colleagues with
     * "Also edit", imported decks and AI drafts too. A formatted number
     * (number(), "-1.234,5") stays a number.
     *
     * @param iterable<list<int|string>> $rows
     */
    public static function document(iterable $rows): string {
        $fh = fopen('php://temp', 'r+');
        foreach ($rows as $row) {
            $row = array_map(static fn (int|string $v): int|string => is_string($v) && !self::isNumber($v) ? self::cell($v) : $v, $row);
            fputcsv($fh, $row, ';', '"', '');
        }
        rewind($fh);
        $csv = stream_get_contents($fh);
        fclose($fh);
        return "\xEF\xBB\xBF" . $csv; // UTF-8 BOM
    }

    /**
     * Formats a number for the export in the export's language. Without
     * this the German export writes a dot and Excel reads the column as
     * text (and the English export a comma, the other way round).
     */
    public static function number(float|int|string $v, string $locale): string {
        $n = (float)$v;
        if (class_exists(\NumberFormatter::class)) {
            $formatted = (new \NumberFormatter($locale, \NumberFormatter::DECIMAL))->format($n);
            if ($formatted !== false) {
                return $formatted;
            }
        }
        return (string)$n;
    }

    /**
     * Free text from the audience (names, free-text answers, words) for the
     * CSV: if it starts like a formula, prefix an apostrophe — otherwise
     * Excel would run "=HYPERLINK(…)" from a player name when opening the file.
     */
    public static function cell(string $s): string {
        return preg_match('/^[=+\-@\t\r\n\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]/u', $s) === 1 ? "'" . $s : $s;
    }

    /**
     * A number as number() writes it in any locale: sign, digits and group
     * or decimal marks only, or a point "X / Y" of two. Excel reads it as
     * text or a value, never as a formula.
     */
    private static function isNumber(string $s): bool {
        $mark = '[\p{Nd} \x{00A0}\x{202F}\x{2019}\'.,\x{066B}\x{066C}]';
        $one = '[+-]?' . $mark . '*\p{Nd}' . $mark . '*%?';
        return preg_match('/^' . $one . '(?: \/ ' . $one . ')?$/u', $s) === 1;
    }

    /** Readable name of a question type for the "Type" column. */
    public static function typeLabel(string $type, IL10N $l10n): string {
        return match ($type) {
            'words' => $l10n->t('Word cloud'),
            'scale' => $l10n->t('Scale'),
            'rank' => $l10n->t('Ranking'),
            'match' => $l10n->t('Matching'),
            'truefalse' => $l10n->t('True/False'),
            'multi' => $l10n->t('Multiple answers'),
            'number' => $l10n->t('Number guess'),
            'text' => $l10n->t('Free text'),
            default => $l10n->t('Multiple choice'),
        };
    }
}
