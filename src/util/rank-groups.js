/**
 * SPDX-FileCopyrightText: 2026 hotochan123
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/*
 * Ties on the desk's leaderboard as one group ("3 tied") instead of a "shared"
 * chip on each row. Pure, so the cut is testable without a browser.
 */

/**
 * Groups leaderboard rows (sorted by rank) by their rank and cuts the list
 * after the group that reaches `limit` people; a group is never split.
 * @param {Array<{rank: number}>} rows the leaderboard rows, best first
 * @param {number} limit how many people to show at least (Infinity = all)
 * @return {{groups: Array<{rank: number, rows: Array<object>}>, rest: number}} the groups shown and the people behind them
 */
export function rankGroups(rows, limit = Infinity) {
	const list = Array.isArray(rows) ? rows : []
	const groups = []
	for (const row of list) {
		const last = groups[groups.length - 1]
		if (last && last.rank === row.rank) last.rows.push(row)
		else groups.push({ rank: row.rank, rows: [row] })
	}
	const shown = []
	let people = 0
	for (const group of groups) {
		if (people >= limit) break
		shown.push(group)
		people += group.rows.length
	}
	return { groups: shown, rest: list.length - people }
}
