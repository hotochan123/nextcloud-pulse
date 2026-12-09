// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// knorkeheld: answers the AI check keeps back stay off a Knorke board, against the real Knorke of the stack and the
// fake AI provider (dev/e2e/fakeai: flags every word with "badword", a batch with "slowpoke" waits 15 s, past
// Pulse's 10 s window). A poll with a word cloud and AI help on, "badword" flagged. "Mind map to Knorke" (laptop,
// light) says "1 answer held back by the AI, not sent. …" under its send button; a late "slowpoke" adds "1 still in
// check" while the dialog is open, and once its check is over the hint is back to the held part and the word goes
// under "Other"; the mind map has no "badword". After the reveal, "To Knorke board" with one more slow word
// says both counts and leaves both out of the send button, then counts the word when its check is over; the board's
// notes have no "badword". Hidden by the moderator, a word counts in no hint. 120 flagged words and 3 in check on a
// 390 px phone (dark): the hint wraps inside the dialog (stress case S11.4, STRESS.md).

import { APP, ApiPhone, api, expect, expectLayout, knorkeApi, until } from '../lib/harness.mjs'
import { closeJoinPanel, confirmAiNotice, expectEqual, primary } from '../lib/flows.mjs'
import { KNORKE_HELD_STRESS } from '../stress/catalog.mjs'

const WORDS_Q = { type: 'words', question: 'What do you drink in the morning?', maxWords: 3 }
const MAP_BUTTON = { name: /^(Mind map to Knorke|Mind map sent at .* to board .*)$/ }
const NOTES_BUTTON = { name: /^(To Knorke board|Sent at .* to board .*)$/ }
const SHOW = ' Show or hide them on the desk.'

async function vote(code, pollId, value) {
	const ph = new ApiPhone(code)
	await ph.req('GET', '/state')
	await ph.req('POST', '/vote', { pollId, value })
}

async function items(code, pollId) {
	return (await api('GET', '/' + code + '/polls/' + pollId + '/results')).moderation?.items || []
}

// Every answer's AI check is over: none is pending any more.
async function settled(code, pollId, n) {
	await until(async () => {
		const its = await items(code, pollId)
		return its.length >= n && its.every((i) => i.state !== 'pending')
	}, 'the AI check of the answers is done', 60000)
}

async function grouped(code, pollId) {
	await api('POST', '/' + code + '/polls/' + pollId + '/group', { action: 'start' })
	await until(async () => (await api('GET', '/' + code + '/polls/' + pollId + '/results')).moderation?.groups?.state === 'ready', 'the themes are ready', 30000)
}

// The fake provider answers a "slowpoke" batch after 15 s; a check queued behind it would pass Pulse's 10 s window.
const slowDone = (since) => new Promise((resolve) => setTimeout(resolve, Math.max(0, 16000 - (Date.now() - since))))

const hintOf = (dialog) => dialog.locator('.knx-held').innerText().then((s) => s.trim()).catch(() => '')

async function hint(dialog, want, what, ms = 20000) {
	await until(async () => (await hintOf(dialog)) === want, what + ': "' + want + '"', ms)
}

/** The leaves of the board's mind maps, lower case. */
async function mapLeaves(boardId) {
	const snap = await knorkeApi('GET', '/api/v1/boards/' + boardId + '/snapshot')
	const out = []
	for (const it of (snap.items || []).filter((i) => i.t === 'mindmap')) {
		for (const pot of Object.values(it.data.texts || {})) out.push(...Object.values(pot).map((s) => String(s).toLowerCase()))
	}
	return out
}

async function noteTexts(boardId) {
	const snap = await knorkeApi('GET', '/api/v1/boards/' + boardId + '/snapshot')
	return (snap.items || []).filter((i) => i.t === 'sticky').map((i) => String(i.data.text).toLowerCase())
}

