// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// roomlist: "My rooms" as rows (R1, R4). Each row: title (or "Untitled" with "Set title"), type, questions and
// the state in words — "Running" only with a question on the projector AND phones in the room, "Open · x of y
// finished" for an open self-paced quiz, "Practice run" ("Practice run · running" with a dot when a question is on
// the projector AND a phone is in it, "Practice run · open" with a dot while a self-paced practice run's window is open,
// "Practice run" again once it is closed); "Last used"; "Last round" with its participants or
// "no round yet"; a results symbol only with results (it opens the summary); ⋯ with exactly Share, Copy, Export,
// Delete. A copy of an untitled room is "Untitled (copy)". No room code anywhere in the list, its attributes or
// the delete confirmation. Layout (STRESS S22): the longest title, the Danube word, a right-to-left title and an
// untitled room at 1366, 1440, 820 and 390 px, light and dark: nothing sideways or overlapping, one filled
// button, everything tappable 44 px below 760 px.
// R2, R3: the head counts my rooms; search (part of the title, any case), the type filter as a radio group
// and the order by name; a search without a hit says so with the search and the filter, "Reset search" clears both.
// "New room" is a dialog: an empty title makes no room and shows its error at the field, Escape gives the focus
// back, "Import from file …" opens the import, a title and Quiz make that room and open its type grid. The landing
// only without rooms of my own (GET /rooms answered with [] by the test) with three separate buttons; a list that
// cannot load shows a notice with "Load again" while "New room" still works; "Join a room" sits in ⋯ of the head.
// A deleted room (deep link, or a row clicked after the delete) shows "This room no longer exists" with one button
// and no code. STRESS S22.2: no hit for the Danube search, the dialog with its error and the longest title, the
// landing, the load error and the gone page at the same sizes.

import { APP, ApiPhone, api, expect, expectLayout, until } from '../lib/harness.mjs'
import { expectEqual } from '../lib/flows.mjs'

const CHOICE = { type: 'choice', question: 'Coffee or tea?', options: ['Coffee', 'Tea'] }
const QUIZ = { type: 'choice', question: 'Capital of France?', options: ['Berlin', 'Paris'], correctIndex: 1, timeLimit: 30 }
const W30 = 'Donaudampfschifffahrtsgesellsc'
const LONG_TITLE = `${W30} ${W30} ${W30}`.slice(0, 80)
const DANUBE = 'Donaudampfschifffahrtsgesellschaftskapitänsmützenabzeichenherstellerinnung'
const RTL = 'ما هي عاصمة ألمانيا؟'

const spaced = (code) => code.replace(/(.{3})(.{3})/, '$1 $2')
const primaries = (page) => page.locator('.pulse-btn.is-primary:visible').count()
const rowOf = (page, title) => page.locator('.pulse-room-row').filter({ has: page.locator('.myroom-title', { hasText: title }) }).first()

async function home(page) {
	await page.goto(APP + '/')
	await page.locator('.myrooms .pulse-room-row').first().waitFor()
}

async function stateOf(page, title) {
	const chip = rowOf(page, title).locator('.myroom-state')
	return (await chip.count()) ? (await chip.innerText()).trim() : ''
}

