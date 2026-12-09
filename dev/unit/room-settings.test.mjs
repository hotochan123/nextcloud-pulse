#!/usr/bin/env node
// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Unit test for src/util/room-settings.js: which room settings the deck's dialog
// offers (poll, moderated quiz, self-paced quiz in each window state, with and
// without an AI provider), the words of the line "How the session runs: …" and
// the locks of a self-paced quiz, without a browser.
//
//   node dev/unit/room-settings.test.mjs      # exit 0 = all green
import assert from 'node:assert/strict'
import { roomSettings, settingsLine, paceLockHint } from '../../src/util/room-settings.js'

let passed = 0
const failures = []
function test(name, fn) {
	try {
		fn()
		passed++
	} catch (e) {
		failures.push(name)
		console.log('FAIL ' + name + '\n     ' + String(e.message).split('\n').join('\n     '))
	}
}

const keys = (secs) => secs.map((s) => s.key + ':' + s.items.map((i) => i.key).join(','))
const item = (secs, key) => secs.flatMap((s) => s.items).find((i) => i.key === key)
const quiz = (extra = {}) => ({ mode: 'quiz', pace: 'live', ...extra })
const paced = (state, extra = {}) => ({ mode: 'quiz', pace: 'self', window: { state }, ...extra })

test('no room, no settings', () => {
	assert.deepEqual(roomSettings(null), [])
	assert.deepEqual(settingsLine([]), [])
})

test('poll: only the reactions switch, AI help only with a provider', () => {
	assert.deepEqual(keys(roomSettings({ mode: 'poll' })), ['extras:reactions'])
	assert.deepEqual(settingsLine(roomSettings({ mode: 'poll' })), ['Reactions on the projector'])
	const ai = roomSettings({ mode: 'poll', aiAvailable: true, aiHelp: true, reactionsOnScreen: false })
	assert.deepEqual(keys(ai), ['extras:reactions,aihelp'])
	assert.deepEqual(settingsLine(ai), ['Reactions only on the desk', 'AI help on'])
})

test('moderated quiz: every setting, words in the order of the dialog', () => {
	const s = roomSettings(quiz())
	assert.deepEqual(keys(s), ['flow:pace,reveal,practice', 'joining:lock,nicknames', 'extras:reactions'])
	assert.deepEqual(settingsLine(s), ['Live, moderated', 'Reveal after each question', 'Joining open', 'Free nicknames', 'Reactions on the projector'])
})

test('moderated quiz: states flip their words and values', () => {
	const s = roomSettings(quiz({ revealAtEnd: true, joinsLocked: true, generatedNames: true, practice: true, aiAvailable: true, aiHelp: false }))
	assert.deepEqual(settingsLine(s), ['Live, moderated', 'Reveal at the end', 'Joining locked', 'Generated nicknames', 'Reactions on the projector', 'AI help off'])
	assert.equal(item(s, 'reveal').value, 'end')
	assert.equal(item(s, 'pace').value, 'live')
	assert.equal(item(s, 'practice').checked, true)
	assert.equal(item(s, 'lock').checked, true)
	assert.equal(item(s, 'aihelp').checked, false)
	// the practice run is in the dialog, not in the line (chip and banner show it)
	assert.equal(item(s, 'practice').word, '')
})

test('moderated quiz: nothing is locked', () => {
	const s = roomSettings(quiz({ practice: true }))
	for (const it of s.flatMap((x) => x.items)) assert.equal(it.hint, '', it.key)
})

test('self-paced draft: no reveal, no reactions, nothing locked', () => {
	const s = roomSettings(paced('draft'), 'draft')
	assert.deepEqual(keys(s), ['flow:pace,practice', 'joining:lock,nicknames'])
	assert.deepEqual(settingsLine(s), ['At their own pace', 'Joining open', 'Free nicknames'])
	assert.equal(item(s, 'pace').value, 'self')
	assert.equal(item(s, 'pace').hint, '')
	assert.equal(item(s, 'practice').hint, '')
})

test('self-paced open: pace and practice locked with "Close the quiz first."', () => {
	const s = roomSettings(paced('open'), 'open')
	assert.equal(item(s, 'pace').hint, 'Close the quiz first.')
	assert.equal(item(s, 'practice').hint, 'Close the quiz first.')
	assert.equal(item(s, 'lock').hint, '')
})

test('self-paced closed: pace and switching practice on locked, ending practice free', () => {
	const off = roomSettings(paced('closed'), 'closed')
	assert.equal(item(off, 'pace').hint, 'Release or reset first.')
	assert.equal(item(off, 'practice').hint, 'Release or reset first.')
	const on = roomSettings(paced('closed', { practice: true }), 'closed')
	assert.equal(item(on, 'practice').hint, '')
})

test('self-paced released: joining settings gone', () => {
	const s = roomSettings(paced('released', { aiAvailable: true }), 'released')
	assert.deepEqual(keys(s), ['flow:pace,practice', 'extras:aihelp'])
	assert.deepEqual(settingsLine(s), ['At their own pace', 'AI help off'])
})

test('paceLockHint matches the menu locks of before', () => {
	assert.equal(paceLockHint(false, 'open', true), '')
	assert.equal(paceLockHint(true, 'draft', true), '')
	assert.equal(paceLockHint(true, 'open', false), 'Close the quiz first.')
	assert.equal(paceLockHint(true, 'closed', false), '')
	assert.equal(paceLockHint(true, 'closed', true), 'Release or reset first.')
	assert.equal(paceLockHint(true, 'released', true), '')
})

test('switches carry a label and a sentence, segments two options', () => {
	const s = roomSettings(quiz({ aiAvailable: true }))
	for (const it of s.flatMap((x) => x.items)) {
		assert.ok(it.label, it.key + ' label')
		if (it.kind === 'switch') assert.ok(it.sentence, it.key + ' sentence')
		else assert.equal(it.options.length, 2, it.key + ' options')
	}
})

console.log(`==== room-settings: ${passed} ok / ${failures.length} failed ====`)
process.exit(failures.length ? 1 : 0)
