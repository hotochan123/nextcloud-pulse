// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// deckside: the deck's right column and its rows (laptop, light unless said). The column holds "Last round",
// "Get questions" and "Access" instead of the QR code and the large code: access shows the code once, small,
// "Copy link" copies the join link; the last round names its participants and "To the results" opens the
// summary, a fresh room says "No round yet". Rows: no type plaque, the meta line type · time · solution · with
// image, "Present from here" as a quiet icon that starts the talk at that question; the ⋯ holds Edit, Present
// from here, Insert below, Move up/down, Delete (a self-paced quiz without Present from here). "Insert below"
// puts the new question under its anchor on the server. Delete asks nothing: the row goes, "Undo" brings it back
// with its votes; without Undo the server deletes after the undo time, or at once when the deck is left. "New
// question" in the list head and "Add question at the end" open the type grid; one filled button throughout.
// Layout: 1366 and 1440 (the longest title S1.6, a 1000-character question S1.1, a word wider than a phone S2.1,
// right-to-left S4.1), 820 and 390 px, light and dark: nothing sideways, the column under the list below 1200 px,
// 44 px row actions on the phone and no play icon there (only in the ⋯).

import { APP, api, expect, expectLayout, until, uploadImage, ApiPhone } from '../lib/harness.mjs'
import { composeQuestion, expectEqual } from '../lib/flows.mjs'
import { stripes } from '../stress/png.mjs'

const Q1 = { type: 'choice', question: 'Capital of France?', options: ['Berlin', 'Paris'], correctIndex: 1, timeLimit: 30 }
const Q2 = { type: 'choice', question: 'Largest planet?', options: ['Jupiter', 'Mars'], correctIndex: 0, timeLimit: 30 }
const Q3 = { type: 'choice', question: 'Smallest prime?', options: ['1', '2'], correctIndex: 1, timeLimit: 30 }
const LONG_TITLE = 'Donaudampfschifffahrtsgesellsch Donaudampfschifffahrtsgesellsch Quizabend Saal'
const S1_1 = ('Welche der folgenden Aussagen über Ludwig van Beethoven sind korrekt? ').repeat(14).slice(0, 1000)

const spaced = (code) => code.slice(0, 3) + ' ' + code.slice(3)
const questions = async (code) => (await api('GET', '/' + code)).polls.map((p) => p.question)
const primaries = (page) => page.locator('.pulse-btn.is-primary:visible').count()

async function openDeck(page, code) {
	await page.goto(APP + '/room/' + code)
	await page.locator('.deck-head').waitFor()
}

async function rowMenu(page, question) {
	const row = page.locator('.deck-item').filter({ hasText: question })
	await row.getByRole('button', { name: 'More actions for this question' }).click()
	const menu = page.getByRole('menu')
	await menu.waitFor()
	return menu
}

