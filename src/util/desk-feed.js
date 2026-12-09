/**
 * SPDX-FileCopyrightText: 2026 hotochan123
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/*
 * Desk feed: the control desk is the one source of the participant count and
 * the remaining time while it presents. Its projector preview (Screen.vue in an
 * iframe of the desk) used to poll and count on its own, a few hundred
 * milliseconds apart from the desk — so header and preview showed different
 * numbers ("0 here" next to "10 of 10 here") and clocks one second apart.
 * Now the desk posts both values to the preview, and the preview shows them
 * instead of its own.
 *
 * Pure helpers only; the views do the postMessage and the listening.
 */

export const DESK_FEED_TYPE = 'pulse:desk-feed'

/** Without a message for this long the preview falls back to its own poll (desk closed). */
export const DESK_FEED_STALE_MS = 10000

/**
 * The message the desk posts to its preview.
 * @param {string} code room code
 * @param {number} present participants connected (server's `present`)
 * @param {number} pollId the question the remaining time belongs to (0 = none)
 * @param {number|null} remaining seconds left on the countdown, null without one
 * @return {{type: string, code: string, present: number, pollId: number, remaining: number|null}}
 */
export function deskFeedMessage(code, present, pollId, remaining) {
	return {
		type: DESK_FEED_TYPE,
		code: String(code || ''),
		pollId: Number.isInteger(pollId) && pollId > 0 ? pollId : 0,
		present: Number.isInteger(present) && present >= 0 ? present : 0,
		remaining: Number.isInteger(remaining) && remaining >= 0 ? remaining : null,
	}
}

/**
 * Checks a message event in the preview. Accepted only from the window that
 * holds the preview (`parent`), from the same origin and for the same room;
 * anything else (another tab, the PowerPoint host around an embed, a script)
 * is ignored.
 * @param {MessageEvent} event the message event
 * @param {{origin: string, parent: object, self: object, code: string}} ctx the preview's window
 * @return {{present: number, pollId: number, remaining: number|null}|null} null = ignore
 */
export function readDeskFeed(event, ctx) {
	if (!event || !ctx || ctx.parent === ctx.self) return null
	if (event.origin !== ctx.origin || event.source !== ctx.parent) return null
	const d = event.data
	if (!d || typeof d !== 'object' || d.type !== DESK_FEED_TYPE) return null
	if (typeof d.code !== 'string' || d.code === '' || d.code.toUpperCase() !== String(ctx.code || '').toUpperCase()) return null
	if (!Number.isInteger(d.present) || d.present < 0) return null
	if (!Number.isInteger(d.pollId) || d.pollId < 0) return null
	if (d.remaining !== null && (!Number.isInteger(d.remaining) || d.remaining < 0)) return null
	return { present: d.present, pollId: d.pollId, remaining: d.remaining }
}

/**
 * The reference number of the answer display ("7 of N here"): exactly the
 * connected people, the number the desk header shows, so it drops with the
 * presence (the grid itself keeps its high-water mark). When more have
 * answered than are connected (people left, demo votes) "of N here" would be
 * wrong either way: then no reference (0), the display says "7 answers".
 * @param {number} present connected
 * @param {number} answered answers so far
 * @return {number} 0 = no reference
 */
export function intakeReference(present, answered) {
	const p = Number(present) || 0
	return p > 0 && p >= (Number(answered) || 0) ? p : 0
}
