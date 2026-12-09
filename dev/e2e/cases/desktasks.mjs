// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// desktasks: the task bar and the layout of the desk while presenting (L5, L6 of the desk overhaul).
// - The task bar under the header says "Nothing is waiting for you." and that everything but the preview stays
//   with the moderator; it counts open free-text answers, new audience questions and answers the AI held back
//   (fake AI: "badword") live, without a reload, and drops a task once it is done.
// - A task jumps by keyboard: Enter on "Release audience question" scrolls the page to the audience questions and
//   focuses their first button (also with reduced motion); the block lies between the header and the control bar.
// - The page scrolls as a whole: from 1200 px a work area and a 380 px side column (preview on top), below one
//   column (work area first), on a 390 px phone the preview is a closed <details> at the end. No sideways
//   scrolling and no element of its own that scrolls vertically, light and dark; with a long page (12 audience
//   questions, 15 answers) the control bar stays in the window at the top, the middle and the end, and the last
//   block ends above it.
// - A focused task that is done goes away and leaves the focus in the task bar.
// - Fullscreen (the projected mode) keeps only the preview: no task bar, no answers, no audience questions.

import { APP, ApiPhone, api, expect, screenDevice, sleep, until } from '../lib/harness.mjs'
import { closeJoinPanel, confirmAiNotice, expectEqual, menu } from '../lib/flows.mjs'

const QUIZ = [{ type: 'text', question: 'Capital of Germany?', answers: ['Berlin'], timeLimit: 600 }]
const WORDS = [{ type: 'words', question: 'One word for the team', maxWords: 3 }]
const SIZES = [
	{ width: 1366, height: 768, cols: 2 },
	{ width: 1440, height: 900, cols: 2 },
	{ width: 1199, height: 800, cols: 1 },
	{ width: 820, height: 1180, cols: 1, touch: true },
	{ width: 390, height: 844, cols: 1, touch: true, phone: true },
]

const text = async (loc) => ((await loc.innerText().catch(() => '')) || '').replace(/\s+/g, ' ').trim()
const task = (page, key) => page.locator(`.pulse-tasks [data-task="${key}"]`)

async function phone(code, name) {
	const p = new ApiPhone(code)
	await p.req('GET', '/state')
	await p.join(name)
	return p
}

// The layout of the live desk: columns, order, sideways scrolling, scroll boxes.
function geometry(page) {
	return page.evaluate(() => {
		const root = document.querySelector('.pulse-mod')
		const live = document.querySelector('.mod-live')
		const work = document.querySelector('.mod-work')
		const side = document.querySelector('.mod-side')
		const pv = document.querySelector('.mod-pv')
		const wr = work.getBoundingClientRect()
		const sr = side.getBoundingClientRect()
		const boxes = [...live.querySelectorAll('*')].filter((el) => {
			if (el.closest('.mod-joinpanel, textarea, iframe, [role="menu"]')) return false
			const cs = getComputedStyle(el)
			return /(auto|scroll)/.test(cs.overflowY) && el.scrollHeight > el.clientHeight + 1
		}).map((el) => el.className)
		const last = [...side.children].filter((c) => c.getBoundingClientRect().height > 0)
			.sort((a, b) => a.getBoundingClientRect().top - b.getBoundingClientRect().top).pop()
		return {
			sideways: root.scrollWidth > root.clientWidth + 1 || document.documentElement.scrollWidth > document.documentElement.clientWidth + 1,
			twoCols: Math.abs(wr.top - sr.top) < 2 && sr.left >= wr.right,
			sideWidth: Math.round(sr.width),
			workFirst: wr.top <= sr.top,
			pvFirst: side.firstElementChild === pv && getComputedStyle(pv).order === '0',
			pvOpen: pv.open,
			pvLast: last === pv,
			boxes,
		}
	})
}

// The control bar stays in the window wherever the page is scrolled; at the end the last block ends above it.
async function stickyBar(page, what) {
	for (const at of ['top', 'middle', 'end']) {
		const r = await page.evaluate((at) => {
			const root = document.querySelector('.pulse-mod')
			const max = root.scrollHeight - root.clientHeight
			root.scrollTop = at === 'top' ? 0 : at === 'middle' ? Math.round(max / 2) : max
			const bar = document.querySelector('.mod-bar').getBoundingClientRect()
			const rr = root.getBoundingClientRect()
			const blocks = [...document.querySelectorAll('.mod-work > *, .mod-side > *')].filter((el) => el.getBoundingClientRect().height > 0)
			const lowest = Math.max(...blocks.map((el) => el.getBoundingClientRect().bottom))
			return { max, barTop: bar.top, barBottom: bar.bottom, rootBottom: rr.bottom, lowest }
		}, at)
		expect(r.barBottom <= r.rootBottom + 1 && r.barBottom >= r.rootBottom - 1, `${page.e2eLabel}: the control bar sits at the bottom of the window (${at}, ${what})`, r)
		if (at === 'end') expect(r.lowest <= r.barTop + 1, `${page.e2eLabel}: at the end the last block lies above the control bar (${what})`, r)
	}
	await page.evaluate(() => { document.querySelector('.pulse-mod').scrollTop = 0 })
}

