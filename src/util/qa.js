/**
 * SPDX-FileCopyrightText: 2026 hotochan123
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/*
 * Audience questions (Q&A): pure helpers shared by desk, phone and projector.
 */

/**
 * Type size step of an audience question on the projector, by its length in
 * characters (code points, so an emoji counts once): 's' up to 80, 'm' up
 * to 160, 'l' beyond (the server allows 280).
 * @param {string} text the question
 * @return {'s'|'m'|'l'} the step
 */
export function qaSizeClass(text) {
	const len = [...String(text || '')].length
	if (len <= 80) return 's'
	if (len <= 160) return 'm'
	return 'l'
}

/**
 * The desk's groups of a list of questions (as the server sorted them):
 * new ones oldest first, released ones (on the projector included) by votes,
 * answered and hidden ones.
 * @param {Array<{id:number,state:string,votes:number,createdAt:number}>} items the desk list
 * @return {{fresh: Array, live: Array, answered: Array, hidden: Array}} the groups
 */
export function qaGroups(items) {
	const list = Array.isArray(items) ? items : []
	const fresh = list.filter((q) => q.state === 'new')
		.slice().sort((a, b) => (a.createdAt - b.createdAt) || (a.id - b.id))
	const live = list.filter((q) => q.state === 'live' || q.state === 'screen')
		.slice().sort((a, b) => (b.votes - a.votes) || (a.createdAt - b.createdAt) || (a.id - b.id))
	return {
		fresh,
		live,
		answered: list.filter((q) => q.state === 'answered'),
		hidden: list.filter((q) => q.state === 'hidden'),
	}
}
