/**
 * SPDX-FileCopyrightText: 2026 hotochan123
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/*
 * The desk's header and control bar while presenting: pure helpers for the
 * time pill, the sentence that says what the main button does, the
 * "answered" counter and the connection state. No Vue state, so the rules
 * can be tested without a browser (dev/unit/desk-bar.test.mjs).
 */
import { t, n } from './l10n.js'

/** Failed results polls in a row before the desk says "No connection". */
export const OFFLINE_AFTER_MISSES = 2
/** How long "Connected again" stays after the connection is back (ms). */
export const RECONNECTED_MS = 3000
/** Dots in the answered counter: one per connected phone, up to this many. */
export const METER_DOTS_MAX = 30
/** The next question in "Up next: …" is cut to this many characters. */
const NEXT_MAX = 60

/**
 * Remaining seconds as m:ss for the time pill (120 -> "2:00", 5 -> "0:05").
 * @param {number|null|undefined} secs remaining seconds
 * @return {string} '' without a time, "0:00" for anything below zero
 */
export function formatClock(secs) {
	if (secs === null || secs === undefined || secs === '' || !isFinite(Number(secs))) return ''
	const s = Math.max(0, Math.ceil(Number(secs)))
	return Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0')
}

/**
 * The connection state after one results poll.
 * @param {{missed: number, since: number|null}} state before
 * @param {boolean} ok the poll got an answer (also 204 or 404)
 * @param {number} nowMs Date.now()
 * @return {{missed: number, since: number|null, online: boolean, back: boolean}}
 *   back = the desk had said "No connection" and this poll ended it
 */
export function connectionAfter(state, ok, nowMs) {
	const wasOffline = (state.missed || 0) >= OFFLINE_AFTER_MISSES
	if (ok) return { missed: 0, since: null, online: true, back: wasOffline }
	const missed = (state.missed || 0) + 1
	return { missed, since: state.since || nowMs, online: missed < OFFLINE_AFTER_MISSES, back: false }
}

/**
 * Whole seconds since the first missed poll.
 * @param {number|null} sinceMs first miss
 * @param {number} nowMs now
 * @return {number}
 */
export function offlineSeconds(sinceMs, nowMs) {
	return sinceMs ? Math.max(0, Math.floor((nowMs - sinceMs) / 1000)) : 0
}

/**
 * "Up next: …" — the next question's text, cut, or "Slide n".
 * @param {object|null} poll the next deck item
 * @param {number} index its 0-based position in the deck
 * @return {string}
 */
export function nextItemLabel(poll, index) {
	if (!poll) return ''
	if (poll.type === 'slide') return t('pulse', 'Slide {number}', { number: index + 1 })
	const text = String(poll.question || '').replace(/\s+/g, ' ').trim()
	const chars = Array.from(text)
	return chars.length > NEXT_MAX ? chars.slice(0, NEXT_MAX - 1).join('').trimEnd() + '…' : text
}

/**
 * The sentence next to the main button (D6): what it does.
 * @param {string} key the main action (Moderator.primary.key)
 * @param {object} ctx { type, quiz, next, offline }
 *   type: the current question's type; quiz: a quiz room; next: label of the
 *   next item ('' = none); offline: no connection (the button is disabled)
 * @return {string} '' when there is nothing to say
 */
export function deskSay(key, ctx = {}) {
	if (ctx.offline) {
		return key === 'reveal'
			? t('pulse', 'Reveal works again once the connection is back.')
			: t('pulse', 'This works again once the connection is back.')
	}
	switch (key) {
	case 'reveal':
		if (ctx.type === 'words') return t('pulse', 'Reveal ends the input; the cloud stays on the projector.')
		if (ctx.type === 'text') return t('pulse', 'Reveal shows the accepted answers on the projector. Grading works afterwards too.')
		return ctx.quiz
			? t('pulse', 'Reveal shows the solution and distribution on the projector.')
			: t('pulse', 'Reveal closes voting; the result stays on the projector.')
	case 'next':
		return ctx.next ? t('pulse', 'Up next: {item}', { item: ctx.next }) : ''
	case 'standings':
	case 'end':
		return t('pulse', 'Shows the final standings on the projector and the phones.')
	case 'results':
		return t('pulse', 'The results show every question, the export and the AI summary.')
	case 'finish':
		return t('pulse', 'Ends the round; the results stay in the summary.')
	default:
		return ''
	}
}

/**
 * The counter at the right of the bar: "3 of 5 answered", or "3 answers"
 * without a connected number to refer to (see intakeReference).
 * @param {number} answered answers to the current question
 * @param {number} reference connected phones (0 = unknown)
 * @return {string}
 */
export function answeredText(answered, reference) {
	return reference > 0
		? t('pulse', '{answered} of {total} answered', { answered, total: reference })
		: n('pulse', '%n answer', '%n answers', answered)
}

/**
 * The dots of the counter: one per connected phone, filled per answer; none
 * above METER_DOTS_MAX (they would only be a grey band).
 * @param {number} answered answers
 * @param {number} reference connected phones
 * @return {boolean[]} true = filled
 */
export function meterDots(answered, reference) {
	if (!(reference > 0) || reference > METER_DOTS_MAX) return []
	return Array.from({ length: reference }, (_, i) => i < answered)
}