export async function roomlist(world) {
	// A room presenting right now: question on the projector, a phone in the room that voted.
	const live = await world.room('poll', 'E2E roomlist live', [CHOICE])
	await api('POST', `/${live.code}/current`, { pollId: live.polls[0].id })
	const phone = new ApiPhone(live.code)
	await phone.req('GET', '/state')
	await phone.req('GET', '/state')
	await phone.req('POST', '/vote', { value: live.polls[0].options[0].id })
	// The cursor left on a question, but no phone ever came: not "Running".
	const stale = await world.room('poll', 'E2E roomlist stale', [CHOICE])
	await api('POST', `/${stale.code}/current`, { pollId: stale.polls[0].id })
	const practice = await world.room('quiz', 'E2E roomlist practice', [QUIZ])
	await api('POST', `/${practice.code}/practice`, { on: true })
	// A practice run in use: a question on the projector and a phone in the room.
	const practiceLive = await world.room('quiz', 'E2E roomlist trial running', [QUIZ])
	await api('POST', `/${practiceLive.code}/practice`, { on: true })
	await api('POST', `/${practiceLive.code}/current`, { pollId: practiceLive.polls[0].id })
	const trial = new ApiPhone(practiceLive.code)
	await trial.req('GET', '/state')
	await trial.req('GET', '/state')
	// Self-paced practice runs: one with its window open, one closed again.
	const trialOpen = await world.room('quiz', 'E2E roomlist trial open', [QUIZ])
	await api('POST', `/${trialOpen.code}/practice`, { on: true })
	await api('POST', `/${trialOpen.code}/pace`, { action: 'set', pace: 'self' })
	await api('POST', `/${trialOpen.code}/pace`, { action: 'open' })
	const trialClosed = await world.room('quiz', 'E2E roomlist trial closed', [QUIZ])
	await api('POST', `/${trialClosed.code}/practice`, { on: true })
	await api('POST', `/${trialClosed.code}/pace`, { action: 'set', pace: 'self' })
	await api('POST', `/${trialClosed.code}/pace`, { action: 'open' })
	await api('POST', `/${trialClosed.code}/pace`, { action: 'close' })
	// Self-paced, open: two joined, one answered the (only, so last) question.
	const paced = await world.room('quiz', 'E2E roomlist paced', [QUIZ])
	await api('POST', `/${paced.code}/pace`, { action: 'set', pace: 'self' })
	await api('POST', `/${paced.code}/pace`, { action: 'open' })
	const done = new ApiPhone(paced.code)
	await done.join('Done')
	await done.next(0)
	await done.req('POST', '/vote', { pollId: paced.polls[0].id, value: paced.polls[0].options[1].id })
	const waiting = new ApiPhone(paced.code)
	await waiting.join('Waiting')
	const empty = await world.room('poll', 'E2E roomlist empty', [CHOICE])
	const untitled = await world.room('poll', '', [CHOICE])

	const desk = await world.page('laptop', 'light', { moderator: true, label: 'laptop-light-roomlist' })
	await home(desk)

	// ── R4: the state in words ──
	expectEqual(await stateOf(desk, 'E2E roomlist live'), 'Running', 'question on the projector + phone = Running')
	expectEqual(await stateOf(desk, 'E2E roomlist stale'), '', 'a cursor without phones is not Running')
	expectEqual(await stateOf(desk, 'E2E roomlist practice'), 'Practice run', 'practice run')
	expectEqual(await rowOf(desk, 'E2E roomlist practice').locator('.myroom-state .pulse-chip-dot').count(), 0, 'a quiet practice run has no dot')
	expectEqual(await stateOf(desk, 'E2E roomlist trial running'), 'Practice run · running', 'practice run with a question on the projector + phone')
	expectEqual(await rowOf(desk, 'E2E roomlist trial running').locator('.myroom-state .pulse-chip-dot').count(), 1, 'a running practice run pulses like Running')
	expectEqual(await stateOf(desk, 'E2E roomlist trial open'), 'Practice run · open', 'self-paced practice run with its window open')
	expectEqual(await rowOf(desk, 'E2E roomlist trial open').locator('.myroom-state .pulse-chip-dot').count(), 1, 'an open self-paced practice run pulses')
	expectEqual(await stateOf(desk, 'E2E roomlist trial closed'), 'Practice run', 'a closed self-paced practice run is a plain practice run')
	expectEqual(await rowOf(desk, 'E2E roomlist trial closed').locator('.myroom-state .pulse-chip-dot').count(), 0, 'a closed practice run has no dot')
	expectEqual(await stateOf(desk, 'E2E roomlist paced'), 'Open · 1 of 2 finished', 'open self-paced quiz')
	expectEqual(await stateOf(desk, 'E2E roomlist empty'), '', 'an unused room has no state chip')

	// ── R1: last round and the results symbol ──
	const liveRow = rowOf(desk, 'E2E roomlist live')
	expect((await liveRow.locator('.rr-round').innerText()).includes('1 participant'), 'last round with its participant', await liveRow.locator('.rr-round').innerText())
	expect((await liveRow.locator('.rr-used').innerText()).includes('Today'), 'last used today', await liveRow.locator('.rr-used').innerText())
	const emptyRow = rowOf(desk, 'E2E roomlist empty')
	expect((await emptyRow.locator('.rr-round').innerText()).includes('no round yet'), 'no round yet')
	expectEqual(await emptyRow.locator('.rr-results').count(), 0, 'no results symbol without results')
	expectEqual(await liveRow.locator('.rr-results').count(), 1, 'a results symbol with results')

	// ── ⋯: exactly share, copy, export, delete ──
	await emptyRow.getByRole('button', { name: 'Actions for E2E roomlist empty' }).click()
	const items = (await desk.getByRole('menuitem').allInnerTexts()).map((s) => s.trim())
	expectEqual(items, ['Share with colleagues', 'Copy', 'Export deck', 'Delete room'], 'the row menu')
	await desk.keyboard.press('Escape')

	// ── No code anywhere in the list, nor in the delete confirmation ──
	const codes = [live, stale, practice, practiceLive, trialOpen, trialClosed, paced, empty, untitled].map((r) => r.code)
	const html = await desk.locator('.myrooms').evaluate((el) => el.outerHTML + ' ' + el.innerText)
	for (const c of codes) expect(!html.includes(c) && !html.includes(spaced(c)), 'no room code in the list (text or attribute)', c)
	await emptyRow.getByRole('button', { name: 'Actions for E2E roomlist empty' }).click()
	await desk.getByRole('menuitem', { name: 'Delete room' }).click()
	const confirm = desk.getByRole('dialog')
	await confirm.waitFor()
	const said = await confirm.innerText()
	expect(said.includes('E2E roomlist empty') && !said.includes(empty.code) && !said.includes(spaced(empty.code)), 'the delete confirmation names the title, not the code', said)
	await desk.keyboard.press('Escape')
	await confirm.waitFor({ state: 'detached' })

	// ── Copy of an untitled room: "Untitled (copy)" ──
	const untitledRow = desk.locator('.pulse-room-row').filter({ has: desk.locator('.myroom-title.is-untitled') }).first()
	await untitledRow.getByRole('button', { name: 'Actions for Untitled' }).click()
	await desk.getByRole('menuitem', { name: 'Copy', exact: true }).click()
	await until(() => rowOf(desk, 'Untitled (copy)').isVisible(), 'the copy in the list')
	for (const r of await api('GET', '')) if (r.title === 'Untitled (copy)') world.track(r.code)

	// ── The results symbol opens the summary ──
	await liveRow.locator('.rr-results').click()
	await desk.locator('.summary-view').waitFor()

	// ── R2: head, search, type filter, order ──
	await home(desk)
	const mine = await api('GET', '')
	expectEqual((await desk.locator('.rl-title').innerText()).trim(), 'My rooms', 'the head says My rooms')
	expectEqual(Number((await desk.locator('.rl-count').innerText()).trim()), mine.length, 'the head counts every room of mine')
	const search = desk.getByRole('searchbox', { name: 'Search rooms' })
	await search.fill('ROOMLIST PA')
	expectEqual(await titles(desk), ['E2E roomlist paced'], 'search: a part of the title in any case')
	await search.fill('')
	const types = desk.getByRole('radiogroup', { name: 'Type' })
	await types.getByRole('radio', { name: 'Quiz' }).click()
	expectEqual(await types.getByRole('radio', { name: 'Quiz' }).getAttribute('aria-checked'), 'true', 'the filter is a radio group')
	const quizTitles = mine.filter((r) => r.mode === 'quiz').length
	expectEqual(await desk.locator('.myrooms-list:not(.sharedrooms-list) .pulse-room-row').count(), quizTitles, 'filter Quiz: only the quiz rooms')
	expectEqual(await desk.locator('.myrooms-list:not(.sharedrooms-list) .myroom-type.is-accent').count(), 0, 'filter Quiz: no poll row')
	await types.getByRole('radio', { name: 'All' }).click()
	await desk.getByLabel('Sort').selectOption('name')
	const byName = (await titles(desk)).filter((x) => x !== 'Untitled')
	expectEqual(byName, [...byName].sort((a, b) => a.localeCompare(b, 'en-US', { sensitivity: 'base', numeric: true })), 'order by name')
	await desk.getByLabel('Sort').selectOption('used')
	await types.getByRole('radio', { name: 'Polls' }).click()
	await search.fill('zzz nothing')
	const nohit = desk.locator('.rl-nohit')
	expectEqual((await nohit.locator('.rl-nohit-txt').innerText()).trim(), 'No room matches „zzz nothing“ in this filter.', 'no hit: the sentence names the search and the filter')
	await nohit.getByRole('button', { name: 'Reset search' }).click()
	expectEqual(await search.inputValue(), '', 'reset clears the search')
	expectEqual(await types.getByRole('radio', { name: 'All' }).getAttribute('aria-checked'), 'true', 'reset sets the filter back to All')
	expectEqual(await desk.locator('.myrooms-list:not(.sharedrooms-list) .pulse-room-row').count(), mine.length, 'reset shows every room again')
	expect(await desk.evaluate(() => document.activeElement && document.activeElement.type === 'search'), 'reset puts the focus into the search')

	// ── R3: "New room" as a dialog ──
	const newBtn = desk.locator('.rl-new')
	await newBtn.click()
	const dlg = desk.getByRole('dialog', { name: 'New room' })
	await dlg.waitFor()
	expectEqual(await primaries(desk), 1, 'dialog open: one filled button')
	expectEqual(await newBtn.evaluate((el) => el.classList.contains('is-secondary')), true, 'dialog open: New room turns secondary')
	await dlg.getByRole('button', { name: 'Create room' }).click()
	const field = dlg.getByLabel('Title')
	expectEqual(await field.getAttribute('aria-invalid'), 'true', 'empty title: the field is invalid')
	const errId = await field.getAttribute('aria-describedby')
	expectEqual((await desk.locator('#' + errId).innerText()).trim(), 'Give the room a title – that is how you find it again later.', 'the error sits at the field')
	expect(await field.evaluate((el) => el === document.activeElement), 'the focus goes into the title')
	expectEqual((await api('GET', '')).length, mine.length, 'an empty title makes no room')
	await field.fill('E2E roomlist new')
	expectEqual(await field.getAttribute('aria-invalid'), 'false', 'typing takes the error away')
	await desk.keyboard.press('Escape')
	await dlg.waitFor({ state: 'detached' })
	expect(await newBtn.evaluate((el) => el === document.activeElement), 'Escape: the focus back on New room')
	await newBtn.click()
	await dlg.getByRole('button', { name: 'Import from file …' }).click()
	await dlg.waitFor({ state: 'detached' })
	const imp = desk.locator('.dfi')
	await imp.waitFor()
	await desk.keyboard.press('Escape')
	await imp.waitFor({ state: 'detached' })
	await newBtn.click()
	await field.fill('  E2E roomlist new  ')
	await dlg.getByRole('radio', { name: /^Quiz/ }).click()
	await dlg.getByRole('button', { name: 'Create room' }).click()
	await desk.waitForURL(/\/room\/[A-Za-z0-9]{6}/)
	const made = desk.url().match(/\/room\/([A-Za-z0-9]{6})/)[1]
	world.track(made)
	const madeRoom = await api('GET', '/' + made)
	expectEqual([madeRoom.title, madeRoom.mode], ['E2E roomlist new', 'quiz'], 'the new room has its title and type')
	await desk.locator('.deck-first-pick').waitFor()

	// ── F8, E20, F27: the landing only without rooms of my own; the list can fail to load ──
	const landing = await world.page('laptop', 'light', { moderator: true, label: 'laptop-light-landing' })
	await withRooms(landing, '[]', async () => {
		await landing.goto(APP + '/')
		await landing.locator('.start-landing').waitFor()
		const acts = (await landing.locator('.landing-acts > *').allInnerTexts()).map((x) => x.trim())
		expectEqual(acts, ['Create your first room', 'Import a deck', 'Join a room'], 'the landing: three separate buttons')
		expectEqual(await primaries(landing), 1, 'the landing: one filled button')
		expectEqual(await landing.locator('.landing-new.is-primary').count(), 1, 'the landing: Create your first room is the filled one')
		expectEqual(await landing.locator('.rl-tools, .rl-head').count(), 0, 'the landing: no head or tools of a list')
		await landing.locator('.landing-new').click()
		await landing.getByRole('dialog', { name: 'New room' }).waitFor()
		await landing.keyboard.press('Escape')
	})
	await withRooms(landing, 500, async () => {
		await landing.goto(APP + '/')
		const alert = landing.locator('.rl-loaderr[role="alert"]')
		await alert.waitFor()
		expect((await alert.innerText()).includes('Your rooms could not be loaded'), 'load error: the notice')
		expectEqual(await landing.locator('.start-landing').count(), 0, 'load error: no landing')
		await landing.locator('.rl-new').click()
		await landing.getByRole('dialog', { name: 'New room' }).waitFor()
		await landing.keyboard.press('Escape')
	})
	await landing.getByRole('button', { name: 'Load again' }).click()
	await landing.locator('.myrooms .pulse-room-row').first().waitFor()
	expectEqual(await landing.locator('.rl-loaderr').count(), 0, 'Load again: the list is back')
	expect(await landing.locator('.rl-head').getByRole('button', { name: 'More actions' }).count() === 1, 'the head has ⋯')
	await landing.locator('.rl-head').getByRole('button', { name: 'More actions' }).click()
	const headItems = (await landing.getByRole('menuitem').allInnerTexts()).map((x) => x.trim())
	expectEqual(headItems, ['Import a deck', 'Join a room'], 'Join a room sits in ⋯ of the head')
	await landing.keyboard.press('Escape')

	// ── §5a: a room that no longer exists ──
	const goneRoom = await world.room('poll', 'E2E roomlist gone', [CHOICE])
	await api('DELETE', '/' + goneRoom.code)
	await landing.goto(APP + '/room/' + goneRoom.code)
	await expectGone(landing, goneRoom.code, 'deep link')
	await landing.getByRole('button', { name: 'To my rooms' }).click()
	await landing.locator('.myrooms .pulse-room-row').first().waitFor()
	const goneRow = await world.room('poll', 'E2E roomlist gone row', [CHOICE])
	await home(landing)
	await api('DELETE', '/' + goneRow.code)
	await rowOf(landing, 'E2E roomlist gone row').locator('.rr-open').click()
	await expectGone(landing, goneRow.code, 'a row whose room was deleted')

	// ── Layout (STRESS S22) ──
	await world.room('poll', LONG_TITLE, [CHOICE])
	await world.room('quiz', DANUBE, [QUIZ])
	await world.room('poll', RTL, [CHOICE])
	for (const [device, scheme] of [['laptop', 'dark'], [{ viewport: { width: 1440, height: 900 } }, 'light'], ['tablet', 'dark'], ['phone', 'dark'], ['phone', 'light']]) {
		const p = await world.page(device, scheme, { moderator: true })
		await home(p)
		const m = await measure(p, `room list (${p.e2eLabel})`)
		if (m.width >= 1200) expectEqual(m.cols, 'grid', `${p.e2eLabel}: the list in columns`)
		if (m.width < 760) expectEqual(m.cols, 'none', `${p.e2eLabel}: the list as stacked rows`)
		// S22.2: a long search word without a hit, the dialog with the longest title and its error
		await p.getByRole('searchbox', { name: 'Search rooms' }).fill('Kein' + DANUBE) // no room has this title
		await p.locator('.rl-nohit').waitFor()
		await measure(p, `no hit (${p.e2eLabel})`)
		await p.locator('.rl-nohit').getByRole('button', { name: 'Reset search' }).click()
		await p.locator('.rl-new').click()
		const d = p.getByRole('dialog', { name: 'New room' })
		await d.getByRole('button', { name: 'Create room' }).click()
		await d.locator('.nrd-err').waitFor()
		await measure(p, `new room dialog with its error (${p.e2eLabel})`, '.nrd')
		await d.getByLabel('Title').fill(LONG_TITLE)
		await measure(p, `new room dialog, longest title (${p.e2eLabel})`, '.nrd')
		await p.keyboard.press('Escape')
		await withRooms(p, '[]', async () => {
			await p.goto(APP + '/')
			await p.locator('.start-landing').waitFor()
			await measure(p, `landing (${p.e2eLabel})`)
		})
		await withRooms(p, 500, async () => {
			await p.goto(APP + '/')
			await p.locator('.rl-loaderr').waitFor()
			await measure(p, `load error (${p.e2eLabel})`)
		})
		await p.goto(APP + '/room/' + goneRoom.code)
		await p.locator('.room-gone').waitFor()
		await measure(p, `room gone (${p.e2eLabel})`)
	}
}

