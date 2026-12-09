// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// share: sharing a deck with colleagues. Two fresh accounts (added and removed over the provisioning API, so the
// test account must be an admin: the stack of run.sh). alice shares a quiz through the dialog of her room card
// with the first ("Also edit") and the second ("Use and copy"); the dialog fits a laptop (light) and a tablet
// (dark) with 44 px controls. The editor finds the deck under "Shared with me", sees no code and no join panel,
// changes a question (the server has the change in alice's room), adds questions from a deck file through
// "From file" of the type grid (preview, one unticked; they land at the end of alice's deck), then "Run as my own room": a copy in the
// editor's account, where an API phone answers and the editor sees the vote; alice's list does not hold the copy
// and her results stay empty. The second colleague can open the deck but neither add nor edit questions, and
// gets 403 on an editing route and on the file import, and no "From file". Nothing scrolls sideways.

import { randomBytes } from 'node:crypto'
import { APP, ApiPhone, URL_BASE, USER, PASS, api, expect, expectLayout, until } from '../lib/harness.mjs'
import { expectEqual } from '../lib/flows.mjs'

export async function ocs(method, path, body) {
	const r = await fetch(URL_BASE + '/ocs/v2.php' + path, {
		method,
		headers: {
			Authorization: 'Basic ' + Buffer.from(USER + ':' + PASS).toString('base64'),
			'OCS-APIRequest': 'true',
			'Content-Type': 'application/json',
			Accept: 'application/json',
		},
		body: body === undefined ? undefined : JSON.stringify(body),
	})
	if (r.status >= 300) throw new Error(`OCS ${method} ${path} -> ${r.status} ${(await r.text()).slice(0, 200)}`)
}

/** The app's API as another account; answers { status, data } and never throws. */
export async function apiAs(user, pass, method, path, body) {
	const r = await fetch(APP + path, {
		method,
		headers: {
			Authorization: 'Basic ' + Buffer.from(user + ':' + pass).toString('base64'),
			'OCS-APIRequest': 'true',
			'Content-Type': 'application/json',
			Accept: 'application/json',
		},
		body: body === undefined ? undefined : JSON.stringify(body),
	})
	const text = await r.text()
	let data = text
	try { data = JSON.parse(text) } catch {}
	return { status: r.status, data, text }
}

export async function loginAs(world, device, scheme, user, pass) {
	const page = await world.page(device, scheme, { label: device + '-' + scheme + '-' + user })
	await page.goto(URL_BASE + '/index.php/login')
	await page.locator('#user').fill(user)
	await page.locator('#password').fill(pass)
	await page.locator('#password').press('Enter')
	await page.waitForURL((u) => !u.pathname.includes('/login'), { timeout: 30000 })
	await page.goto(APP + '/')
	return page
}

async function noSideScroll(page, what) {
	const wide = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
	expect(wide <= 1, `${what}: nothing scrolls sideways`, wide)
}

/** Open the share dialog of a room card on alice's start screen. */
async function openDialog(page, title) {
	const card = page.locator('.myroom').filter({ hasText: title })
	await card.getByRole('button', { name: /^Actions for / }).click()
	await page.getByRole('menuitem', { name: 'Share with colleagues' }).click()
	const dialog = page.getByRole('dialog', { name: 'Share with colleagues' })
	await dialog.waitFor()
	return dialog
}

async function addShare(dialog, page, uid, name) {
	await dialog.getByRole('combobox', { name: 'Add a person or group' }).fill(uid)
	const hit = dialog.getByRole('option', { name })
	await hit.waitFor({ timeout: 15000 })
	await hit.click()
	await dialog.locator('.shd-row').filter({ hasText: name }).waitFor()
}

async function expectTargets(dialog, what) {
	const sizes = await dialog.locator('button, select, input').evaluateAll((els) => els.map((el) => {
		const r = el.getBoundingClientRect()
		return { what: el.getAttribute('aria-label') || el.textContent.trim(), h: Math.round(r.height), w: Math.round(r.width) }
	}))
	expect(sizes.every((s) => s.h >= 44 && s.w >= 44), `${what}: the dialog's controls are at least 44 px`, sizes)
}