export async function deckside(world) {
	const room = await world.room('quiz', 'E2E deckside', [Q1, Q2, Q3])
	await uploadImage(room.code, room.polls[0].id, stripes(320, 200))
	// one round: question 1 runs, a phone answers, the cursor goes back to the deck
	await api('POST', `/${room.code}/current`, { pollId: room.polls[0].id })
	const phone = new ApiPhone(room.code)
	await phone.join('Ada')
	await phone.req('POST', '/vote', { pollId: room.polls[0].id, value: room.polls[0].options[1].id })
	await api('POST', `/${room.code}/current`, { pollId: 0 })
	const fresh = await world.room('poll', 'E2E deckside fresh', [{ type: 'choice', question: 'Tea or coffee?', options: ['Tea', 'Coffee'] }])
	const paced = await world.room('quiz', 'E2E deckside paced', [Q1, Q2])
	await api('POST', `/${paced.code}/pace`, { action: 'set', pace: 'self' })

	const desk = await world.page('laptop', 'light', { moderator: true, label: 'laptop-light-deckside' })
	await openDeck(desk, room.code)

	// ── K3: the column ──
	const side = desk.locator('.present-aside')
	expect(await desk.locator('.present .qr-card, .present .join-code').count() === 0, 'no QR code and no large code in the deck')
	expectEqual((await side.locator('h3').allInnerTexts()).map((s) => s.trim()), ['Last round', 'Get questions', 'Access'], 'the cards of the column')
	const sideText = await side.innerText()
	expectEqual(sideText.split(spaced(room.code)).length - 1, 1, 'access shows the code once')
	expect(await side.locator('.deck-card-code').evaluate((el) => parseFloat(getComputedStyle(el).fontSize) <= 16), 'the code is small')
	await desk.context().grantPermissions(['clipboard-read', 'clipboard-write'])
	await side.getByRole('button', { name: 'Copy link' }).click()
	await until(() => desk.getByText('Join link copied.').isVisible(), '"Copy link" says it copied')
	const copied = await desk.evaluate(() => navigator.clipboard.readText())
	expect(copied.endsWith('/s/' + room.code), '"Copy link" copies the join link', copied)
	expect(await side.getByRole('button', { name: 'From file' }).isVisible(), '"Get questions" offers "From file"')
	expect(/1 participant\b/.test(await side.locator('.deck-card--round').innerText()), 'the last round names its participant', await side.locator('.deck-card--round').innerText())

	// ── K4: the rows ──
	expect(await desk.locator('.deck-tico, .deck-imgflag').count() === 0, 'no type plaque, no image flag')
	const meta = (await desk.locator('.deck-item').first().locator('.deck-meta').allInnerTexts()).map((s) => s.trim())
	expectEqual(meta.length, 4, 'meta of a quiz row with an image: four parts')
	expectEqual([meta[0], meta[1], meta[3]], ['Multiple choice', '30 s', 'with image'], 'type · time · solution · with image')
	expect(/^Answer B$/.test(meta[2]), 'the solution in the meta line', meta)
	expectEqual(await primaries(desk), 1, 'one filled button in the deck')
	let menu = await rowMenu(desk, Q1.question)
	expectEqual((await menu.getByRole('menuitem').allInnerTexts()).map((s) => s.trim()), ['Edit', 'Present from here', 'Insert below', 'Move up', 'Move down', 'Delete question'], 'the row menu')
	await desk.keyboard.press('Escape')

	// "New question" in the list head and "Add question at the end" open the type grid, a type the composer
	await desk.locator('.deck-list-head').getByRole('button', { name: 'New question' }).click()
	await desk.locator('.pulse-type-pick').waitFor()
	expect(await primaries(desk) <= 1, 'at most one filled button with the type grid open')
	await desk.locator('.pulse-type-pick').getByRole('button', { name: 'Cancel', exact: true }).click()
	await desk.getByRole('button', { name: 'Add question at the end' }).click()
	await desk.locator('.pulse-type-pick .pulse-type[data-type="choice"]').click()
	await desk.locator('.composer').waitFor()
	expectEqual(await primaries(desk), 1, 'one filled button with the composer open')
	await desk.locator('.composer').getByRole('button', { name: 'Cancel', exact: true }).click()

	// "Insert below" question 1
	menu = await rowMenu(desk, Q1.question)
	await menu.getByRole('menuitem', { name: 'Insert below' }).click()
	await desk.locator('.deck-item').nth(0).locator('.pulse-type-pick .pulse-type[data-type="truefalse"]').click()
	await desk.locator('.composer-insert-note').filter({ hasText: 'Will be inserted below question 1.' }).waitFor()
	await composeQuestion(desk, { type: 'truefalse', question: 'Inserted below?', correctIndex: 0, timeLimit: 30 }, true)
	await until(async () => (await questions(room.code)).join('|') === [Q1.question, 'Inserted below?', Q2.question, Q3.question].join('|'), 'the new question is second on the server', 20000)
	await openDeck(desk, room.code)
	expectEqual((await desk.locator('.deck-q').allInnerTexts()).map((s) => s.trim())[1], 'Inserted below?', 'after a reload it is still second')

	// Delete with Undo: no dialog, the row goes, Undo brings it back with its vote
	menu = await rowMenu(desk, Q1.question)
	await menu.getByRole('menuitem', { name: 'Delete question' }).click()
	await desk.locator('.deck-undo').filter({ hasText: 'Question 1 deleted.' }).waitFor()
	expect(await desk.getByRole('dialog').count() === 0, 'deleting asks nothing')
	expectEqual(await desk.locator('.deck-item').count(), 3, 'the row is gone at once')
	expect(await desk.evaluate(() => document.activeElement && document.activeElement !== document.body), 'the focus stays in the deck')
	await desk.locator('.deck-undo').getByRole('button', { name: 'Undo' }).click()
	expectEqual((await desk.locator('.deck-q').allInnerTexts()).map((s) => s.trim())[0], Q1.question, 'Undo puts it back first')
	await openDeck(desk, room.code)
	expectEqual((await questions(room.code))[0], Q1.question, 'after Undo the server still has it first')
	expectEqual((await api('GET', `/${room.code}/polls/${room.polls[0].id}/results`)).total, 1, 'and its vote')

	// without Undo: deleted after the undo time
	menu = await rowMenu(desk, 'Inserted below?')
	await menu.getByRole('menuitem', { name: 'Delete question' }).click()
	await desk.locator('.deck-undo').waitFor()
	await until(async () => !(await questions(room.code)).includes('Inserted below?'), 'deleted on the server after the undo time', 20000)
	await until(async () => await desk.locator('.deck-undo').count() === 0, 'the notice goes with it')

	// leaving the deck deletes at once
	menu = await rowMenu(desk, Q3.question)
	await menu.getByRole('menuitem', { name: 'Delete question' }).click()
	await desk.locator('.deck-undo').waitFor()
	await desk.locator('.deck-back').click()
	await until(async () => !(await questions(room.code)).includes(Q3.question), 'leaving the deck deletes at once', 5000)

	// the last round leads to the results
	await openDeck(desk, room.code)
	await desk.locator('.present-aside').getByRole('button', { name: 'To the results' }).click()
	await desk.locator('.summary-view').waitFor()

	// "Present from here" starts the talk at that question
	await openDeck(desk, room.code)
	await desk.getByRole('button', { name: 'Present from question 2' }).click()
	await until(async () => (await api('GET', '/' + room.code)).activePollId === room.polls[1].id, 'the talk starts at question 2')
	// a second phone answers; back in the deck the last round counts it without a reload
	const ben = new ApiPhone(room.code)
	await ben.join('Ben')
	await ben.req('POST', '/vote', { pollId: room.polls[1].id, value: room.polls[1].options[0].id })
	await desk.locator('.mod-top').getByRole('button', { name: 'More actions' }).click()
	await desk.getByRole('menu').getByRole('menuitem', { name: 'Overview', exact: true }).click()
	await desk.locator('.deck-head').waitFor()
	await until(async () => /2 participants/.test(await desk.locator('.deck-card--round').innerText()), 'back in the deck, the last round counts the new phone')
	await api('POST', `/${room.code}/current`, { pollId: 0 })

	// a fresh poll: no round yet, a row without time and solution
	await openDeck(desk, fresh.code)
	const round = desk.locator('.deck-card--round')
	expect(/No round yet/.test(await round.innerText()) && await round.getByRole('button').count() === 0, 'a fresh room: "No round yet" without a button')
	expectEqual((await desk.locator('.deck-item').first().locator('.deck-meta').allInnerTexts()).map((s) => s.trim()), ['Multiple choice'], 'a poll row: the type only')

	// a self-paced quiz: no "Present from here"
	await openDeck(desk, paced.code)
	menu = await rowMenu(desk, Q1.question)
	expect(await menu.getByRole('menuitem', { name: 'Present from here' }).count() === 0, 'self-paced: no "Present from here" in the menu')
	await desk.keyboard.press('Escape')
	expect(await desk.getByRole('button', { name: 'Present from question 1' }).count() === 0, 'self-paced: no play icon')

	// ── layout ──
	const stress = await world.room('quiz', LONG_TITLE, [
		{ type: 'choice', question: S1_1, options: ['Ja', 'Nein'], correctIndex: 0, timeLimit: 30 },
		{ type: 'choice', question: 'Wer trägt die Donaudampfschifffahrtsgesellschaftskapitänsmützenabzeichenherstellerinnung?', options: ['Ich', 'Du'], correctIndex: 0, timeLimit: 120 },
		{ type: 'choice', question: 'ما هي عاصمة ألمانيا؟', options: ['برلين', 'Berlin (DE)', 'בֶּרְלִין'], correctIndex: 0, timeLimit: 30 },
	])
	await uploadImage(stress.code, stress.polls[1].id, stripes(320, 200))
	for (const [device, scheme] of [['laptop', 'dark'], [{ viewport: { width: 1440, height: 900 } }, 'light'], ['tablet', 'dark'], ['phone', 'dark'], ['phone', 'light']]) {
		const p = await world.page(device, scheme, { moderator: true })
		await openDeck(p, stress.code)
		await expectLayout(p, '.pulse-mod', `deck with the column (${p.e2eLabel})`)
		const m = await p.evaluate(() => {
			const list = document.querySelector('.deck-list').getBoundingClientRect()
			const aside = document.querySelector('.present-aside').getBoundingClientRect()
			const play = [...document.querySelectorAll('.deck-play')].filter((el) => el.offsetParent !== null).length
			const menus = [...document.querySelectorAll('.deck-item .pulse-menu > .pulse-btn')].map((el) => Math.round(el.getBoundingClientRect().height))
			return { width: window.innerWidth, listTop: Math.round(list.top), asideTop: Math.round(aside.top), asideLeft: Math.round(aside.left), listRight: Math.round(list.right), play, menus, sideways: document.documentElement.scrollWidth - document.documentElement.clientWidth }
		})
		expect(m.sideways <= 0, `${p.e2eLabel}: nothing sideways`, m)
		if (m.width >= 1200) expect(m.asideLeft >= m.listRight, `${p.e2eLabel}: the column right of the list`, m)
		else expect(m.asideTop > m.listTop, `${p.e2eLabel}: the column under the list`, m)
		if (m.width < 760) {
			expectEqual(m.play, 0, `${p.e2eLabel}: no play icon on the phone`)
			expect(m.menus.every((h) => h >= 44), `${p.e2eLabel}: row menus 44 px`, m.menus)
		} else {
			expectEqual(m.play, 3, `${p.e2eLabel}: a play icon per row`)
		}
		expectEqual(await primaries(p), 1, `${p.e2eLabel}: one filled button`)
	}
}
