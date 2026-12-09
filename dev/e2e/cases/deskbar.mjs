// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// deskbar: the desk while presenting has ONE filled button, a header and a control bar of one line each, the
// grading as a choice and one eye per free-text answer, the six reactions in a fixed grid, and says plainly when
// the connection is gone. A live quiz (a 120 s multiple choice, a free text) with two API phones and an audience
// question, then a poll (multiple choice, word cloud), then a quiz with a long title at the four sizes of the
// hand-off, light and dark.

import { APP, ApiPhone, api, expect, expectLayout, screenDevice, sleep, until } from '../lib/harness.mjs'
import { closeJoinPanel, expectEqual, primary } from '../lib/flows.mjs'

const QUIZ = [
	{ type: 'choice', question: 'Which planet is the largest?', options: ['Mars', 'Jupiter', 'Venus'], correctIndex: 1, timeLimit: 120 },
	{ type: 'text', question: 'Capital of Germany?', answers: ['Berlin'], timeLimit: 120 },
]
const POLL = [
	{ type: 'choice', question: 'Favourite colour?', options: ['Red', 'Green', 'Blue'] },
	{ type: 'words', question: 'One word for today', maxWords: 3 },
]
const LONG_TITLE = 'Donaudampfschifffahrtsgesellschaftskapitäne Quizabend im Gemeindesaal'
// The sizes of the hand-off, plus two laptops where the header is tightest.
const SIZES = [{ width: 1366, height: 768 }, { width: 1440, height: 900 }, { width: 1280, height: 720 }, { width: 1024, height: 768 }, { width: 820, height: 1180 }, { width: 390, height: 844 }]

// The filled buttons a person sees: is-primary, the solid danger button, a pressed toggle.
function filled(page) {
	return page.evaluate(() => {
		const shown = (el) => {
			const r = el.getBoundingClientRect()
			const cs = getComputedStyle(el)
			return r.width > 0 && r.height > 0 && cs.visibility !== 'hidden' && cs.display !== 'none'
		}
		const els = [...document.querySelectorAll('.pulse-btn.is-primary, .pulse-btn.is-solid, .pulse-btn.is-on')].filter(shown)
		return { count: els.length, main: els.length === 1 && els[0].classList.contains('mod-primary'), texts: els.map((e) => e.textContent.trim()) }
	})
}

async function expectOneFilled(page, what) {
	const f = await filled(page)
	expect(f.count === 1 && f.main, `${page.e2eLabel}: one filled button, the main one (${what})`, f)
}

// All visible children of a bar share one line: their vertical ranges overlap.
function oneLine(page, sel) {
	return page.evaluate((sel) => {
		const root = document.querySelector(sel)
		if (!root) return { ok: false, why: 'missing ' + sel }
		const boxes = []
		const walk = (el) => {
			for (const c of el.children) {
				const cs = getComputedStyle(c)
				if (cs.display === 'contents') { walk(c); continue }
				const r = c.getBoundingClientRect()
				if (r.width > 0 && r.height > 0 && cs.position !== 'absolute') boxes.push({ cls: c.className, top: r.top, bottom: r.bottom })
			}
		}
		walk(root)
		const top = Math.max(...boxes.map((b) => b.top))
		const bottom = Math.min(...boxes.map((b) => b.bottom))
		return { ok: boxes.length > 0 && top < bottom, boxes }
	}, sel)
}

async function expectOneLine(page, sel, what) {
	const r = await oneLine(page, sel)
	expect(r.ok, `${page.e2eLabel}: ${what} in one line`, r)
}

const text = async (loc) => ((await loc.innerText().catch(() => '')) || '').replace(/\s+/g, ' ').trim()

