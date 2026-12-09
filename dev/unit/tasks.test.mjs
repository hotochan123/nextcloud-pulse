#!/usr/bin/env node
// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Unit test for src/util/tasks.js: the tasks of the desk's task bar ("Waiting for
// you") from the polled data, in their fixed order, without a browser.
//
//   node dev/unit/tasks.test.mjs      # exit 0 = all green
import assert from 'node:assert/strict'
import { readFileSync, readdirSync, statSync } from 'node:fs'
import { dirname, join, relative } from 'node:path'
import { fileURLToPath } from 'node:url'
import { deskTasks } from '../../src/util/tasks.js'

const APP = join(dirname(fileURLToPath(import.meta.url)), '..', '..')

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
const pick = (list) => list.map((x) => x.key + ':' + x.count)

const TEXT = { type: 'text' }
const textResults = {
	answers: [
		{ status: 'pending', ai: true },
		{ status: 'pending', ai: false },
		{ status: 'pending' },
		{ status: 'accepted', ai: true },
	],
}

test('free text: open answers and AI suggestions of the open ones', () => {
	const t = deskTasks({ poll: TEXT, results: textResults, aiSuggest: true })
	assert.deepEqual(pick(t), ['grade:3', 'ai:2'])
	assert.equal(t[0].target, 'grade')
	assert.equal(t[1].target, 'suggest')
})

test('no AI suggestion task while suggestions are off', () => {
	assert.deepEqual(pick(deskTasks({ poll: TEXT, results: textResults, aiSuggest: false })), ['grade:3'])
})

test('held back answers: free text and word cloud', () => {
	const text = deskTasks({ poll: TEXT, results: { answers: [{ status: 'accepted', mod: 'held' }, { status: 'accepted', mod: 'shown' }] } })
	assert.deepEqual(pick(text), ['held:1'])
	assert.equal(text[0].target, 'grade')
	const words = deskTasks({ poll: { type: 'words' }, results: { moderation: { items: [{ state: 'held' }, { state: 'held' }, { state: 'shown' }] } } })
	assert.deepEqual(pick(words), ['held:2'])
	assert.equal(words[0].target, 'filter')
})

test('audience questions, also without a question', () => {
	assert.deepEqual(pick(deskTasks({ qaFresh: 2 })), ['qa:2'])
	assert.deepEqual(pick(deskTasks({ poll: null, results: null, qaFresh: 0 })), [])
	assert.deepEqual(pick(deskTasks({ qaFresh: -3 })), [])
})

test('slides, choice questions and missing results give no answer tasks', () => {
	assert.deepEqual(deskTasks({ poll: { type: 'slide' }, results: textResults }), [])
	assert.deepEqual(deskTasks({ poll: { type: 'choice' }, results: textResults }), [])
	assert.deepEqual(deskTasks({ poll: TEXT, results: null }), [])
	assert.deepEqual(deskTasks(), [])
})

test('fixed order: grade, ai, held, qa', () => {
	const results = { answers: [{ status: 'pending', ai: true, mod: 'held' }] }
	assert.deepEqual(deskTasks({ poll: TEXT, results, aiSuggest: true, qaFresh: 1 }).map((x) => x.key), ['grade', 'ai', 'held', 'qa'])
})

// The desk jumps with scrollTo (HANDOFF §0.7): no new scrollIntoView call in src/; the composer lost its own
// (it opens at the row, K5), only the run view keeps one.
test('no new scrollIntoView call in src/', () => {
	const hits = []
	const walk = (dir) => {
		for (const name of readdirSync(dir)) {
			const f = join(dir, name)
			if (statSync(f).isDirectory()) walk(f)
			else if (/\.(vue|js)$/.test(name)) readFileSync(f, 'utf8').split('\n').forEach((line) => { if (/\.scrollIntoView\(/.test(line)) hits.push(relative(APP, f) + ': ' + line.trim()) })
		}
	}
	walk(join(APP, 'src'))
	assert.equal(hits.length, 1, hits.join('\n'))
	assert.ok(hits.some((h) => /^src\/components\/PaceRun\.vue: /.test(h)), hits.join('\n'))
})

console.log(`\n==== tasks.js: ${passed} ok / ${failures.length} failed ====`)
process.exit(failures.length ? 1 : 0)
