/**
 * SPDX-FileCopyrightText: 2026 hotochan123
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/*
 * Edit conflict in the composer: someone saved the question while it was
 * open here, and the server refused the save with 409 (DeckService::updatePoll).
 * The pure parts of the composer's notice, without Vue state:
 * - conflictView(): from the 409 body to what the notice says — who (or
 *   "Someone"), when (a time today, else a short date with the time) and
 *   the field groups that differ, in words.
 */
import { getCanonicalLocale } from '@nextcloud/l10n'
import { t } from './l10n.js'

/** Field groups of the 409 (DeckService::EDIT_FIELDS) in words. */
function fieldLabel(key, slide) {
	switch (key) {
	case 'type': return t('pulse', 'Type')
	case 'question': return slide ? t('pulse', 'Heading') : t('pulse', 'Question')
	case 'text': return t('pulse', 'Text')
	case 'answers': return t('pulse', 'Answers')
	case 'solution': return t('pulse', 'Solution')
	case 'time': return t('pulse', 'Time')
	case 'explanation': return t('pulse', 'Explanation')
	case 'settings': return t('pulse', 'Settings')
	default: return ''
	}
}

/**
 * @param {number} ts Unix seconds (0 or missing: unknown)
 * @param {number} nowMs laptop clock in ms
 * @return {string} "14:05" on the same local day, else a short date with the time; '' unknown
 */
export function conflictTime(ts, nowMs) {
	const v = Number(ts)
	if (!isFinite(v) || v <= 0) return ''
	const d = new Date(v * 1000)
	const now = new Date(nowMs)
	const sameDay = d.getFullYear() === now.getFullYear() && d.getMonth() === now.getMonth() && d.getDate() === now.getDate()
	const opts = sameDay
		? { hour: '2-digit', minute: '2-digit' }
		: { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }
	return new Intl.DateTimeFormat(getCanonicalLocale(), opts).format(d)
}

/**
 * @param {object} body the 409 body: { current, updatedBy, updatedAt, fields }
 * @param {number} nowMs laptop clock in ms
 * @return {{name: string, time: string, fields: string, current: object|null}}
 */
export function conflictView(body, nowMs) {
	const b = body && typeof body === 'object' ? body : {}
	const current = b.current && typeof b.current === 'object' ? b.current : null
	const slide = !!current && current.type === 'slide'
	const name = typeof b.updatedBy === 'string' && b.updatedBy.trim() ? b.updatedBy : t('pulse', 'Someone')
	const fields = (Array.isArray(b.fields) ? b.fields : [])
		.map((f) => fieldLabel(f, slide))
		.filter(Boolean)
		.join(', ')
	return { name, time: conflictTime(b.updatedAt, nowMs), fields, current }
}