export async function deskbar(world) {
	// ── a live quiz ────────────────────────────────────────────────────────
	const { code, polls } = await world.room('quiz', 'E2E deskbar', QUIZ)
	const phones = []
	for (const name of ['Ada', 'Ben']) {
		const p = new ApiPhone(code)
		await p.req('GET', '/state')
		await p.join(name)
		phones.push(p)
	}
	let stop = false
	const loop = (async () => {
		while (!stop) {
			await Promise.all(phones.map((p) => p.req('GET', '/state').catch(() => {})))
			await sleep(1300)
		}
	})()

	try {
		const desk = await world.page('laptop', 'light', { moderator: true, label: 'desk' })
		await desk.goto(APP + '/room/' + code)
		await desk.getByRole('button', { name: 'Start presenting' }).click()
		await closeJoinPanel(desk)

		// Header: position · type · state in words · time pill · connected · join with the code.
		await until(async () => (await text(desk.locator('.mod-conn'))) === '2 connected', 'header: 2 connected', 20000)
		expectEqual(await text(desk.locator('.mod-pos')), 'Question 1 of 2', 'header: position')
		expectEqual(await text(desk.locator('.mod-type')), 'Multiple choice', 'header: type')
		expectEqual(await text(desk.locator('.mod-state')), 'Answers coming in', 'header: state in words')
		const clock = await text(desk.locator('.mod-timer-v'))
		expect(/^(2:00|1:[0-5]\d)$/.test(clock), 'header: the time pill shows m:ss of a 120 s question', clock)
		expect(await desk.locator('.mod-timer').evaluate((el) => el.scrollWidth <= el.clientWidth + 1), 'the time pill does not overflow')
		expectEqual(await desk.locator('.mod-timer').getAttribute('role'), 'timer', 'the time pill is a timer')
		const join = await text(desk.locator('.mod-join'))
		expect(join.startsWith('Join · ') && join.replace(/[\s·]/g, '').toUpperCase().endsWith(code.toUpperCase()), 'header: "Join · CODE"', join)
		expectEqual(await desk.locator('.mod-here, .mod-code, .mod-cd').count(), 0, 'no separate code, "here" chip or ring in the header')

		// An audience question waits for "Release": a secondary button.
		await phones[0].req('POST', '/questions', { text: 'Why is Jupiter so big?', name: '' })
		await until(() => desk.locator('.qa-desk').getByRole('button', { name: 'Release' }).isVisible(), 'the desk offers "Release"', 15000)

		// One filled button; "Next" beside it while the question runs; the sentence says what it does.
		await expectOneFilled(desk, 'question open, an audience question to release')
		expect(await desk.locator('.mod-next').isVisible(), '"Next" beside the main button while the question runs')
		expectEqual(await desk.locator('.mod-next').getAttribute('aria-label'), 'Next without revealing', '"Next" says it skips the reveal')
		expectEqual(await text(desk.locator('.mod-say')), 'Reveal shows the solution and distribution on the projector.', 'the sentence of "Reveal"')
		await phones[0].req('POST', '/vote', { pollId: polls[0].id, value: polls[0].options[1].id })
		await until(async () => (await text(desk.locator('.mod-meter'))) === '1 of 2 answered', 'the counter: 1 of 2 answered')
		expectEqual(await desk.locator('.mod-meter-dots i').count(), 2, 'one dot per connected phone')
		await expectOneLine(desk, '.mod-top', 'header')
		await expectOneLine(desk, '.mod-bar', 'control bar')

		// Reactions: a fixed grid of six, none cut.
		const rx = await desk.evaluate(() => {
			const list = document.querySelector('.rx-desk .rd-list')
			const lr = list.getBoundingClientRect()
			const items = [...list.querySelectorAll('.rd-item')].map((el) => {
				const r = el.getBoundingClientRect()
				return { inside: r.left >= lr.left - 0.5 && r.right <= lr.right + 0.5, fits: el.scrollWidth <= el.clientWidth + 1, top: Math.round(r.top) }
			})
			return { n: items.length, ok: items.every((i) => i.inside && i.fits), rows: new Set(items.map((i) => i.top)).size }
		})
		expect(rx.n === 6 && rx.ok && rx.rows === 1, 'the desk shows six reactions in one row of a grid, none cut (1366)', rx)

		// Reveal: state "Revealed", no pill, no "Next" beside the main button, the sentence names what is next.
		await primary(desk, 'Reveal')
		await until(async () => (await text(desk.locator('.mod-state'))) === 'Revealed', 'header: Revealed')
		expectEqual(await desk.locator('.mod-timer').count(), 0, 'no time pill after the reveal')
		expectEqual(await desk.locator('.mod-next').count(), 0, 'no "Next" beside "Next question"')
		expectEqual(await text(desk.locator('.mod-say')), 'Up next: Capital of Germany?', 'the sentence names the next question')
		await expectOneFilled(desk, 'revealed')

		// Free text: one row per answer, the grading as a choice, the eye to hide.
		await primary(desk, 'Next question')
		await until(async () => (await text(desk.locator('.mod-pos'))) === 'Question 2 of 2', 'the free-text question runs')
		await phones[0].req('POST', '/vote', { pollId: polls[1].id, value: 'Berlln' })
		await phones[1].req('POST', '/vote', { pollId: polls[1].id, value: 'Hamburg' })
		const row = (t) => desk.locator('.text-grading .tg-row').filter({ hasText: t })
		await until(() => row('Hamburg').isVisible(), 'the desk lists the answers', 15000)
		expectEqual(await text(desk.locator('.mod-say')), 'Reveal shows the accepted answers on the projector. Grading works afterwards too.', 'the sentence of a free text')
		const correct = row('Berlln').getByRole('radio', { name: 'Correct' })
		expectEqual(await correct.getAttribute('aria-checked'), 'false', 'an open answer has nothing chosen')
		expectEqual(await row('Berlln').getByRole('radiogroup').getAttribute('aria-label'), 'Grading for Berlln', 'the choice names its answer')
		await correct.click()
		await until(async () => (await correct.getAttribute('aria-checked')) === 'true', '"Correct" is chosen')
		await until(async () => ((await api('GET', '/' + code + '/polls/' + polls[1].id + '/results')).answers || []).some((a) => a.sample === 'Berlln' && a.status === 'accepted'), 'the server counts Berlln as correct')
		const hide = row('Hamburg').getByRole('button', { name: 'Hide: Hamburg' })
		expectEqual(await hide.getAttribute('aria-pressed'), 'false', 'the eye is not pressed while the answer shows')
		await hide.click()
		const show = row('Hamburg').getByRole('button', { name: 'Show: Hamburg' })
		await until(async () => (await show.getAttribute('aria-pressed').catch(() => '')) === 'true', 'the eye is pressed once hidden')
		await until(async () => ((await api('GET', '/' + code + '/polls/' + polls[1].id + '/results')).moderation?.items || []).some((i) => i.label === 'Hamburg' && i.state === 'hidden'), 'the server keeps Hamburg off the projector')
		for (const t of ['Berlln', 'Hamburg']) {
			const h = await row(t).evaluate((el) => el.getBoundingClientRect().height)
			expect(h <= 110, `the row of "${t}" uses at most two lines in the side panel (1366)`, h)
		}

		// Correct and Wrong: compact on the laptop (fine pointer), finger-sized with room between them on a touch tablet.
		const gradeBoxes = (r) => r.getByRole('radiogroup').evaluate((g) => {
			const [a, b] = [...g.querySelectorAll('[role="radio"]')].map((e) => e.getBoundingClientRect())
			return { h: Math.min(a.height, b.height), gap: b.left - a.right }
		})
		const lap = await gradeBoxes(row('Berlln'))
		expect(lap.h < 43 && lap.gap < 8, 'the grading on the laptop stays compact (1366, fine pointer)', lap)
		const tab = await world.page({ ...screenDevice({ width: 820, height: 1180 }), hasTouch: true }, 'light', { moderator: true, label: 'desk tablet touch' })
		await tab.goto(APP + '/room/' + code)
		await until(() => tab.locator('.mod-live').isVisible(), 'tablet: live view')
		await closeJoinPanel(tab)
		const tabRow = tab.locator('.text-grading .tg-row').filter({ hasText: 'Berlln' })
		await until(() => tabRow.isVisible(), 'tablet: the desk lists the answers', 15000)
		const touch = await gradeBoxes(tabRow)
		expect(touch.h >= 43.5 && touch.gap >= 7.5, 'tablet with touch (820): Correct and Wrong at least 44 px high, at least 8 px apart', touch)
		await tab.context().close()
		await expectOneFilled(desk, 'free text graded, one hidden, an audience question to release')

		// The connection goes: one failed poll says nothing, the second shows the band and disables the main button.
		let failed = 0
		await desk.route('**/polls/*/results*', (route) => { failed++; return route.abort() })
		const band = desk.getByRole('alert').filter({ hasText: 'No connection for' })
		await until(() => band.isVisible(), 'the desk says "No connection"', 20000)
		expect(failed >= 2, 'not after one missed poll', failed)
		const main = desk.locator('.mod-primary')
		expect(await main.isDisabled(), 'the main button is disabled while offline')
		const said = await main.getAttribute('aria-describedby')
		expectEqual(await text(desk.locator('#' + said)), 'Reveal works again once the connection is back.', 'the main button says why')
		await desk.unroute('**/polls/*/results*')
		await band.getByRole('button', { name: 'Reconnect now' }).click()
		await until(async () => !(await band.isVisible()), 'the band goes once the connection is back', 10000)
		await until(() => desk.getByRole('status').filter({ hasText: 'Connected again' }).isVisible(), '"Connected again"', 5000)
		expect(await main.isEnabled(), 'the main button works again')

		// Reveal; the hidden answer stays off the preview.
		await primary(desk, 'Reveal')
		await sleep(2500)
		const preview = await desk.evaluate(() => document.querySelector('.mod-frame').contentDocument.body.innerText)
		expect(!preview.includes('Hamburg') && preview.includes('Berlln'), 'the preview shows the graded answer and not the hidden one', preview.slice(0, 300))

		// Final standings: "Quiz finished", still one filled button.
		await primary(desk, 'Show final standings')
		await until(async () => (await text(desk.locator('.mod-state'))) === 'Quiz finished', 'header: Quiz finished')
		await expectOneFilled(desk, 'final standings')
		expect(desk.e2eErrors.length === 0, 'no script errors on the desk', desk.e2eErrors)
	} finally {
		stop = true
		await loop
	}

	// ── a poll ─────────────────────────────────────────────────────────────
	const poll = await world.room('poll', 'E2E deskbar poll', POLL)
	const pd = await world.page('laptop', 'dark', { moderator: true, label: 'desk poll' })
	await pd.goto(APP + '/room/' + poll.code)
	await pd.getByRole('button', { name: 'Start presenting' }).click()
	await closeJoinPanel(pd)
	await until(async () => (await text(pd.locator('.mod-say'))) === 'Reveal closes voting; the result stays on the projector.', 'the sentence of a poll question')
	await expectOneFilled(pd, 'poll question open')
	await primary(pd, 'Reveal')
	await expectOneFilled(pd, 'poll question revealed')
	await primary(pd, 'Next question')
	const ph = new ApiPhone(poll.code)
	await ph.req('GET', '/state')
	await ph.req('POST', '/vote', { pollId: poll.polls[1].id, value: 'sunny' })
	await until(() => pd.locator('.answer-filter').getByRole('button', { name: /Hide/ }).first().isVisible(), 'the word list offers "Hide"', 15000)
	expectEqual(await text(pd.locator('.mod-say')), 'Reveal ends the input; the cloud stays on the projector.', 'the sentence of a word cloud')
	await expectOneFilled(pd, 'word cloud open')
	await pd.context().close()

	// ── the four sizes, light and dark: a quiz with a long title ──────────
	const big = await world.room('quiz', LONG_TITLE, [QUIZ[0]])
	// Every chip the header can carry at once: practice run, reveal at the end, joining locked.
	await api('POST', '/' + big.code + '/practice', { on: true })
	await api('POST', '/' + big.code + '/reveal', { on: true })
	await api('POST', '/' + big.code + '/pace', { action: 'lockJoins' })
	const starter = await world.page('laptop', 'light', { moderator: true, label: 'desk start' })
	await starter.goto(APP + '/room/' + big.code)
	await starter.getByRole('button', { name: 'Start presenting' }).click()
	await starter.context().close()
	for (const scheme of ['light', 'dark']) {
		for (const size of SIZES) {
			const phone = size.width < 760
			const dev = phone ? { ...screenDevice(size), hasTouch: true, isMobile: true } : screenDevice(size)
			const p = await world.page(dev, scheme, { moderator: true, label: `desk ${size.width} ${scheme}` })
			await p.goto(APP + '/room/' + big.code)
			await until(() => p.locator('.mod-live').isVisible(), `${p.e2eLabel}: live view`)
			await closeJoinPanel(p)
			await until(() => p.locator('.mod-timer').isVisible(), `${p.e2eLabel}: the time pill`)
			await expectLayout(p, '.mod-live', p.e2eLabel)
			await expectOneLine(p, '.mod-top', 'header')
			const head = await p.evaluate(() => {
				const top = document.querySelector('.mod-top')
				const inside = (el) => { const r = el && el.getBoundingClientRect(); return !!r && r.width > 0 && r.left >= -0.5 && r.right <= innerWidth + 0.5 }
				return { fits: top.scrollWidth <= top.clientWidth + 1, join: inside(top.querySelector('.mod-join')), menu: inside([...top.querySelectorAll('button')].pop()), practice: !!top.querySelector('.mod-practice') }
			})
			expect(head.fits && head.join && head.menu && head.practice, `${p.e2eLabel}: with every chip the header stays inside, Join and the menu wholly on screen`, head)
			await expectOneLine(p, phone ? '.mod-bar-btns' : '.mod-bar', phone ? 'the buttons of the bar' : 'control bar')
			await expectOneFilled(p, 'question open')
			const room = p.locator('.mod-room')
			if (await room.isVisible()) {
				const t = await room.evaluate((el) => ({ cut: el.scrollWidth > el.clientWidth + 1, ellipsis: getComputedStyle(el).textOverflow === 'ellipsis', lines: Math.round(el.getBoundingClientRect().height / (parseFloat(getComputedStyle(el).lineHeight) || parseFloat(getComputedStyle(el).fontSize) * 1.4)) }))
				expect(t.ellipsis && t.lines <= 1, `${p.e2eLabel}: the long title stays one line, cut with an ellipsis where it does not fit`, t)
			}
			if (phone) {
				const small = await p.evaluate(() => [...document.querySelectorAll('.mod-top button, .mod-bar button')]
					.map((b) => ({ t: b.getAttribute('aria-label') || b.textContent.trim(), h: b.getBoundingClientRect().height, w: b.getBoundingClientRect().width }))
					.filter((b) => b.h > 0 && (b.h < 43.5 || b.w < 43.5)))
				expect(small.length === 0, `${p.e2eLabel}: every button at least 44 px`, small)
				expect(!(await text(p.locator('.mod-top'))).replace(/\s/g, '').toUpperCase().includes(big.code.toUpperCase()), `${p.e2eLabel}: the code is not in the phone header's text`)
				expectEqual(await p.locator('.mod-join').getAttribute('aria-expanded'), 'false', `${p.e2eLabel}: the join button is there`)
			}
			await p.context().close()
		}
	}
}
deskbar.limit = 300
