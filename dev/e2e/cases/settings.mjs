// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// settings: the deck's room settings. Under the deck title the line "How the session runs: …" says the room's
// settings in words; "Change" opens them as a dialog with switches (role switch) and two choices (role radio).
// Laptop (light): every switch that used to be a check mark in the deck menu works in the dialog, the line and the
// server follow at once, the practice run asks first; one filled button with and without the dialog; Escape closes
// it and the focus goes back to "Change". The deck menu holds no check items any more, "Share with colleagues"
// opens the share dialog. A self-paced quiz that is open locks "flow" and "practice run" with "Close the quiz
// first.". Line and dialog fit 1440×900 (light, the longest room title, STRESS S1.6), 820×1180 and a 390 px phone
// (dark, the account in German: the longest words), with 44 px switches on the phone and nothing sideways.

import { mkdirSync } from 'node:fs'
import { join } from 'node:path'
import { APP, OUT, URL_BASE, USER, PASS, api, expect, expectLayout, until } from '../lib/harness.mjs'
import { expectEqual } from '../lib/flows.mjs'

const Q = { type: 'choice', question: 'Capital of France?', options: ['Berlin', 'Paris'], correctIndex: 1, timeLimit: 30 }
const LONG_TITLE = 'Donaudampfschifffahrtsgesellsch Donaudampfschifffahrtsgesellsch Quizabend Saal'

const DIALOG = { name: 'How the session runs' }
const words = async (page) => (await page.locator('.pulse-settings-word').allInnerTexts()).map((s) => s.trim())

async function ocsUser(method, key, value) {
	const r = await fetch(URL_BASE + '/ocs/v2.php/cloud/users/' + encodeURIComponent(USER) + (method === 'GET' ? '?format=json' : ''), {
		method,
		headers: {
			Authorization: 'Basic ' + Buffer.from(USER + ':' + PASS).toString('base64'),
			'OCS-APIRequest': 'true',
			'Content-Type': 'application/json',
			Accept: 'application/json',
		},
		body: method === 'GET' ? undefined : JSON.stringify({ key, value }),
	})
	if (r.status >= 300) throw new Error(`OCS ${method} user -> ${r.status}`)
	return method === 'GET' ? (await r.json()).ocs.data : null
}

async function openDeck(page, code) {
	await page.goto(APP + '/room/' + code)
	await page.locator('.deck-head, .pace-run').first().waitFor()
	if (await page.locator('.pace-run').isVisible()) {
		await page.locator('.pace-top').getByRole('button', { name: 'More actions' }).click()
		await page.getByRole('menu').getByRole('menuitem', { name: 'Overview', exact: true }).click()
		await page.locator('.deck-head').waitFor()
	}
}

async function openDialog(page) {
	await page.locator('.pulse-settings-line').getByRole('button', { name: 'Change', exact: true }).click()
	const dialog = page.getByRole('dialog', DIALOG)
	await dialog.waitFor()
	return dialog
}

const primaries = (page) => page.locator('.pulse-btn.is-primary:visible').allInnerTexts().then((l) => l.map((s) => s.trim()))

// The dialog inside the window, nothing sideways, every switch inside the dialog; 44 px switches on touch.
async function fits(page, dialog, touch) {
	if (process.env.PULSE_E2E_SHOTS === '1') {
		mkdirSync(join(OUT, 'shots'), { recursive: true })
		await page.screenshot({ path: join(OUT, 'shots', `settings-${page.e2eLabel}-dialog.png`) })
	}
	const m = await page.evaluate(() => {
		const d = document.querySelector('.rsd')
		const r = d.getBoundingClientRect()
		const out = [...d.querySelectorAll('.pulse-switch, .pseg, .rsd-sentence')].filter((el) => {
			const b = el.getBoundingClientRect()
			return b.left < r.left - 0.5 || b.right > r.right + 0.5
		}).map((el) => el.textContent.trim().slice(0, 40))
		return {
			sideways: document.documentElement.scrollWidth - document.documentElement.clientWidth,
			box: [r.left, r.top, r.right, r.bottom].map(Math.round),
			win: [window.innerWidth, window.innerHeight],
			out,
			heights: [...d.querySelectorAll('.pulse-switch, .pseg-item')].map((el) => Math.round(el.getBoundingClientRect().height)),
		}
	})
	expect(m.sideways <= 0, `${page.e2eLabel}: nothing scrolls sideways with the dialog open`, m)
	expect(m.box[0] >= 0 && m.box[1] >= 0 && m.box[2] <= m.win[0] && m.box[3] <= m.win[1], `${page.e2eLabel}: the dialog inside the window`, m)
	expect(m.out.length === 0, `${page.e2eLabel}: switches and choices inside the dialog`, m.out)
	if (touch) expect(m.heights.every((h) => h >= 44), `${page.e2eLabel}: switches and choices at least 44 px high`, m.heights)
	// the last button can be reached by scrolling the dialog
	const done = dialog.locator('.rsd-foot .pulse-btn')
	await done.scrollIntoViewIfNeeded()
	expect(await done.isVisible(), `${page.e2eLabel}: "All set" reachable`)
}

