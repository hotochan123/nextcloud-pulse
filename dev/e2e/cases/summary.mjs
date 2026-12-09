// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// summary: the AI summary on the results overview against the fake text-generation provider of dev/e2e/fakeai
// (its key points end with "Seen: …", the answers that went out). A moderated quiz with four players (API phones),
// one free-text answer hidden on the desk. No button while "AI help" is off; switched on, the button writes a
// text with Pulse's numbers, the AI's key points (without the hidden answer) and the top 3 of the leaderboard;
// "Try again" writes a new one; the text edited by hand is what "Save in Files" puts into the folder "Pulse", "Open in
// Files" links it, a second save gets a number. In a self-paced quiz the deck's settings offer "AI help" and the
// summary its button. A5: the panel is the first block of the content, without a side stripe, "Save in Files" the one
// filled button while it is open (none closed, none once saved), "Close" gives the focus back to its button; a summary
// the fake AI fails ("failsummary") shows "The AI is not responding right now. The results themselves are complete."
// with "Try again" and "Close" and no text field. A question the fake AI answers only with made-up numbers ("badnumbers")
// keeps its numbers and the panel notes it in a warning (not in the text) with "Generate again", which asks first once
// the text was edited. Runs on a tablet in dark mode (touch).

import { APP, ApiPhone, api, dav, expect, expectLayout, until } from '../lib/harness.mjs'
import { confirmAiNotice, deckSetting, expectEqual } from '../lib/flows.mjs'

const QS = [
	{ type: 'choice', question: 'Capital of France?', options: ['Berlin', 'Paris', 'Rome'], correctIndex: 1, timeLimit: 60 },
	{ type: 'text', question: 'What did you like most?', answers: ['pizza'], timeLimit: 60 },
]
// nickname, choice option, free text
const PLAYERS = [['Ada', 1, 'The pizza'], ['Ben', 1, 'the pizza'], ['Cleo', 0, 'Music'], ['Dan', 2, 'rudeword']]
const BUTTON = { name: 'Summary with AI' }
const primaries = (page) => page.locator('.summary-view .pulse-btn.is-primary:visible').allInnerTexts().then((l) => l.map((s) => s.trim()))

async function roomMenu(page, item, role = 'menuitem') {
	// the deck's header, or the live view's top bar (a room that ran opens there)
	await page.locator('.deck-head, .mod-top').first().getByRole('button', { name: 'More actions' }).click()
	await page.getByRole('menu').getByRole(role, { name: item, exact: true }).click()
	// a checkbox item leaves the menu open
	if (await page.getByRole('menu').isVisible().catch(() => false)) await page.keyboard.press('Escape')
}

async function openSummary(page) {
	await roomMenu(page, 'Summary')
	await page.locator('.summary-view').waitFor()
}

