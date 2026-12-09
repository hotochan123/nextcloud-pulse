// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// reactions: live reactions on phone, projector and desk. In a live poll the phone (390×844 dark, German, touch) and
// a 320×640 phone show the six reaction buttons (44 px, nothing scrolls sideways) in the lobby, on an open and a
// revealed question and in the tab "Questions"; each phone counts once per kind like a like: a tap presses the button
// (aria-pressed, a thicker border in light and dark) and the desk (laptop) counts one person, a second tap takes it back,
// a reload shows the pressed buttons again, a second phone makes it two; on the projector
// (1280×720 dark, 1920×1080 light) the emojis rise at places spread across the width, inside the window and without
// catching clicks, while the stage check stays green; "Reactions on projector" off keeps them off the projector while the desk counts on and says so, on
// brings them back; eleven quick taps lock the buttons with "Slow down a little.". A live quiz shows the bar only
// after joining, a self-paced quiz never.

import { APP, ApiPhone, api, expect, expectLayout, until } from '../lib/harness.mjs'
import { closeJoinPanel, expectEqual, pickName, press, primary, waitQuestion } from '../lib/flows.mjs'

const Q1 = { type: 'choice', question: 'How is the pace?', options: ['Fine', 'Too fast'] }
const KINDS = ['heart', 'like', 'question', 'slower', 'laugh', 'clap']

async function expectBar(page, what) {
	const btns = page.locator('.rx-bar .rx-btn')
	expectEqual(await btns.count(), 6, `${page.e2eLabel} ${what}: six buttons`)
	for (let i = 0; i < 6; i++) {
		const b = await btns.nth(i).boundingBox()
		expect(b && Math.min(b.width, b.height) >= 43.5, `${page.e2eLabel} ${what}: button below 44 px`, { i, b })
	}
	expectEqual(await btns.evaluateAll((els) => els.map((e) => e.dataset.kind)), KINDS, `${page.e2eLabel} ${what}: order`)
	await expectLayout(page, '.pulse-part', what)
}

/** The rising emojis lie inside the window (nothing past an edge); they may cross the stage. */
async function expectEmojisInside(page, what) {
	const bad = await page.evaluate(() => {
		const out = []
		for (const el of document.querySelectorAll('.scr-rx-emoji')) {
			const r = el.getBoundingClientRect()
			if (r.width < 1) continue
			if (r.left < -1 || r.top < -1 || r.right > innerWidth + 1 || r.bottom > innerHeight + 1) out.push(['outside the window', r.left, r.top, r.right, r.bottom])
		}
		return out
	})
	expectEqual(bad, [], `${page.e2eLabel} ${what}: emojis inside the window`)
}

/** Places across the width where emojis started (their left edges, in px). */
const emojiLefts = (page) => page.locator('.scr-rx-emoji').evaluateAll((els) => els.map((e) => e.getBoundingClientRect().left))

/** The layer takes no clicks: the element under an emoji's centre is never the emoji or its layer. */
async function expectNoClickCatch(page, what) {
	const hits = await page.evaluate(() => [...document.querySelectorAll('.scr-rx-emoji')].map((el) => {
		const r = el.getBoundingClientRect()
		const hit = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2)
		return hit ? hit.closest('.scr-rx') !== null : false
	}))
	expect(!hits.includes(true), `${page.e2eLabel} ${what}: the reaction layer takes no clicks`, hits)
}

/** The phone's button of a kind is shown pressed (aria-pressed and the thicker border) or not. */
async function expectPressed(page, kind, pressed, what) {
	const btn = page.locator(`.rx-bar .rx-btn[data-kind="${kind}"]`)
	await until(async () => (await btn.getAttribute('aria-pressed')) === String(pressed), `${page.e2eLabel} ${what}: ${kind} ${pressed ? 'pressed' : 'not pressed'}`)
	const look = await btn.evaluate((el) => {
		const cs = getComputedStyle(el)
		return { border: cs.borderTopWidth, color: cs.borderTopColor, bg: cs.backgroundColor }
	})
	expect(pressed ? look.border === '3px' : look.border === '2px', `${page.e2eLabel} ${what}: border of the ${pressed ? 'pressed' : 'free'} button`, look)
}

