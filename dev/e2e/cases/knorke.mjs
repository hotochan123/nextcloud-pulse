// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// knorke: "To Knorke board" against the real Knorke of the stack (dev/e2e/run.sh mounts a Knorke checkout). A
// live quiz with a free-text question, four API players ("Idee", "idee", "Anderes" and one answer the desk
// hides); after the reveal the desk (laptop, light) sends the answers to a new board with the suggested title:
// one frame headed by the question, two notes ("Idee\n×2", "Anderes") as its children, nothing of the hidden
// answer, no names. A second send to that board, now as an existing one, puts a second frame right of the first;
// the button says "Sent at …". Then a word cloud on the results overview on a phone (dark): the dialog fits the
// 390 px screen with the longest room title and question and a board of 200 characters in the list, the words go
// to the same board as a third frame, hidden ones left out. Stress cases S11 (STRESS.md).

import { APP, ApiPhone, api, expect, expectLayout, knorkeApi, until } from '../lib/harness.mjs'
import { expectEqual, primary } from '../lib/flows.mjs'
import { KNORKE_STRESS } from '../stress/catalog.mjs'

const TEXT_Q = { type: 'text', question: 'Ideas for the team day?', answers: ['Idee'], timeLimit: 120 }
// S11.1: the longest question; the room carries the longest title (see below)
const WORDS_Q = { type: 'words', question: KNORKE_STRESS.question, maxWords: 3 }
const cut = (s, n) => Array.from(s).slice(0, n).join('')
const BUTTON = { name: /^(To Knorke board|Sent at .* to board .*)$/ }

async function vote(code, pollId, value, name) {
	const ph = new ApiPhone(code)
	if (name) await ph.join(name)
	await ph.req('GET', '/state')
	await ph.req('POST', '/vote', { pollId, value })
}

/** The board's frames with their notes' texts, frames in the order of x. */
async function frames(boardId) {
	const snap = await knorkeApi('GET', '/api/v1/boards/' + boardId + '/snapshot')
	const items = snap.items || []
	return items.filter((it) => it.t === 'frame').sort((a, b) => a.x - b.x).map((f) => ({
		frame: f,
		notes: items.filter((it) => it.t === 'sticky' && it.parent === f.id).map((it) => it.data.text).sort(),
	}))
}

async function sendDialog(page, { existing = false, notes }) {
	const dialog = page.getByRole('dialog', { name: 'To Knorke board' })
	await dialog.waitFor()
	if (existing) {
		const radio = dialog.getByRole('radio', { name: 'Existing board' })
		await until(() => radio.isEnabled(), 'the board list has loaded')
		await radio.check()
	}
	await dialog.getByRole('button', { name: notes === 1 ? 'Send 1 note' : `Send ${notes} notes` }).click()
	await until(async () => !(await dialog.isVisible().catch(() => false)), 'the dialog closes after sending', 30000)
}

