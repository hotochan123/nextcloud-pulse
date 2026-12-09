#!/usr/bin/env node
// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Unit test for src/util/summary-overview.js: the tiles and jump-mark values
// of the summary (first place with ties, most chosen, open free text, the
// share of full marks, "–" without a value).
//
//   node dev/unit/summary-overview.test.mjs      # exit 0 = all green
import assert from 'node:assert/strict'
import { firstPlace, mostChosen, openAnswers, questionRate, toGrade, tocLabel } from '../../src/util/summary-overview.js'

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

const text = (...statuses) => ({ type: 'text', total: statuses.length, answers: statuses.map((status, i) => ({ norm: 'a' + i, count: 1, status })), fullyCorrect: statuses.filter((s) => s === 'accepted').length })
const choice = (counts, fullyCorrect = null) => ({ type: 'choice', total: counts.reduce((a, b) => a + b, 0), fullyCorrect, results: counts.map((count, i) => ({ id: 'o' + i, label: 'Option ' + i, count })) })

test('open answers: pending only, not accepted or rejected', () => {
	assert.equal(openAnswers(text('accepted', 'pending', 'rejected', 'pending')), 2)
	assert.equal(openAnswers(choice([1, 2])), 0)
	assert.equal(openAnswers(null), 0)
})

test('to be graded: the sum over all questions, the first question with open answers', () => {
	const out = toGrade([{ results: choice([1]) }, { results: text('accepted') }, { results: text('pending') }, { results: text('pending', 'pending') }])
	assert.deepEqual(out, { count: 3, first: 2 })
	assert.deepEqual(toGrade([{ results: text('accepted') }]), { count: 0, first: -1 })
	assert.deepEqual(toGrade(undefined), { count: 0, first: -1 })
})

test('rate: whole percent of full marks', () => {
	assert.deepEqual(questionRate(choice([2, 6], 6)), { kind: 'percent', percent: 75 })
	assert.deepEqual(questionRate(choice([1, 2], 1)), { kind: 'percent', percent: 33 })
	assert.deepEqual(questionRate(choice([0, 3], 0)), { kind: 'percent', percent: 0 })
})

test('rate: open free text is a task, not a percentage', () => {
	assert.deepEqual(questionRate(text('accepted', 'pending')), { kind: 'open', count: 1 })
})

test('rate: no value without fullyCorrect (poll) or without answers, never estimated', () => {
	assert.deepEqual(questionRate(choice([3, 1], null)), { kind: 'none' })
	assert.deepEqual(questionRate(choice([0, 0], 0)), { kind: 'none' })
	assert.deepEqual(questionRate({ type: 'multi', total: 4 }), { kind: 'none' })
	assert.deepEqual(questionRate(null), { kind: 'none' })
})

test('first place: score and all names on rank 1', () => {
	const rows = [{ rank: 1, nickname: 'Mira', score: 7874 }, { rank: 1, nickname: 'Jonas', score: 7874 }, { rank: 3, nickname: 'Felix', score: 7870 }]
	assert.deepEqual(firstPlace(rows), { score: 7874, names: ['Mira', 'Jonas'] })
	assert.deepEqual(firstPlace([{ rank: 1, nickname: 'Solo', score: 10 }]), { score: 10, names: ['Solo'] })
	assert.equal(firstPlace([]), null)
	assert.equal(firstPlace(null), null)
})

test('most chosen: the option with the most votes over all choice questions', () => {
	const out = mostChosen([{ results: choice([1, 4]) }, { results: text('pending') }, { results: choice([2, 7, 0]) }])
	assert.deepEqual(out, { label: 'Option 1', count: 7, question: 3 })
})

test('most chosen: a tie goes to the earlier question, then the earlier option', () => {
	assert.deepEqual(mostChosen([{ results: choice([5, 5]) }, { results: choice([5]) }]), { label: 'Option 0', count: 5, question: 1 })
})

test('most chosen: none without votes or without choice questions', () => {
	assert.equal(mostChosen([{ results: choice([0, 0]) }]), null)
	assert.equal(mostChosen([{ results: { type: 'words', total: 3, results: [] } }]), null)
	assert.equal(mostChosen([]), null)
})

test('toc label: short questions stay, long ones are cut after 80 characters with …', () => {
	assert.equal(tocLabel('Capital of France?'), 'Capital of France?')
	assert.equal(tocLabel('a\n  b'), 'a b')
	const long = 'x'.repeat(200)
	assert.equal(tocLabel(long), 'x'.repeat(80) + '…')
	assert.equal(tocLabel('x'.repeat(80)), 'x'.repeat(80))
	assert.equal(Array.from(tocLabel('😀'.repeat(100))).length, 81, 'an emoji counts as one character and is never split')
	assert.equal(tocLabel(null), '')
})

console.log(`==== summary-overview: ${passed} ok / ${failures.length} failed ====`)
process.exit(failures.length ? 1 : 0)
