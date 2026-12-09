// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// deskcontent: what the desk's work area shows per question type, and the final standings (L7, L8 of the desk
// overhaul).
// - Choice (true/false included): the distribution as desk rows (one per option, "n · p%") with the votes in the block head; in a quiz
//   the leaderboard below it, labelled "Standings during question 1" and, revealed, "Standings after question 1".
//   A tie is one row with the names and "N tied" once, never a "shared" chip (STRESS S17.1: 14 players tied, 12
//   of them with 24 letters without a space).
// - Audience questions: "Released (n)" is a <details>, open while no new question waits, closed while one waits;
//   a toggle of the moderator survives the polling.
// - Final standings: exactly one filled button, "To the results", which opens the summary; "Back to the deck" is
//   secondary with the back icon and leads to the deck; the podium is compact, a tie shares its card.
// - Word cloud: no cloud in the work area, only the word list with words and mentions; a word the AI held back
//   (fake AI: "badword") stands first, covered — its text nowhere in the desk's DOM, attributes included — until
//   "View"; "Hide" works while it is covered (STRESS S17.2).
// - The hand-off's sizes (1366, 1440, 820, 390), light and dark: nothing sideways, nothing over each other, one
//   filled button, the work area's buttons at least 44 px on the phone.

import { APP, ApiPhone, api, expect, expectLayout, screenDevice, sleep, until } from '../lib/harness.mjs'
import { closeJoinPanel, confirmAiNotice, expectEqual, menu, primary } from '../lib/flows.mjs'

const QUIZ = [{ type: 'choice', question: 'Capital of France?', options: ['Berlin', 'Paris', 'Rome'], correctIndex: 1, timeLimit: 600 }]
const WORDS = [{ type: 'words', question: 'One word for the team', maxWords: 3 }]
// S17.1: twelve names of 24 letters without a space, tied with Ben and Cleo
const LONG = Array.from({ length: 12 }, (_, i) => ('Donaudampfschifffahrtsg' + 'abcdefghijkl'[i]).slice(0, 24))
const SIZES = [
	{ width: 1366, height: 768 },
	{ width: 1440, height: 900 },
	{ width: 820, height: 1180, touch: true },
	{ width: 390, height: 844, touch: true, phone: true },
]

const text = async (loc) => ((await loc.innerText().catch(() => '')) || '').replace(/\s+/g, ' ').trim()

async function phone(code, name) {
	const p = new ApiPhone(code)
	await p.req('GET', '/state')
	await p.join(name)
	return p
}

async function openDesk(world, code, device, scheme, label, opts = {}) {
	const p = await world.page(device, scheme, { moderator: true, label, ...opts })
	await p.goto(APP + '/room/' + code)
	await until(() => p.locator('.mod-live').isVisible(), `${label}: live view`)
	await closeJoinPanel(p)
	return p
}

// HANDOFF §7 at one size: nothing sideways, nothing over each other, one filled button, 44 px on the phone.
async function acceptance(page, phoneSize, what) {
	await expectLayout(page, '.pulse-mod', what)
	const r = await page.evaluate(() => ({
		sideways: document.querySelector('.pulse-mod').scrollWidth > document.querySelector('.pulse-mod').clientWidth + 1,
		filled: [...document.querySelectorAll('.pulse-btn.is-primary')].filter((el) => el.getBoundingClientRect().height > 0).length,
		small: [...document.querySelectorAll('.mod-work button, .mod-work summary')]
			.filter((el) => { const b = el.getBoundingClientRect(); return b.height > 0 && b.height < 43.5 })
			.map((el) => (el.getAttribute('aria-label') || el.textContent).trim()),
	}))
	expect(!r.sideways, `${page.e2eLabel} ${what}: nothing scrolls sideways`, r)
	expectEqual(r.filled, 1, `${page.e2eLabel} ${what}: one filled button`)
	if (phoneSize) expect(r.small.length === 0, `${page.e2eLabel} ${what}: the work area's buttons are at least 44 px high`, r.small)
}

