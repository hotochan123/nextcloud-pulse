#!/usr/bin/env node
// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Deck file import on the client (src/util/deck-file.js): which questions of
// a preview are ticked and sent, and the body of the request. The file limit
// matches the server's (lib/Service/DeckFile.php).
//
//   node dev/unit/deck-file.test.mjs      # exit 0 = all green
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { EXPORT_FORMATS, FILE_MAX, TEMPLATE_FORMATS, baseName, categoryGroups, fileNameOf, groupState, initialPicks, pickedIndexes, quizOnlyCount, setGroup, sourceBody } from '../../src/util/deck-file.js'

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

const preview = [
	{ i: 0, type: 'choice', valid: true, quizOnly: false },
	{ i: 1, type: 'multi', valid: false, quizOnly: true, reason: 'Only in quiz rooms.' },
	{ i: 2, type: 'choice', valid: false, quizOnly: false, reason: 'Options are missing.' },
	{ i: 3, type: 'slide', valid: true, quizOnly: false },
]

test('valid questions start ticked, invalid ones do not', () => {
	assert.deepEqual(initialPicks(preview), [true, false, false, true])
})

test('only ticked valid questions are sent, by their server index', () => {
	assert.deepEqual(pickedIndexes(preview, [true, true, true, true]), [0, 3])
	assert.deepEqual(pickedIndexes(preview, [false, true, false, true]), [3])
	assert.deepEqual(pickedIndexes([], []), [])
})

test('quiz-only questions are counted for the poll-room notice', () => {
	assert.equal(quizOnlyCount(preview), 1)
	assert.equal(quizOnlyCount([]), 0)
})

test('body: a device file, or a path; lists as JSON', () => {
	const file = new File(['x'], 'mine.pulse')
	let b = sourceBody({ file }, { pick: [0, 3], code: 'ABCDEF' })
	assert.equal(b.get('file').name, 'mine.pulse')
	assert.equal(b.get('pick'), '[0,3]')
	assert.equal(b.get('code'), 'ABCDEF')
	assert.equal(b.get('path'), null)
	b = sourceBody({ path: '/Pulse/a.pulse' })
	assert.equal(b.get('path'), '/Pulse/a.pulse')
	assert.equal(b.get('file'), null)
})

test('file name of a path', () => {
	assert.equal(baseName('/Pulse/Quiz – Deck.pulse'), 'Quiz – Deck.pulse')
	assert.equal(baseName(''), '')
})

test('the file input has no type filter (Android greys out the unknown .pulse); limit matches DeckFile', () => {
	const vue = readFileSync(new URL('../../src/components/DeckImportDialog.vue', import.meta.url), 'utf8')
	assert.ok(!/<input[^>]*type="file"[^>]*accept/s.test(vue), 'no accept on the deck file input')
	const php = readFileSync(new URL('../../lib/Service/DeckFile.php', import.meta.url), 'utf8')
	assert.match(php, /FILE_MAX = 64 \* 1024 \* 1024;/)
	assert.equal(FILE_MAX, 64 * 1024 * 1024)
})

test('file name of a download', () => {
	assert.equal(fileNameOf("attachment; filename=Quiz - Deck.pulse; filename*=utf-8''Quiz%20%E2%80%93%20Deck%202026-11-23.pulse"), 'Quiz – Deck 2026-11-23.pulse')
	assert.equal(fileNameOf('attachment; filename="a b.pulse"'), 'a b.pulse')
	assert.equal(fileNameOf('attachment; filename=x.pulse'), 'x.pulse')
	assert.equal(fileNameOf(''), '')
})

test('template formats match the route of the server', () => {
	assert.deepEqual([...TEMPLATE_FORMATS], ['csv', 'xlsx'])
	const routes = readFileSync(new URL('../../appinfo/routes.php', import.meta.url), 'utf8')
	assert.match(routes, /'\/api\/1\.0\/import\/template\.\{format\}'.*'format' => 'csv\|xlsx'/)
})

test('a question of a type Pulse lacks is shown as not supported', () => {
	const vue = readFileSync(new URL('../../src/components/DeckImportDialog.vue', import.meta.url), 'utf8')
	assert.match(vue, /q\.type \? typeLabel\(q\.type\) : t\('pulse', 'Not supported'\)/)
})

const moodle = [
	{ i: 0, type: 'choice', valid: true, category: 'Unit 1' },
	{ i: 1, type: '', valid: false, category: 'Unit 1', reason: 'not supported' },
	{ i: 2, type: 'multi', valid: true, category: 'Unit 2' },
	{ i: 3, type: 'text', valid: true, category: 'Unit 1' },
	{ i: 4, type: '', valid: false, category: '' },
]

test('Moodle questions are grouped by category in file order, other formats stay flat', () => {
	assert.deepEqual(categoryGroups(moodle), [
		{ category: 'Unit 1', ks: [0, 1, 3] },
		{ category: 'Unit 2', ks: [2] },
		{ category: '', ks: [4] },
	])
	assert.equal(categoryGroups(preview), null)
	assert.equal(categoryGroups([]), null)
})

test('the head of a category is on, off, mixed or has nothing to pick', () => {
	assert.equal(groupState(moodle, [true, false, true, true, false], [0, 1, 3]), 'on')
	assert.equal(groupState(moodle, [false, false, true, false, false], [0, 1, 3]), 'off')
	assert.equal(groupState(moodle, [true, false, true, false, false], [0, 1, 3]), 'mixed')
	assert.equal(groupState(moodle, [false, false, false, false, false], [4]), 'none')
})

test('switching a category ticks only its valid questions', () => {
	const off = setGroup(moodle, [true, false, true, true, false], [0, 1, 3], false)
	assert.deepEqual(off, [false, false, true, false, false])
	assert.deepEqual(setGroup(moodle, off, [0, 1, 3], true), [true, false, true, true, false])
	assert.deepEqual(pickedIndexes(moodle, setGroup(moodle, initialPicks(moodle), [2], false)), [0, 3])
})

test('export formats match the server', () => {
	assert.deepEqual([...EXPORT_FORMATS], ['pulse', 'moodle'])
	const php = readFileSync(new URL('../../lib/Controller/DeckFileController.php', import.meta.url), 'utf8')
	assert.match(php, /getParam\('format'\) === 'moodle'/)
})

console.log(`==== deck-file: ${passed} ok / ${failures.length} failed ====`)
process.exit(failures.length ? 1 : 0)