export async function share(world) {
	const tag = randomBytes(3).toString('hex')
	const ed = { uid: 'e2eed' + tag, name: 'Edda Editor ' + tag, pass: 'Pw-' + randomBytes(12).toString('hex') }
	const us = { uid: 'e2eus' + tag, name: 'Ulf User ' + tag, pass: 'Pw-' + randomBytes(12).toString('hex') }
	const created = []
	try {
		for (const u of [ed, us]) {
			await ocs('POST', '/cloud/users', { userid: u.uid, password: u.pass, displayName: u.name })
			created.push(u.uid)
		}
		const title = 'E2E shared quiz ' + tag
		const { code, polls } = await world.room('quiz', title, [
			{ type: 'choice', question: 'Capital of France?', options: ['Berlin', 'Paris', 'Rome'], correctIndex: 1, timeLimit: 60 },
			{ type: 'text', question: 'Largest planet?', answers: ['Jupiter'], timeLimit: 60 },
		])

		// ── alice shares through the dialog (laptop, light) ──
		const desk = await world.page('laptop', 'light', { moderator: true, label: 'desk' })
		await desk.goto(APP + '/')
		let dialog = await openDialog(desk, title)
		await addShare(dialog, desk, ed.uid, ed.name)
		await dialog.locator('.shd-row').filter({ hasText: ed.name }).locator('select').selectOption('edit')
		await until(async () => (await api('GET', '/' + code + '/shares')).some((s) => s.with === ed.uid && s.permission === 'edit'), 'the editor has the right "Also edit"')
		await addShare(dialog, desk, us.uid, us.name)
		await expectTargets(dialog, 'laptop')
		await expectLayout(desk, '.shd', 'share dialog (laptop, light)')
		await dialog.getByRole('button', { name: 'Done' }).click()
		await desk.locator('.myroom').filter({ hasText: title }).locator('.myroom-shared').waitFor()
		const shares = await api('GET', '/' + code + '/shares')
		expectEqual(shares.map((s) => s.with + ':' + s.permission).sort(), [ed.uid + ':edit', us.uid + ':use'].sort(), 'the two shares on the server')

		// the dialog on a tablet in dark mode
		const tab = await world.page('tablet', 'dark', { moderator: true, label: 'desk-tablet' })
		await tab.goto(APP + '/')
		dialog = await openDialog(tab, title)
		await dialog.locator('.shd-row').nth(1).waitFor()
		await expectTargets(dialog, 'tablet')
		await expectLayout(tab, '.shd', 'share dialog (tablet, dark)')
		await noSideScroll(tab, 'tablet with the dialog')
		await tab.keyboard.press('Escape')

		// ── the editor ──
		const edPage = await loginAs(world, 'laptop', 'light', ed.uid, ed.pass)
		const card = edPage.locator('.sharedrooms-list .myroom').filter({ hasText: title })
		await card.waitFor()
		await expectLayout(edPage, '.pulse-mod', 'start screen with "Shared with me" (laptop, light)')
		expect(await card.getByText('Also edit').isVisible(), 'the editor\'s card names the right')
		await card.locator('.myroom-hit').click()
		await edPage.locator('.shared-note').waitFor()
		// The right column of a colleague's deck: only "Get questions" — no last round, no access,
		// and the code nowhere: not as text, not in an attribute, not spaced (a search over the DOM).
		const side = edPage.locator('.present-aside')
		await side.waitFor()
		expect(await side.getByRole('heading', { name: 'Get questions' }).isVisible(), 'a colleague\'s deck to edit offers "Get questions"')
		expect(await side.getByRole('heading', { name: 'Last round' }).count() === 0 && await side.getByRole('heading', { name: 'Access' }).count() === 0, 'no "Last round" and no "Access" in a colleague\'s deck')
		expect(await side.getByRole('button', { name: 'From file' }).isVisible(), '"From file" in the column')
		const edDom = (await edPage.evaluate(() => document.documentElement.outerHTML)).toUpperCase()
		expect(!edDom.includes(code.toUpperCase()) && !edDom.includes((code.slice(0, 3) + ' ' + code.slice(3)).toUpperCase()), 'the room code is nowhere in the editor\'s DOM, raw or spaced')
		expect(await edPage.locator('.pulse-settings-line').count() === 0 && await edPage.getByRole('button', { name: 'Change', exact: true }).count() === 0, 'no room settings in a colleague\'s deck')
		expect(!(await edPage.content()).includes(code), 'the room code appears nowhere on the editor\'s page')
		expect(!edPage.url().includes(code), 'nor in its address')
		await edPage.locator('.deck-q').filter({ hasText: 'Capital of France?' }).click()
		expectEqual(await edPage.locator('.deck-item.is-open .composer').count(), 1, 'the colleague\'s composer opens in the row')
		const openDom = (await edPage.evaluate(() => document.documentElement.outerHTML)).toUpperCase()
		expect(!openDom.includes(code.toUpperCase()) && !openDom.includes((code.slice(0, 3) + ' ' + code.slice(3)).toUpperCase()), 'the room code is nowhere in the DOM with the composer open')
		await edPage.locator('.composer .pinput--q').fill('Capital of France, edited?')
		await edPage.getByRole('button', { name: 'Save', exact: true }).click()
		await until(async () => (await api('GET', '/' + code)).polls.some((p) => p.question === 'Capital of France, edited?'), 'the edit is in alice\'s room')
		await noSideScroll(edPage, 'editor\'s deck')
		await expectLayout(edPage, '.pulse-mod', 'a colleague\'s deck to edit (laptop, light)')

		// the editor adds questions from a deck file (device), with the preview's choice
		const deckFile = { name: 'colleague.json', mimeType: 'application/json', buffer: Buffer.from(JSON.stringify({ format: 'pulse-deck', version: 1, title: 'From a colleague', mode: 'quiz', questions: [
			{ type: 'choice', question: 'Imported one?', options: ['Yes', 'No'], correctIndex: 0, timeLimit: 30 },
			{ type: 'choice', question: 'Left out?', options: ['Yes', 'No'], correctIndex: 1, timeLimit: 30 },
			{ type: 'text', question: 'Imported two?', answers: ['two'], timeLimit: 30 },
		] })) }
		await edPage.getByRole('button', { name: 'Add question at the end' }).click()
		await edPage.locator('.pulse-type-pick').getByRole('button', { name: 'From file', exact: true }).click()
		const fileDialog = edPage.getByRole('dialog')
		await fileDialog.waitFor()
		await fileDialog.locator('input[type="file"]').setInputFiles(deckFile)
		await until(async () => await fileDialog.locator('.dfi-q').count() === 3, 'the preview lists the three questions', 30000)
		await fileDialog.locator('.dfi-q').filter({ hasText: 'Left out?' }).locator('.dfi-check').uncheck()
		await noSideScroll(edPage, 'editor\'s import dialog')
		await fileDialog.getByRole('button', { name: 'Add 2 questions' }).click()
		await fileDialog.waitFor({ state: 'detached' })
		await until(async () => await edPage.locator('.deck-item').count() === 4, 'the editor\'s list shows the two new questions')
		expectEqual(await edPage.locator('.deck-item .deck-q').evaluateAll((els) => els.map((el) => el.textContent.trim()).slice(2)), ['Imported one?', 'Imported two?'], 'the editor\'s list ends with the imported questions')
		expectEqual((await api('GET', '/' + code)).polls.map((p) => p.question), ['Capital of France, edited?', 'Largest planet?', 'Imported one?', 'Imported two?'], 'the imported questions are at the end of alice\'s deck')
		expect(!(await edPage.content()).includes(code), 'the room code appears nowhere after the import either')

		await edPage.getByRole('button', { name: 'Run as my own room' }).click()
		await edPage.waitForURL((u) => /\/room\/[A-Za-z0-9]{6}$/.test(u.pathname))
		const copyCode = edPage.url().match(/\/room\/([A-Za-z0-9]{6})$/)[1]
		expect(copyCode.toUpperCase() !== code.toUpperCase(), 'the copy has a code of its own')
		const copy = await apiAs(ed.uid, ed.pass, 'GET', '/api/1.0/rooms/' + copyCode)
		expectEqual(copy.status, 200, 'the copy belongs to the editor')
		expectEqual(copy.data.polls.map((p) => p.question), ['Capital of France, edited?', 'Largest planet?', 'Imported one?', 'Imported two?'], 'the copy\'s questions')
		const first = copy.data.polls[0]
		expectEqual((await apiAs(ed.uid, ed.pass, 'POST', '/api/1.0/rooms/' + copyCode + '/current', { pollId: first.id })).status, 200, 'the editor starts the first question')
		const phone = new ApiPhone(copyCode)
		await phone.join('Ada')
		await phone.req('POST', '/vote', { pollId: first.id, value: first.options[1].id })
		await until(async () => (await apiAs(ed.uid, ed.pass, 'GET', '/api/1.0/rooms/' + copyCode + '/polls/' + first.id + '/results')).data.total === 1, 'the editor sees the vote of their round')

		// alice sees neither the copy nor its vote
		const mine = await api('GET', '')
		expect(!mine.some((r) => r.code.toUpperCase() === copyCode.toUpperCase()), 'the copy is not in alice\'s list')
		expectEqual((await api('GET', '/' + code + '/polls/' + polls[0].id + '/results')).total, 0, 'alice\'s room has no votes')
		// and the editor cannot read alice's results with her code
		expectEqual((await apiAs(ed.uid, ed.pass, 'GET', '/api/1.0/rooms/' + code + '/polls/' + polls[0].id + '/results')).status, 404, 'alice\'s results are a 404 for the editor')

		// ── the colleague with "Use and copy" ──
		const usPage = await loginAs(world, 'phone', 'dark', us.uid, us.pass)
		const usCard = usPage.locator('.sharedrooms-list .myroom').filter({ hasText: title })
		await usCard.waitFor()
		await usCard.locator('.myroom-hit').click()
		await usPage.locator('.shared-note').waitFor()
		expect(await usPage.getByRole('button', { name: 'Add question at the end' }).count() === 0, 'no "Add question" with "Use and copy"')
		expect(await usPage.getByRole('button', { name: 'More actions for this question' }).count() === 0, 'no question menu with "Use and copy"')
		expect(await usPage.locator('.deck-q').first().isDisabled(), 'a question does not open the composer')
		expect(await usPage.getByRole('button', { name: 'Run as my own room' }).isVisible(), '"Run as my own room" is offered')
		expect(await usPage.getByRole('button', { name: 'From file' }).count() === 0, 'no "From file" with "Use and copy"')
		expect(await usPage.locator('.present-aside').count() === 0, 'no right column with "Use and copy"')
		const usDom = (await usPage.evaluate(() => document.documentElement.outerHTML)).toUpperCase()
		expect(!usDom.includes(code.toUpperCase()) && !usDom.includes((code.slice(0, 3) + ' ' + code.slice(3)).toUpperCase()), 'the room code is nowhere in the DOM with "Use and copy"')
		await noSideScroll(usPage, 'phone deck of "Use and copy"')
		await expectLayout(usPage, '.pulse-mod', 'a colleague\'s deck to use (phone, dark)')
		const shared = await apiAs(us.uid, us.pass, 'GET', '/api/1.0/shared')
		const id = shared.data.find((r) => r.title === title).id
		expectEqual((await apiAs(us.uid, us.pass, 'POST', '/api/1.0/shared/' + id + '/polls', { type: 'choice', question: 'Sneaked?', options: ['A', 'B'], correctIndex: 0 })).status, 403, '"Use and copy" may not add a question')
		const sneak = new FormData()
		sneak.append('file', new Blob([deckFile.buffer], { type: 'application/json' }), 'colleague.json')
		const sneakImport = await fetch(APP + '/api/1.0/shared/' + id + '/import', { method: 'POST', headers: { Authorization: 'Basic ' + Buffer.from(us.uid + ':' + us.pass).toString('base64'), 'OCS-APIRequest': 'true' }, body: sneak })
		expectEqual(sneakImport.status, 403, '"Use and copy" may not import a file into the deck')
		expectEqual((await api('GET', '/' + code)).polls.length, 4, 'alice\'s deck is unchanged by the refused import')
		expect(!(await apiAs(us.uid, us.pass, 'GET', '/api/1.0/shared/' + id)).text.includes(code), 'the shared deck\'s JSON carries no code')
	} finally {
		// a deleted account takes its rooms (the copy) and the shares to it along
		for (const uid of created) await ocs('DELETE', '/cloud/users/' + uid).catch(() => {})
	}
}
