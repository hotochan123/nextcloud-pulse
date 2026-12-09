#!/usr/bin/env node
// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Unit test for src/util/rank-groups.js: ties on the desk's leaderboard as one
// group per rank, cut after whole groups.
//
//   node dev/unit/rank-groups.test.mjs      # exit 0 = all green
import assert from 'node:assert/strict'
import { rankGroups } from '../../src/util/rank-groups.js'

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
const rows = (...ranks) => ranks.map((rank, i) => ({ rank, nickname: 'P' + i, score: 100 - rank }))
const sizes = (out) => out.groups.map((g) => g.rank + ':' + g.rows.length)

test('ranks 1,1,1,4,5,5 make three groups', () => {
	assert.deepEqual(sizes(rankGroups(rows(1, 1, 1, 4, 5, 5))), ['1:3', '4:1', '5:2'])
})

test('limit 5: the group that reaches 5 stands whole, nothing left', () => {
	const out = rankGroups(rows(1, 1, 1, 4, 5, 5), 5)
	assert.deepEqual(sizes(out), ['1:3', '4:1', '5:2'])
	assert.equal(out.rest, 0)
})

test('limit 4: two groups and two people behind them', () => {
	const out = rankGroups(rows(1, 1, 1, 4, 5, 5), 4)
	assert.deepEqual(sizes(out), ['1:3', '4:1'])
	assert.equal(out.rest, 2)
})

test('a row the server marks shared without its partner in the list stays a group of one', () => {
	const out = rankGroups([{ rank: 1, shared: false }, { rank: 2, shared: true }])
	assert.deepEqual(sizes(out), ['1:1', '2:1'])
})

test('no rows, no groups', () => {
	assert.deepEqual(rankGroups([]), { groups: [], rest: 0 })
	assert.deepEqual(rankGroups(null), { groups: [], rest: 0 })
})

console.log(`\n==== rank-groups.js: ${passed} ok / ${failures.length} failed ====`)
process.exit(failures.length ? 1 : 0)
