#!/usr/bin/env node
// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Unit test for src/util/deck-rows.js: deleting a deck question with "Undo"
// (the waiting delete, its timer, pause, flush on leaving), a reload during
// the undo time, the focus after a removal, "Insert below" and the row's meta
// line, without a browser.
//
//   node dev/unit/deck-rows.test.mjs      # exit 0 = all green
import assert from 'node:assert/strict'
import { pendingDelete, withoutWaiting, restoreRow, focusAfterRemove, placeBelow, metaParts, UNDO_MS } from '../../src/util/deck-rows.js'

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

// A fake clock: timers run when the test moves the time on.
function clock() {
	let t = 0
	let seq = 0
	const timers = new Map()
	return {
		now: () => t,
		setTimer: (fn, d) => { timers.set(++seq, { fn, at: t + d }); return seq },
		clearTimer: (h) => { timers.delete(h) },
		tick(ms) {
			t += ms
			for (const [h, x] of [...timers]) {
				if (x.at <= t) { timers.delete(h); x.fn() }
			}
		},
		get pending() { return timers.size },
	}
}

const deck = (...ids) => ids.map((id) => ({ id }))
const ids = (polls) => polls.map((p) => p.id).join(',')

test('undo time is ten seconds', () => assert.equal(UNDO_MS, 10000))

test('the delete waits, then commits once', () => {
	const c = clock()
	const done = []
	const pd = pendingDelete({ commit: (it) => done.push(it.poll.id), ...c })
	pd.start({ poll: { id: 7 }, index: 1 })
	c.tick(9999)
	assert.deepEqual(done, [])
	c.tick(1)
	assert.deepEqual(done, [7])
	assert.equal(pd.item, null)
	c.tick(20000)
	assert.deepEqual(done, [7])
})

test('undo returns the item and nothing is committed', () => {
	const c = clock()
	const done = []
	const pd = pendingDelete({ commit: (it) => done.push(it.poll.id), ...c })
	pd.start({ poll: { id: 7 }, index: 1 })
	c.tick(5000)
	const back = pd.undo()
	assert.equal(back.poll.id, 7)
	c.tick(20000)
	assert.deepEqual(done, [])
	assert.equal(c.pending, 0)
	assert.equal(pd.undo(), null)
})

test('a second delete commits the first at once', () => {
	const c = clock()
	const done = []
	const pd = pendingDelete({ commit: (it) => done.push(it.poll.id), ...c })
	pd.start({ poll: { id: 7 }, index: 1 })
	pd.start({ poll: { id: 8 }, index: 2 })
	assert.deepEqual(done, [7])
	assert.equal(pd.item.poll.id, 8)
	c.tick(UNDO_MS)
	assert.deepEqual(done, [7, 8])
})

test('flush (leaving the deck) commits now, and only once', () => {
	const c = clock()
	const done = []
	const pd = pendingDelete({ commit: (it) => done.push(it.poll.id), ...c })
	pd.start({ poll: { id: 7 }, index: 0 })
	pd.flush()
	pd.flush()
	c.tick(UNDO_MS)
	assert.deepEqual(done, [7])
})

test('pause holds the remaining time, resume goes on with it', () => {
	const c = clock()
	const done = []
	const pd = pendingDelete({ commit: (it) => done.push(it.poll.id), ...c })
	pd.start({ poll: { id: 7 }, index: 0 })
	c.tick(4000)
	pd.pause()
	c.tick(60000)
	assert.deepEqual(done, [], 'paused: nothing')
	pd.resume()
	c.tick(5999)
	assert.deepEqual(done, [])
	c.tick(1)
	assert.deepEqual(done, [7])
})

test('a reload during the undo time keeps the waiting question hidden', () => {
	assert.equal(ids(withoutWaiting(deck(1, 2, 3), { poll: { id: 2 } })), '1,3')
	assert.equal(ids(withoutWaiting(deck(1, 2, 3), null)), '1,2,3')
})

test('undo puts the question back at its place', () => {
	assert.equal(ids(restoreRow(deck(1, 3), { poll: { id: 2 }, index: 1 })), '1,2,3')
	assert.equal(ids(restoreRow(deck(1, 3), { poll: { id: 2 }, index: 0 })), '2,1,3')
})

test('undo after the deck got shorter: at the end', () => {
	assert.equal(ids(restoreRow(deck(1), { poll: { id: 5 }, index: 4 })), '1,5')
	assert.equal(ids(restoreRow(deck(), { poll: { id: 5 }, index: 2 })), '5')
})

test('undo never doubles a question already back from a reload', () => {
	assert.equal(ids(restoreRow(deck(1, 2, 3), { poll: { id: 2 }, index: 1 })), '1,2,3')
})

test('focus after a removal: the row now there, else the one before, else none', () => {
	assert.equal(focusAfterRemove(deck(1, 3), 1), 3)
	assert.equal(focusAfterRemove(deck(1, 2), 2), 2)
	assert.equal(focusAfterRemove(deck(), 0), 0)
})

test('insert below: the new question right under its anchor', () => {
	assert.equal(ids(placeBelow(deck(1, 2, 3, 9), 9, 1)), '1,9,2,3')
	assert.equal(ids(placeBelow(deck(1, 2, 3, 9), 9, 3)), '1,2,3,9')
	assert.equal(ids(placeBelow(deck(1, 2, 3, 9), 9, 42)), '1,2,3,9', 'anchor gone: stays at the end')
})

test('meta line: type · time · solution · image, empty parts left out', () => {
	assert.deepEqual(metaParts({ type: 'Multiple choice', time: '30 s', solution: 'Answer B', image: 'with image' }), ['Multiple choice', '30 s', 'Answer B', 'with image'])
	assert.deepEqual(metaParts({ type: 'Word cloud', time: '', solution: '', image: '' }), ['Word cloud'])
	assert.deepEqual(metaParts({ type: 'Slide', time: '', solution: '', image: 'with image' }), ['Slide', 'with image'])
})

console.log(`==== deck-rows: ${passed} ok / ${failures.length} failed ====`)
process.exit(failures.length ? 1 : 0)