export async function knorke(world) {
	try {
		await knorkeApi('GET', '/api/v1/boards')
	} catch (e) {
		throw new Error('Knorke is not in the stack (dev/e2e/run.sh, PULSE_E2E_KNORKE): ' + e.message)
	}
	// ── Free text on the desk ──────────────────────────────────────────────
	const { code, polls } = await world.room('quiz', 'E2E knorke', [TEXT_Q])
	const id = polls[0].id
	await api('POST', `/${code}/current`, { pollId: id })
	// S11.3: markup and a 100-character word arrive as literal text
	const answers = ['Idee', 'idee', 'Anderes', 'Weg damit', ...KNORKE_STRESS.answers]
	for (const [i, v] of answers.entries()) await vote(code, id, v, 'Player' + (i + 1))
	await api('POST', `/${code}/polls/${id}/moderate`, { answer: 'Weg damit', action: 'hide' })

	const desk = await world.page('laptop', 'light', { moderator: true, label: 'desk' })
	await desk.goto(APP + '/room/' + code)
	const panel = desk.locator('.mod-work')
	await panel.waitFor()
	expectEqual(await panel.getByRole('button', BUTTON).count(), 0, 'no button before the reveal')
	await primary(desk, 'Reveal')
	const button = panel.getByRole('button', BUTTON)
	await until(() => button.isVisible(), 'the button appears after the reveal')
	await button.click()

	const dialog = desk.getByRole('dialog', { name: 'To Knorke board' })
	await dialog.waitFor()
	const title = dialog.getByRole('textbox', { name: 'Title of the new board' })
	expectEqual(await title.inputValue(), 'E2E knorke – Ideas for the team day?', 'suggested board title')
	await expectLayout(desk, '.knx-dlg', 'dialog on a laptop')
	await sendDialog(desk, { notes: 4 })

	const done = panel.getByRole('status').filter({ hasText: 'notes on board' })
	await until(() => done.isVisible(), 'the message "4 notes on board …"')
	expect(/4 notes on board E2E knorke – Ideas for the team day\?/.test(await done.innerText()), 'the message names count and board', await done.innerText())
	const href = await done.getByRole('link', { name: 'Open board' }).getAttribute('href')
	expectEqual(await done.getByRole('link', { name: 'Open board' }).getAttribute('target'), '_blank', 'the board opens in a new tab')
	const m = /\/apps\/knorke\/b\/(\d+)$/.exec(href || '')
	expect(m, 'the link points to the board', href)
	const boardId = Number(m[1])

	let got = await frames(boardId)
	expectEqual(got.length, 1, 'one frame on the new board')
	expectEqual(got[0].frame.data.title, TEXT_Q.question, 'the frame is headed by the question')
	expectEqual(JSON.stringify(got[0].notes), JSON.stringify([...KNORKE_STRESS.answers, 'Anderes', 'Idee\n×2'].sort()), 'equal answers are one note with ×n, the hidden one is missing')
	await until(() => button.innerText().then((s) => /^Sent at \d{1,2}:\d{2}/.test(s.trim())), 'the button says when it was sent')

	// Keyboard and an error: a board deleted between the list and "Send" gives a message, the focus stays in the
	// dialog, Escape closes it and gives the focus back to the button. Nothing is written.
	const victim = await knorkeApi('POST', '/api/v1/boards', { title: 'E2E knorke gone' })
	await button.focus()
	await desk.keyboard.press('Enter')
	await dialog.waitFor()
	const existingRadio = dialog.getByRole('radio', { name: 'Existing board' })
	await until(() => existingRadio.isEnabled(), 'the board list has loaded')
	await existingRadio.check()
	await dialog.getByRole('combobox', { name: 'Board' }).selectOption(String(victim.board.id))
	await knorkeApi('DELETE', '/api/v1/boards/' + victim.board.id)
	await dialog.getByRole('button', { name: 'Send 4 notes' }).focus()
	await desk.keyboard.press('Enter')
	await until(() => dialog.getByRole('alert').isVisible(), 'the error shows in the dialog')
	expectEqual(await dialog.getByRole('alert').innerText(), 'You cannot edit this board.', 'the error message')
	await until(() => dialog.evaluate((el) => el.contains(document.activeElement)), 'the focus is back in the dialog')
	await desk.keyboard.press('Escape')
	await until(async () => !(await dialog.isVisible()), 'Escape closes the dialog after the error')
	await until(() => button.evaluate((el) => el === document.activeElement), 'the focus returns to the button')

	// Picking "Existing board" by keyboard keeps the focus in the dialog: arrow keys move within the radio group,
	// Tab reaches the board list, Escape closes.
	await button.click()
	await dialog.waitFor()
	await until(() => dialog.getByRole('radio', { name: 'Existing board' }).isEnabled(), 'the board list has loaded')
	await dialog.getByRole('radio', { name: 'New board' }).focus()
	await desk.keyboard.press('ArrowDown')
	await until(() => dialog.getByRole('radio', { name: 'Existing board' }).isChecked(), 'the arrow key picks "Existing board"')
	expectEqual(await dialog.getByRole('radio', { name: 'Existing board' }).evaluate((el) => el === document.activeElement), true, 'the focus stays on the picked radio')
	await desk.keyboard.press('Tab')
	expectEqual(await dialog.getByRole('combobox', { name: 'Board' }).evaluate((el) => el === document.activeElement), true, 'Tab reaches the board list')
	// back past the picked radio: the focus wraps to "Send" instead of leaving the dialog
	await desk.keyboard.press('Shift+Tab')
	expectEqual(await dialog.getByRole('radio', { name: 'Existing board' }).evaluate((el) => el === document.activeElement), true, 'Shift+Tab goes back to the picked radio')
	await desk.keyboard.press('Shift+Tab')
	expectEqual(await dialog.getByRole('button', { name: /^Send/ }).evaluate((el) => el === document.activeElement), true, 'Shift+Tab from the first field wraps to "Send"')
	await desk.keyboard.press('Escape')
	await until(async () => !(await dialog.isVisible()), 'Escape closes the dialog')

	// Again, to the same board as an existing one: a second frame right of the first.
	await button.click()
	await sendDialog(desk, { existing: true, notes: 4 })
	got = await frames(boardId)
	expectEqual(got.length, 2, 'a second frame on the board')
	expect(got[1].frame.x >= got[0].frame.x + got[0].frame.w, 'the new frame sits right of the existing content', got.map((g) => [g.frame.x, g.frame.w]))
	expectEqual(got[1].frame.y, got[0].frame.y, 'top-aligned with it')

	// ── Word cloud on the results overview, on a phone ─────────────────────
	// S11.2: a board with a title of 200 characters without a space in the list
	const long = await knorkeApi('POST', '/api/v1/boards', { title: KNORKE_STRESS.boardTitle })
	const w = await world.room('poll', KNORKE_STRESS.roomTitle, [WORDS_Q])
	const wid = w.polls[0].id
	await api('POST', `/${w.code}/current`, { pollId: wid })
	await vote(w.code, wid, ['Mut', 'Ruhe'])
	await vote(w.code, wid, ['mut', 'Mist'])
	await api('POST', `/${w.code}/polls/${wid}/moderate`, { answer: 'Mist', action: 'hide' })
	await api('POST', `/${w.code}/polls/${wid}/lock`)
	await api('POST', `/${w.code}/end`)

	const phone = await world.page('phone', 'dark', { moderator: true, label: 'overview' })
	await phone.goto(APP + '/room/' + w.code)
	await phone.locator('.deck-head, .mod-top').first().getByRole('button', { name: 'More actions' }).click()
	await phone.getByRole('menu').getByRole('menuitem', { name: 'Summary', exact: true }).click()
	await phone.locator('.summary-view').waitFor()
	await phone.locator('.summary-item').getByRole('button', BUTTON).click()
	const pd = phone.getByRole('dialog', { name: 'To Knorke board' })
	await pd.waitFor()
	expectEqual(await pd.getByRole('textbox', { name: 'Title of the new board' }).inputValue(),
		cut(KNORKE_STRESS.roomTitle + ' – ' + KNORKE_STRESS.question.replace(/\s+/g, ' ').trim(), 200), 'S11.1: suggested title cut to 200')
	await expectLayout(phone, '.knx-dlg', 'dialog on a phone, new board')
	const radio = pd.getByRole('radio', { name: 'Existing board' })
	await until(() => radio.isEnabled(), 'the board list has loaded')
	await radio.check()
	const select = pd.getByRole('combobox', { name: 'Board' })
	expect((await select.locator('option').allInnerTexts()).includes(KNORKE_STRESS.boardTitle), 'S11.2: the long board is in the list')
	await select.selectOption(String(boardId))
	await expectLayout(phone, '.knx-dlg', 'dialog on a phone, existing board')
	await sendDialog(phone, { notes: 2 })
	await until(() => phone.locator('.summary-item').getByRole('status').filter({ hasText: 'notes on board' }).isVisible(), 'the overview says where the notes went')
	got = await frames(boardId)
	expectEqual(got.length, 3, 'a third frame for the word cloud')
	expectEqual(got[2].frame.data.title, cut(WORDS_Q.question, 200), 'headed by the word-cloud question (200 characters)')
	expect(got[2].notes.length === 2 && got[2].notes.some((t) => /^Mut\n×2$/i.test(t)) && got[2].notes.some((t) => /^Ruhe$/i.test(t)),
		'words summed by case, the hidden word left out', got[2].notes)
	await knorkeApi('DELETE', '/api/v1/boards/' + boardId).catch(() => {})
	await knorkeApi('DELETE', '/api/v1/boards/' + long.board.id).catch(() => {})
}
knorke.limit = 240
