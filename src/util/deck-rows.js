/**
 * SPDX-FileCopyrightText: 2026 hotochan123
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
// Deck rows: deleting with "Undo" instead of a confirmation, "Insert below",
// and the meta line of a row. Pure logic, the deck editor (Moderator.vue)
// holds the state; dev/unit/deck-rows.test.mjs checks it.

/** How long "Undo" stays offered before the question is really deleted. */
export const UNDO_MS = 10000

/**
 * A delete that waits: start() hides the question at once and runs `commit`
 * after `ms`, unless undo() comes first. Only one waits at a time: a second
 * delete commits the first. flush() commits at once (leaving the deck,
 * closing the tab). pause()/resume() hold the time while the pointer or the
 * focus is on the notice. The timer functions can be replaced for tests.
 *
 * @param {{ ms?: number, commit: (item: object) => any, setTimer?: Function, clearTimer?: Function, now?: () => number }} opts
 */
export function pendingDelete(opts) {
	const ms = opts.ms ?? UNDO_MS
	const setTimer = opts.setTimer || ((fn, d) => setTimeout(fn, d))
	const clearTimer = opts.clearTimer || ((h) => clearTimeout(h))
	const now = opts.now || (() => Date.now())
	let item = null
	let timer = null
	let left = 0
	let since = 0
	const arm = () => {
		since = now()
		timer = setTimer(() => api.flush(), left)
	}
	const disarm = () => {
		if (timer !== null) clearTimer(timer)
		timer = null
	}
	const api = {
		/** The waiting item, or null. */
		get item() { return item },
		start(next) {
			api.flush()
			item = next
			left = ms
			arm()
		},
		/** Take the waiting item back; returns it (null if none). */
		undo() {
			const back = item
			disarm()
			item = null
			return back
		},
		/** Commit the waiting item now; returns what commit returned. */
		flush() {
			if (!item) return undefined
			const gone = item
			disarm()
			item = null
			return opts.commit(gone)
		},
		pause() {
			if (!item || timer === null) return
			disarm()
			left = Math.max(0, left - (now() - since))
		},
		resume() {
			if (!item || timer !== null) return
			arm()
		},
	}
	return api
}

/**
 * The deck as the server sent it, without a question whose delete is still
 * waiting (a reload during the undo time must not bring it back).
 * @param {Array<{id: number}>} polls
 * @param {?{poll: {id: number}}} waiting
 */
export function withoutWaiting(polls, waiting) {
	return waiting ? polls.filter((p) => p.id !== waiting.poll.id) : polls
}

/**
 * "Undo": the question back at its old place (or at the end if the deck got shorter).
 * @param {Array<{id: number}>} polls
 * @param {{poll: {id: number}, index: number}} waiting
 */
export function restoreRow(polls, waiting) {
	const arr = polls.filter((p) => p.id !== waiting.poll.id)
	const at = Math.min(Math.max(0, waiting.index), arr.length)
	arr.splice(at, 0, waiting.poll)
	return arr
}

/**
 * Where the focus goes after a row was removed at `index`: the row now at
 * that place, else the one before, else none (id or 0).
 * @param {Array<{id: number}>} polls the deck after the removal
 * @param {number} index
 */
export function focusAfterRemove(polls, index) {
	const p = polls[index] || polls[index - 1]
	return p ? p.id : 0
}

/**
 * "Insert below": the deck with the new question moved right under the one
 * with id `afterId` (the server appended it at the end). Unknown `afterId`:
 * unchanged.
 * @param {Array<{id: number}>} polls including the new question
 * @param {number} newId
 * @param {number} afterId
 */
export function placeBelow(polls, newId, afterId) {
	const fresh = polls.find((p) => p.id === newId)
	const rest = polls.filter((p) => p.id !== newId)
	const at = rest.findIndex((p) => p.id === afterId)
	if (!fresh || at < 0) return polls
	rest.splice(at + 1, 0, fresh)
	return rest
}

/**
 * The parts of a row's meta line, in the order type · time · solution · image.
 * @param {{ type: string, time: string, solution: string, image: string }} parts the texts, '' to leave one out
 * @return {string[]}
 */
export function metaParts(parts) {
	return [parts.type, parts.time, parts.solution, parts.image].filter((s) => !!s)
}
