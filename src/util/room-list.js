/**
 * SPDX-FileCopyrightText: 2026 hotochan123
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/*
 * "My rooms" as rows: the pure parts of a row, without Vue state.
 * - usedDay(): the column "Last used" — the day in words (Today, Yesterday,
 *   a date) over how long ago it was.
 * - stateChip(): the room's state in words, from the server's `state`
 *   (RoomService::listState): "Running" only when phones are really in the
 *   room, "Open · x of y finished", "Practice run" ("Practice run · running"
 *   when the server's `running` says phones are in it, "Practice run · open"
 *   while a self-paced practice run's window is open); an idle self-paced room
 *   keeps its window chip ("Quiz closed", "Results released").
 * - roundLine(): the column "Last round".
 */
import { getCanonicalLocale } from '@nextcloud/l10n'
import { t, n } from './l10n.js'
import { fmtAgo, fmtRoundDay, paceStateChip } from './format.js'
import { windowState } from './pace.js'

/** Local midnight of a time in ms. */
function dayStart(ms) {
	const d = new Date(ms)
	d.setHours(0, 0, 0, 0)
	return d.getTime()
}

/**
 * @param {number} ts Unix seconds (0 or missing: unknown)
 * @param {number} nowMs laptop clock in ms
 * @return {{day: string, ago: string}} empty strings without a time
 */
export function usedDay(ts, nowMs) {
	const v = Number(ts)
	if (!isFinite(v) || v <= 0) return { day: '', ago: '' }
	const ms = v * 1000
	const days = Math.round((dayStart(nowMs) - dayStart(ms)) / 864e5)
	const ago = fmtAgo(v, nowMs / 1000)
	if (days <= 0) return { day: t('pulse', 'Today'), ago }
	if (days === 1) return { day: t('pulse', 'Yesterday'), ago }
	const day = new Intl.DateTimeFormat(getCanonicalLocale(), { day: '2-digit', month: '2-digit', year: 'numeric' }).format(new Date(ms))
	return { day, ago }
}

/**
 * @param {object} r a row of GET /rooms
 * @param {number} nowServer now in server time (seconds), for the window chip
 * @return {{cls: string, dot: boolean, label: string}|null} null = no chip
 */
export function stateChip(r, nowServer) {
	switch (r && r.state) {
	case 'live':
		return { cls: 'is-live', dot: true, label: t('pulse', 'Running') }
	case 'open':
		return { cls: 'is-live', dot: true, label: t('pulse', 'Open · {done} of {total} finished', { done: Number(r.finished) || 0, total: Number(r.players) || 0 }) }
	case 'practice':
		if (r.running === true) {
			return { cls: 'is-warning', dot: true, label: t('pulse', 'Practice run · running') }
		}
		// A self-paced practice run with its window open (a passed deadline
		// already counts as closed here, like on the progress view).
		if (r.pace === 'self' && windowState(r.window, nowServer) === 'open') {
			return { cls: 'is-warning', dot: true, label: t('pulse', 'Practice run · open') }
		}
		return { cls: 'is-warning', dot: false, label: t('pulse', 'Practice run') }
	}
	// Idle: a self-paced room still says whether its window closed or its
	// results are out — that is no activity, but it is what the owner looks for.
	if (r && r.pace === 'self' && r.window && (r.window.state === 'closed' || r.window.state === 'released')) {
		return paceStateChip(r.window, nowServer)
	}
	return null
}

/**
 * @param {object} r a row of GET /rooms
 * @return {{people: string, day: string}|null} null = no round yet
 */
export function roundLine(r) {
	if (!r || !r.lastRoundAt) return null
	return {
		people: n('pulse', '%n participant', '%n participants', Number(r.lastRoundParticipants) || 0),
		day: fmtRoundDay(r.lastRoundAt),
	}
}

/**
 * Search, filter and sort of "My rooms" (R2): a pure function over the rows of
 * GET /rooms, so the list and its unit test share it.
 *
 * @param {Array} rooms rows of GET /rooms
 * @param {object} o options
 * @param {string} o.query part of the title, any case; trimmed
 * @param {string} o.filter 'all' | 'poll' | 'quiz'
 * @param {string} o.sort 'used' (newest first) | 'name'
 * @param {string} o.untitled the label an untitled room shows ("Untitled"):
 *   a search for it finds those rooms
 * @param {string} [o.locale] for the order by name
 * @return {Array} a new array; the input stays as it is
 */
export function filterRooms(rooms, { query = '', filter = 'all', sort = 'used', untitled = '', locale } = {}) {
	const q = String(query || '').trim().toLocaleLowerCase()
	let out = (Array.isArray(rooms) ? rooms : []).filter((r) => {
		if (!r) return false
		if (filter === 'poll' || filter === 'quiz') {
			if ((r.mode === 'quiz' ? 'quiz' : 'poll') !== filter) return false
		}
		if (!q) return true
		const title = r.title ? String(r.title) : String(untitled || '')
		return title.toLocaleLowerCase().includes(q)
	})
	if (sort === 'name') {
		const coll = new Intl.Collator(locale || undefined, { sensitivity: 'base', numeric: true })
		out = out.sort((a, b) => {
			// Untitled rooms at the end, in their order of use.
			if (!a.title !== !b.title) return a.title ? -1 : 1
			if (!a.title) return usedOf(b) - usedOf(a)
			return coll.compare(String(a.title), String(b.title)) || usedOf(b) - usedOf(a)
		})
	} else {
		out = out.sort((a, b) => usedOf(b) - usedOf(a))
	}
	return out
}

/** When a row was last used, in seconds (its creation for an unused room). */
function usedOf(r) {
	return Number(r.lastUsedAt) || Number(r.createdAt) || 0
}

/**
 * A room that answers 404 or 403 is gone for this account (deleted, or a
 * share taken back): the desk shows "This room no longer exists". Anything
 * else (no network, 5xx) is not proof of that.
 *
 * @param {number} status HTTP status (0 or missing: no answer)
 * @return {boolean}
 */
export function isGoneStatus(status) {
	return status === 404 || status === 403
}
