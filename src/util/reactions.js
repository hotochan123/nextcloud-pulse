/**
 * SPDX-FileCopyrightText: 2026 hotochan123
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/*
 * Live reactions: pure helpers shared by phone, desk and projector.
 */

/**
 * The reactions in the order of the phone's bar; the same keys and order as
 * ReactionService::KINDS on the server.
 */
export const REACTIONS = [
	{ kind: 'heart', emoji: '❤️' },
	{ kind: 'like', emoji: '👍' },
	{ kind: 'question', emoji: '❓' },
	{ kind: 'slower', emoji: '🐢' },
	{ kind: 'laugh', emoji: '😂' },
	{ kind: 'clap', emoji: '👏' },
]

/** At most this many emojis of one kind per update rise on the projector. */
export const PER_KIND = 5
/** At most this many emojis rise at the same time. */
export const MAX_FLYING = 12

/**
 * The emojis that rise for one update of the counts. The first update after
 * loading (prev null) is only the baseline; a count that went down (the room
 * was emptied) is a new baseline as well.
 * @param {Object<string,number>|null} prev the counts seen before
 * @param {Object<string,number>|null} next the counts now
 * @param {number} flying how many emojis are rising right now
 * @return {string[]} the kinds to let rise, in bar order, kinds taking turns
 */
export function risePlan(prev, next, flying = 0) {
	if (!prev || !next) return []
	const left = Math.max(0, MAX_FLYING - flying)
	const want = REACTIONS.map(({ kind }) => {
		const d = (Number(next[kind]) || 0) - (Number(prev[kind]) || 0)
		return { kind, n: d > 0 ? Math.min(d, PER_KIND) : 0 }
	})
	const out = []
	// round-robin so that a burst of one kind leaves room for the others
	for (let round = 0; round < PER_KIND && out.length < left; round++) {
		for (const w of want) {
			if (round < w.n && out.length < left) out.push(w.kind)
		}
	}
	return out
}

/** Two emojis started one after the other keep at least this share of the width apart. */
export const MIN_GAP = 0.12

/**
 * Where an emoji starts to rise on the projector: a share of the usable width,
 * uniform in [0, 1]. Too close to the emoji started just before (prev), it is
 * drawn once more, so a burst spreads over the picture instead of stacking.
 * @param {function(): number} [random] random number in [0, 1)
 * @param {number|null} [prev] where the emoji before started
 * @return {number} in [0, 1]
 */
export function riseX(random = Math.random, prev = null) {
	const draw = () => {
		const x = Number(random())
		if (Number.isNaN(x)) return 0.5
		return Math.min(1, Math.max(0, x))
	}
	const x = draw()
	return prev !== null && Math.abs(x - prev) < MIN_GAP ? draw() : x
}

/** The kinds that can raise a hint on the desk (ReactionService::HINT_KINDS). */
export const HINT_KINDS = ['question', 'slower']

/**
 * Which desk hints show. The server sends a hint for each kind of HINT_KINDS
 * that at least five people hold; "OK" remembers the count it hid
 * (dismissed[kind]). A hidden hint shows again once more people hold the kind
 * than at "OK"; once the kind is below five, "OK" is forgotten, so a new rise
 * to five shows it again.
 * @param {Array<{kind: string, count: number}>|null} hints from the server
 * @param {Object<string, number>|null} dismissed kind → count at "OK"
 * @return {{show: Array<{kind: string, count: number}>, dismissed: Object<string, number>}}
 */
export function hintView(hints, dismissed) {
	const now = {}
	for (const h of Array.isArray(hints) ? hints : []) {
		if (h && HINT_KINDS.includes(h.kind) && Number.isInteger(h.count) && h.count > 0) now[h.kind] = h.count
	}
	const show = []
	const left = {}
	for (const kind of HINT_KINDS) {
		if (!(kind in now)) continue
		const at = dismissed && Number.isInteger(dismissed[kind]) ? dismissed[kind] : null
		if (at !== null && now[kind] <= at) {
			left[kind] = at
		} else {
			show.push({ kind, count: now[kind] })
		}
	}
	return { show, dismissed: left }
}