export async function settings(world) {
	const { code } = await world.room('quiz', 'E2E settings', [Q, { ...Q, question: 'Largest planet?', options: ['Mars', 'Jupiter'] }])

	// ── laptop, light: the line, the menu, each switch ──
	const desk = await world.page('laptop', 'light', { moderator: true, label: 'desk' })
	await openDeck(desk, code)
	const line = desk.locator('.pulse-settings-line')
	await line.waitFor()
	expect((await line.innerText()).startsWith('How the session runs:'), 'the line starts with "How the session runs:"', await line.innerText())
	// "AI help" only where an admin set up a provider (run.sh's stack has the fake one)
	const ai = (await api('GET', '/' + code)).aiAvailable ? ['AI help off'] : []
	expectEqual(await words(desk), ['Live, moderated', 'Reveal after each question', 'Joining open', 'Free nicknames', 'Reactions on the projector', ...ai], 'the line says the settings in words')
	expectEqual(await primaries(desk), ['Start presenting'], 'one filled button in the deck')

	// the deck menu: view, passing on, danger; no check items
	await desk.locator('.deck-head').getByRole('button', { name: 'More actions', exact: true }).click()
	const menu = desk.getByRole('menu')
	await menu.locator('[role^="menuitem"]').first().waitFor()
	expect(await menu.getByRole('menuitemcheckbox').count() === 0, 'no check items in the deck menu')
	const entries = (await menu.getByRole('menuitem').allInnerTexts()).map((s) => s.trim())
	expectEqual(entries, ['Full screen', 'Projector', 'Leaderboard', 'Share with colleagues', 'Export deck', 'PowerPoint add-in', 'Summary', 'Reset votes'], 'the deck menu\'s entries')
	await menu.getByRole('menuitem', { name: 'Share with colleagues', exact: true }).click()
	const share = desk.getByRole('dialog', { name: 'Share with colleagues' })
	await share.waitFor()
	await desk.keyboard.press('Escape')
	await share.waitFor({ state: 'hidden' })

	// the dialog: one filled button ("All set"), the start steps back
	const dialog = await openDialog(desk)
	expect(await dialog.evaluate((el) => el.contains(document.activeElement)), 'the focus is in the dialog')
	expectEqual(await primaries(desk), ['All set'], 'one filled button with the dialog open')

	const flip = async (name, role, field, want, word) => {
		const el = dialog.getByRole(role, { name, exact: true })
		await el.click()
		await until(async () => (await el.getAttribute('aria-checked')) === 'true', `"${name}" is on`)
		await until(async () => (await words(desk)).includes(word), `the line says "${word}"`)
		await until(async () => (await api('GET', '/' + code))[field] === want, `the server has ${field} = ${want}`)
	}
	await flip('Lock joining', 'switch', 'joinsLocked', true, 'Joining locked')
	await flip('Generated nicknames', 'switch', 'generatedNames', true, 'Generated nicknames')
	await flip('Reveal at the end', 'radio', 'revealAtEnd', true, 'Reveal at the end')
	// off: the line says it, the server keeps it off the projector
	const rx = dialog.getByRole('switch', { name: 'Reactions on projector', exact: true })
	await rx.click()
	await until(async () => (await rx.getAttribute('aria-checked')) === 'false', '"Reactions on projector" is off')
	await until(async () => (await words(desk)).includes('Reactions only on the desk'), 'the line says "Reactions only on the desk"')
	await until(async () => (await api('GET', '/' + code)).reactionsOnScreen === false, 'the server keeps reactions off the projector')

	// the practice run asks first; cancelled, nothing changes
	const practice = dialog.getByRole('switch', { name: 'Practice run', exact: true })
	await practice.click()
	const ask = desk.getByRole('dialog', { name: 'Start the practice run?' })
	await ask.waitFor()
	await desk.keyboard.press('Escape')
	await ask.waitFor({ state: 'hidden' })
	expect(await dialog.isVisible(), 'Escape on the confirmation leaves the settings open')
	expect((await practice.getAttribute('aria-checked')) === 'false' && (await api('GET', '/' + code)).practice === false, 'a cancelled practice run changes nothing')
	await until(async () => dialog.evaluate((el) => el.contains(document.activeElement)), 'the focus is back in the settings')
	await practice.click()
	await ask.getByRole('button', { name: 'Start practice run', exact: true }).click()
	await until(async () => (await api('GET', '/' + code)).practice === true, 'the server has the practice run on')
	await until(async () => (await practice.getAttribute('aria-checked')) === 'true', '"Practice run" is on')
	await desk.locator('.practice-banner').waitFor()
	await until(async () => dialog.evaluate((el) => el.contains(document.activeElement)), 'the focus is back in the settings after the confirmation')

	// Escape closes, the focus goes back to "Change"
	await desk.keyboard.press('Escape')
	await dialog.waitFor({ state: 'hidden' })
	expect(await desk.evaluate(() => document.activeElement && document.activeElement.textContent.trim()) === 'Change', 'the focus is back on "Change"')
	expectEqual(await primaries(desk), ['Start presenting'], 'one filled button after the dialog')
	expect(desk.e2eErrors.length === 0, 'no script errors on the desk', desk.e2eErrors)

	// ── self-paced and open: flow and practice run locked ──
	const paced = await world.room('quiz', 'E2E settings paced', [Q])
	await api('POST', `/${paced.code}/pace`, { action: 'set', pace: 'self' })
	await api('POST', `/${paced.code}/pace`, { action: 'open' })
	await openDeck(desk, paced.code)
	expectEqual((await words(desk)).slice(0, 1), ['At their own pace'], 'the line of a self-paced quiz')
	expect(!(await words(desk)).some((w) => w.startsWith('Reveal') || w.startsWith('Reactions')), 'no reveal and no reactions in a self-paced line', await words(desk))
	const pd = await openDialog(desk)
	const own = pd.getByRole('radio', { name: 'At their own pace', exact: true })
	expect(await own.isDisabled(), 'the flow is locked while the quiz is open')
	expect(await pd.getByRole('switch', { name: 'Practice run', exact: true }).isDisabled(), 'the practice run is locked while the quiz is open')
	expect((await pd.locator('[data-setting="pace"]').innerText()).includes('Close the quiz first.'), 'the flow says why')
	const pdesc = await pd.getByRole('switch', { name: 'Practice run', exact: true }).getAttribute('aria-describedby')
	expect((await desk.locator('#' + pdesc).innerText()).trim() === 'Close the quiz first.', 'the practice run says why')
	await desk.keyboard.press('Escape')

	// ── sizes: the line and the dialog fit ──
	const big = await world.room('quiz', LONG_TITLE, [Q])
	const wide = await world.page({ viewport: { width: 1440, height: 900 } }, 'light', { moderator: true, label: '1440x900-light' })
	await openDeck(wide, big.code)
	await wide.locator('.pulse-settings-line').waitFor()
	await expectLayout(wide, '.pulse-mod', 'deck with the settings line and the longest title')
	await fits(wide, await openDialog(wide), false)

	const before = (await ocsUser('GET')).language || 'en'
	await ocsUser('PUT', 'language', 'de')
	try {
		for (const [device, label] of [['tablet', 'tablet-dark'], ['phone', 'phone-dark']]) {
			const page = await world.page(device, 'dark', { moderator: true, label })
			await openDeck(page, big.code)
			const l = page.locator('.pulse-settings-line')
			await l.waitFor()
			expect((await l.innerText()).includes('So läuft der Abend'), `${label}: the line speaks German`, await l.innerText())
			await expectLayout(page, '.pulse-mod', 'deck with the settings line (German)')
			const d = await page.locator('.pulse-settings-line').getByRole('button', { name: 'Ändern', exact: true }).click().then(() => page.getByRole('dialog', { name: 'So läuft der Abend' }))
			await d.waitFor()
			await fits(page, d, true)
			expect(page.e2eErrors.length === 0, `no script errors on ${label}`, page.e2eErrors)
		}
	} finally {
		await ocsUser('PUT', 'language', before).catch(() => {})
	}
}