export async function deskcontent(world) {
	await confirmAiNotice()
	const { code, polls } = await world.room('quiz', 'E2E deskcontent', QUIZ)
	const opt = polls[0].options
	await api('POST', `/${code}/current`, { pollId: polls[0].id })
	const desk = await openDesk(world, code, 'laptop', 'light', 'desk')

	// Choice: desk rows and the standings during question 1.
	const ada = await phone(code, 'Ada')
	await ada.req('POST', '/vote', { pollId: polls[0].id, value: opt[1].id })
	const wrong = []
	for (const name of ['Ben', 'Cleo', ...LONG]) {
		const p = await phone(code, name)
		await p.req('POST', '/vote', { pollId: polls[0].id, value: opt[0].id })
		wrong.push(p)
	}
	const dist = desk.locator('.mod-dist')
	await until(async () => (await text(dist.locator('.mod-sec-meta'))).startsWith('15 votes'), 'the distribution counts 15 votes', 20000)
	expectEqual(await dist.locator('.desk-rows .srow').count(), 3, 'one desk row per option')
	expect((await text(dist.locator('.desk-rows'))).includes('14 · 93%'), 'a row says "n · p%"', await text(dist.locator('.desk-rows')))
	expectEqual(await desk.locator('.mod-work .bar-row').count(), 0, 'no old bars on the desk')
	const lb = desk.locator('.mod-private-lb')
	await until(async () => (await text(lb.locator('.mod-sec-meta'))) === 'Standings during question 1', 'the leaderboard is labelled during question 1')

	// Revealed: standings after question 1, the tie as one group.
	await primary(desk, 'Reveal')
	await until(async () => (await text(lb.locator('.mod-sec-meta'))) === 'Standings after question 1', 'the leaderboard is labelled after question 1', 20000)
	await until(async () => (await lb.locator('.lb-group').count()) === 2, 'two places: Ada, and the 14 tied', 20000)
	const tie = await text(lb.locator('.lb-group').nth(1))
	expect(tie.includes('Ben') && tie.includes('Cleo') && tie.includes('14 tied'), 'the tie is one row with the names and "14 tied"', tie)
	expectEqual(await desk.locator('.mod-live .lb-tie').count(), 0, 'no "shared" chip on the desk')
	expect(!(await text(desk.locator('.mod-work'))).includes('shared'), 'the word "shared" is not on the desk')

	// Audience questions: "Released" folded while a new one waits; a toggle of the moderator stays.
	await ada.req('POST', '/questions', { text: 'When is the break?', name: '' })
	const qa = desk.locator('.qa-desk')
	await until(async () => (await qa.getByRole('button', { name: 'Release' }).count()) === 1, 'the audience question arrives', 15000)
	await qa.getByRole('button', { name: 'Release' }).click()
	const released = qa.locator('details.qd-released')
	await until(() => released.evaluate((el) => el.open).catch(() => false), '"Released" is open while nothing new waits', 15000)
	await wrong[0].req('POST', '/questions', { text: 'And lunch?', name: '' })
	await until(() => released.evaluate((el) => !el.open), '"Released" folds while a new question waits', 15000)
	await released.locator('summary').click()
	await sleep(4000) // the audience questions poll every 3 s
	expect(await released.evaluate((el) => el.open), 'the moderator\'s toggle survives the polling')

	// The layout of a revealed choice question with standings, at the hand-off's sizes.
	for (const size of SIZES) {
		for (const scheme of ['light', 'dark']) {
			const label = `${size.width}x${size.height}-${scheme}`
			const p = await openDesk(world, code, { ...screenDevice(size), hasTouch: !!size.touch, isMobile: !!size.phone }, scheme, label)
			await until(async () => (await p.locator('.mod-private-lb .lb-group').count()) === 2, `${label}: the standings are there`, 20000)
			await acceptance(p, !!size.phone, 'choice revealed')
			await p.context().close()
		}
	}

	// Final standings: on to the results, back to the deck secondary, a compact podium.
	await primary(desk, 'Show final standings')
	await until(() => desk.locator('.mod-standings .lb-pod').isVisible(), 'the final standings show the podium', 20000)
	const filled = desk.locator('.pulse-btn.is-primary')
	expectEqual(await filled.count(), 1, 'final standings: one filled button')
	expectEqual(await text(filled), 'To the results', 'the filled button leads to the results')
	const toDeck = desk.locator('.mod-todeck')
	expect(await toDeck.evaluate((el) => el.classList.contains('is-secondary') && !el.classList.contains('is-primary')), '"Back to the deck" is secondary')
	const icons = await desk.evaluate(() => [document.querySelector('.mod-todeck svg').innerHTML, document.querySelector('.mod-prev svg').innerHTML])
	expectEqual(icons[0], icons[1], '"Back to the deck" carries the back icon, no forward chevron')
	const pod = await desk.locator('.mod-standings .lb-pod').evaluate((el) => el.getBoundingClientRect().height)
	expect(pod <= 160, 'the podium is compact', pod)
	expectEqual(await desk.locator('.lb-pod-card').count(), 2, 'one card per place')
	expect((await text(desk.locator('.lb-pod .lb-sub-meta'))) === '14 tied', 'the podium head says the tie once', await text(desk.locator('.lb-pod .lb-sub-meta')))
	for (const size of [SIZES[0], SIZES[3]]) {
		const p = await world.page({ ...screenDevice(size), hasTouch: !!size.touch, isMobile: !!size.phone }, 'dark', { moderator: true, label: `standings-${size.width}` })
		await p.goto(APP + '/room/' + code)
		await until(() => p.locator('.pulse-mod').isVisible(), 'desk loads')
		await closeJoinPanel(p)
		// a fresh desk opens on the last question: the standings come through the menu
		await until(() => p.locator('.mod-live').isVisible(), `${size.width}: live view`)
		if (!(await p.locator('.mod-standings').isVisible())) await menu(p, 'Leaderboard')
		await until(() => p.locator('.mod-standings .lb-pod').isVisible(), `${size.width}: final standings`, 20000)
		await expectLayout(p, '.pulse-mod', 'final standings')
		await p.context().close()
	}
	await primary(desk, 'To the results')
	await until(() => desk.locator('.summary-view').isVisible(), '"To the results" opens the summary', 15000)
	await desk.locator('.summary-back').click()
	await until(() => desk.locator('.deck-head').isVisible(), 'back from the summary in the deck')
	await desk.locator('.deck-head').getByRole('button', { name: 'More actions' }).click()
	await desk.getByRole('menu').getByRole('menuitem', { name: 'Final standings', exact: true }).click()
	await until(() => desk.locator('.mod-todeck').isVisible(), 'the final standings again')
	await desk.locator('.mod-todeck').click()
	await until(() => desk.locator('.deck-head').isVisible(), '"Back to the deck" leads to the deck')

	// True/false is a choice: two desk rows with the block head.
	const tf = await world.room('quiz', 'E2E deskcontent true/false', [{ type: 'truefalse', question: 'The earth is flat.', correctIndex: 1, timeLimit: 600 }])
	await api('POST', `/${tf.code}/current`, { pollId: tf.polls[0].id })
	const tfDesk = await openDesk(world, tf.code, 'laptop', 'light', 'desk true/false')
	const tfVoter = await phone(tf.code, 'Tia')
	await tfVoter.req('POST', '/vote', { pollId: tf.polls[0].id, value: tf.polls[0].options[1].id })
	await until(async () => (await text(tfDesk.locator('.mod-dist .mod-sec-meta'))).startsWith('1 vote'), 'true/false: the block head counts the vote', 20000)
	expectEqual(await tfDesk.locator('.mod-dist .desk-rows .srow').count(), 2, 'true/false: two desk rows')
	expectEqual(await tfDesk.locator('.mod-work .bar-row').count(), 0, 'true/false: no old bars')

	// Word cloud: the word list only, a held-back word covered until "View".
	const cloud = await world.room('poll', 'E2E deskcontent words', WORDS)
	await api('POST', `/${cloud.code}/current`, { pollId: cloud.polls[0].id })
	const wdesk = await openDesk(world, cloud.code, 'laptop', 'light', 'desk words')
	await wdesk.locator('.mod-top').getByRole('button', { name: 'More actions' }).click()
	await wdesk.getByRole('menu').getByRole('menuitemcheckbox', { name: 'AI help' }).click()
	if (await wdesk.getByRole('menu').isVisible()) await wdesk.keyboard.press('Escape')
	await until(async () => (await api('GET', '/' + cloud.code)).aiHelp === true, 'the room has AI help on')
	const voter = new ApiPhone(cloud.code)
	await voter.req('GET', '/state')
	await voter.req('POST', '/vote', { pollId: cloud.polls[0].id, value: ['badword', 'teamwork', 'Donaudampfschifffahrtsgesellsc'] })
	const list = wdesk.locator('.answer-filter')
	await until(async () => (await text(list.locator('.af-row').first())).includes('Held back by the AI'), 'the held-back word stands first, covered', 30000)
	expectEqual(await wdesk.locator('.mod-work .cloud, .mod-work .word-cloud').count(), 0, 'no second cloud in the work area')
	await until(async () => (await text(list.locator('.af-meta'))) === '2 words · 2 mentions', 'the list counts what the projector shows', 15000)
	const leaks = await wdesk.evaluate(() => document.querySelector('.pulse-mod').outerHTML.includes('badword'))
	expect(!leaks, 'the held-back word is nowhere in the desk\'s DOM before "View"')
	for (const size of [SIZES[0], SIZES[3]]) {
		const p = await openDesk(world, cloud.code, { ...screenDevice(size), hasTouch: !!size.touch, isMobile: !!size.phone }, 'dark', `words-${size.width}`)
		await until(() => p.locator('.af-peek').isVisible(), `${size.width}: the covered word`, 20000)
		await acceptance(p, !!size.phone, 'word list covered')
		await p.locator('.af-peek').click()
		await until(async () => (await text(p.locator('.af-row').first())).includes('badword'), `${size.width}: "View" shows the word`)
		await until(() => p.evaluate(() => !!document.activeElement?.classList.contains('af-row')), `${size.width}: the focus stays on its row`, 5000)
		await acceptance(p, !!size.phone, 'word list uncovered')
		await p.context().close()
	}
	// "Hide" works while covered.
	await list.locator('.af-row').first().getByRole('button', { name: /^Hide/ }).click()
	await until(async () => (await list.locator('.af-row.is-hidden').count()) === 1, '"Hide" works on the covered word', 15000)
}
