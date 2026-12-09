// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// rowcomposer: the composer opens at the row (K5–K6). Clicking question 1 opens it inside the row of question 1
// (one composer, the row framed and aria-expanded), a second click closes it and the focus is back on the question;
// question 3 opens in row 3, "Insert below" question 2 in row 2, "Add question at the end" below the last row; no
// dragging while it is open. Switching rows asks only after a real change: "Keep editing" keeps the text, "Discard"
// opens the other row and the server keeps the old text. The fixed order for every type: type · question · image
// · the type's own part · time + partial credit · explanation (folded away while empty) · buttons, a slide without
// time and explanation. The vote warning names the number of votes and only shows with votes. A save without
// connection says so above the buttons, keeps the input and "Save again" saves it. Layout (STRESS S20): the
// composer open in a row with a 1000-character question (S1.1), a word wider than a phone (S2.1) and right to left
// (S4.1) at 1366, 1440, 820 and 390 px, light and dark: nothing sideways, one filled button, 44 px below 760 px.

import { APP, api, expect, expectLayout, until, ApiPhone } from '../lib/harness.mjs'
import { expectEqual, newRoomDialog } from '../lib/flows.mjs'

const Q1 = { type: 'choice', question: 'Capital of France?', options: ['Berlin', 'Paris'], correctIndex: 1, timeLimit: 30 }
const Q2 = { type: 'number', question: 'Moon landing year?', target: 1969, tolerance: 0, timeLimit: 30 }
const Q3 = { type: 'slide', question: 'Coffee break', text: 'Back at 10:30' }
const S1_1 = ('Welche der folgenden Aussagen über Ludwig van Beethoven sind korrekt? ').repeat(14).slice(0, 1000)
const S2_1 = 'Wer trägt die Donaudampfschifffahrtsgesellschaftskapitänsmützenabzeichenherstellerinnung?'
const S4_1 = 'ما هي عاصمة ألمانيا؟'

const primaries = (page) => page.locator('.pulse-btn.is-primary:visible').count()
const row = (page, i) => page.locator('.deck-item').nth(i)

async function openDeck(page, code) {
	await page.goto(APP + '/room/' + code)
	await page.locator('.deck-head').waitFor()
}

/** Index of the row the one composer sits in (-1 = not in a row), and how many composers there are. */
function where(page) {
	return page.evaluate(() => {
		const all = document.querySelectorAll('.composer')
		const rows = [...document.querySelectorAll('.deck-item')]
		const c = all[0]
		return { count: all.length, row: c ? rows.findIndex((r) => r.contains(c)) : -1, open: rows.map((r) => r.classList.contains('is-open')) }
	})
}

/** The composer's parts in document order, by the selectors given (missing ones left out). */
function order(page, sels) {
	return page.evaluate((list) => {
		const c = document.querySelector('.composer')
		const found = list.map((s) => [s, c.querySelector(s)]).filter(([, el]) => el)
		found.sort((a, b) => (a[1].compareDocumentPosition(b[1]) & Node.DOCUMENT_POSITION_FOLLOWING ? -1 : 1))
		return found.map(([s]) => s)
	}, sels)
}

