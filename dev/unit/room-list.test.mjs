#!/usr/bin/env node
// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Unit test for src/util/room-list.js, the pure parts of a row of "My rooms":
//
//   TZ=Europe/Berlin node dev/unit/room-list.test.mjs      # exit 0 = all green
//
// - usedDay(): "Last used" says Today / Yesterday / a date by the local
//   calendar day, not by 24-hour blocks, and how long ago below it.
// - stateChip(): the state in words from the server's `state` — "Running"
//   only for `live`, "Open · x of y finished", "Practice run" ("Practice run ·
//   running" when `running` is true, "Practice run · open" while a self-paced
//   practice run's window is open); an idle room
//   has no chip unless its self-paced window is closed or released.
// - roundLine(): "Last round" with the number of participants, or none.
// - filterRooms(): search (part of the title, any case, "Untitled" finds the
//   untitled rooms), filter poll/quiz, order by last use or by name.
//
// Without Nextcloud's translation bundle t()/n() return the English source
// texts, so the expectations are the English strings.
import assert from 'node:assert/strict'
import { usedDay, stateChip, roundLine, filterRooms, isGoneStatus } from '../../src/util/room-list.js'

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
// 5 Dec 2026, 00:20 local time: a vote at 23:50 the evening before is
// 30 minutes ago, but yesterday.
const NOW = new Date(2026, 11, 5, 0, 20).getTime()

test('usedDay: same calendar day is Today', () => {
	assert.equal(usedDay(sec(new Date(2026, 11, 5, 0, 1)), NOW).day, 'Today')
})

test('usedDay: 30 minutes ago across midnight is Yesterday', () => {
	const u = usedDay(sec(new Date(2026, 11, 4, 23, 50)), NOW)
	assert.equal(u.day, 'Yesterday')
	assert.equal(u.ago, '30 min ago')
})

test('usedDay: two calendar days back is a date with the days ago', () => {
	const u = usedDay(sec(new Date(2026, 11, 3, 23, 59)), NOW)
	assert.ok(/2026/.test(u.day) && /03/.test(u.day), u.day)
	assert.equal(u.ago, '1 day ago')
})

test('usedDay: no time gives empty strings', () => {
	assert.deepEqual(usedDay(0, NOW), { day: '', ago: '' })
	assert.deepEqual(usedDay(undefined, NOW), { day: '', ago: '' })
})

test('stateChip: live is Running with a dot', () => {
	assert.deepEqual(stateChip({ state: 'live', pace: 'live' }, 0), { cls: 'is-live', dot: true, label: 'Running' })
})

test('stateChip: an idle room with a cursor left behind has no chip', () => {
	assert.equal(stateChip({ state: 'idle', pace: 'live', activePollId: 12 }, 0), null)
})

test('stateChip: open says how many of the players are finished', () => {
	const c = stateChip({ state: 'open', pace: 'self', players: 9, finished: 4, window: { state: 'open' } }, 0)
	assert.equal(c.label, 'Open · 4 of 9 finished')
	assert.equal(c.cls, 'is-live')
})

test('stateChip: practice run', () => {
	assert.deepEqual(stateChip({ state: 'practice', pace: 'live' }, 0), { cls: 'is-warning', dot: false, label: 'Practice run' })
})

test('stateChip: a practice run with phones in it says running, with a dot', () => {
	assert.deepEqual(stateChip({ state: 'practice', pace: 'live', running: true }, 0), { cls: 'is-warning', dot: true, label: 'Practice run · running' })
	assert.deepEqual(stateChip({ state: 'practice', pace: 'live', running: false }, 0), { cls: 'is-warning', dot: false, label: 'Practice run' })
})

test('stateChip: a self-paced practice run with its window open says open, with a dot', () => {
	const open = { cls: 'is-warning', dot: true, label: 'Practice run · open' }
	const quiet = { cls: 'is-warning', dot: false, label: 'Practice run' }
	assert.deepEqual(stateChip({ state: 'practice', pace: 'self', window: { state: 'open', closesAt: 0 } }, 1000), open)
	assert.deepEqual(stateChip({ state: 'practice', pace: 'self', window: { state: 'open', closesAt: 2000 } }, 1999), open)
	// No server clock yet: the server's word counts.
	assert.deepEqual(stateChip({ state: 'practice', pace: 'self', window: { state: 'open', closesAt: 2000 } }, 0), open)
	// The deadline passed while the list is open: no longer open.
	assert.deepEqual(stateChip({ state: 'practice', pace: 'self', window: { state: 'open', closesAt: 2000 } }, 2000), quiet)
	for (const st of ['closed', 'released', 'draft']) {
		assert.deepEqual(stateChip({ state: 'practice', pace: 'self', window: { state: st, closesAt: 0 } }, 1000), quiet, st)
	}
	assert.deepEqual(stateChip({ state: 'practice', pace: 'self', window: null }, 1000), quiet)
	assert.deepEqual(stateChip({ state: 'practice', pace: 'self' }, 1000), quiet)
	// Only a self-paced room's window counts.
	assert.deepEqual(stateChip({ state: 'practice', pace: 'live', window: { state: 'open', closesAt: 0 } }, 1000), quiet)
})