/** Titles of my rooms as the list shows them, in its order. */
async function titles(page) {
	return (await page.locator('.myrooms-list:not(.sharedrooms-list) .myroom-title').allInnerTexts()).map((x) => x.trim())
}

/**
 * GET /rooms answered by the test: a JSON body (string) or an HTTP status; every other request goes through.
 * The route is gone again after fn.
 */
async function withRooms(page, answer, fn) {
	const hit = (url) => /\/api\/1\.0\/rooms$/.test(new URL(url).pathname)
	const handler = (route) => {
		if (route.request().method() !== 'GET') return route.continue()
		if (typeof answer === 'number') return route.fulfill({ status: answer, contentType: 'application/json', body: '{"message":"down"}' })
		return route.fulfill({ status: 200, contentType: 'application/json', body: answer })
	}
	await page.route(hit, handler)
	try {
		await fn()
	} finally {
		await page.unroute(hit, handler)
	}
}

/** "This room no longer exists": one button, never the code (text, attributes, address). */
async function expectGone(page, code, what) {
	const gone = page.locator('.room-gone')
	await gone.waitFor()
	expectEqual((await gone.locator('h1').innerText()).trim(), 'This room no longer exists', `${what}: the page`)
	const buttons = await page.locator('.pulse-mod button:visible, .pulse-mod a.pulse-btn:visible').count()
	expectEqual(buttons, 1, `${what}: one button only`)
	expectEqual(await primaries(page), 1, `${what}: To my rooms is the filled button`)
	const html = await page.locator('.pulse-mod').evaluate((el) => el.outerHTML)
	expect(!html.includes(code) && !html.includes(spaced(code)), `${what}: no code on the page`)
	expect(!page.url().includes(code), `${what}: no code in the address`, page.url())
}

