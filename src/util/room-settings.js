/**
 * SPDX-FileCopyrightText: 2026 hotochan123
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/*
 * Room settings of the deck: the line "How the session runs: …" under the deck
 * title and the dialog behind its "Change" button. Pure logic, no Vue: which
 * settings apply to a room, the words that say their state, and which ones are
 * locked in a self-paced quiz. The conditions are the ones the deck menu used
 * when these settings were check marks there.
 */
import { isPacedRoom } from './pace.js'
import { t } from './l10n.js'

/**
 * Lock of a switch in a self-paced quiz: open -> locked ("Close the quiz
 * first."), closed -> locked only where closedToo ("Release or reset first.").
 * Moderated rooms never lock.
 * @param {boolean} paced the room runs self-paced
 * @param {string} state window state (draft|open|closed|released)
 * @param {boolean} closedToo also lock while closed
 * @return {string} the reason, '' when not locked
 */
export function paceLockHint(paced, state, closedToo) {
	if (!paced) return ''
	if (state === 'open') return t('pulse', 'Close the quiz first.')
	if (closedToo && state === 'closed') return t('pulse', 'Release or reset first.')
	return ''
}

/**
 * The settings that apply to a room, grouped as in the dialog.
 * Each item: { key, kind: 'segment'|'switch', label, value (segment) or
 * checked (switch), options (segment), sentence, hint (lock reason, '' =
 * free), word (its state in words for the line, '' = not in the line) }.
 * @param {object|null} room room JSON (mode, pace, window, revealAtEnd, practice,
 *   joinsLocked, generatedNames, aiAvailable, aiHelp, reactionsOnScreen)
 * @param {string} [state] window state of a self-paced room ('' when moderated)
 * @return {Array<{key: string, title: string, items: Array<object>}>} sections, empty ones left out
 */
export function roomSettings(room, state = '') {
	if (!room) return []
	const quiz = room.mode === 'quiz'
	const paced = isPacedRoom(room)
	const flow = []
	const joining = []
	const extras = []
	if (quiz) {
		flow.push({
			key: 'pace',
			kind: 'segment',
			label: t('pulse', 'Flow'),
			value: paced ? 'self' : 'live',
			options: [
				{ value: 'live', label: t('pulse', 'Live, moderated') },
				{ value: 'self', label: t('pulse', 'At their own pace') },
			],
			sentence: paced
				? t('pulse', 'Everyone works on their own; you open and close the quiz.')
				: t('pulse', 'You move on question by question.'),
			hint: paceLockHint(paced, state, true),
			word: paced ? t('pulse', 'At their own pace') : t('pulse', 'Live, moderated'),
		})
		// Self-paced mode has no "Reveal at the end": the window governs it.
		if (!paced) {
			const end = !!room.revealAtEnd
			flow.push({
				key: 'reveal',
				kind: 'segment',
				label: t('pulse', 'Reveal'),
				value: end ? 'end' : 'each',
				options: [
					{ value: 'each', label: t('pulse', 'Reveal after each question') },
					{ value: 'end', label: t('pulse', 'Reveal at the end') },
				],
				sentence: '',
				hint: '',
				word: end ? t('pulse', 'Reveal at the end') : t('pulse', 'Reveal after each question'),
			})
		}
		// Ending a practice run also works while closed (only test data is lost).
		const practice = !!room.practice
		flow.push({
			key: 'practice',
			kind: 'switch',
			label: t('pulse', 'Practice run'),
			checked: practice,
			sentence: t('pulse', 'Votes do not count; ending it clears the room.'),
			hint: paceLockHint(paced, state, !practice),
			word: '',
		})
		// Self-paced until the release; a moderated quiz at any time.
		if (!paced || state !== 'released') {
			joining.push({
				key: 'lock',
				kind: 'switch',
				label: t('pulse', 'Lock joining'),
				checked: !!room.joinsLocked,
				sentence: t('pulse', 'Whoever is not in yet cannot join any more.'),
				hint: '',
				word: room.joinsLocked ? t('pulse', 'Joining locked') : t('pulse', 'Joining open'),
			})
			joining.push({
				key: 'nicknames',
				kind: 'switch',
				label: t('pulse', 'Generated nicknames'),
				checked: !!room.generatedNames,
				sentence: t('pulse', 'Phones offer three names to pick, no free typing.'),
				hint: '',
				word: room.generatedNames ? t('pulse', 'Generated nicknames') : t('pulse', 'Free nicknames'),
			})
		}
	}
	// Live reactions on the projector: moderated rooms (the desk counts them anyway).
	if (!paced) {
		const on = room.reactionsOnScreen !== false
		extras.push({
			key: 'reactions',
			kind: 'switch',
			label: t('pulse', 'Reactions on projector'),
			checked: on,
			sentence: t('pulse', 'Otherwise only you see them on the desk.'),
			hint: '',
			word: on ? t('pulse', 'Reactions on the projector') : t('pulse', 'Reactions only on the desk'),
		})
	}
	// Only offered when the admin set up an AI provider.
	if (room.aiAvailable) {
		extras.push({
			key: 'aihelp',
			kind: 'switch',
			label: t('pulse', 'AI help'),
			checked: !!room.aiHelp,
			sentence: t('pulse', 'Checks free texts and suggests grades.'),
			hint: '',
			word: room.aiHelp ? t('pulse', 'AI help on') : t('pulse', 'AI help off'),
		})
	}
	return [
		{ key: 'flow', title: t('pulse', 'Flow'), items: flow },
		{ key: 'joining', title: t('pulse', 'Joining'), items: joining },
		{ key: 'extras', title: t('pulse', 'Projector and AI'), items: extras },
	].filter((s) => s.items.length)
}

/**
 * The words of the line "How the session runs: …", in the dialog's order.
 * @param {Array<object>} sections result of roomSettings
 * @return {string[]}
 */
export function settingsLine(sections) {
	const words = []
	for (const s of sections) {
		for (const it of s.items) {
			if (it.word) words.push(it.word)
		}
	}
	return words
}