export async function summary(world) {
	await confirmAiNotice()
	const { code, polls } = await world.room('quiz', 'E2E summary', QS)
	const phones = []
	for (const [name] of PLAYERS) {
		const ph = new ApiPhone(code)
		await ph.join(name)
		phones.push(ph)
	}
	for (const [i, poll] of polls.entries()) {
		await api('POST', `/${code}/current`, { pollId: poll.id })
		for (const [k, ph] of phones.entries()) {
			await ph.req('GET', '/state')
			const value = i === 0 ? poll.options[PLAYERS[k][1]].id : PLAYERS[k][2]
			await ph.req('POST', '/vote', { pollId: poll.id, value })
		}
		await api('POST', `/${code}/polls/${poll.id}/lock`)
	}
	await api('POST', `/${code}/end`)
	await api('POST', `/${code}/polls/${polls[1].id}/moderate`, { answer: 'rudeword', action: 'hide' })

	const desk = await world.page('tablet', 'dark', { moderator: true, label: 'desk' })
	await desk.goto(APP + '/room/' + code)
	await openSummary(desk)
	expect(await desk.getByRole('button', BUTTON).count() === 0, 'no AI summary button while "AI help" is off')

	await desk.getByRole('button', { name: 'Back to the deck' }).click()
	await deckSetting(desk, 'AI help')
	await until(async () => (await api('GET', '/' + code)).aiHelp === true, 'the room has AI help on')
	await openSummary(desk)
	await desk.getByRole('button', BUTTON).click()
	expectEqual(await desk.getByRole('button', BUTTON).getAttribute('aria-expanded'), 'true', 'the AI button says its panel is open')

	const area = desk.getByRole('textbox', { name: 'Summary (Markdown)' })
	await until(async () => (await area.inputValue().catch(() => '')).includes('Point A of question 2'), 'the summary text with key points', 30000)
	await expectLayout(desk, '.pulse-mod', 'summary panel on a tablet')
	// A5: on top of the content, no coloured side stripe, its "Save in Files" the one filled button
	const look = await desk.locator('.ais').evaluate((el) => ({
		first: el.parentElement.classList.contains('sum-main') && el.parentElement.firstElementChild === el,
		side: getComputedStyle(el).borderInlineStartWidth,
		top: getComputedStyle(el).borderTopWidth,
	}))
	expect(look.first, 'the AI panel is the first block of the content', look)
	expectEqual(look.side, look.top, 'the AI panel has no thicker side stripe')
	expectEqual(await primaries(desk), ['Save in Files'], 'the open panel holds the one filled button, "Save in Files"')
	const text = await area.inputValue()
	expect(/^# E2E summary – Summary \d{4}-\d{2}-\d{2}\n/.test(text), 'the heading names the room and the date', text.slice(0, 80))
	expect(text.includes('- Berlin: 1 (25%)\n- Paris: 2 (50%)\n- Rome: 1 (25%)'), 'the numbers of the choice question come from Pulse', text)
	expect(text.includes('- 4 answers\n- The pizza: 2 (50%)\n- Music: 1 (25%)'), 'the free-text numbers without the hidden answer', text)
	expect(text.includes('- Seen: The pizza, Music\n'), 'only the visible answers went to the AI', text)
	expect(!/rudeword/i.test(text), 'the hidden answer is nowhere in the summary', text)
	const board = text.slice(text.indexOf('## Leaderboard'))
	expect(text.includes('## Leaderboard'), 'a quiz has its leaderboard', text)
	expectEqual(board.split('\n').filter((l) => /^\d+\. /.test(l)).length, 3, 'top 3 of the leaderboard')
	expect(/^1\. (Ada|Ben) – \d+ points$/m.test(board), 'the winner with nickname and points', board)
	expect(!board.includes('Dan'), 'fourth place is not in the summary', board)

	// "Try again": a new text
	const run = /run ([a-z]+)/.exec(text)[1]
	await desk.locator('.ais').getByRole('button', { name: 'Try again' }).click()
	await until(async () => {
		const v = await area.inputValue().catch(() => '')
		return v.includes('Point A of question 2') && !v.includes(`run ${run})`)
	}, 'a new text after "Try again"', 30000)

	// edited by hand, then saved twice
	const saved = []
	try {
		for (const round of [1, 2]) {
			if (round === 2) {
				await desk.locator('.ais').getByRole('button', { name: 'Close' }).click()
				await desk.locator('.ais').waitFor({ state: 'detached' })
				await until(async () => desk.getByRole('button', BUTTON).evaluate((b) => b === document.activeElement), '"Close" gives the focus back to "Summary with AI"')
				expectEqual(await desk.getByRole('button', BUTTON).getAttribute('aria-expanded'), 'false', 'the AI button says its panel is closed')
				expectEqual(await primaries(desk), [], 'a closed panel: no filled button (F23)')
				await desk.getByRole('button', BUTTON).click()
				await until(async () => (await area.inputValue().catch(() => '')).includes('Point A'), 'the summary again', 30000)
			}
			const edited = (await area.inputValue()) + `\nEdited by hand ${round}\n`
			await area.fill(edited)
			await desk.locator('.ais').getByRole('button', { name: 'Save in Files' }).click()
			const link = desk.locator('.ais').getByRole('link', { name: 'Open in Files' })
			await link.waitFor()
			expectEqual(await primaries(desk), [], `save ${round}: saved, no filled button left`)
			const name = await link.getAttribute('title')
			saved.push(name)
			expect(/\/f\/\d+$/.test(await link.getAttribute('href')), `save ${round}: the link opens the file in Files`, await link.getAttribute('href'))
			expect(/^E2E summary – Summary \d{4}-\d{2}-\d{2}( \(\d+\))?\.md$/.test(name), `save ${round}: the file name`, name)
			expectEqual(await dav('GET', '/Pulse/' + name), edited, `save ${round}: the file holds the edited text`)
		}
		expect(saved[0] !== saved[1] && / \(\d+\)\.md$/.test(saved[1]), 'the second save gets a new name with a number', saved)
	} finally {
		for (const name of saved) await dav('DELETE', '/Pulse/' + name).catch(() => {})
	}
	expect(desk.e2eErrors.length === 0, 'no script errors on the desk', desk.e2eErrors)

	// self-paced: the switch sits in the deck's settings, the summary gets its button
	const paced = await world.room('quiz', 'E2E summary paced', [QS[0]])
	await api('POST', `/${paced.code}/pace`, { action: 'set', pace: 'self' })
	await desk.goto(APP + '/room/' + paced.code)
	await deckSetting(desk, 'AI help')
	await until(async () => (await api('GET', '/' + paced.code)).aiHelp === true, 'the self-paced room has AI help on')
	await openSummary(desk)
	await desk.getByRole('button', BUTTON).waitFor()
	await desk.getByRole('button', BUTTON).click()
	await until(async () => (await area.inputValue().catch(() => '')).startsWith('# E2E summary paced'), 'a self-paced summary without free text comes at once', 30000)
	await desk.locator('.ais').getByRole('button', { name: 'Close' }).click()
	await desk.locator('.ais').waitFor({ state: 'detached' })

	// the AI does not answer: a notice that the results are complete, no empty text field, nothing filled
	const failing = await world.room('quiz', 'E2E summary fails', [QS[1]])
	const ph = new ApiPhone(failing.code)
	await ph.join('Eve')
	await api('POST', `/${failing.code}/current`, { pollId: failing.polls[0].id })
	await ph.req('GET', '/state')
	await ph.req('POST', '/vote', { pollId: failing.polls[0].id, value: 'failsummary please' })
	await api('POST', `/${failing.code}/polls/${failing.polls[0].id}/lock`)
	await api('POST', `/${failing.code}/end`)
	await api('POST', `/${failing.code}/ai-help`, { on: true })
	await desk.goto(APP + '/room/' + failing.code)
	await openSummary(desk)
	await desk.getByRole('button', BUTTON).click()
	const alert = desk.locator('.ais [role="alert"]')
	await until(() => alert.isVisible(), 'the panel says that the AI does not answer', 30000)
	expect((await alert.innerText()).includes('The AI is not responding right now. The results themselves are complete.'), 'the notice says the results are complete', await alert.innerText())
	expectEqual(await desk.locator('.ais textarea').count(), 0, 'no empty text field')
	expectEqual((await desk.locator('.ais .ais-actions .pulse-btn').allInnerTexts()).map((s) => s.trim()), ['Try again', 'Close'], 'a failed summary offers "Try again" and "Close"')
	expectEqual(await primaries(desk), [], 'a failed summary: no filled button')
	await expectLayout(desk, '.pulse-mod', 'failed AI summary on a tablet')
	await desk.locator('.ais').getByRole('button', { name: 'Close' }).click()
	await desk.locator('.ais').waitFor({ state: 'detached' })

	// made-up numbers: the question keeps only Pulse's numbers, a warning names it, "Generate again" asks first when edited
	const bad = await world.room('quiz', 'E2E summary numbers', [{ type: 'text', question: 'Your idea?', answers: ['idea'], timeLimit: 60 }, { type: 'text', question: 'Anything else?', answers: ['else'], timeLimit: 60 }])
	const bp = new ApiPhone(bad.code)
	await bp.join('Fay')
	for (const [i, value] of ['badnumbers idea', 'A good idea'].entries()) {
		await api('POST', `/${bad.code}/current`, { pollId: bad.polls[i].id })
		await bp.req('GET', '/state')
		await bp.req('POST', '/vote', { pollId: bad.polls[i].id, value })
		await api('POST', `/${bad.code}/polls/${bad.polls[i].id}/lock`)
	}
	await api('POST', `/${bad.code}/end`)
	await api('POST', `/${bad.code}/ai-help`, { on: true })
	await desk.goto(APP + '/room/' + bad.code)
	await openSummary(desk)
	await desk.getByRole('button', BUTTON).click()
	const note = desk.locator('.ais .ais-empty')
	await until(() => note.isVisible(), 'the panel notes the question without usable key points', 30000)
	expectEqual((await note.locator('.ais-empty-txt').innerText()).trim(), 'For question 1 the AI gave nothing usable; only the numbers are shown there.', 'the note names question 1')
	const first = await area.inputValue()
	expect(!/98765|4321|nothing usable/.test(first), 'neither the made-up points nor the note are in the text', first)
	expect(first.includes('## 1. Your idea? (Free text)\n\n- 1 answer\n- badnumbers idea: 1 (100%)\n\n## 2.'), 'question 1 keeps its numbers', first)
	expect(first.includes('Point A of question 2'), 'question 2 has its key points', first)
	const regen = note.getByRole('button', { name: 'Generate again' })
	const box = await regen.boundingBox()
	expect(box && box.height >= 44, '"Generate again" is a finger target', box)
	await expectLayout(desk, '.pulse-mod', 'AI summary with a note on a tablet')
	const firstRun = /run ([a-z]+)/.exec(first)[1]
	await area.fill(first + '\nMy own line\n')
	await regen.click()
	const dialog = desk.getByRole('dialog', { name: 'Generate the summary again?' })
	await dialog.waitFor()
	await dialog.getByRole('button', { name: 'Cancel' }).click()
	await dialog.waitFor({ state: 'detached' })
	expect((await area.inputValue()).includes('My own line'), 'cancelled: the edited text stays')
	await regen.click()
	await desk.getByRole('dialog', { name: 'Generate the summary again?' }).getByRole('button', { name: 'Generate again' }).click()
	await until(async () => {
		const v = await area.inputValue().catch(() => '')
		return v.includes('Point A of question 2') && !v.includes(`run ${firstRun})`) && !v.includes('My own line')
	}, 'a new text after "Generate again"', 30000)
	await until(() => note.isVisible(), 'the new text has the note again', 30000)
	expect(desk.e2eErrors.length === 0, 'no script errors on the desk', desk.e2eErrors)
	await desk.locator('.ais').getByRole('button', { name: 'Close' }).click()
	await desk.locator('.ais').waitFor({ state: 'detached' })
}
