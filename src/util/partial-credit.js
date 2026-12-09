/**
 * SPDX-FileCopyrightText: 2026 hotochan123
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/*
 * Pulse: partial credit of a quiz answer (multiple answers, ordering,
 * matching with the switch "Partial credit"). The server stores the share
 * (0…1) of a partly right answer; these helpers turn it into what the phone,
 * the projector and the desk show. Pure functions, runnable under plain
 * `node` (dev/unit/partial-credit.test.mjs).
 */
import { t } from './l10n.js'

/** Question types the switch "Partial credit" applies to (Poll::PARTIAL_TYPES). */
export const PARTIAL_TYPES = ['multi', 'rank', 'match']

/**
 * The share of a partly right answer in whole percent (1…99), or null when the
 * answer is not partly right (no share, nothing right, or all right). Kept off
 * 0 and 100 so "partly right" never reads as all or nothing.
 */
export function partlyPercent(share) {
	if (typeof share !== 'number' || !isFinite(share) || share <= 0 || share >= 1) return null
	return Math.min(99, Math.max(1, Math.round(share * 100)))
}

/** "Partly right – 60 %", or '' when the answer is not partly right. */
export function partlyRightText(share) {
	const percent = partlyPercent(share)
	return percent === null ? '' : t('pulse', 'Partly right – {percent} %', { percent })
}

/**
 * The summary line of a partial-credit question after the reveal (tally
 * field `credit`), or '' without one.
 */
export function creditLine(credit) {
	if (!credit || typeof credit !== 'object') return ''
	const num = (v) => (Number.isFinite(Number(v)) ? Math.max(0, Math.round(Number(v))) : 0)
	return t('pulse', '{full} right · {partial} partly right – average {average} %', {
		full: num(credit.full), partial: num(credit.partial), average: Math.min(100, num(credit.average)),
	})
}