async function sendAndBoard(page, dialog, scope, sendName, doneText) {
	await dialog.getByRole('button', { name: sendName }).click()
	await until(async () => !(await dialog.isVisible().catch(() => false)), 'the dialog closes after sending', 30000)
	const done = scope.getByRole('status').filter({ hasText: doneText })
	await until(() => done.isVisible(), 'the message "' + doneText + '"')
	const href = await done.getByRole('link', { name: 'Open board' }).getAttribute('href')
	const m = /\/apps\/knorke\/b\/(\d+)$/.exec(href || '')
	expect(m, 'the link points to the board', href)
	return Number(m[1])
}

export async function knorkeheld(world) {
	try {
		await knorkeApi('GET', '/api/v1/boards')
	} catch (e) {
		throw new Error('Knorke is not in the stack (dev/e2e/run.sh, PULSE_E2E_KNORKE): ' + e.message)
	}
	await confirmAiNotice()
	const { code, polls } = await world.room('poll', 'E2E knorke held', [WORDS_Q])
	const id = polls[0].id
	await api('POST', '/' + code + '/ai-help', { on: true })
	await api('POST', '/' + code + '/current', { pollId: id })
	for (const words of [['Tea', 'Coffee'], ['tea', 'badword']]) await vote(code, id, words)
	await settled(code, id, 3)
	expectEqual((await items(code, id)).find((i) => /badword/i.test(i.label))?.state, 'held', 'the AI holds "badword" back')
	await grouped(code, id)

	const desk = await world.page('laptop', 'light', { moderator: true, label: 'desk' })
	await desk.goto(APP + '/room/' + code)
	await closeJoinPanel(desk)

	// ── Mind map: held back, then one more in the check while the dialog is open ──
	const themes = desk.locator('.theme-groups')
	const mapButton = themes.getByRole('button', MAP_BUTTON)
	await until(() => mapButton.isVisible(), 'the mind map button is beside the themes', 30000)
	await mapButton.click()
	const mapDialog = desk.getByRole('dialog', { name: 'Mind map to Knorke' })
	await mapDialog.waitFor()
	await hint(mapDialog, '1 answer held back by the AI, not sent.' + SHOW, 'the mind map dialog names the held-back word')
	const order = await mapDialog.evaluate((d) => {
		const actions = d.querySelector('.knx-actions')
		const held = d.querySelector('.knx-held')
		return !!(actions && held && (actions.compareDocumentPosition(held) & Node.DOCUMENT_POSITION_FOLLOWING))
	})
	expect(order, 'the hint sits under the send button')
	expect(!/badword/i.test(await mapDialog.innerText()), 'the hint has numbers only, no answer text')
	await vote(code, id, ['slowpoke'])
	await hint(mapDialog, '1 answer held back by the AI, 1 still in check, not sent.' + SHOW, 'a word in the check joins the hint while the dialog is open', 9000)
	await hint(mapDialog, '1 answer held back by the AI, not sent.' + SHOW, 'after its 10 s the word leaves the hint', 30000)
	const mapBoard = await sendAndBoard(desk, mapDialog, themes, 'Send mind map', 'Mind map on board')
	const leaves = await mapLeaves(mapBoard)
	expect(!leaves.some((s) => s.includes('badword')), 'the held-back word is not in the mind map', leaves)
	expect(leaves.some((s) => s.includes('slowpoke')), 'the word whose check is over is in the mind map', leaves)

	// ── To Knorke board after the reveal: held back and in the check ─────────────
	await vote(code, id, ['slowpoke2'])
	const slow2At = Date.now()
	await primary(desk, 'Reveal')
	const panel = desk.locator('.mod-work')
	const notesButton = panel.getByRole('button', NOTES_BUTTON)
	await until(() => notesButton.isVisible(), 'the button appears after the reveal', 6000)
	await notesButton.click()
	const dialog = desk.getByRole('dialog', { name: 'To Knorke board' })
	await dialog.waitFor()
	await hint(dialog, '1 answer held back by the AI, 1 still in check, not sent.' + SHOW, 'the notes dialog names both', 8000)
	// tea, coffee, slowpoke; neither badword nor slowpoke2
	expect(await dialog.getByRole('button', { name: 'Send 3 notes' }).isVisible(), 'the send button counts neither', await dialog.innerText())
	await hint(dialog, '1 answer held back by the AI, not sent.' + SHOW, 'the check is over, the hint follows', 30000)
	await until(() => dialog.getByRole('button', { name: 'Send 4 notes' }).isVisible(), 'the word whose check is over counts now')
	const notesBoard = await sendAndBoard(desk, dialog, panel, 'Send 4 notes', 'notes on board')
	const notes = await noteTexts(notesBoard)
	expectEqual(JSON.stringify(notes.slice().sort()), JSON.stringify(['coffee', 'slowpoke', 'slowpoke2', 'tea\n×2']), 'the board has the notes without the held-back word')

	// Hidden by the moderator: in no hint
	await api('POST', '/' + code + '/polls/' + id + '/moderate', { answer: 'badword', action: 'hide' })
	await until(async () => (await items(code, id)).find((i) => /badword/i.test(i.label))?.state === 'hidden', 'the word is hidden')
	await notesButton.click()
	await dialog.waitFor()
	await until(async () => (await dialog.locator('.knx-held').count()) === 0, 'no hint when nothing is held back or in the check')
	await dialog.getByRole('button', { name: 'Cancel' }).click()

	// the slow check of "slowpoke2" (15 s) would hold up the checks of the next words past their 10 s
	await slowDone(slow2At)

	// ── S11.4: 120 held back and 3 in the check on a 390 px phone ────────────────
	const sr = await world.room('poll', 'E2E knorke held stress', [WORDS_Q])
	const sid = sr.polls[0].id
	await api('POST', '/' + sr.code + '/ai-help', { on: true })
	await api('POST', '/' + sr.code + '/current', { pollId: sid })
	await vote(sr.code, sid, KNORKE_HELD_STRESS.fine)
	for (let i = 0; i < KNORKE_HELD_STRESS.held.length; i += 3) await vote(sr.code, sid, KNORKE_HELD_STRESS.held.slice(i, i + 3))
	await settled(sr.code, sid, KNORKE_HELD_STRESS.fine.length + KNORKE_HELD_STRESS.held.length)
	await grouped(sr.code, sid)
	const p = await world.page('phone', 'dark', { moderator: true, label: 'desk-phone' })
	await p.goto(APP + '/room/' + sr.code)
	await closeJoinPanel(p)
	const pb = p.locator('.theme-groups').getByRole('button', MAP_BUTTON)
	await until(() => pb.isVisible(), 'the phone desk has the mind map button', 30000)
	await pb.click()
	const pd = p.getByRole('dialog', { name: 'Mind map to Knorke' })
	await pd.waitFor()
	await vote(sr.code, sid, KNORKE_HELD_STRESS.slow)
	const slowAt = Date.now()
	const want = KNORKE_HELD_STRESS.held.length + ' answers held back by the AI, ' + KNORKE_HELD_STRESS.slow.length + ' still in check, not sent.' + SHOW
	await hint(pd, want, 'the phone dialog names both counts', 9000)
	await expectLayout(p, '.knx-dlg', 'S11.4: the hint with 120 held back and 3 in the check')
	await pd.getByRole('button', { name: 'Cancel' }).click()
	await p.close()
	// the fake provider answers a "slowpoke" batch after 15 s: let it finish, so the next case's checks do not wait behind it
	await slowDone(slowAt)
	await knorkeApi('DELETE', '/api/v1/boards/' + mapBoard).catch(() => {})
	await knorkeApi('DELETE', '/api/v1/boards/' + notesBoard).catch(() => {})
}
knorkeheld.limit = 300