/**
 * HANDOFF §7 on the start page as it stands: nothing sideways or overlapping, one filled button, everything
 * tappable 44 px below 760 px.
 */
async function measure(page, what, root = '.pulse-mod') {
	await expectLayout(page, root, what)
	const m = await page.evaluate(() => {
		const sel = '.myrooms .rr-acts .pulse-btn, .myrooms .myroom-settitle, .rl-head .pulse-btn, .rl-tools input, .rl-tools select, .rl-tools [role="radio"], .rl-nohit .pulse-btn, .rl-loaderr .pulse-btn, .landing-acts .pulse-btn, .room-gone .pulse-btn, .nrd .pulse-btn, .nrd input, .nrd [role="radio"]'
		const hit = [...document.querySelectorAll(sel)].filter((el) => el.offsetParent !== null)
		const cols = document.querySelector('.rr-cols')
		return {
			width: window.innerWidth,
			sideways: document.documentElement.scrollWidth - document.documentElement.clientWidth,
			small: hit.map((el) => [el.className, el.getBoundingClientRect()]).filter(([, r]) => r.height < 44 || (r.width < 44)).map(([c, r]) => c + ' ' + Math.round(r.width) + '×' + Math.round(r.height)),
			cols: cols ? getComputedStyle(cols).display : '',
		}
	})
	expect(m.sideways <= 0, `${what}: nothing sideways`, m)
	if (m.width < 760) expectEqual(m.small, [], `${what}: everything tappable 44 px`)
	expectEqual(await primaries(page), 1, `${what}: one filled button`)
	return m
}