async function openDesk(world, code, device, scheme, label, opts = {}) {
	const p = await world.page(device, scheme, { moderator: true, label, ...opts })
	await p.goto(APP + '/room/' + code)
	await until(() => p.locator('.mod-live').isVisible(), `${label}: live view`)
	await closeJoinPanel(p)
	return p
}

// Enter on a focused task: the focus lands on the first button of the block, which lies in view.
async function jump(page, key, firstName) {
	await task(page, key).focus()
	await page.keyboard.press('Enter')
	await until(() => page.evaluate((name) => (document.activeElement?.textContent || '').trim() === name && !!document.activeElement.closest('.qa-desk'), firstName), `${page.e2eLabel}: the focus lies on "${firstName}" of the audience questions`, 5000)
	await sleep(900) // a smooth scroll
	const r = await page.evaluate(() => {
		const el = document.activeElement.getBoundingClientRect()
		const bar = document.querySelector('.mod-bar').getBoundingClientRect()
		const root = document.querySelector('.pulse-mod').getBoundingClientRect()
		return { top: el.top, bottom: el.bottom, barTop: bar.top, rootTop: root.top }
	})
	expect(r.top >= r.rootTop && r.bottom <= r.barTop, `${page.e2eLabel}: the focused button is in view above the control bar`, r)
}

