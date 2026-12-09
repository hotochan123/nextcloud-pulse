#!/usr/bin/env node
// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Unit test for src/util/desk-feed.js and the countdown maths of
// src/util/format.js: the desk is the one source of "N here" and the remaining
// time for its projector preview.
//
//   node dev/unit/desk-feed.test.mjs      # exit 0 = all green
//
// - readDeskFeed(): the preview takes a message only from the desk around it
//   (same origin, its parent window, same room, sane numbers).
// - remainingSecs(): counts from the server's questionEndsAt, falls back to
//   startedAt + timeLimit.
// - intakeReference(): "of N here" is the connected number or nothing.
import assert from 'node:assert/strict'
import { deskFeedMessage, readDeskFeed, intakeReference, DESK_FEED_TYPE } from '../../src/util/desk-feed.js'
import { remainingSecs } from '../../src/util/format.js'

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

const desk = {}
const preview = {}
const ctx = { origin: 'https://cloud.example', parent: desk, self: preview, code: 'ABC123' }
const event = (data, over = {}) => ({ origin: 'https://cloud.example', source: desk, data, ...over })

// ── readDeskFeed ─────────────────────────────────────────────────────────

test('a message of the desk is taken', () => {
	assert.deepEqual(readDeskFeed(event(deskFeedMessage('ABC123', 4, 7, 23)), ctx), { present: 4, pollId: 7, remaining: 23 })
	assert.deepEqual(readDeskFeed(event(deskFeedMessage('abc123', 0, 7, null)), ctx), { present: 0, pollId: 7, remaining: null })
})

test('another origin or another window is ignored', () => {
	const msg = deskFeedMessage('ABC123', 9999, 7, 5)
	assert.equal(readDeskFeed(event(msg, { origin: 'https://evil.example' }), ctx), null)
	assert.equal(readDeskFeed(event(msg, { source: {} }), ctx), null)
	assert.equal(readDeskFeed(event(msg, { source: null }), ctx), null)
})

test('a page that is not in a frame takes nothing', () => {
	const top = {}
	assert.equal(readDeskFeed({ origin: ctx.origin, source: top, data: deskFeedMessage('ABC123', 3, 7, 5) }, { ...ctx, parent: top, self: top }), null)
})

test('another room or another message type is ignored', () => {
	assert.equal(readDeskFeed(event(deskFeedMessage('XYZ999', 3, 7, 5)), ctx), null)
	assert.equal(readDeskFeed(event({ ...deskFeedMessage('ABC123', 3, 7, 5), type: 'other' }), ctx), null)
	assert.equal(readDeskFeed(event({ ...deskFeedMessage('ABC123', 3, 7, 5), code: '' }), { ...ctx, code: '' }), null)
	assert.equal(readDeskFeed(event('pulse:desk-feed'), ctx), null)
	assert.equal(readDeskFeed(event(null), ctx), null)
})

test('numbers that are not whole and not negative are refused', () => {
	const base = { type: DESK_FEED_TYPE, code: 'ABC123', pollId: 7 }
	for (const present of [-1, 1.5, '3', null, NaN, Infinity]) {
		assert.equal(readDeskFeed(event({ ...base, present, remaining: 5 }), ctx), null, 'present ' + present)
	}
	for (const remaining of [-2, 1.5, '5', undefined, NaN]) {
		assert.equal(readDeskFeed(event({ ...base, present: 3, remaining }), ctx), null, 'remaining ' + remaining)
	}
	assert.equal(readDeskFeed(event({ ...base, present: 3, remaining: 5, pollId: -1 }), ctx), null)
})

test('the desk message carries only sane values', () => {
	assert.deepEqual(deskFeedMessage('ABC123', -4, 0, -1), { type: DESK_FEED_TYPE, code: 'ABC123', present: 0, pollId: 0, remaining: null })
})

// ── remainingSecs ────────────────────────────────────────────────────────

test('remaining time from the server end of the question', () => {
	const poll = { timeLimit: 30, startedAt: 1000, questionEndsAt: 1030 }
	assert.equal(remainingSecs(poll, 1010, 0), 20)
	assert.equal(remainingSecs(poll, 1005, 5), 20, 'skew: the laptop clock is 5 s behind')
	assert.equal(remainingSecs(poll, 1040, 0), 0, 'never negative')
})

test('the end wins over startedAt + timeLimit (one value to count from)', () => {
	assert.equal(remainingSecs({ timeLimit: 30, startedAt: 1000, questionEndsAt: 1050 }, 1010, 0), 40)
})

test('without questionEndsAt (older server) startedAt + timeLimit', () => {
	assert.equal(remainingSecs({ timeLimit: 30, startedAt: 1000 }, 1010, 0), 20)
	assert.equal(remainingSecs({ timeLimit: 30, startedAt: 1000, questionEndsAt: null }, 1010, 0), 20)
})

test('no time limit, no countdown', () => {
	assert.equal(remainingSecs({ timeLimit: 0, startedAt: 1000, questionEndsAt: null }, 1010, 0), null)
	assert.equal(remainingSecs(null, 1010, 0), null)
})

// ── intakeReference ──────────────────────────────────────────────────────

test('"of N here" is the connected number', () => {
	assert.equal(intakeReference(4, 2), 4)
	assert.equal(intakeReference(4, 4), 4)
})

test('more answers than connected people, or nobody connected: no reference', () => {
	assert.equal(intakeReference(0, 10), 0, 'demo votes in an empty room')
	assert.equal(intakeReference(2, 3), 0)
	assert.equal(intakeReference(0, 0), 0)
})

console.log(`\n==== desk-feed.js: ${passed} ok / ${failures.length} failed ====`)
process.exit(failures.length ? 1 : 0)
