#!/usr/bin/env node
// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Unit test for src/util/desk-bar.js: the desk's header and control bar while
// presenting (time pill, sentence of the main button, answered counter,
// connection state).
//
//   node dev/unit/desk-bar.test.mjs      # exit 0 = all green
import assert from 'node:assert/strict'
import { formatClock, connectionAfter, offlineSeconds, nextItemLabel, deskSay, answeredText, meterDots, OFFLINE_AFTER_MISSES, METER_DOTS_MAX } from '../../src/util/desk-bar.js'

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

// ── formatClock ─────────────────────────────────────────────────────────

test('formatClock: m:ss for the time pill', () => {
	const cases = [[0, '0:00'], [5, '0:05'], [59, '0:59'], [60, '1:00'], [65, '1:05'], [120, '2:00'], [600, '10:00'], [3599, '59:59']]
	for (const [s, want] of cases) assert.equal(formatClock(s), want, String(s))
})

test('formatClock: below zero is 0:00, no time is empty', () => {
	assert.equal(formatClock(-3), '0:00')
	assert.equal(formatClock(null), '')
	assert.equal(formatClock(undefined), '')
	assert.equal(formatClock(NaN), '')
})

test('formatClock: a fraction counts up (the countdown shows the started second)', () => {
	assert.equal(formatClock(4.2), '0:05')
})

// ── connectionAfter ─────────────────────────────────────────────────────

test('connection: one missed poll is not yet "offline", the second is', () => {
	let s = { missed: 0, since: null }
	s = connectionAfter(s, false, 1000)
	assert.equal(s.online, true)
	assert.equal(s.since, 1000)
	s = connectionAfter(s, false, 3000)
	assert.equal(OFFLINE_AFTER_MISSES, 2)
	assert.equal(s.online, false)
	assert.equal(s.since, 1000, 'since stays at the first miss')
})

test('connection: a good poll ends it, "back" only after a shown offline state', () => {
	const off = connectionAfter(connectionAfter({ missed: 0, since: null }, false, 1), false, 2)
	const back = connectionAfter(off, true, 3)
	assert.deepEqual(back, { missed: 0, since: null, online: true, back: true })
	const once = connectionAfter({ missed: 0, since: null }, false, 1)
	assert.equal(connectionAfter(once, true, 2).back, false, 'one miss and back: no "Connected again"')
})

test('offlineSeconds: whole seconds since the first miss', () => {
	assert.equal(offlineSeconds(1000, 13999), 12)
	assert.equal(offlineSeconds(null, 5000), 0)
	assert.equal(offlineSeconds(5000, 4000), 0)
})

// ── sentence and next item ──────────────────────────────────────────────

test('deskSay: reveal by question type and room kind', () => {
	assert.match(deskSay('reveal', { type: 'words' }), /cloud stays/)
	assert.match(deskSay('reveal', { type: 'text', quiz: true }), /accepted answers/)
	assert.match(deskSay('reveal', { type: 'choice', quiz: true }), /solution and distribution/)
	assert.match(deskSay('reveal', { type: 'choice', quiz: false }), /closes voting/)
})

test('deskSay: next, standings, finish, nothing for the rest', () => {
	assert.equal(deskSay('next', { next: 'Largest planet?' }), 'Up next: Largest planet?')
	assert.equal(deskSay('next', { next: '' }), '')
	assert.match(deskSay('standings'), /final standings/)
	assert.match(deskSay('end'), /final standings/)
	assert.match(deskSay('finish'), /Ends the round/)
	assert.match(deskSay('results'), /every question, the export and the AI summary/)
	assert.equal(deskSay('add'), '')
	assert.equal(deskSay('deck'), '')
})

test('deskSay: offline replaces every sentence', () => {
	assert.equal(deskSay('reveal', { offline: true, type: 'choice' }), 'Reveal works again once the connection is back.')
	assert.equal(deskSay('next', { offline: true, next: 'x' }), 'This works again once the connection is back.')
})

test('nextItemLabel: question text cut to 60, a slide by its number', () => {
	assert.equal(nextItemLabel({ type: 'choice', question: '  Capital   of\nFrance? ' }, 1), 'Capital of France?')
	const long = nextItemLabel({ type: 'text', question: 'x'.repeat(200) }, 0)
	assert.equal(Array.from(long).length, 60)
	assert.ok(long.endsWith('…'))
	assert.equal(nextItemLabel({ type: 'slide', question: 'Break' }, 3), 'Slide 4')
	assert.equal(nextItemLabel(null, 0), '')
	// an emoji sequence is not cut in half
	assert.ok(!nextItemLabel({ type: 'choice', question: '😀'.repeat(80) }, 0).includes('�'))
})

// ── counter ─────────────────────────────────────────────────────────────

test('answeredText: "n of m answered", or "n answers" without a reference', () => {
	assert.equal(answeredText(2, 5), '2 of 5 answered')
	assert.equal(answeredText(3, 0), '3 answers')
	assert.equal(answeredText(1, 0), '1 answer')
})

test('meterDots: one per connected, filled per answer, none above the cap', () => {
	assert.deepEqual(meterDots(2, 4), [true, true, false, false])
	assert.deepEqual(meterDots(0, 0), [])
	assert.equal(meterDots(3, METER_DOTS_MAX).length, METER_DOTS_MAX)
	assert.deepEqual(meterDots(3, METER_DOTS_MAX + 1), [])
})

console.log(`==== desk-bar: ${passed} ok / ${failures.length} failed ====`)
if (failures.length) process.exit(1)
