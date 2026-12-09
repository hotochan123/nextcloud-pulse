#!/usr/bin/env node
// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Unit test for src/util/reactions.js (live reactions): the order of the
// reactions (the same as on the server), the projector's rise plan and where
// each emoji starts (riseX), which desk hints show (hintView),
// without a browser and without Nextcloud.
//
//   node dev/unit/reactions.test.mjs      # exit 0 = all green
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { REACTIONS, risePlan, riseX, hintView, HINT_KINDS, MAX_FLYING, PER_KIND, MIN_GAP } from '../../src/util/reactions.js'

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

const zero = () => Object.fromEntries(REACTIONS.map(r => [r.kind, 0]))

test('same kinds in the same order as ReactionService::KINDS', () => {
	const php = readFileSync(new URL('../../lib/Service/ReactionService.php', import.meta.url), 'utf8')
	const m = php.match(/const KINDS = \[([^\]]*)\]/)
	assert.ok(m, 'KINDS not found')
	const kinds = [...m[1].matchAll(/'([a-z]+)'/g)].map(x => x[1])
	assert.deepEqual(REACTIONS.map(r => r.kind), kinds)
	assert.equal(REACTIONS.length, 6)
})

test('first update is only the baseline', () => {
	assert.deepEqual(risePlan(null, { heart: 40 }), [])
})

test('one emoji per new reaction, at most PER_KIND per kind', () => {
	const prev = zero()
	assert.deepEqual(risePlan(prev, { ...prev, heart: 1 }), ['heart'])
	assert.deepEqual(risePlan(prev, { ...prev, clap: 2, slower: 1 }), ['slower', 'clap', 'clap'])
	assert.equal(risePlan(prev, { ...prev, laugh: 50 }).length, PER_KIND)
})

test('at most MAX_FLYING at once, kinds take turns', () => {
	const prev = zero()
	const next = Object.fromEntries(REACTIONS.map(r => [r.kind, 9]))
	const plan = risePlan(prev, next)
	assert.equal(plan.length, MAX_FLYING)
	assert.deepEqual(plan.slice(0, 6), REACTIONS.map(r => r.kind))
	assert.equal(risePlan(prev, next, MAX_FLYING - 2).length, 2)
	assert.deepEqual(risePlan(prev, next, MAX_FLYING + 3), [])
})

test('a count that went down (room emptied) brings no emoji', () => {
	assert.deepEqual(risePlan({ ...zero(), heart: 7 }, zero()), [])
	assert.deepEqual(risePlan({ ...zero(), heart: 7 }, { ...zero(), heart: 1 }), [])
})

test('missing or broken counts count as 0', () => {
	assert.deepEqual(risePlan({}, { like: 'x', clap: 1 }), ['clap'])
})

test('riseX: spread over the whole width, always inside [0, 1]', () => {
	const tenths = new Set()
	let prev = null
	for (let i = 0; i < 1000; i++) {
		const x = riseX(Math.random, prev)
		assert.ok(Number.isFinite(x) && x >= 0 && x <= 1, String(x))
		tenths.add(Math.min(9, Math.floor(x * 10)))
		prev = x
	}
	assert.ok(tenths.size >= 8, 'tenths hit: ' + tenths.size)
})

test('riseX: too close to the emoji before, it draws once more', () => {
	let calls = 0
	const seq = [0.3, 0.8]
	assert.equal(riseX(() => seq[calls++], 0.32), 0.8)
	assert.equal(calls, 2)
	calls = 0
	assert.equal(riseX(() => seq[calls++], 0.3 + MIN_GAP + 0.01), 0.3, 'far enough: first draw')
	assert.equal(calls, 1)
	calls = 0
	assert.equal(riseX(() => { calls++; return 0.5 }, null), 0.5, 'no emoji before: one draw')
	assert.equal(calls, 1)
})

test('riseX: nonsense from the random source stays inside', () => {
	assert.equal(riseX(() => NaN), 0.5)
	assert.equal(riseX(() => -1), 0)
	assert.equal(riseX(() => 2), 1)
	assert.equal(riseX(() => undefined), 0.5)
})

test('hint kinds are the same as ReactionService::HINT_KINDS', () => {
	const php = readFileSync(new URL('../../lib/Service/ReactionService.php', import.meta.url), 'utf8')
	const m = php.match(/const HINT_KINDS = \[([^\]]*)\]/)
	assert.ok(m, 'HINT_KINDS not found')
	assert.deepEqual([...m[1].matchAll(/'([a-z]+)'/g)].map(x => x[1]), HINT_KINDS)
})

test('hintView: shows what the server sends, in the order of HINT_KINDS', () => {
	assert.deepEqual(hintView([], {}), { show: [], dismissed: {} })
	assert.deepEqual(hintView([{ kind: 'slower', count: 6 }, { kind: 'question', count: 5 }], {}).show,
		[{ kind: 'question', count: 5 }, { kind: 'slower', count: 6 }])
})

test('hintView: OK hides until more people join, below five forgets OK', () => {
	const slow = (n) => [{ kind: 'slower', count: n }]
	let d = { slower: 6 } // OK at 6
	let v = hintView(slow(6), d)
	assert.deepEqual(v.show, [])
	v = hintView(slow(6), v.dismissed)
	assert.deepEqual(v.show, [], 'still 6: stays hidden')
	v = hintView(slow(7), v.dismissed)
	assert.deepEqual(v.show, [{ kind: 'slower', count: 7 }], 'one more: back')
	assert.deepEqual(v.dismissed, {})
	d = { slower: 6 }
	v = hintView([], d)
	assert.deepEqual(v, { show: [], dismissed: {} }, 'below five: OK forgotten')
	v = hintView(slow(5), v.dismissed)
	assert.deepEqual(v.show, [{ kind: 'slower', count: 5 }], 'a new rise to five shows again')
	// OK of one kind leaves the other
	v = hintView([{ kind: 'question', count: 5 }, { kind: 'slower', count: 5 }], { slower: 5 })
	assert.deepEqual(v.show, [{ kind: 'question', count: 5 }])
	assert.deepEqual(v.dismissed, { slower: 5 })
})

test('hintView: broken input shows nothing', () => {
	assert.deepEqual(hintView(null, null).show, [])
	assert.deepEqual(hintView('x', 'y').show, [])
	assert.deepEqual(hintView([null, { kind: 'heart', count: 9 }, { kind: 'slower', count: '9' }, { kind: 'question', count: 1.5 }], { slower: 'x' }).show, [])
	assert.deepEqual(hintView([{ kind: 'slower', count: 5 }], { slower: 'x' }).show, [{ kind: 'slower', count: 5 }])
})

console.log(`==== reactions: ${passed} ok / ${failures.length} failed ====`)
process.exit(failures.length ? 1 : 0)
