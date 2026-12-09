// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

/*
 * Deck files (components/DeckImportDialog.vue, DeckExportDialog.vue): the
 * preview's questions and what the import sends. Pure functions, tested in
 * dev/unit/deck-file.test.mjs.
 *
 * A preview question is {i, type, question, valid, reason, quizOnly, image,
 * category, notice}
 * (DeckExchangeService::preview on the server).
 */

/** Bytes of a deck file (DeckFile::FILE_MAX). */
export const FILE_MAX = 64 * 1024 * 1024

/** Formats of the spreadsheet template (GET …/import/template.<format>). */
export const TEMPLATE_FORMATS = Object.freeze(['csv', 'xlsx'])

/**
 * The first ticks: every question that would get in, nothing else.
 * @param {object[]} questions preview questions
 * @return {boolean[]} tick per question
 */
export function initialPicks(questions) {
	return questions.map((q) => !!q.valid)
}

/**
 * The indexes the import sends: ticked and valid, in file order.
 * @param {object[]} questions preview questions
 * @param {boolean[]} picked tick per question
 * @return {number[]} indexes (the server's `i`)
 */
export function pickedIndexes(questions, picked) {
	return questions.filter((q, k) => q.valid && picked[k]).map((q) => q.i)
}

/**
 * Questions that cannot go into a poll room because they are quiz types.
 * @param {object[]} questions preview questions
 * @return {number} count
 */
export function quizOnlyCount(questions) {
	return questions.filter((q) => q.quizOnly).length
}

/**
 * The multipart body of a preview or an import.
 * @param {{file?: File|Blob, path?: string}} source a file of the device or a path in Files
 * @param {object} [extra] more fields; lists go as JSON text
 * @return {FormData} body
 */
export function sourceBody(source, extra = {}) {
	const body = new FormData()
	if (source.file) body.append('file', source.file, source.file.name || 'deck.pulse')
	else body.append('path', source.path || '')
	for (const [k, v] of Object.entries(extra)) {
		body.append(k, Array.isArray(v) ? JSON.stringify(v) : String(v))
	}
	return body
}

/**
 * The file name of a picked path (shown in the dialog).
 * @param {string} path path in the account's Files
 * @return {string} last segment
 */
export function baseName(path) {
	const parts = String(path || '').split('/').filter(Boolean)
	return parts.length ? parts[parts.length - 1] : ''
}

/**
 * The file name of a download's Content-Disposition (RFC 6266: filename* in
 * UTF-8 first, then the plain fallback).
 * @param {string} header Content-Disposition
 * @return {string} name, '' when none
 */
export function fileNameOf(header) {
	const h = String(header || '')
	const star = h.match(/filename\*\s*=\s*(?:utf-8|UTF-8)''([^;]+)/)
	if (star) {
		try {
			return decodeURIComponent(star[1].trim())
		} catch (e) {
			// a broken encoding falls back to the plain name
		}
	}
	const plain = h.match(/filename\s*=\s*("([^"]*)"|[^;]+)/)
	return plain ? (plain[2] !== undefined ? plain[2] : plain[1].trim()) : ''
}

/** Formats of the deck export (`format` of GET …/deck): Moodle XML only for a quiz room. */
export const EXPORT_FORMATS = Object.freeze(['pulse', 'moodle'])

/**
 * The preview's questions by category (Moodle XML), in file order: each
 * category once, where its first question stands. Null when no question has
 * a category (every other format): the list stays flat.
 * @param {object[]} questions preview questions
 * @return {{category: string, ks: number[]}[]|null} groups; ks = positions in `questions`
 */
export function categoryGroups(questions) {
	if (!questions.some((q) => q.category)) return null
	const groups = []
	const byName = new Map()
	questions.forEach((q, k) => {
		const name = q.category || ''
		let g = byName.get(name)
		if (!g) {
			g = { category: name, ks: [] }
			byName.set(name, g)
			groups.push(g)
		}
		g.ks.push(k)
	})
	return groups
}

/**
 * The tick of a category's head: 'on' when every valid question of it is
 * ticked, 'off' when none is, else 'mixed'; 'none' when it has no valid one.
 * @param {object[]} questions preview questions
 * @param {boolean[]} picked tick per question
 * @param {number[]} ks the group's positions
 * @return {'on'|'off'|'mixed'|'none'} state
 */
export function groupState(questions, picked, ks) {
	const valid = ks.filter((k) => questions[k] && questions[k].valid)
	if (!valid.length) return 'none'
	const on = valid.filter((k) => picked[k]).length
	return on === valid.length ? 'on' : (on === 0 ? 'off' : 'mixed')
}

/**
 * Ticks with every valid question of a group set to `on` (invalid ones stay off).
 * @param {object[]} questions preview questions
 * @param {boolean[]} picked tick per question
 * @param {number[]} ks the group's positions
 * @param {boolean} on tick or untick
 * @return {boolean[]} new ticks
 */
export function setGroup(questions, picked, ks, on) {
	const next = picked.slice()
	for (const k of ks) {
		if (questions[k] && questions[k].valid) next[k] = !!on
	}
	return next
}
