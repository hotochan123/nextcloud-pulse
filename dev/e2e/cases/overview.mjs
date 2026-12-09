// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// overview: the summary as an overview (A1–A3). A moderated quiz with a slide and four API phones: the header has
// no filled button, "Export ▾" with three entries and ⋯ with "Create as new copy" and "Clear room …" (Escape gives
// the focus back); tiles Participants, Content (with the slide), First place (the leaderboard's score) and "To be
// graded" while a free-text answer is open — its link jumps to that question and focuses its heading; grading the
// answer removes the tile. The jump marks: a fixed column from 1000 px, "Jump to …" below, each question with its
// share of full marks ("75 %"), "1 open" while an answer waits. A poll shows "Most chosen" and "–" marks. Layout
// at 1366, 1440, 820 and 390 px, light and dark; STRESS S23.1: a question of 1000 characters, the Danube word, a
// right-to-left question and the longest title and nickname at 1366 and 390 px. A4: the notice "n answers not graded
// yet" counts down while grading, open rows say "open", the tile counts along, the focus stays in the row (polls
// have no free text). S23.2: open answers of one long word, a long sentence and right-to-left text.

import { APP, ApiPhone, api, expect, expectLayout, until } from '../lib/harness.mjs'
import { expectEqual } from '../lib/flows.mjs'
import { Q1000 } from '../stress/catalog.mjs'

const QS = [
	{ type: 'choice', question: 'Capital of France?', options: ['Berlin', 'Paris', 'Rome'], correctIndex: 1, timeLimit: 60 },
	{ type: 'slide', question: 'Break', text: 'Coffee' },
	{ type: 'text', question: 'Largest planet?', answers: ['Jupiter'], timeLimit: 60 },
]
// nickname, choice option, free text ("Saturn" and "Mars" stay open)
const PLAYERS = [['Ada', 1, 'Jupiter'], ['Ben', 1, 'Saturn'], ['Cleo', 0, 'Jupiter'], ['Dan', 1, 'Mars']]
const W30 = 'Donaudampfschifffahrtsgesellsc'
const LONG_TITLE = `${W30} ${W30} ${W30}`.slice(0, 80)
const DANUBE = 'Donaudampfschifffahrtsgesellschaftskapitänsmützenabzeichenherstellerinnung'
const RTL = 'ما هي عاصمة ألمانيا؟'
const SIZES = [['laptop', 'light'], [{ viewport: { width: 1440, height: 900 } }, 'dark'], ['tablet', 'light'], ['tablet', 'dark'], ['phone', 'light'], ['phone', 'dark']]

const primaries = (page) => page.locator('.summary-view .pulse-btn.is-primary:visible').count()
const tile = (page, cls) => page.locator('.sum-tiles .' + cls)
const tocRate = (page, n) => page.locator('.pulse-toc:visible .pulse-toc-q').nth(n - 1).locator('.pulse-toc-r')

/** Questions answered by API phones, each locked, the quiz ended (a poll: just the votes). */
async function play(code, polls, players, quiz = true) {
	const phones = []
	for (const [name] of players) {
		const ph = new ApiPhone(code)
		if (quiz) await ph.join(name)
		phones.push(ph)
	}
	const questions = polls.filter((p) => p.type !== 'slide')
	for (const [i, poll] of questions.entries()) {
		await api('POST', `/${code}/current`, { pollId: poll.id })
		for (const [k, ph] of phones.entries()) {
			await ph.req('GET', '/state')
			const a = players[k][i + 1]
			const value = typeof a === 'number' ? poll.options[a].id : a
			await ph.req('POST', '/vote', { pollId: poll.id, value })
		}
		if (quiz) await api('POST', `/${code}/polls/${poll.id}/lock`)
	}
	if (quiz) await api('POST', `/${code}/end`)
}

async function openSummary(page, code) {
	await page.goto(APP + '/room/' + code)
	await page.locator('.deck-head, .mod-top').first().getByRole('button', { name: 'More actions' }).click()
	await page.getByRole('menu').getByRole('menuitem', { name: 'Summary', exact: true }).click()
	await page.locator('.summary-view .sum-tiles').waitFor()
}

/** The focused element's id and whether the element with `id` starts inside the window. */
async function focusAndView(page, id) {
	return page.evaluate((id) => {
		const el = document.getElementById(id)
		const r = el ? el.getBoundingClientRect() : null
		return { inside: !!r && r.top >= 0 && r.top < window.innerHeight, focusIn: !!el && el.contains(document.activeElement) }
	}, id)
}

