// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// mindmap: "Mind map to Knorke" against the real Knorke of the stack (dev/e2e/run.sh mounts a Knorke checkout) and
// the fake AI provider (dev/e2e/fakeai: one theme per first letter, "Theme <letter>"). A poll with a word cloud and
// AI help on: the desk (laptop, light) groups the words, one word is hidden afterwards and one comes in late (in no
// theme). "Mind map to Knorke" beside the themes sends a new board one mind map: the question in the centre, a
// branch per theme, the late word under "Other", the hidden word nowhere, equal words as one leaf "… ×2". The board
// opens in Knorke without an error. A second send to that board as an existing one puts a second mind map right of
// the first; the button says "Mind map sent at …". The desk on a phone (dark) and a tablet (light) with six long
// themes and the button: nothing runs past the screen, the dialog fits 390 px, the "sent" line with a board title
// of 200 characters wraps (stress cases S12, STRESS.md).

import { APP, ApiPhone, api, expect, expectLayout, knorkeApi, until } from '../lib/harness.mjs'
import { closeJoinPanel, confirmAiNotice, expectEqual } from '../lib/flows.mjs'
import { MINDMAP_STRESS } from '../stress/catalog.mjs'

const WORDS_Q = { type: 'words', question: 'What do you drink in the morning?', maxWords: 3 }
const BUTTON = { name: /^(Mind map to Knorke|Mind map sent at .* to board .*)$/ }

async function vote(code, pollId, value) {
	const ph = new ApiPhone(code)
	await ph.req('GET', '/state')
	await ph.req('POST', '/vote', { pollId, value })
}

async function results(code, pollId) {
	return api('GET', '/' + code + '/polls/' + pollId + '/results')
}

// The AI check of the answers is done (only checked answers are grouped).
async function checked(code, pollId) {
	await until(async () => {
		const items = (await results(code, pollId)).moderation?.items || []
		return items.length > 0 && items.every((i) => i.state === 'visible' || i.state === 'hidden')
	}, 'the AI check of the answers is done', 30000)
}

async function grouped(code, pollId) {
	await api('POST', '/' + code + '/polls/' + pollId + '/group', { action: 'start' })
	await until(async () => (await results(code, pollId)).moderation?.groups?.state === 'ready', 'the themes are ready', 30000)
}

/** The board's mind maps as trees ({x, w, root, branches: [{text, leaves}]}), in the order of x. */
async function mindmaps(boardId) {
	const snap = await knorkeApi('GET', '/api/v1/boards/' + boardId + '/snapshot')
	return (snap.items || []).filter((it) => it.t === 'mindmap').sort((a, b) => a.x - b.x).map((it) => {
		const nodes = new Map()
		for (const [b, pot] of Object.entries(it.data.nodes)) {
			for (const [k, n] of Object.entries(pot)) nodes.set(k, { ...n, text: ((it.data.texts || {})[b] || {})[k] })
		}
		const kids = (key) => [...nodes].filter(([, n]) => n.p === key).sort((a, b) => (a[1].o < b[1].o ? -1 : 1))
		const [rootKey, root] = [...nodes].find(([, n]) => !('p' in n))
		return {
			x: it.x, w: it.w, parent: it.parent,
			root: root.text,
			branches: kids(rootKey).map(([k, n]) => ({ text: n.text, leaves: kids(k).map(([, l]) => l.text.toLowerCase()).sort() })),
		}
	})
}

async function sendDialog(page, { existing = null } = {}) {
	const dialog = page.getByRole('dialog', { name: 'Mind map to Knorke' })
	await dialog.waitFor()
	if (existing !== null) {
		const radio = dialog.getByRole('radio', { name: 'Existing board' })
		await until(() => radio.isEnabled(), 'the board list has loaded')
		await radio.check()
		await dialog.getByRole('combobox', { name: 'Board' }).selectOption(String(existing))
	}
	await dialog.getByRole('button', { name: 'Send mind map' }).click()
	await until(async () => !(await dialog.isVisible().catch(() => false)), 'the dialog closes after sending', 30000)
}

