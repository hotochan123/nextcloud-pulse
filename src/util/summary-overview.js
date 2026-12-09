/**
 * SPDX-FileCopyrightText: 2026 hotochan123
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/*
 * The numbers of the summary's overview: the tiles on top and the value of
 * each jump mark. Pure, so they are testable without a browser. A value the
 * server does not give stays empty ("–"), it is never estimated.
 */

/** Open free-text answer groups of one question (neither accepted nor rejected). */
export function openAnswers(results) {
	if (!results || results.type !== 'text' || !Array.isArray(results.answers)) return 0
	return results.answers.filter((a) => a.status !== 'accepted' && a.status !== 'rejected').length
}

/**
 * "To be graded": the open free-text answer groups of all questions, and the
 * index of the first question that has some (-1 without).
 * @param {Array<{results: object}>} summary
 * @return {{count: number, first: number}}
 */
export function toGrade(summary) {
	let count = 0
	let first = -1
	;(Array.isArray(summary) ? summary : []).forEach((item, i) => {
		const n = openAnswers(item && item.results)
		if (n > 0 && first < 0) first = i
		count += n
	})
	return { count, first }
}

/**
 * The value of a jump mark: open answers first (a task), then the share of
 * full marks in whole percent, else none.
 * @return {{kind: 'open', count: number} | {kind: 'percent', percent: number} | {kind: 'none'}}
 */
export function questionRate(results) {
	const open = openAnswers(results)
	if (open > 0) return { kind: 'open', count: open }
	const right = results ? results.fullyCorrect : null
	const total = results ? results.total : 0
	if (typeof right !== 'number' || !(total > 0)) return { kind: 'none' }
	return { kind: 'percent', percent: Math.round(right / total * 100) }
}

/**
 * "First place" of a quiz: the score of rank 1 and everyone on it.
 * @param {Array<{rank: number, nickname: string, score: number}>} rows the leaderboard, best first
 * @return {{score: number, names: string[]} | null} null without a leaderboard
 */
export function firstPlace(rows) {
	const list = Array.isArray(rows) ? rows : []
	if (!list.length) return null
	const top = list.filter((r) => r.rank === list[0].rank)
	return { score: top[0].score, names: top.map((r) => r.nickname) }
}

/**
 * "Most chosen" of a poll: the option with the most votes over all choice
 * questions. A tie goes to the earlier question, then the earlier option.
 * @return {{label: string, count: number, question: number} | null} question is 1-based; null without votes
 */
export function mostChosen(summary) {
	let best = null
	;(Array.isArray(summary) ? summary : []).forEach((item, i) => {
		const r = item && item.results
		if (!r || r.type !== 'choice' || !Array.isArray(r.results)) return
		for (const opt of r.results) {
			if (opt.count > 0 && (!best || opt.count > best.count)) best = { label: String(opt.label ?? ''), count: opt.count, question: i + 1 }
		}
	})
	return best
}

/** How many characters of a question a jump mark shows; the block below shows it whole. */
export const TOC_CHARS = 80

/**
 * The label of a jump mark: the question, cut after TOC_CHARS characters
 * (code points, so no emoji is split) with "…". A jump mark is an index
 * entry, not the place that shows the question.
 */
export function tocLabel(question) {
	const chars = Array.from(String(question ?? '').replace(/\s+/g, ' ').trim())
	return chars.length > TOC_CHARS ? chars.slice(0, TOC_CHARS).join('').trimEnd() + '…' : chars.join('')
}
