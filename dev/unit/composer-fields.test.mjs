#!/usr/bin/env node
// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Unit test for src/util/composer-fields.js: the options of "Time per question"
// (a value from an import gets its own option) and the question length limit
// from the page's initial state; where the composer opens in the deck and whether
// its draft was changed.
//
//   node dev/unit/composer-fields.test.mjs      # exit 0 = all green
import assert from 'node:assert/strict'
import { TIME_CHOICES, timeOptions, questionMaxOf, composerSpot, draftKey } from '../../src/util/composer-fields.js'
import { emptyDraft } from '../../src/util/question-types.js'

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

test('a value of the list: the list as it is, nothing imported', () => {
	for (const v of TIME_CHOICES) {
		const opts = timeOptions(v)
		assert.deepEqual(opts.map((o) => o.value), TIME_CHOICES)
		assert.ok(opts.every((o) => !o.imported))
	}
})

test('120 s from an import: its own option, in order, marked imported', () => {
	const opts = timeOptions(120)
	assert.deepEqual(opts.map((o) => o.value), [10, 15, 20, 30, 45, 60, 90, 120])
	assert.deepEqual(opts.filter((o) => o.imported).map((o) => o.value), [120])
	assert.deepEqual(timeOptions(5).map((o) => o.value)[0], 5)
	assert.deepEqual(timeOptions(25).map((o) => o.value), [10, 15, 20, 25, 30, 45, 60, 90])
	assert.deepEqual(timeOptions('300').filter((o) => o.imported).map((o) => o.value), [300])
})

test('no time or nonsense: no extra option', () => {
	for (const v of [undefined, null, 0, -10, 12.5, 'abc', NaN]) {
		assert.deepEqual(timeOptions(v).map((o) => o.value), TIME_CHOICES, String(v))
	}
})

test('question limit: a positive whole number, else 1000', () => {
	assert.equal(questionMaxOf(1000), 1000)
	assert.equal(questionMaxOf(4000), 4000)
	assert.equal(questionMaxOf('250'), 250)
	for (const v of [undefined, null, 0, -5, 1.5, 'x', {}]) assert.equal(questionMaxOf(v), 1000, String(v))
})

test('composer spot: in the row it edits, below its anchor, else at the end', () => {
	const deck = [{ id: 4 }, { id: 7 }, { id: 9 }]
	assert.equal(composerSpot({ open: false, editingId: 7, insertAfterId: 0, deck }), '')
	assert.equal(composerSpot({ open: true, editingId: 4, insertAfterId: 0, deck }), 'p4')
	assert.equal(composerSpot({ open: true, editingId: 0, insertAfterId: 7, deck }), 'p7')
	assert.equal(composerSpot({ open: true, editingId: 0, insertAfterId: 0, deck }), 'end')
	assert.equal(composerSpot({ open: true, editingId: 0, insertAfterId: 0, deck: [] }), 'end')
	// the question is gone: editing has no place left, inserting goes to the end
	assert.equal(composerSpot({ open: true, editingId: 5, insertAfterId: 0, deck }), '')
	assert.equal(composerSpot({ open: true, editingId: 0, insertAfterId: 5, deck }), 'end')
})

test('draft key: equal for an untouched draft, different after any change', () => {
	const a = emptyDraft()
	assert.equal(draftKey(a), draftKey(emptyDraft()))
	const changes = [
		(d) => { d.question = 'x' },
		(d) => { d.options[1] = 'B' },
		(d) => { d.type = 'multi' },
		(d) => { d.correctIndex = 1 },
		(d) => { d.timeLimit = 45 },
		(d) => { d.explanation = 'why' },
		(d) => { d.pairs[0].left = 'L' },
		(d) => { d.imageRemove = true },
		(d) => { d.imageFile = { name: 'a.png', size: 10, lastModified: 1 } },
	]
	for (const change of changes) {
		const d = emptyDraft()
		change(d)
		assert.notEqual(draftKey(d), draftKey(a), String(change))
	}
	// the preview URL alone is no change
	const p = emptyDraft()
	p.imagePreview = 'blob:x'
	assert.equal(draftKey(p), draftKey(a))
	// another file is another change
	const f1 = emptyDraft(); f1.imageFile = { name: 'a.png', size: 10, lastModified: 1 }
	const f2 = emptyDraft(); f2.imageFile = { name: 'b.png', size: 10, lastModified: 1 }
	assert.notEqual(draftKey(f1), draftKey(f2))
})

console.log(`\n==== composer-fields.js: ${passed} ok / ${failures.length} failed ====`)
process.exit(failures.length ? 1 : 0)
