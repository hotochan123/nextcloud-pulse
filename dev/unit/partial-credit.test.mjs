#!/usr/bin/env node
// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Unit test for src/util/partial-credit.js, without a browser and without
// Nextcloud:
//
//   node dev/unit/partial-credit.test.mjs      # exit 0 = all green
//
// - partlyPercent()/partlyRightText(): what the phone shows for a partly right
//   answer (share 0…1 from the server), and nothing for none, all or garbage.
// - creditLine(): the summary line of a partial-credit question after the
//   reveal, with hostile values kept to whole numbers.
// - PARTIAL_TYPES matches the server's Poll::PARTIAL_TYPES.
//
// Without Nextcloud's translation bundle t() returns the English source texts.
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { PARTIAL_TYPES, creditLine, partlyPercent, partlyRightText } from '../../src/util/partial-credit.js'

let passed = 0
const failures = []
function test(name, fn) {
	try {
		fn()
		passed++
	} catch (e) {
		failures.push(name)
		console.error(`FAIL ${name}\n     ${e.message}`)
	}
}

test('partlyPercent: whole percent between 1 and 99', () => {
	assert.equal(partlyPercent(0.6), 60)
	assert.equal(partlyPercent(0.6667), 67)
	assert.equal(partlyPercent(0.3333), 33)
	assert.equal(partlyPercent(0.999), 99, 'never reads as 100 %')
	assert.equal(partlyPercent(0.001), 1, 'never reads as 0 %')
})

test('partlyPercent: null for no share, nothing right, all right and garbage', () => {
	for (const v of [null, undefined, 0, 1, 1.5, -0.2, NaN, Infinity, '0.5', {}, []]) {
		assert.equal(partlyPercent(v), null, String(v))
	}
})

test('partlyRightText: the phone verdict', () => {
	assert.equal(partlyRightText(0.6), 'Partly right – 60 %')
	assert.equal(partlyRightText(1), '')
	assert.equal(partlyRightText(null), '')
})

test('creditLine: counts and average of the question', () => {
	assert.equal(creditLine({ full: 3, partial: 5, average: 58 }), '3 right · 5 partly right – average 58 %')
	assert.equal(creditLine({ full: 120, partial: 345, average: 100 }), '120 right · 345 partly right – average 100 %')
	assert.equal(creditLine(null), '')
	assert.equal(creditLine('x'), '')
	assert.equal(creditLine({ full: '<b>', partial: -4, average: 250 }), '0 right · 0 partly right – average 100 %')
})

test('PARTIAL_TYPES equals Poll::PARTIAL_TYPES', () => {
	const php = readFileSync(new URL('../../lib/Db/Poll.php', import.meta.url), 'utf8')
	const m = php.match(/PARTIAL_TYPES = \[([^\]]*)\]/)
	assert.ok(m, 'constant found')
	assert.deepEqual(m[1].split(',').map((s) => s.trim().replace(/'/g, '')), PARTIAL_TYPES)
})

console.log(`\n==== partial-credit.js: ${passed} ok / ${failures.length} failed ====`)
process.exit(failures.length ? 1 : 0)
