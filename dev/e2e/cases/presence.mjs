// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// presence: one source for "N here" and the remaining time. A live quiz with a timed question and four API phones;
// two answer and keep polling, two go silent. While all four poll, the desk header, the desk's answer display, the
// projector preview inside the desk and a projector tab of its own all say 4; once the silent two are past the grace
// window (three poll intervals, 15 s) all of them say 2 together. The desk's countdown and the preview's, read in the
// same tick, are equal. A message to the preview from anywhere but the desk around it changes nothing. The live
// view at 1366, 1440, 820 and 390 px, light and dark: nothing scrolls sideways and header and preview agree.

import { APP, ApiPhone, expect, expectLayout, screenDevice, sleep, until } from '../lib/harness.mjs'
import { closeJoinPanel } from '../lib/flows.mjs'

const Q = { type: 'choice', question: 'Which planet is the largest?', options: ['Mars', 'Jupiter', 'Venus'], correctIndex: 1, timeLimit: 300 }

const num = (s) => Number(((s || '').match(/\d+/) || [])[0])
// The counter of the desk's bar, "<answered> of <connected> answered": its second number.
const ref = (s) => Number(((s || '').match(/\d+/g) || [])[1])
// The desk's time pill m:ss in seconds.
const secs = (s) => { const m = (s || '').match(/(\d+):(\d\d)/); return m ? Number(m[1]) * 60 + Number(m[2]) : NaN }

// Every number the desk page shows for the presence, read in one go: header chip, the desk's answer display, and
// inside the preview iframe its answer display (same origin, so the desk can read it).
async function counts(desk) {
	return desk.evaluate(() => {
		const text = (root, sel) => (root && root.querySelector(sel) ? root.querySelector(sel).textContent : '')
		const frame = document.querySelector('.mod-frame')
		const doc = frame && frame.contentDocument
		return { header: text(document, '.mod-conn'), intake: text(document, '.mod-meter-txt'), preview: text(doc, '.intake-ref') }
	})
}

async function expectAll(desk, n, what) {
	await until(async () => {
		const c = await counts(desk)
		return num(c.header) === n && ref(c.intake) === n && num(c.preview) === n
	}, `${desk.e2eLabel}: header, answer display and preview all say ${n} (${what})`, 30000, 250)
}

export async function presence(world) {
	const { code, polls } = await world.room('quiz', 'E2E presence', [Q])
	const phones = []
	for (const name of ['Ada', 'Ben', 'Cleo', 'Dan']) {
		const p = new ApiPhone(code)
		await p.join(name)
		await p.req('GET', '/state')
		phones.push(p)
	}
	// The phones poll like a phone with a question on screen (1.3 s); a silent one stops.
	const alive = new Set(phones)
	let stop = false
	const loop = (async () => {
		while (!stop) {
			await Promise.all([...alive].map((p) => p.req('GET', '/state').catch(() => {})))
			await sleep(1300)
		}
	})()

	try {
		const desk = await world.page('laptop', 'light', { moderator: true, label: 'desk' })
		const beamer = await world.page('projector', 'light', { label: 'projector' })
		await desk.goto(APP + '/room/' + code)
		await desk.getByRole('button', { name: 'Start presenting' }).click()
		await closeJoinPanel(desk)
		await beamer.goto(APP + '/screen/' + code)

		await expectAll(desk, 4, 'all four phones poll')
		await until(async () => num(await beamer.locator('.intake-ref').innerText().catch(() => '')) === 4, 'projector tab: of 4 here')

		// Two answer and stay, two go silent.
		for (const p of phones.slice(0, 2)) await p.req('POST', '/vote', { pollId: polls[0].id, value: polls[0].options[1].id })
		alive.delete(phones[2])
		alive.delete(phones[3])
		const silentAt = Date.now()
		await expectAll(desk, 2, 'two phones silent past the grace window')
		expect(Date.now() - silentAt >= 14000, 'the silent phones counted for the grace window first', Date.now() - silentAt)
		await until(async () => num(await beamer.locator('.intake-ref').innerText().catch(() => '')) === 2, 'projector tab: of 2 here', 15000)

		// The countdown: desk and preview read in the same tick show the same second.
		for (let i = 0; i < 5; i++) {
			const t = await desk.evaluate(() => {
				const doc = document.querySelector('.mod-frame').contentDocument
				return { desk: document.querySelector('.mod-timer-v')?.textContent, preview: doc.querySelector('.scr-cd .cdr-num')?.textContent }
			})
			expect(t.desk && secs(t.desk) === Number(t.preview), `countdown sample ${i + 1}: desk and preview show the same second`, t)
			await sleep(700)
		}

		// Messages from anywhere else: the preview itself (not its parent) and the desk with another room's code.
		const frame = desk.frame({ url: /\/screen\// })
		await frame.evaluate(() => {
			window.e2eSeen = []
			new MutationObserver(() => {
				const ref = document.querySelector('.intake-ref')
				if (ref) window.e2eSeen.push(ref.textContent)
			}).observe(document.body, { subtree: true, childList: true, characterData: true })
		})
		await frame.evaluate(({ code, pollId }) => window.postMessage({ type: 'pulse:desk-feed', code, present: 999, pollId, remaining: 5 }, location.origin), { code, pollId: polls[0].id })
		await desk.evaluate(({ pollId }) => document.querySelector('.mod-frame').contentWindow.postMessage({ type: 'pulse:desk-feed', code: 'ZZZZZZ', present: 777, pollId, remaining: 5 }, location.origin), { pollId: polls[0].id })
		await sleep(1500)
		const seen = await frame.evaluate(() => window.e2eSeen)
		expect(!seen.some((s) => /999|777/.test(s)), 'the preview ignores messages that are not from the desk around it', seen)
		expect(num((await counts(desk)).preview) === 2, 'the preview still says 2')

		// The live view at the sizes of the hand-off, light and dark.
		for (const scheme of ['light', 'dark']) {
			for (const size of [{ width: 1366, height: 768 }, { width: 1440, height: 900 }, { width: 820, height: 1180 }, { width: 390, height: 844 }]) {
				const dev = size.width < 760 ? { ...screenDevice(size), hasTouch: true, isMobile: true } : screenDevice(size)
				const p = await world.page(dev, scheme, { moderator: true, label: `desk ${size.width} ${scheme}` })
				await p.goto(APP + '/room/' + code)
				await until(() => p.locator('.mod-live').isVisible(), `${p.e2eLabel}: live view`)
				await closeJoinPanel(p)
				await until(async () => {
					const c = await counts(p)
					return num(c.header) === 2 && (c.preview === '' || num(c.preview) === 2)
				}, `${p.e2eLabel}: header and preview say 2`, 20000)
				await expectLayout(p, '.mod-live', p.e2eLabel)
				await p.context().close()
			}
		}
	} finally {
		stop = true
		await loop
	}
}