export async function mindmap(world) {
	try {
		await knorkeApi('GET', '/api/v1/boards')
	} catch (e) {
		throw new Error('Knorke is not in the stack (dev/e2e/run.sh, PULSE_E2E_KNORKE): ' + e.message)
	}
	await confirmAiNotice()
	const { code, polls } = await world.room('poll', 'E2E mindmap', [WORDS_Q])
	const id = polls[0].id
	await api('POST', '/' + code + '/ai-help', { on: true })
	await api('POST', '/' + code + '/current', { pollId: id })
	for (const words of [['Tea', 'Coffee'], ['tea', 'Cocoa'], ['Water', 'Wine']]) await vote(code, id, words)
	await checked(code, id)

	const desk = await world.page('laptop', 'light', { moderator: true, label: 'desk' })
	await desk.goto(APP + '/room/' + code)
	await closeJoinPanel(desk)
	const panel = desk.locator('.theme-groups')
	await until(() => panel.isVisible(), 'the desk offers "Group with AI"')
	expectEqual(await panel.getByRole('button', BUTTON).count(), 0, 'no mind map button before the grouping')
	await panel.getByRole('button', { name: 'Group with AI' }).click()
	await until(() => panel.locator('.thg-row').filter({ hasText: 'Theme W' }).isVisible(), 'the desk shows the themes', 30000)
	// after the grouping: one word hidden, one word in no theme
	await api('POST', '/' + code + '/polls/' + id + '/moderate', { answer: 'Wine', action: 'hide' })
	await vote(code, id, ['Juice'])
	await checked(code, id)
	await until(() => panel.getByText('1 answer is not in a theme').isVisible(), 'the late word is in no theme')

	const button = panel.getByRole('button', BUTTON)
	await until(() => button.isVisible(), 'the mind map button is beside the themes')
	const btnBox = await button.boundingBox()
	expect(btnBox && btnBox.height >= 44, 'the button is at least 44 px high', btnBox)
	await button.click()
	const dialog = desk.getByRole('dialog', { name: 'Mind map to Knorke' })
	await dialog.waitFor()
	expectEqual(await dialog.getByRole('textbox', { name: 'Title of the new board' }).inputValue(),
		'E2E mindmap – ' + WORDS_Q.question, 'suggested board title')
	expect(/mind map with 5 answers/.test(await dialog.innerText()), 'the dialog says how many answers go', await dialog.innerText())
	await expectLayout(desk, '.knx-dlg', 'mind map dialog on a laptop')
	await sendDialog(desk)

	const done = panel.getByRole('status').filter({ hasText: 'Mind map on board' })
	await until(() => done.isVisible(), 'the message "Mind map on board …"')
	const href = await done.getByRole('link', { name: 'Open board' }).getAttribute('href')
	const m = /\/apps\/knorke\/b\/(\d+)$/.exec(href || '')
	expect(m, 'the link points to the board', href)
	const boardId = Number(m[1])

	let got = await mindmaps(boardId)
	expectEqual(got.length, 1, 'one mind map on the new board')
	expectEqual(got[0].parent, null, 'the mind map lies free on the board')
	expectEqual(got[0].root, WORDS_Q.question, 'the question is the centre')
	// themes in the desk's order (count; "Theme C" and "Theme T" tie at 2), "Other" last
	const themesOf = (bs) => [...bs.slice(0, -1).sort((x, y) => x.text.localeCompare(y.text)), bs[bs.length - 1]]
	expectEqual(JSON.stringify(themesOf(got[0].branches)), JSON.stringify([
		{ text: 'Theme C', leaves: ['cocoa', 'coffee'] },
		{ text: 'Theme T', leaves: ['tea ×2'] },
		{ text: 'Theme W', leaves: ['water'] },
		{ text: 'Other', leaves: ['juice'] },
	]), 'a branch per theme, equal words as one leaf with ×n, the late word under "Other", the hidden one left out')
	await until(() => button.innerText().then((s) => /^Mind map sent at \d{1,2}:\d{2}/.test(s.trim())), 'the button says when it was sent')

	// The board opens in Knorke without an error.
	const kn = await world.page('laptop', 'light', { moderator: true, label: 'knorke' })
	await kn.goto(new URL(href, desk.url()).href)
	await until(() => kn.locator('canvas').first().isVisible(), 'the Knorke board shows its canvas', 30000)
	await kn.waitForTimeout(1500)
	expectEqual(JSON.stringify(kn.e2eErrors || []), '[]', 'no script error on the Knorke board')
	await kn.close()

	// Again, to the same board as an existing one: a second mind map right of the first.
	await button.click()
	await sendDialog(desk, { existing: boardId })
	got = await mindmaps(boardId)
	expectEqual(got.length, 2, 'a second mind map on the board')
	expect(got[1].x >= got[0].x + got[0].w, 'the new mind map sits right of the existing content', got.map((g) => [g.x, g.w]))

	// ── Six long themes, the desk on a phone and a tablet (S12) ─────────────────
	const longBoard = await knorkeApi('POST', '/api/v1/boards', { title: MINDMAP_STRESS.boardTitle })
	const lr = await world.room('poll', 'E2E mindmap layout', [WORDS_Q])
	const lid = lr.polls[0].id
	await api('POST', '/' + lr.code + '/ai-help', { on: true })
	await api('POST', '/' + lr.code + '/current', { pollId: lid })
	for (const w of MINDMAP_STRESS.words) await vote(lr.code, lid, [w])
	await checked(lr.code, lid)
	await grouped(lr.code, lid)
	for (const [device, scheme] of [['phone', 'dark'], ['tablet', 'light']]) {
		const p = await world.page(device, scheme, { moderator: true, label: 'desk-' + device })
		await p.goto(APP + '/room/' + lr.code)
		await closeJoinPanel(p)
		const tg = p.locator('.theme-groups')
		await until(async () => await tg.locator('.thg-row').count() === 6, p.e2eLabel + ' lists six themes')
		const b = tg.getByRole('button', BUTTON)
		await until(() => b.isVisible(), p.e2eLabel + ': the mind map button is there')
		await expectLayout(p, '.pulse-mod', 'six long themes with the mind map button')
		if (device === 'phone') {
			await b.click()
			await expectLayout(p, '.knx-dlg', 'mind map dialog on a phone')
			await sendDialog(p, { existing: longBoard.board.id })
			await until(() => b.innerText().then((s) => /^Mind map sent at/.test(s.trim())), 'the phone desk says it was sent')
			await expectLayout(p, '.pulse-mod', 'S12.2: the "sent" line with a board title of 200 characters')
			const lm = await mindmaps(longBoard.board.id)
			expectEqual(lm.length, 1, 'the long-theme mind map arrived')
			expectEqual(lm[0].branches.length, 6, 'six branches')
		}
		await p.close()
	}
	await knorkeApi('DELETE', '/api/v1/boards/' + boardId).catch(() => {})
	await knorkeApi('DELETE', '/api/v1/boards/' + longBoard.board.id).catch(() => {})
}
mindmap.limit = 300