export async function desktasks(world) {
	await confirmAiNotice()
	const { code, polls } = await world.room('quiz', 'E2E desktasks', QUIZ)
	await api('POST', `/${code}/current`, { pollId: polls[0].id })
	const desk = await openDesk(world, code, 'laptop', 'light', 'desk')
	const bar = desk.locator('.pulse-tasks')

	// Nothing waits yet.
	await until(async () => (await text(bar)).includes('Nothing is waiting for you.'), 'the task bar says nothing waits')
	expect((await text(bar)).includes('Everything except the preview stays with you – none of it goes to the projector.'), 'the task bar says what stays with the moderator', await text(bar))
	expectEqual(await bar.getAttribute('role'), 'region', 'the task bar is a region')

	// Free text: two open answers counted live, one fewer once graded.
	const ada = await phone(code, 'Ada')
	const ben = await phone(code, 'Ben')
	await ada.req('POST', '/vote', { pollId: polls[0].id, value: 'Hamburg' })
	await ben.req('POST', '/vote', { pollId: polls[0].id, value: 'Munich' })
	await until(async () => (await text(task(desk, 'grade'))) === '2 Grade answers', 'the task bar counts 2 answers to grade', 20000)
	await desk.locator('.text-grading .tg-row').filter({ hasText: 'Hamburg' }).getByRole('radio', { name: 'Correct' }).click()
	await until(async () => (await text(task(desk, 'grade'))) === '1 Grade answer', 'the task bar counts 1 answer once one is graded', 15000)
	expect(!(await task(desk, 'grade').evaluate((el) => el.classList.contains('is-primary'))), 'a task is no filled button')

	// An audience question: counted, jumped to by keyboard, gone once released.
	await ada.req('POST', '/questions', { text: 'When does the break start?', name: '' })
	await until(async () => (await text(task(desk, 'qa'))) === '1 Release audience question', 'the task bar counts the audience question', 15000)
	await jump(desk, 'qa', 'Release')
	const reduced = await openDesk(world, code, 'laptop', 'dark', 'desk reduced motion', { reducedMotion: 'reduce' })
	await until(() => task(reduced, 'qa').isVisible(), 'reduced motion: the audience question task')
	await jump(reduced, 'qa', 'Release')
	// A focused task that is done goes away: the focus stays in the task bar.
	await task(reduced, 'grade').focus()
	await desk.locator('.text-grading .tg-row').filter({ hasText: 'Munich' }).getByRole('radio', { name: 'Correct' }).click()
	await until(async () => (await task(reduced, 'grade').count()) === 0, 'reduced motion: the grading task goes once all are graded', 15000)
	await until(() => reduced.evaluate(() => !!document.activeElement?.classList.contains('pulse-tasks')), 'the focus stays in the task bar once its task is done', 5000)
	await desk.locator('.qa-desk').getByRole('button', { name: 'Release' }).first().click()
	await until(async () => (await task(desk, 'qa').count()) === 0, 'the task goes once the question is released', 15000)

	// A long page: 12 audience questions and 15 answers.
	for (let i = 0; i < 12; i++) {
		const p = await phone(code, 'Q' + i)
		await p.req('POST', '/questions', { text: `Audience question number ${i + 1}, long enough to take a second line in the side column?`, name: '' })
		await p.req('POST', '/vote', { pollId: polls[0].id, value: 'Answer' + i })
	}
	for (let i = 12; i < 15; i++) await (await phone(code, 'P' + i)).req('POST', '/vote', { pollId: polls[0].id, value: 'Answer' + i })
	await until(async () => (await text(task(desk, 'qa'))) === '12 Release audience questions', 'the task bar counts 12 audience questions', 20000)

	// The layout at the sizes of the hand-off, light and dark.
	for (const size of SIZES) {
		for (const scheme of ['light', 'dark']) {
			const label = `${size.width}x${size.height}-${scheme}`
			const p = await openDesk(world, code, { ...screenDevice(size), hasTouch: !!size.touch, isMobile: !!size.phone }, scheme, label)
			await until(async () => (await p.locator('.text-grading .tg-row').count()) >= 17, `${label}: the answers are listed`, 20000)
			await until(async () => (await p.locator('.qa-desk .qd-row').count()) >= 12, `${label}: the audience questions are listed`, 20000)
			const g = await geometry(p)
			expect(!g.sideways, `${label}: nothing scrolls sideways`, g)
			expect(g.boxes.length === 0, `${label}: no scroll box of its own on the desk`, g.boxes)
			if (size.cols === 2) {
				expect(g.twoCols && Math.abs(g.sideWidth - 380) <= 1 && g.pvFirst && g.pvOpen, `${label}: two columns, a 380 px side column with the preview on top`, g)
			} else {
				expect(!g.twoCols && g.workFirst, `${label}: one column, the work area first`, g)
			}
			if (size.phone) {
				expect(!g.pvOpen && g.pvLast, `${label}: the preview is closed and last`, g)
				await p.locator('.mod-pv-sum').click()
				await until(() => p.evaluate(() => document.querySelector('.mod-frame').getBoundingClientRect().width > 0), `${label}: the opened preview shows the projector`)
				const small = await p.evaluate(() => [...document.querySelectorAll('.pulse-task, .mod-pv-sum')]
					.filter((el) => el.getBoundingClientRect().height > 0 && el.getBoundingClientRect().height < 43.5).map((el) => el.textContent.trim()))
				expect(small.length === 0, `${label}: tasks and the preview summary are at least 44 px high`, small)
			} else {
				expect(g.pvOpen, `${label}: the preview is open`, g)
			}
			if (scheme === 'light' && (size.width === 1366 || size.phone)) await stickyBar(p, 'long page')
			await p.context().close()
		}
	}

	// Word cloud: a word the AI holds back is a task.
	const cloud = await world.room('poll', 'E2E desktasks words', WORDS)
	await api('POST', `/${cloud.code}/current`, { pollId: cloud.polls[0].id })
	const wdesk = await openDesk(world, cloud.code, 'laptop', 'light', 'desk words')
	await wdesk.locator('.mod-top').getByRole('button', { name: 'More actions' }).click()
	await wdesk.getByRole('menu').getByRole('menuitemcheckbox', { name: 'AI help' }).click()
	if (await wdesk.getByRole('menu').isVisible()) await wdesk.keyboard.press('Escape')
	await until(async () => (await api('GET', '/' + cloud.code)).aiHelp === true, 'the room has AI help on')
	const voter = new ApiPhone(cloud.code)
	await voter.req('GET', '/state')
	await voter.req('POST', '/vote', { pollId: cloud.polls[0].id, value: ['badword', 'teamwork'] })
	await until(async () => (await text(task(wdesk, 'held'))) === '1 Held back by the AI', 'the task bar counts the held back word', 30000)
	await task(wdesk, 'held').click()
	await until(() => wdesk.evaluate(() => !!document.activeElement?.closest('.af-row')), 'the jump focuses the first button of the word filter', 5000)

	// Fullscreen keeps only the preview.
	await menu(desk, 'Full screen')
	const fs = await desk.evaluate(() => !!document.fullscreenElement)
	expect(fs, 'the browser enters fullscreen')
	await until(async () => (await desk.locator('.pulse-tasks, .mod-work, .qa-desk, .rx-desk, .text-grading, .af-row').count()) === 0, 'fullscreen: no task bar, no answers, no audience questions in the document', 5000)
	await until(() => desk.evaluate(() => {
		const r = document.querySelector('.mod-frame').getBoundingClientRect()
		return r.width >= innerWidth * 0.9 || r.height >= innerHeight * 0.9
	}), 'fullscreen: the preview fills the window', 5000)
	await desk.evaluate(() => document.exitFullscreen())
	await until(() => desk.locator('.pulse-tasks').isVisible(), 'after fullscreen the task bar is back', 5000)
	await until(() => desk.locator('.mod-side .qa-desk').isVisible(), 'after fullscreen the side column is back', 5000)
}
