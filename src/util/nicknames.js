/**
 * SPDX-FileCopyrightText: 2026 hotochan123
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/*
 * Generated nicknames on the phone ("Generated nicknames" of a quiz room):
 * "<word> <number>" names ("Eiche 42") drawn from the same lists the server
 * checks against (lib/Service/nickname-words.json, NicknameGenerator::isGenerated).
 */
import WORDS from '../../lib/Service/nickname-words.json'

/**
 * The numbers a name may end in, as strings ("10" … "99" without the skipped hate codes).
 *
 * @type {string[]}
 */
export const NICKNAME_NUMBERS = (() => {
	const { min, max, skip } = WORDS.numbers
	const out = []
	for (let i = min; i <= max; i++) if (!skip.includes(i)) out.push(String(i))
	return out
})()

/**
 * Language of the word lists for a Nextcloud language code: German for de, de_DE, …, else English.
 *
 * @param {string} code language code of the page (getLanguage())
 * @return {'de'|'en'}
 */
export function nameLanguage(code) {
	return /^de(?:[_-]|$)/i.test(String(code || '')) ? 'de' : 'en'
}

/**
 * $n different generated names of a language, none of them in `avoid`
 * (the ones shown before: "Roll again" shows three new ones).
 *
 * @param {'de'|'en'} lang list language
 * @param {number} [count] how many
 * @param {string[]} [avoid] names not to draw
 * @param {function(): number} [random] random number in [0, 1)
 * @return {string[]}
 */
export function suggestNames(lang, count = 3, avoid = [], random = Math.random) {
	const words = (WORDS[lang] || WORDS.en).words
	const pick = (list) => list[Math.min(list.length - 1, Math.floor(random() * list.length))]
	const out = []
	const skip = new Set(avoid)
	// Enough tries that a repeating random source still ends; 86 × 82 names leave plenty.
	for (let tries = 0; out.length < count && tries < 1000; tries++) {
		const name = pick(words) + ' ' + pick(NICKNAME_NUMBERS)
		if (!skip.has(name)) {
			skip.add(name)
			out.push(name)
		}
	}
	return out
}

export { WORDS as NICKNAME_WORDS }