export async function rowcomposer(world) {
	const room = await world.room('quiz', 'E2E rowcomposer', [Q1, Q2, Q3])
	// two votes on question 1
	await api('POST', `/${room.code}/current`, { pollId: room.polls[0].id })
	for (const name of ['Ada', 'Ben']) {
		const phone = new ApiPhone(room.code)
		await phone.join(name)
		await phone.req('POST', '/vote', { pollId: room.polls[0].id, value: room.polls[0].options[1].id })
	}
	await api('POST', `/${room.code}/current`, { pollId: 0 })

	const desk = await world.page('laptop', 'light', { moderator: true, label: 'laptop-light-rowcomposer' })
	await openDeck(desk, room.code)
	const q1 = row(desk, 0).locator('.deck-q')

	// ── K5: question 1 opens under question 1 ──
	expectEqual(await q1.getAttribute('aria-expanded'), 'false', 'closed row: aria-expanded false')
	await q1.click()
	await desk.locator('.composer').waitFor()
	let w = await where(desk)
	expectEqual(w.count, 1, 'one composer')
	expectEqual(w.row, 0, 'question 1 opens in row 1')
	expectEqual(w.open, [true, false, false], 'only row 1 is framed as open')
	expectEqual(await q1.getAttribute('aria-expanded'), 'true', 'open row: aria-expanded true')
	expect(await desk.evaluate(() => document.activeElement && document.activeElement.id === 'pulse-question'), 'the question field has the focus')
	expectEqual(await desk.locator('.drag-handle.is-off').count(), 3, 'no dragging while the composer is open')
	expectEqual(await primaries(desk), 1, 'one filled button with the composer open')

	// the vote warning names the votes
	expectEqual((await desk.locator('.composer .edit-note').innerText()).trim(), 'Saving resets the 2 votes of this question.', 'vote warning with the number')

	// K6: the fixed order for a choice question
	const SHELL = ['.composer-head', '#pulse-question', '.img-row', '.opt-row', '.num-fields', '#pulse-slide-text', '.composer-settings', '.explain-open', '#pulse-explain', '.composer-actions']
	expectEqual(await order(desk, SHELL), ['.composer-head', '#pulse-question', '.img-row', '.opt-row', '.composer-settings', '.explain-open', '.composer-actions'], 'choice: type · question · image · answers · time · explanation · buttons')
	await desk.locator('.composer').getByRole('button', { name: 'Add explanation' }).click()
	await desk.locator('#pulse-explain').waitFor()
	expect(await desk.evaluate(() => document.activeElement && document.activeElement.id === 'pulse-explain'), '"Add explanation" opens the field and focuses it')
	expectEqual(await order(desk, SHELL), ['.composer-head', '#pulse-question', '.img-row', '.opt-row', '.composer-settings', '#pulse-explain', '.composer-actions'], 'the explanation unfolds in its place')

	// a second click closes; the focus is back on the question
	await q1.click()
	await until(() => desk.locator('.composer').count().then((n) => n === 0), 'a second click closes the row')
	expect(await desk.getByRole('dialog').count() === 0, 'closing an unchanged row asks nothing')
	expectEqual(await q1.getAttribute('aria-expanded'), 'false', 'aria-expanded back to false')
	expect(await q1.evaluate((el) => document.activeElement === el), 'the focus is back on the question of the row')

	// question 3 (a slide): in row 3, no warning, its own order
	await row(desk, 2).locator('.deck-q').click()
	await desk.locator('.composer').waitFor()
	w = await where(desk)
	expectEqual(w.row, 2, 'question 3 opens in row 3')
	expect(await desk.locator('.composer .edit-note').count() === 0, 'no vote warning without votes')
	expectEqual(await order(desk, SHELL), ['.composer-head', '#pulse-question', '.img-row', '#pulse-slide-text', '.composer-actions'], 'slide: heading · image · text · buttons, no time, no explanation')

	// question 2 (number): switching from an unchanged row asks nothing
	await row(desk, 1).locator('.deck-q').click()
	await until(async () => (await where(desk)).row === 1, 'question 2 opens in row 2')
	expect(await desk.getByRole('dialog').count() === 0, 'switching from an unchanged row asks nothing')
	expectEqual(await order(desk, SHELL), ['.composer-head', '#pulse-question', '.img-row', '.num-fields', '.composer-settings', '.explain-open', '.composer-actions'], 'number: type · question · image · number · time · explanation · buttons')

	// ── F18: a change asks first ──
	await desk.locator('#pulse-question').fill('Moon landing year, changed?')
	await q1.click()
	const confirm = desk.getByRole('dialog')
	await confirm.waitFor()
	await confirm.getByRole('button', { name: 'Keep editing' }).click()
	await confirm.waitFor({ state: 'detached' })
	expectEqual((await where(desk)).row, 1, '"Keep editing" keeps row 2 open')
	expectEqual(await desk.locator('#pulse-question').inputValue(), 'Moon landing year, changed?', '"Keep editing" keeps the text')
	await q1.click()
	await confirm.waitFor()
	await confirm.getByRole('button', { name: 'Discard', exact: true }).click()
	await until(async () => (await where(desk)).row === 0, '"Discard" opens row 1')
	expectEqual((await api('GET', '/' + room.code)).polls[1].question, Q2.question, 'the server keeps the old text')

	// "Insert below" question 2 opens in row 2, "Add question at the end" below the last row
	await row(desk, 1).getByRole('button', { name: 'More actions for this question' }).click()
	await desk.getByRole('menu').getByRole('menuitem', { name: 'Insert below' }).click()
	await row(desk, 1).locator('.pulse-type-pick .pulse-type[data-type="choice"]').click()
	await until(async () => (await where(desk)).row === 1, '"Insert below" opens in row 2')
	await desk.locator('.composer-insert-note').filter({ hasText: 'Will be inserted below question 2.' }).waitFor()
	await desk.locator('.deck-list-head').getByRole('button', { name: 'New question' }).click()
	await desk.locator('.pulse-type-pick .pulse-type[data-type="choice"]').click()
	await until(async () => (await where(desk)).row === -1 && (await where(desk)).count === 1, '"New question" opens below the list')
	expect(await desk.evaluate(() => {
		const rows = document.querySelectorAll('.deck-item')
		const c = document.querySelector('.composer')
		return !!(rows[rows.length - 1].compareDocumentPosition(c) & Node.DOCUMENT_POSITION_FOLLOWING) && c.classList.contains('is-open')
	}), 'the composer at the end comes after the last row, framed')
	expect(await desk.getByRole('button', { name: 'Add question at the end' }).count() === 0, '"Add question at the end" gives way to the composer')
	await desk.locator('.composer').getByRole('button', { name: 'Cancel', exact: true }).click()
	await until(() => desk.locator('.composer').count().then((n) => n === 0), 'Cancel closes')

	// ── §5a: not saved ──
	await row(desk, 2).locator('.deck-q').click()
	await desk.locator('.composer').waitFor()
	const putPoll = (r) => r.request().method() === 'PUT' && /\/polls\/\d+$/.test(new URL(r.request().url()).pathname)
	const cut = (r) => (putPoll(r) ? r.abort('internetdisconnected') : r.continue())
	await desk.route('**/rooms/**', cut)
	await desk.locator('#pulse-question').fill('Coffee break, longer')
	await desk.locator('.composer').getByRole('button', { name: 'Save', exact: true }).click()
	const err = desk.locator('.composer .composer-error[role="alert"]')
	await err.waitFor()
	expect((await err.innerText()).includes('Not saved – no connection.'), 'the error says why', await err.innerText())
	expectEqual(await desk.locator('#pulse-question').inputValue(), 'Coffee break, longer', 'the input stays')
	expectEqual((await where(desk)).row, 2, 'the composer stays open in its row')
	expect(await desk.evaluate(() => {
		const e = document.querySelector('.composer-error')
		const a = document.querySelector('.composer-actions')
		return !!(e.compareDocumentPosition(a) & Node.DOCUMENT_POSITION_FOLLOWING)
	}), 'the error stands above the buttons')
	await desk.unroute('**/rooms/**', cut)
	await desk.locator('.composer').getByRole('button', { name: 'Save again' }).click()
	await until(() => desk.locator('.composer').count().then((n) => n === 0), '"Save again" saves and closes')
	expectEqual((await api('GET', '/' + room.code)).polls[2].question, 'Coffee break, longer', 'the server has the new text')

	// a new room after a changed and failed composer starts clean: no old error, Cancel asks nothing
	await desk.route('**/rooms/**', cut)
	await row(desk, 1).locator('.deck-q').click()
	await desk.locator('#pulse-question').fill('Moon landing year, not saved')
	await desk.locator('.composer').getByRole('button', { name: 'Save', exact: true }).click()
	await err.waitFor()
	await desk.unroute('**/rooms/**', cut)
	await desk.locator('.deck-back').click()
	await desk.locator('.rl-new').click()
	await newRoomDialog(desk, 'quiz', 'E2E rowcomposer fresh')
	await desk.waitForURL(/\/room\/[A-Za-z0-9]{6}/)
	world.track(desk.url().match(/\/room\/([A-Za-z0-9]{6})/)[1])
	// a new room starts with the type grid (D10); its composer is a fresh one
	await desk.locator('.deck-first-pick .pulse-type[data-type="choice"]').click()
	await desk.locator('.composer').waitFor()
	expect(await desk.locator('.composer-error').count() === 0, 'a new room\'s composer shows no old error')
	expectEqual((await desk.locator('.composer-actions .is-primary').innerText()).trim(), 'Add to the deck', 'a new room\'s composer offers "Add to the deck"')
	await desk.locator('.composer').getByRole('button', { name: 'Cancel', exact: true }).click()
	await until(() => desk.locator('.composer').count().then((n) => n === 0), 'Cancel closes the unchanged composer of a new room')
	await desk.locator('.deck-first-pick').waitFor()
	expect(await desk.getByRole('dialog').count() === 0, 'an unchanged composer of a new room asks nothing')

	// ── layout (STRESS S20) ──
	const stress = await world.room('quiz', 'E2E rowcomposer stress', [
		{ type: 'choice', question: S1_1, options: ['Ja', 'Nein'], correctIndex: 0, timeLimit: 30 },
		{ type: 'choice', question: S2_1, options: ['Donaudampfschifffahrtsgesellschaftskapitän', 'Du'], correctIndex: 0, timeLimit: 120 },
		{ type: 'choice', question: S4_1, options: ['برلين', 'Berlin (DE)', 'בֶּרְלִין'], correctIndex: 0, timeLimit: 30 },
	])
	const SIZES = [['laptop', 'light'], ['laptop', 'dark'], [{ viewport: { width: 1440, height: 900 } }, 'light'], [{ viewport: { width: 1440, height: 900 } }, 'dark'],
		['tablet', 'light'], ['tablet', 'dark'], ['phone', 'light'], ['phone', 'dark']]
	for (const [device, scheme] of SIZES) {
		const p = await world.page(device, scheme, { moderator: true })
		await openDeck(p, stress.code)
		for (const i of [0, 1, 2]) {
			await row(p, i).locator('.deck-q').click()
			await until(async () => (await where(p)).row === i, `${p.e2eLabel}: row ${i + 1} opens`)
			await expectLayout(p, '.pulse-mod', `composer in row ${i + 1} (${p.e2eLabel})`)
			const m = await p.evaluate(() => ({
				width: window.innerWidth,
				sideways: document.documentElement.scrollWidth - document.documentElement.clientWidth,
				small: [...document.querySelectorAll('.composer .pulse-btn')].filter((el) => el.offsetParent !== null)
					.filter((el) => el.getBoundingClientRect().height < 44).map((el) => (el.getAttribute('aria-label') || el.textContent.trim()) + ' ' + Math.round(el.getBoundingClientRect().height)),
			}))
			expect(m.sideways <= 0, `${p.e2eLabel}: nothing sideways with row ${i + 1} open`, m)
			if (m.width < 760) expectEqual(m.small, [], `${p.e2eLabel}: the composer's buttons are 44 px`)
			expectEqual(await primaries(p), 1, `${p.e2eLabel}: one filled button with row ${i + 1} open`)
		}
		await p.close()
	}
}
