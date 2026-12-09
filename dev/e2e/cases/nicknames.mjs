// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// nicknames: "Generated nicknames" of a quiz room. The desk switches it on in the deck's settings; a phone (dark, German,
// touch) shows three German names to pick from and no text field, "Roll again" shows three others, a tap picks one,
// "Let's go" joins with it and the room's leaderboard lists the name; a second phone (light, English) gets English names; a
// free name sent over the API is refused. The name form stays inside the screen with 44 px targets, also with the
// longest generated name (STRESS.md S2.8) on a phone at zoom 200 %.

import { readFileSync } from 'node:fs'
import { APP, ApiPhone, api, expect, expectLayout, until } from '../lib/harness.mjs'
import { deckSetting, press } from '../lib/flows.mjs'

// The lists the server checks against (run.sh mounts them, PULSE_E2E_WORDS): no word is in both languages
// (NicknameGeneratorTest), so a name's word tells its language.
const WORDS = JSON.parse(readFileSync(process.env.PULSE_E2E_WORDS || new URL('../../../lib/Service/nickname-words.json', import.meta.url), 'utf8'))

const Q = { type: 'choice', question: 'Capital of France?', options: ['Berlin', 'Paris', 'Rome'], correctIndex: 1, timeLimit: 60 }
const LONGEST = 'Schmetterling 99'

const names = (page) => page.locator('.nick-choice .nick-choice-name').allInnerTexts().then((l) => l.map((s) => s.trim()))

async function nameForm(page, lang) {
	await until(async () => (await names(page)).length === 3, `${page.e2eLabel}: three names to pick from`)
	const shown = await names(page)
	expect(new Set(shown).size === 3, `${page.e2eLabel}: three different names`, shown)
	expect(await page.locator('.nick-input').count() === 0, `${page.e2eLabel}: no text field`)
	// "<word> <number>" with a word of the phone's language ("Eiche 42" / "Maple 42").
	expect(shown.every((n) => /^\p{Lu}\p{Ll}+ [1-9][0-9]$/u.test(n) && WORDS[lang].words.includes(n.split(' ')[0])),
		`${page.e2eLabel}: names of the phone's language (${lang})`, shown)
	const targets = await page.locator('.nick-choice, .nick-roll, .nick button.submit').evaluateAll((els) => els.map((el) => {
		const b = el.getBoundingClientRect()
		return { cls: el.className, h: Math.round(b.height), w: Math.round(b.width) }
	}))
	expect(targets.length === 5 && targets.every((t) => t.h >= 44), `${page.e2eLabel}: picks, "Roll again" and the join button at least 44 px high`, targets)
	await expectLayout(page, '.pulse-part', `${page.e2eLabel} name form`, false, { text: true })
	return shown
}

export async function nicknames(world) {
	const { code } = await world.room('quiz', 'E2E nicknames', [Q])

	// The switch, in the deck's settings dialog.
	const desk = await world.page('laptop', 'light', { moderator: true, label: 'desk' })
	await desk.goto(APP + '/room/' + code)
	await deckSetting(desk, 'Generated nicknames')
	await until(async () => (await api('GET', '/' + code)).generatedNames === true, 'the room has generated nicknames on')

	// German phone: pick, roll, join.
	const de = await world.page('phone', 'dark', { label: 'phone de', locale: 'de-DE' })
	await de.goto(APP + '/s/' + code)
	const first = await nameForm(de, 'de')
	await press(de.locator('.nick-roll'))
	await until(async () => {
		const next = await names(de)
		return next.length === 3 && next.every((n) => !first.includes(n))
	}, 'phone de: "Roll again" shows three other names')
	const rolled = await names(de)
	await press(de.locator('.nick-choice').nth(1))
	expect(await de.locator('.nick-choice').nth(1).getAttribute('aria-pressed') === 'true', 'phone de: the tapped name is picked')
	expect(await de.locator('.nick-choice[aria-pressed="true"]').count() === 1, 'phone de: one name picked')
	await press(de.locator('.nick button.submit'))
	await until(() => de.locator('.you').first().isVisible(), 'phone de joined')
	expect((await de.locator('.you').first().innerText()).includes(rolled[1]), 'phone de: joined with the picked name', rolled[1])
	const players = await api('GET', '/' + code + '/leaderboard')
	expect(players.some((p) => p.nickname === rolled[1]), 'the room lists the picked name', players)

	// English phone.
	const en = await world.page('phone', 'light', { label: 'phone en', locale: 'en-US' })
	await en.goto(APP + '/s/' + code)
	await nameForm(en, 'en')

	// A free name over the API is refused; a generated one already taken as well.
	for (const [name, why] of [['Anna', 'Please choose one of the suggested names.'], [rolled[1], 'This name is already taken.']]) {
		let refused = ''
		try {
			await new ApiPhone(code).join(name)
		} catch (e) {
			refused = e.message
		}
		expect(/-> 400 /.test(refused) && refused.includes(why), `API join "${name}" is refused`, refused)
	}

	// The longest generated name on a phone at zoom 200 % (STRESS.md S2.8): wraps inside the screen, nothing cut.
	const zoom = await world.page('zoomPhone', 'dark', { label: 'phone zoom', locale: 'de-DE' })
	await zoom.goto(APP + '/s/' + code)
	await until(async () => (await names(zoom)).length === 3, 'phone zoom: three names')
	await zoom.locator('.nick-choice .nick-choice-name').first().evaluate((el, text) => { el.textContent = text }, LONGEST)
	await expectLayout(zoom, '.pulse-part', 'phone zoom name form, longest name', false, { text: true })
}
