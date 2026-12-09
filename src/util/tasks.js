/**
 * SPDX-FileCopyrightText: 2026 hotochan123
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/*
 * The desk's task bar ("Waiting for you"): what the moderator has to deal with
 * right now, counted from the data the desk polls anyway. Pure, so the order
 * and the counts are testable without a browser; the desk only adds the words.
 */

/**
 * The open tasks of the live desk, in a fixed order (grade, ai, held, qa),
 * each with the block it jumps to. A task with nothing to do is left out.
 * @param {object} input what the desk knows
 * @param {object|null} input.poll the current question ({type}) or null
 * @param {object|null} input.results the polled results of that question
 * @param {boolean} input.aiSuggest whether AI grading suggestions are on
 * @param {number} input.qaFresh new audience questions (the Q&A desk reports them)
 * @return {Array<{key: string, count: number, target: string}>} the tasks
 */
export function deskTasks({ poll = null, results = null, aiSuggest = false, qaFresh = 0 } = {}) {
	const tasks = []
	const type = poll && poll.type
	const answers = results && Array.isArray(results.answers) ? results.answers : []
	if (type === 'text') {
		const open = answers.filter((a) => a && a.status === 'pending')
		if (open.length) tasks.push({ key: 'grade', count: open.length, target: 'grade' })
		const suggested = aiSuggest ? open.filter((a) => typeof a.ai === 'boolean').length : 0
		if (suggested) tasks.push({ key: 'ai', count: suggested, target: 'suggest' })
		const held = answers.filter((a) => a && a.mod === 'held').length
		if (held) tasks.push({ key: 'held', count: held, target: 'grade' })
	} else if (type === 'words') {
		const items = results && results.moderation && Array.isArray(results.moderation.items) ? results.moderation.items : []
		const held = items.filter((it) => it && it.state === 'held').length
		if (held) tasks.push({ key: 'held', count: held, target: 'filter' })
	}
	const qa = Math.max(0, Math.floor(Number(qaFresh) || 0))
	if (qa) tasks.push({ key: 'qa', count: qa, target: 'qa' })
	return tasks
}
