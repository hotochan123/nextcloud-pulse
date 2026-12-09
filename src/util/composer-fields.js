// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

// Pure helpers for fields of the question composer (src/Moderator.vue).

// The time limits the composer offers for a quiz question (seconds).
export const TIME_CHOICES = [10, 15, 20, 30, 45, 60, 90]

/**
 * The options of "Time per question". A value outside the list (from a deck
 * file or the API: the server keeps 5–300 s) gets an option of its own, in
 * order and marked `imported`, so the field shows it instead of staying empty.
 *
 * @param {number} current the question's time limit
 * @return {Array<{value: number, imported: boolean}>}
 */
export function timeOptions(current) {
	const opts = TIME_CHOICES.map((value) => ({ value, imported: false }))
	const n = Number(current)
	if (Number.isInteger(n) && n > 0 && !TIME_CHOICES.includes(n)) {
		opts.push({ value: n, imported: true })
		opts.sort((a, b) => a.value - b.value)
	}
	return opts
}

/**
 * The question length limit from the page's initial state; anything that is
 * not a positive whole number falls back to the default of 1000.
 *
 * @param {unknown} v
 * @return {number}
 */
export function questionMaxOf(v) {
	const n = Number(v)
	return Number.isInteger(n) && n > 0 ? n : 1000
}

/**
 * Where the composer opens in the deck (K5): `p<id>` = in the row of that
 * question (editing it, or "Insert below" it), `end` = below the list (a new
 * question at the end, or the first one), '' = closed. A question that is no
 * longer in the deck falls back: editing closes, inserting goes to the end.
 *
 * @param {{open: boolean, editingId: number, insertAfterId: number, deck: Array<{id: number}>}} s
 * @return {string}
 */
export function composerSpot({ open, editingId, insertAfterId, deck }) {
	if (!open) return ''
	const has = (id) => deck.some((p) => p.id === id)
	if (editingId) return has(editingId) ? 'p' + editingId : ''
	if (insertAfterId && has(insertAfterId)) return 'p' + insertAfterId
	return 'end'
}

/**
 * A comparable key of a composer draft, to tell whether anything was changed
 * since it opened (F18). The image counts by what would be saved: a newly
 * picked file (name, size, date) or removing the saved one; the preview URL
 * does not count.
 *
 * @param {object} draft
 * @return {string}
 */
export function draftKey(draft) {
	const f = draft.imageFile
	return JSON.stringify({
		...draft,
		imagePreview: undefined,
		imageFile: f ? [f.name, f.size, f.lastModified] : null,
	})
}
