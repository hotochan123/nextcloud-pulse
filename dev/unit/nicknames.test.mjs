#!/usr/bin/env node
// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Unit test for src/util/nicknames.js, the phone's half of "Generated nicknames", without a browser:
//
//   node dev/unit/nicknames.test.mjs      # exit 0 = all green
//
// - nameLanguage: German lists for de / de_DE / de-AT, English for everything else.
// - NICKNAME_NUMBERS: 10 … 99 without the skipped hate codes (88, 18 …).
// - suggestNames: n different "<word> <number>" names of one language, none of the ones to avoid
//   ("Roll again"), also with a random source that repeats itself.
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

const APP = join(dirname(fileURLToPath(import.meta.url)), '..', '..')
// Node cannot import the JSON the bundle imports without an attribute: load the module with the
// word list put in place of its import line.
const WORDS = JSON.parse(readFileSync(join(APP, 'lib/Service/nickname-words.json'), 'utf8'))
const src = readFileSync(join(APP, 'src/util/nicknames.js'), 'utf8')
	.replace(/^import WORDS from .*$/m, 'const WORDS = ' + JSON.stringify(WORDS))
const { NICKNAME_NUMBERS, nameLanguage, suggestNames } = await import('data:text/javascript,' + encodeURIComponent(src))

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

function valid(lang, name) {
	const [word, num, ...rest] = name.split(' ')
	return rest.length === 0 && WORDS[lang].words.includes(word) && NICKNAME_NUMBERS.includes(num)
}

test('nameLanguage: German for de and its regions, English otherwise', () => {
	for (const c of ['de', 'de_DE', 'de-AT', 'DE']) assert.equal(nameLanguage(c), 'de', c)
	for (const c of ['en', 'en_GB', 'fr', 'dex', '', undefined, null]) assert.equal(nameLanguage(c), 'en', String(c))
})

test('NICKNAME_NUMBERS: two digits, hate codes left out', () => {
	assert.equal(NICKNAME_NUMBERS[0], '10')
	assert.equal(NICKNAME_NUMBERS.at(-1), '99')
	for (const n of ['14', '18', '28', '88']) assert.ok(!NICKNAME_NUMBERS.includes(n), n)
	assert.equal(NICKNAME_NUMBERS.length, 90 - WORDS.numbers.skip.length)
})

test('suggestNames: three different names of the language', () => {
	for (const lang of ['de', 'en']) {
		for (let i = 0; i < 200; i++) {
			const names = suggestNames(lang)
			assert.equal(names.length, 3)
			assert.equal(new Set(names).size, 3)
			for (const n of names) assert.ok(valid(lang, n), lang + ': ' + n)
		}
	}
})

test('suggestNames: "Roll again" avoids the names shown before', () => {
	for (let i = 0; i < 200; i++) {
		const first = suggestNames('de')
		const next = suggestNames('de', 3, first)
		assert.equal(next.length, 3)
		for (const n of next) assert.ok(!first.includes(n), n)
	}
})

test('suggestNames: a repeating random source still gives different names and ends', () => {
	const seq = [0, 0, 0, 0, 0.5, 0, 0.99, 0]
	let i = 0
	const names = suggestNames('en', 3, [], () => seq[i++] ?? 0)
	assert.deepEqual(names, [
		WORDS.en.words[0] + ' 10',
		WORDS.en.words[Math.floor(0.5 * WORDS.en.words.length)] + ' 10',
		WORDS.en.words.at(-1) + ' 10',
	])
	assert.deepEqual(suggestNames('en', 3, [], () => 0), [WORDS.en.words[0] + ' 10'], 'a stuck source ends')
})

test('suggestNames: unknown list language falls back to English', () => {
	for (const n of suggestNames('fr')) assert.ok(valid('en', n), n)
})

console.log(`==== nicknames: ${passed} ok / ${failures.length} failed ====`)
process.exit(failures.length ? 1 : 0)