const deskCount = (desk, kind) => desk.locator(`.rx-desk .rd-item[data-kind="${kind}"] .rd-count`).innerText().then((s) => Number(s))

export async function reactions(world) {
	const { code, polls } = await world.room('poll', 'E2E reactions', [Q1])
	const desk = await world.page('laptop', 'light', { moderator: true, label: 'desk' })
	const big = await world.page('projector', 'light', { label: 'projector' })
	const small = await world.page({ viewport: { width: 1280, height: 720 } }, 'dark', { label: 'projector-720' })
	const phone = await world.page('phone', 'dark', { label: 'phone-de', locale: 'de-DE' })
	const narrow = await world.page({ viewport: { width: 320, height: 640 }, hasTouch: true, isMobile: true }, 'light', { label: 'phone-320' })
	await desk.goto(APP + '/room/' + code)
	await big.goto(APP + '/screen/' + code)
	await small.goto(APP + '/screen/' + code)
	await phone.goto(APP + '/s/' + code)
	await narrow.goto(APP + '/s/' + code)

	// Lobby: the bar is there already.
	await until(() => phone.locator('.rx-bar').isVisible(), 'the bar in the lobby')
	await expectBar(phone, 'lobby')
	await until(() => narrow.locator('.rx-bar').isVisible(), 'the bar at 320 px')
	await expectBar(narrow, 'lobby 320 px')
	expect(await phone.getByRole('button', { name: 'Bitte langsamer' }).isVisible(), 'German label of the turtle')

	await desk.getByRole('button', { name: 'Start presenting' }).click()
	await closeJoinPanel(desk)
	await waitQuestion(phone, Q1)
	await waitQuestion(narrow, Q1)
	await expectBar(phone, 'open question')
	await expectBar(narrow, 'open question 320 px')
	// the bar covers no answer: the answer view (scrolling options, submit bar) ends above it
	const app = await narrow.locator('.h-app').boundingBox()
	const bar = await narrow.locator('.rx-bar').boundingBox()
	expect(app && bar && app.y + app.height <= bar.y + 1, 'the bar covers no answer', { app, bar })

	// A tap counts on the desk and rises on the projector, beside the stage.
	await until(() => desk.locator('.rx-desk').isVisible(), 'the desk shows the reactions')
	expectEqual(await deskCount(desk, 'heart'), 0, 'no heart yet')
	await press(phone.locator('.rx-btn[data-kind="heart"]'))
	await until(async () => (await deskCount(desk, 'heart')) === 1, 'the desk counts the tap')
	await expectPressed(phone, 'heart', true, 'after a tap')
	await expectLayout(phone, '.pulse-part', 'a pressed reaction (dark)')
	// A second tap takes it back: one phone never counts more than once.
	await press(phone.locator('.rx-btn[data-kind="heart"]'))
	await until(async () => (await deskCount(desk, 'heart')) === 0, 'the desk drops the taken-back reaction')
	await expectPressed(phone, 'heart', false, 'after a second tap')
	await press(phone.locator('.rx-btn[data-kind="heart"]'))
	await until(async () => (await deskCount(desk, 'heart')) === 1, 'pressed again: one person')
	// A reload shows the own reactions pressed again.
	await phone.reload()
	await waitQuestion(phone, Q1)
	await expectPressed(phone, 'heart', true, 'after a reload')
	await expectPressed(phone, 'like', false, 'after a reload')
	// A second phone: two people.
	await press(narrow.locator('.rx-btn[data-kind="heart"]'))
	await until(async () => (await deskCount(desk, 'heart')) === 2, 'two phones, two people')
	await expectPressed(narrow, 'heart', true, '320 px (light)')
	await expectLayout(narrow, '.pulse-part', 'a pressed reaction at 320 px (light)')
	// A double tap on a slow connection (the first request held back 1.5 s) ends where
	// the phone shows it: not pressed, on the server as well, the desk unchanged.
	const likes0 = await deskCount(desk, 'like')
	let held = false
	await narrow.route('**/s/*/react', async (route) => {
		if (route.request().method() === 'POST' && !held) {
			held = true
			await new Promise((r) => setTimeout(r, 1500))
		}
		await route.continue()
	})
	await press(narrow.locator('.rx-btn[data-kind="like"]'))
	await press(narrow.locator('.rx-btn[data-kind="like"]'))
	await narrow.waitForTimeout(3000)
	await narrow.unroute('**/s/*/react')
	await expectPressed(narrow, 'like', false, 'after a slow double tap')
	const mine = await narrow.evaluate((u) => fetch(u, { headers: { 'X-Requested-With': 'XMLHttpRequest' } }).then((r) => r.json()), APP + '/s/' + code + '/react')
	expectEqual(mine.pressed, ['heart'], 'after a slow double tap: the server has like not pressed either')
	expectEqual(await deskCount(desk, 'like'), likes0, 'after a slow double tap: the desk count is unchanged')
	const helper = new ApiPhone(code)
	await helper.req('GET', '/state')
	for (const p of [big, small]) {
		await until(async () => {
			await helper.req('POST', '/react', { kind: 'clap' })
			return (await p.locator('.scr-rx-emoji').count()) > 0
		}, `${p.e2eLabel} an emoji rises`, 15000)
		await expectEmojisInside(p, 'open question')
		await expectNoClickCatch(p, 'open question')
		await expectLayout(p, '.scr', 'open question with reactions')
	}

	// Zoom 200 % (195 px): one "Reactions" button opens the six, so the question keeps its height.
	const zoom = await world.page('zoomPhone', 'dark', { label: 'phone-zoom' })
	await zoom.goto(APP + '/s/' + code)
	await waitQuestion(zoom, Q1)
	const toggle = zoom.locator('.rx-toggle')
	await until(() => toggle.isVisible(), 'the compact bar at 200 % zoom')
	expectEqual(await zoom.locator('.rx-btn').evaluateAll((els) => els.filter((e) => e.offsetParent).length), 0, 'closed: no reaction button shown')
	const tb = await toggle.boundingBox()
	expect(tb && tb.height >= 43.5, 'toggle below 44 px', tb)
	await expectLayout(zoom, '.pulse-part', 'compact bar closed')
	await press(toggle)
	await until(async () => (await zoom.locator('.rx-btn').evaluateAll((els) => els.filter((e) => e.offsetParent).length)) === 6, 'open: six buttons')
	await expectLayout(zoom, '.pulse-part', 'compact bar open')
	const before0 = await deskCount(desk, 'question')
	await press(zoom.locator('.rx-btn[data-kind="question"]'))
	await until(async () => (await deskCount(desk, 'question')) === before0 + 1, 'a tap from the open compact bar counts')

	// Revealed and in the tab "Questions": the bar stays.
	await primary(desk, 'Reveal')
	await until(() => phone.locator('.pulse-results').first().isVisible(), 'the phone shows the result', 15000)
	await expectBar(phone, 'revealed')
	await press(phone.getByRole('tab', { name: 'Fragen' }))
	await expectBar(phone, 'questions tab')
	await press(phone.locator('#qa-tab-question'))

	// Switched off: none on the projector, the desk counts on and says so.
	await desk.locator('.mod-top').getByRole('button', { name: 'More actions' }).click()
	await desk.getByRole('menu').getByRole('menuitemcheckbox', { name: 'Reactions on projector' }).click()
	if (await desk.getByRole('menu').isVisible()) await desk.keyboard.press('Escape')
	await until(async () => (await api('GET', '/' + code)).reactionsOnScreen === false, 'the switch is off')
	await until(() => desk.locator('.rx-desk').getByText('Not shown on the projector').isVisible(), 'the desk says so')
	await until(async () => (await big.locator('.scr-rx').count()) === 0, 'no reaction layer on the projector')
	const before = await deskCount(desk, 'like')
	const other = new ApiPhone(code)
	await other.req('GET', '/state')
	for (let i = 0; i < 3; i++) await other.req('POST', '/react', { kind: 'like' })
	// on, off, on: one person
	await until(async () => (await deskCount(desk, 'like')) === before + 1, 'the desk counts on')
	await big.waitForTimeout(2500)
	expectEqual(await big.locator('.scr-rx-emoji').count(), 0, 'no emoji while switched off')
	expectEqual(await small.locator('.scr-rx-emoji').count(), 0, 'no emoji while switched off (720)')

	// Switched on again: they rise again.
	await desk.locator('.mod-top').getByRole('button', { name: 'More actions' }).click()
	await desk.getByRole('menu').getByRole('menuitemcheckbox', { name: 'Reactions on projector' }).click()
	if (await desk.getByRole('menu').isVisible()) await desk.keyboard.press('Escape')
	await until(async () => (await api('GET', '/' + code)).reactionsOnScreen === true, 'the switch is on')
	await until(async () => (await desk.locator('.rx-desk').getByText('Not shown on the projector').count()) === 0, 'the desk note goes')
	const again = new ApiPhone(code)
	await again.req('GET', '/state')
	await until(async () => {
		await again.req('POST', '/react', { kind: 'laugh' })
		return (await big.locator('.scr-rx-emoji').count()) > 0
	}, 'emojis rise again', 15000)
	await expectEmojisInside(big, 'revealed')
	// A burst spreads across the width: at least two places more than a tenth of the width apart.
	const seen = []
	const width = await big.evaluate(() => innerWidth)
	await until(async () => {
		await again.req('POST', '/react', { kind: 'laugh' }).catch(() => {})
		seen.push(...await emojiLefts(big))
		return seen.length > 1 && Math.max(...seen) - Math.min(...seen) > width / 10
	}, 'emojis start at different places across the width', 15000)
	await expectEmojisInside(big, 'revealed, burst')
	await expectLayout(big, '.scr', 'revealed with reactions')

	// Eleven quick taps: the bar locks with a note.
	for (let i = 0; i < 11; i++) await narrow.locator('.rx-btn[data-kind="laugh"]').click({ force: true }).catch(() => {})
	await until(() => narrow.getByText('Slow down a little.').isVisible(), 'the note after too many taps')
	expect(await narrow.locator('.rx-btn').first().isDisabled(), 'the buttons are locked')
	await expectLayout(narrow, '.pulse-part', 'locked bar')
	await until(async () => !(await narrow.locator('.rx-btn').first().isDisabled()), 'the buttons unlock again', 8000)
	void polls

	// A live quiz: only after joining. A self-paced one: never.
	const quiz = await world.room('quiz', 'E2E reactions quiz', [{ type: 'choice', question: 'Quiz?', options: ['A', 'B'], correctIndex: 0, timeLimit: 60 }])
	const qp = await world.page('phone', 'light', { label: 'quiz-phone' })
	await qp.goto(APP + '/s/' + quiz.code)
	await qp.locator('.nick-input').waitFor()
	expectEqual(await qp.locator('.rx-bar').count(), 0, 'no bar before joining')
	await pickName(qp, 'Quinn')
	await until(() => qp.locator('.rx-bar').isVisible(), 'the bar after joining')
	const self = await world.room('quiz', 'E2E reactions self', [{ type: 'choice', question: 'Self?', options: ['A', 'B'], correctIndex: 0, timeLimit: 60 }])
	await api('POST', '/' + self.code + '/pace', { action: 'set', pace: 'self' })
	const sp = await world.page('phone', 'light', { label: 'self-phone' })
	await sp.goto(APP + '/s/' + self.code)
	await sp.locator('.nick-input').waitFor()
	await pickName(sp, 'Sam')
	await sp.waitForTimeout(1500)
	expectEqual(await sp.locator('.rx-bar').count(), 0, 'no bar in a self-paced quiz')
}
reactions.limit = 300