test('stateChip: idle self-paced keeps its closed or released window chip, a draft has none', () => {
	assert.equal(stateChip({ state: 'idle', pace: 'self', window: { state: 'closed' } }, 0).label, 'Quiz closed')
	assert.equal(stateChip({ state: 'idle', pace: 'self', window: { state: 'released' } }, 0).label, 'Results released')
	assert.equal(stateChip({ state: 'idle', pace: 'self', window: { state: 'draft' } }, 0), null)
})

test('roundLine: participants and day, or null without a round', () => {
	const r = roundLine({ lastRoundAt: sec(new Date(2026, 11, 4, 10, 0)), lastRoundParticipants: 12 })
	assert.equal(r.people, '12 participants')
	assert.ok(r.day.length > 0)
	assert.equal(roundLine({ lastRoundAt: null, lastRoundParticipants: null }), null)
	assert.equal(roundLine({ lastRoundAt: 5, lastRoundParticipants: 1 }).people, '1 participant')
})

const ROOMS = [
	{ code: 'A', title: 'Teamumfrage Retro', mode: 'poll', lastUsedAt: 300, createdAt: 10 },
	{ code: 'B', title: 'Datenschutz-Schulung Q4', mode: 'quiz', lastUsedAt: 500, createdAt: 20 },
	{ code: 'C', title: '', mode: 'poll', lastUsedAt: 0, createdAt: 400 },
	{ code: 'D', title: 'ärger im Büro', mode: 'quiz', lastUsedAt: 100, createdAt: 30 },
	{ code: 'E', title: 'Zebra', mode: 'poll', lastUsedAt: 0, createdAt: 0 },
]
const codes = (rs) => rs.map((r) => r.code).join('')

test('filterRooms: last used first, the creation stands in for an unused room', () => {
	assert.equal(codes(filterRooms(ROOMS, { untitled: 'Untitled' })), 'BCADE')
})
test('filterRooms: search is a part of the title in any case, trimmed', () => {
	assert.equal(codes(filterRooms(ROOMS, { query: '  SCHULUNG ', untitled: 'Untitled' })), 'B')
	assert.equal(codes(filterRooms(ROOMS, { query: 'ÄRGER', untitled: 'Untitled' })), 'D')
	assert.equal(codes(filterRooms(ROOMS, { query: 'nothing like it', untitled: 'Untitled' })), '')
})
test('filterRooms: the untitled label finds the untitled rooms', () => {
	assert.equal(codes(filterRooms(ROOMS, { query: 'untit', untitled: 'Untitled' })), 'C')
	assert.equal(codes(filterRooms(ROOMS, { query: 'ohne', untitled: 'Ohne Titel' })), 'C')
})
test('filterRooms: filter by type', () => {
	assert.equal(codes(filterRooms(ROOMS, { filter: 'quiz' })), 'BD')
	assert.equal(codes(filterRooms(ROOMS, { filter: 'poll' })), 'CAE')
	assert.equal(codes(filterRooms(ROOMS, { filter: 'quiz', query: 'retro' })), '')
})
test('filterRooms: by name in the language, untitled rooms last', () => {
	assert.equal(codes(filterRooms(ROOMS, { sort: 'name', locale: 'de-DE' })), 'DBAEC')
})
test('filterRooms: leaves its input alone and copes with nothing', () => {
	const before = codes(ROOMS)
	filterRooms(ROOMS, { sort: 'name' })
	assert.equal(codes(ROOMS), before)
	assert.deepEqual(filterRooms(null, {}), [])
})

test('isGoneStatus: only 404 and 403, never a network error or a 5xx', () => {
	assert.equal(isGoneStatus(404), true)
	assert.equal(isGoneStatus(403), true)
	for (const st of [0, undefined, 400, 429, 500, 503]) assert.equal(isGoneStatus(st), false, String(st))
})

console.log(`\n==== room-list.js: ${passed} ok / ${failures.length} failed ====`)
process.exit(failures.length ? 1 : 0)
