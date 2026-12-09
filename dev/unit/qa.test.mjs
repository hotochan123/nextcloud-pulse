#!/usr/bin/env node
// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Unit test for src/util/qa.js (audience questions): the type size step of
// the projector and the desk's groups, without a browser and without Nextcloud.
//
//   node dev/unit/qa.test.mjs      # exit 0 = all green
import assert from 'node:assert/strict'
import { qaSizeClass, qaGroups } from '../../src/util/qa.js'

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

test('size step by length in code points', () => {
	assert.equal(qaSizeClass(''), 's')
	assert.equal(qaSizeClass(undefined), 's')
	assert.equal(qaSizeClass('a'.repeat(80)), 's')
	assert.equal(qaSizeClass('a'.repeat(81)), 'm')
	assert.equal(qaSizeClass('a'.repeat(160)), 'm')
	assert.equal(qaSizeClass('a'.repeat(161)), 'l')
	assert.equal(qaSizeClass('a'.repeat(280)), 'l')
	// an emoji is one character, not two UTF-16 units
	assert.equal(qaSizeClass('😀'.repeat(80)), 's')
})

test('desk groups: new oldest first, released by votes, answered and hidden apart', () => {
	const items = [
		{ id: 1, state: 'live', votes: 1, createdAt: 10 },
		{ id: 2, state: 'new', votes: 0, createdAt: 30 },
		{ id: 3, state: 'screen', votes: 5, createdAt: 20 },
		{ id: 4, state: 'new', votes: 0, createdAt: 5 },
		{ id: 5, state: 'answered', votes: 9, createdAt: 1 },
		{ id: 6, state: 'hidden', votes: 0, createdAt: 2 },
		{ id: 7, state: 'live', votes: 1, createdAt: 3 },
	]
	const g = qaGroups(items)
	assert.deepEqual(g.fresh.map((q) => q.id), [4, 2])
	assert.deepEqual(g.live.map((q) => q.id), [3, 7, 1])
	assert.deepEqual(g.answered.map((q) => q.id), [5])
	assert.deepEqual(g.hidden.map((q) => q.id), [6])
	assert.deepEqual(qaGroups(null), { fresh: [], live: [], answered: [], hidden: [] })
})

console.log(`\n==== qa.js: ${passed} ok / ${failures.length} failed ====`)
process.exit(failures.length ? 1 : 0)
