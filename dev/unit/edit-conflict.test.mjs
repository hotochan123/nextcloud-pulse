#!/usr/bin/env node
// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Unit test for src/util/edit-conflict.js, the composer's notice when the
// server refused a save because someone saved the question meanwhile (409):
//
//   TZ=Europe/Berlin node dev/unit/edit-conflict.test.mjs      # exit 0 = all green
//
// - conflictTime(): a time on the same local day, a date with the time on
//   another day, '' when unknown.
// - conflictView(): the name (or "Someone"), the differing field groups in
//   words and in the server's order, "Heading" for a slide, the current
//   question passed on.
//
// Without Nextcloud's translation bundle t() returns the English source texts.
import assert from 'node:assert/strict'
import { conflictTime, conflictView } from '../../src/util/edit-conflict.js'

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

const sec = (d) => Math.floor(d.getTime() / 1000)
const NOW = new Date(2026, 11, 7, 10, 45).getTime()

test('conflictTime: same day is the time only', () => {
	const s = conflictTime(sec(new Date(2026, 11, 7, 10, 41)), NOW)
	assert.ok(/10.41/.test(s), s)
	assert.ok(!/2026|12/.test(s.replace(/10.41/, '')), s)
})

test('conflictTime: another day carries the date', () => {
	const s = conflictTime(sec(new Date(2026, 11, 6, 23, 59)), NOW)
	assert.ok(/(23|11).59/.test(s) && /06/.test(s), s)
})

test('conflictTime: unknown is empty', () => {
	for (const v of [0, undefined, null, 'x', -5]) assert.equal(conflictTime(v, NOW), '')
})

test('conflictView: name, fields in order, current passed on', () => {
	const current = { id: 4, type: 'choice', version: 3 }
	const v = conflictView({ conflict: true, current, updatedBy: 'Bernd Krause', updatedAt: sec(new Date(2026, 11, 7, 10, 41)), fields: ['answers', 'time'] }, NOW)
	assert.equal(v.name, 'Bernd Krause')
	assert.equal(v.fields, 'Answers, Time')
	assert.equal(v.current, current)
	assert.ok(/10.41/.test(v.time), v.time)
})

test('conflictView: unknown name is Someone, unknown fields dropped', () => {
	const v = conflictView({ updatedBy: null, fields: ['question', 'nope', 'solution'] }, NOW)
	assert.equal(v.name, 'Someone')
	assert.equal(v.fields, 'Question, Solution')
	assert.equal(v.current, null)
	assert.equal(v.time, '')
})

test('conflictView: a slide says Heading and Text', () => {
	const v = conflictView({ current: { type: 'slide' }, updatedBy: '  ', fields: ['question', 'text'] }, NOW)
	assert.equal(v.fields, 'Heading, Text')
	assert.equal(v.name, 'Someone')
})

test('conflictView: copes with no body', () => {
	const v = conflictView(undefined, NOW)
	assert.deepEqual(v, { name: 'Someone', time: '', fields: '', current: null })
})

console.log(`\n==== edit-conflict.js: ${passed} ok / ${failures.length} failed ====`)
process.exit(failures.length ? 1 : 0)
