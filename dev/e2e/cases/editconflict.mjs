// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// editconflict: two people edit the same question of a shared deck (F29). alice shares a quiz with a colleague
// ("Also edit", a fresh account whose display name is the S2.1 word without a break point). Both open question 1 in
// their composer; the colleague saves first, then alice saves: her composer stays open with her input and says on
// top who changed the question, when and what differs, scrolled into view; one filled button ("Save my version"). "Save my version"
// saves hers (the server and the row have her text). The colleague, still on the old version, saves again and gets
// the same notice the other way round, without the room code; "Use the version of …" closes the composer and the
// row shows alice's text, the server keeps it. Layout (STRESS S24.1): the notice with the long name and six differing
// field groups at 1366, 1440, 820 and 390 px, light and dark: nothing sideways, one filled button, every button of
// the composer 44 px below 760 px (adds one account).

import { randomBytes } from 'node:crypto'
import { APP, api, expect, expectLayout, until } from '../lib/harness.mjs'
import { expectEqual } from '../lib/flows.mjs'
import { apiAs, loginAs, ocs } from './share.mjs'

const Q1 = { type: 'choice', question: 'Capital of France?', options: ['Berlin', 'Paris', 'Rome'], correctIndex: 1, timeLimit: 60 }
const Q2 = { type: 'text', question: 'Largest planet?', answers: ['Jupiter'], timeLimit: 60 }
const LONG_NAME = 'Donaudampfschifffahrtsgesellschaftskapitänsmützenabzeichen'
const S2_1 = 'Wer trägt die Donaudampfschifffahrtsgesellschaftskapitänsmützenabzeichenherstellerinnung?'

const primaries = (page) => page.locator('.pulse-btn.is-primary:visible').count()
const row = (page, i) => page.locator('.deck-item').nth(i)

async function openDeck(page, code) {
	await page.goto(APP + '/room/' + code)
	await page.locator('.deck-head').waitFor()
}

async function openShared(page, title) {
	const card = page.locator('.sharedrooms-list .myroom').filter({ hasText: title })
	await card.waitFor()
	await card.locator('.myroom-hit').click()
	await page.locator('.shared-note').waitFor()
}

/** Open question i in the composer and replace its question text. */
async function editQuestion(page, i, text) {
	await row(page, i).locator('.deck-q').click()
	await page.locator('.composer #pulse-question').waitFor()
	await page.locator('.composer #pulse-question').fill(text)
}

/** The notice lies inside the window, below Nextcloud's header (it is scrolled into view after the save). */
async function noticeInView(page, what) {
	await until(() => page.evaluate(() => {
		const el = document.querySelector('.composer .composer-conflict')
		if (!el) return false
		const r = el.getBoundingClientRect()
		const head = document.querySelector('#header')
		const min = head ? head.getBoundingClientRect().bottom : 0
		return r.top >= min - 1 && r.top < window.innerHeight - 40
	}), what + ': the notice is scrolled into view after saving')
}

const saveBtn = (page) => page.locator('.composer .composer-actions .pulse-btn.is-primary')