async function menuOf(page, name) {
	const trigger = page.locator('.summary-view .sum-head').getByRole('button', { name })
	await trigger.click()
	const items = await page.getByRole('menu').getByRole('menuitem').allInnerTexts()
	await page.keyboard.press('Escape')
	await until(async () => trigger.evaluate((b) => b === document.activeElement), `Escape gives the focus back to "${name}"`)
	return items.map((s) => s.trim())
}

export async function overview(world) {
	const { code, polls } = await world.room('quiz', 'E2E overview', QS)
	await play(code, polls, PLAYERS)
	const board = await api('GET', `/${code}/leaderboard`)

	const desk = await world.page('laptop', 'light', { moderator: true, label: 'overview-desk' })
	await openSummary(desk, code)

	expectEqual(await primaries(desk), 0, 'the summary has no filled button (F23)')
	expectEqual((await tile(desk, 'sum-tile-people').locator('.pulse-tile-v').innerText()).trim(), '4', 'Participants: four phones')
	expectEqual((await tile(desk, 'sum-tile-content').locator('.pulse-tile-v').innerText()).trim(), '2', 'Content: two questions')
	expect((await tile(desk, 'sum-tile-content').innerText()).includes('plus 1 slide'), 'Content names the slide', await tile(desk, 'sum-tile-content').innerText())
	const topScore = (await tile(desk, 'sum-tile-top').locator('.pulse-tile-v').innerText()).replace(/\D/g, '')
	expectEqual(topScore, String(board[0].score), 'First place shows the score of rank 1')
	expectEqual((await tile(desk, 'sum-tile-task').locator('.pulse-tile-v').innerText()).trim(), '2', 'To be graded: two open answers')

	// jump marks: the fixed column at 1366, values per question
	expect(await desk.locator('.sum-toc-col .pulse-toc').isVisible(), 'the jump marks stand left at 1366 px')
	expect(!(await desk.locator('.sum-toc-m').isVisible()), 'no "Jump to …" at 1366 px')
	expectEqual((await tocRate(desk, 1).innerText()).trim(), '75 %', 'question 1: three of four fully correct')
	expectEqual(await tocRate(desk, 1).getAttribute('aria-label'), '75 % fully correct', 'question 1: the value is named for screen readers')
	expectEqual((await tocRate(desk, 2).innerText()).trim(), '2 open', 'question 2: two answers open')

	// the task tile jumps to the free-text question and focuses its heading
	await tile(desk, 'sum-tile-task').getByRole('link', { name: 'Question 2' }).click()
	await until(async () => {
		const s = await focusAndView(desk, 'pulse-sum-q2')
		return s.inside && s.focusIn
	}, '"To be graded" brings question 2 into view and focuses it')
	// a jump mark does the same
	await desk.locator('.sum-toc-col').getByRole('link', { name: /Capital of France/ }).click()
	await until(async () => (await focusAndView(desk, 'pulse-sum-q1')).focusIn, 'the jump mark focuses question 1')

	expectEqual(await menuOf(desk, 'Export'), ['Download CSV', 'Save CSV in Files', 'Export deck'], '"Export ▾" has three entries')
	expectEqual(await menuOf(desk, 'More actions'), ['Create as new copy', 'Clear room …'], '⋯ holds the next round')

	// grading afterwards as a task (A4): the notice counts down, open rows say "open", the tile counts along
	const block = desk.locator('#pulse-sum-q2')
	const row = (text) => block.locator('.tg-row').filter({ hasText: text })
	const task = block.locator('.tg-task')
	expectEqual((await task.locator('.tg-task-count').innerText()).trim(), '2 answers not graded yet', 'the notice counts two open answers')
	expect((await task.innerText()).includes('also counts for the leaderboard'), 'a quiz: grading counts for the leaderboard', await task.innerText())
	for (const t of ['Saturn', 'Mars']) expect(await row(t).locator('.tg-open').isVisible(), `"${t}" is marked open in words`)
	expectEqual(await row('Jupiter').locator('.tg-open').count(), 0, 'an accepted answer is not marked open')
	const wrong = row('Saturn').getByRole('radio', { name: 'Wrong' })
	await wrong.click()
	await until(async () => (await task.locator('.tg-task-count').innerText().catch(() => '')).trim() === '1 answer not graded yet', 'the notice counts down to one')
	await until(async () => (await tile(desk, 'sum-tile-task').locator('.pulse-tile-v').innerText().catch(() => '')).trim() === '1', 'the tile counts along')
	expectEqual(await row('Saturn').locator('.tg-open').count(), 0, 'a graded answer is no longer open')
	expectEqual(await wrong.getAttribute('aria-checked'), 'true', 'the choice shows "Wrong"')
	expect(await row('Saturn').evaluate((li) => li.contains(document.activeElement)), 'the focus stays in the graded row')
	await row('Mars').getByRole('radio', { name: 'Wrong' }).click()
	await until(async () => (await block.locator('.tg-task.is-done').innerText().catch(() => '')).trim() === 'All answers graded.', 'all graded: the notice says so')
	await until(async () => (await tile(desk, 'sum-tile-task').count()) === 0, 'no "To be graded" once everything is graded')
	await until(async () => (await tocRate(desk, 2).innerText()).trim() === '50 %', 'question 2: two of four fully correct after grading')

	for (const [device, scheme] of SIZES) {
		const page = device === 'laptop' && scheme === 'light' ? desk : await world.page(device, scheme, { moderator: true })
		if (page !== desk) await openSummary(page, code)
		const wide = (page.viewportSize() || {}).width >= 1000
		expect(await page.locator(wide ? '.sum-toc-col .pulse-toc' : '.sum-toc-m').isVisible(), `${page.e2eLabel}: ${wide ? 'the column' : '"Jump to …"'} of jump marks`)
		if (!wide) await page.locator('.sum-toc-m > summary').click()
		expectEqual(await primaries(page), 0, `${page.e2eLabel}: no filled button`)
		await expectLayout(page, '.pulse-mod', 'summary')
		if ((page.viewportSize() || {}).width < 760) {
			const small = await page.locator('.sum-toc-m .pulse-toc-link, .sum-head .pulse-btn, .summary-view .tg-grade .pseg-item').evaluateAll((els) => els.filter((e) => e.offsetParent && e.getBoundingClientRect().height < 44).map((e) => e.textContent.trim()))
			expectEqual(small, [], `${page.e2eLabel}: jump marks and header buttons are 44 px high`)
		}
	}

	// a poll: "Most chosen", no leaderboard, "–" marks
	const poll = await world.room('poll', 'E2E overview poll', [{ type: 'choice', question: 'Coffee or tea?', options: ['Coffee', 'Tea'] }])
	await play(poll.code, poll.polls, [['a', 1], ['b', 1], ['c', 0]], false)
	await openSummary(desk, poll.code)
	expectEqual((await tile(desk, 'sum-tile-top').locator('.pulse-tile-v').innerText()).trim(), 'Tea', 'Most chosen: Tea')
	expect((await tile(desk, 'sum-tile-top').innerText()).includes('Question 1 · 2 votes'), 'Most chosen names its question and votes', await tile(desk, 'sum-tile-top').innerText())
	expectEqual((await tocRate(desk, 1).innerText()).trim(), '–', 'a poll has no share of full marks')
	expectEqual(await desk.locator('.pulse-toc:visible .pulse-toc-link').count(), 2, 'a poll: Overview and its question, no leaderboard')

	// STRESS S23.1
	const stress = await api('POST', '', { mode: 'quiz', title: LONG_TITLE })
	world.track(stress.code)
	const sp = []
	for (const q of [
		{ type: 'choice', question: Q1000, options: ['A', 'B'], correctIndex: 0, timeLimit: 60 },
		{ type: 'choice', question: `${DANUBE}?`, options: [DANUBE, 'B'], correctIndex: 0, timeLimit: 60 },
		{ type: 'choice', question: RTL, options: ['برلين', 'ميونخ'], correctIndex: 0, timeLimit: 60 },
		{ type: 'text', question: 'S23.2', answers: ['none of these'], timeLimit: 60 },
	]) sp.push(await api('POST', '/' + stress.code + '/polls', q))
	// S23.2: open free-text answers of one long word, a long sentence and right-to-left text
	await play(stress.code, sp, [['W'.repeat(24), 0, 0, 0, DANUBE + DANUBE], ['Zoë', 0, 0, 0, 'Lorem ipsum dolor sit amet '.repeat(8).trim()], ['محمد', 1, 1, 1, 'برلين هي عاصمة ألمانيا']])
	for (const [device, scheme] of [['laptop', 'dark'], ['phone', 'light']]) {
		const page = await world.page(device, scheme, { moderator: true, label: 'overview-stress-' + device })
		await openSummary(page, stress.code)
		if (device === 'phone') await page.locator('.sum-toc-m > summary').click()
		expect(await page.locator('.summary-view .tg-task:not(.is-done)').isVisible(), `${page.e2eLabel}: S23.2 the open answers stand as a task`)
		await expectLayout(page, '.pulse-mod', 'summary S23.1 and S23.2')
	}
	expect(desk.e2eErrors.length === 0, 'no script errors on the desk', desk.e2eErrors)
}