export async function editconflict(world) {
	const tag = randomBytes(3).toString('hex')
	const ed = { uid: 'e2ecf' + tag, name: LONG_NAME, pass: 'Pw-' + randomBytes(12).toString('hex') }
	const created = []
	try {
		await ocs('POST', '/cloud/users', { userid: ed.uid, password: ed.pass, displayName: ed.name })
		created.push(ed.uid)
		const title = 'E2E conflict quiz ' + tag
		const { code, polls } = await world.room('quiz', title, [Q1, Q2])
		await api('POST', '/' + code + '/shares', { type: 'user', with: ed.uid, permission: 'edit' })
		const roomId = (await api('GET', '/' + code)).id
		const sharedPoll = (suffix = '') => '/api/1.0/shared/' + roomId + '/polls/' + polls[0].id + suffix
		const serverQuestion = async () => (await api('GET', '/' + code)).polls.find((p) => p.id === polls[0].id)

		// ── both open question 1; the colleague saves first ──
		const desk = await world.page('laptop', 'light', { moderator: true, label: 'desk' })
		await openDeck(desk, code)
		const edPage = await loginAs(world, 'laptop', 'light', ed.uid, ed.pass)
		await openShared(edPage, title)
		await editQuestion(desk, 0, 'Capital of France? (alice)')
		await editQuestion(edPage, 0, 'Capital of France? (colleague)')
		await saveBtn(edPage).click()
		await until(async () => (await serverQuestion()).question === 'Capital of France? (colleague)', 'the colleague saved')
		await until(() => edPage.locator('.composer').count().then((n) => n === 0), 'the colleague\'s composer closes after saving')

		// ── alice saves on the old version: the notice, her input stays ──
		await saveBtn(desk).click()
		const note = desk.locator('.composer .composer-conflict')
		await note.waitFor()
		await noticeInView(desk, 'laptop')
		const text = await note.innerText()
		expect(text.includes(LONG_NAME + ' changed this question at '), 'the notice names who and when', text)
		expect(text.includes('Different from your version: Question.'), 'the notice names what differs', text)
		expectEqual(await note.getAttribute('role'), 'alert', 'the notice is an alert')
		expectEqual(await desk.locator('.composer #pulse-question').inputValue(), 'Capital of France? (alice)', 'alice\'s input stays')
		expectEqual(await primaries(desk), 1, 'one filled button in the conflict')
		expectEqual((await saveBtn(desk).innerText()).trim(), 'Save my version', 'the filled button saves mine')
		expect(await desk.getByRole('button', { name: 'Use the version of ' + LONG_NAME }).isVisible(), 'the second button takes the other version')
		expect(await desk.locator('.composer .composer-actions .pulse-btn.is-tertiary').filter({ hasText: 'Cancel' }).isVisible(), 'Cancel is quiet')
		expectEqual((await serverQuestion()).question, 'Capital of France? (colleague)', 'the refused save wrote nothing')

		// "Save my version"
		await saveBtn(desk).click()
		await until(async () => (await serverQuestion()).question === 'Capital of France? (alice)', 'alice\'s version saved')
		await until(() => desk.locator('.composer').count().then((n) => n === 0), 'the composer closes after saving')
		expect((await row(desk, 0).locator('.deck-q').innerText()).includes('(alice)'), 'the row shows alice\'s text')

		// ── the colleague, still on the old version, gets the notice the other way round ──
		await editQuestion(edPage, 0, 'Capital of France? (colleague again)')
		await saveBtn(edPage).click()
		const edNote = edPage.locator('.composer .composer-conflict')
		await edNote.waitFor()
		const edText = await edNote.innerText()
		expect(edText.includes('changed this question'), 'the colleague sees the notice', edText)
		expect(!edText.includes(code) && !(await edPage.locator('.pulse-mod').innerText()).includes(code), 'no room code for the colleague')
		await edPage.getByRole('button', { name: /^Use the version of / }).click()
		await until(() => edPage.locator('.composer').count().then((n) => n === 0), '"Use the version of …" closes the composer')
		expect((await row(edPage, 0).locator('.deck-q').innerText()).includes('(alice)'), 'the colleague\'s row shows alice\'s text')
		expectEqual((await serverQuestion()).question, 'Capital of France? (alice)', 'the server keeps alice\'s version')
		await edPage.close()
		await desk.close()

		// ── layout (STRESS S24.1): the notice with the long name and six differing field groups ──
		const SIZES = [['laptop', 'light'], ['laptop', 'dark'], [{ viewport: { width: 1440, height: 900 } }, 'light'], [{ viewport: { width: 1440, height: 900 } }, 'dark'],
			['tablet', 'light'], ['tablet', 'dark'], ['phone', 'light'], ['phone', 'dark']]
		for (const [device, scheme] of SIZES) {
			// question 1 back to the choice question the page loads (a save without a version)
			await api('PUT', `/${code}/polls/${polls[0].id}`, Q1)
			const p = await world.page(device, scheme, { moderator: true })
			await openDeck(p, code)
			await editQuestion(p, 0, S2_1)
			// the colleague changes type, question, answers, solution, time and explanation meanwhile
			const cur = await apiAs(ed.uid, ed.pass, 'GET', '/api/1.0/shared/' + roomId)
			const version = cur.data.polls.find((q) => q.id === polls[0].id).version
			const r = await apiAs(ed.uid, ed.pass, 'PUT', sharedPoll(), {
				type: 'multi', question: 'Capitals ' + version, options: ['Paris', 'Lyon', 'Nice'], correctIndexes: [0], timeLimit: 90,
				explanation: 'Paris since 508.', version,
			})
			expectEqual(r.status, 200, `${p.e2eLabel}: the colleague's save goes through`)
			await saveBtn(p).click()
			await p.locator('.composer .composer-conflict').waitFor()
			await noticeInView(p, p.e2eLabel)
			const t = await p.locator('.composer .composer-conflict').innerText()
			expect(t.includes('Type, Question, Answers, Solution, Time, Explanation'), `${p.e2eLabel}: six field groups`, t)
			await expectLayout(p, '.pulse-mod', `conflict notice (${p.e2eLabel})`)
			const m = await p.evaluate(() => ({
				width: window.innerWidth,
				sideways: document.documentElement.scrollWidth - document.documentElement.clientWidth,
				small: [...document.querySelectorAll('.composer .pulse-btn')].filter((el) => el.offsetParent !== null)
					.filter((el) => el.getBoundingClientRect().height < 44).map((el) => (el.getAttribute('aria-label') || el.textContent.trim()) + ' ' + Math.round(el.getBoundingClientRect().height)),
				past: [...document.querySelectorAll('.composer-conflict, .composer-actions .pulse-btn')]
					.filter((el) => el.getBoundingClientRect().right > document.querySelector('.composer').getBoundingClientRect().right + 1)
					.map((el) => el.className),
			}))
			expect(m.sideways <= 0, `${p.e2eLabel}: nothing sideways with the notice`, m)
			expectEqual(m.past, [], `${p.e2eLabel}: the notice and the buttons stay inside the composer`)
			if (m.width < 760) expectEqual(m.small, [], `${p.e2eLabel}: the composer's buttons are 44 px`)
			expectEqual(await primaries(p), 1, `${p.e2eLabel}: one filled button in the conflict`)
			await p.close()
		}
	} finally {
		for (const uid of created) await ocs('DELETE', '/cloud/users/' + uid).catch(() => {})
	}
}
editconflict.limit = 300
