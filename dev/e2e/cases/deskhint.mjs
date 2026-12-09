// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// deskhint: the desk's hint on many ❓ and 🐢 in a live poll. Four phones on 🐢 show no strip on the desk (laptop
// light), the fifth shows "🐢 5 people would like you to slow down" at the top; the projector (1920×1080) never shows
// a hint and its state holds none; one phone taking back hides the strip, a fifth again shows it; "OK" hides it until
// a sixth phone joins in; five phones on ❓ add a second strip. Catalog case S13.1: both strips with three-digit counts
// (the desk's answer rewritten in the browser) on a 1280×720 laptop (light), a tablet (dark) and a 390 px phone
// (dark) stay inside the desk, "OK" has 44 px on touch. The desk speaks the account's language, not the browser's.

import { APP, ApiPhone, expect, expectLayout, until } from '../lib/harness.mjs'
import { closeJoinPanel, expectEqual } from '../lib/flows.mjs'
import { DESK_HINT_STRESS } from '../stress/catalog.mjs'

const Q1 = { type: 'choice', question: 'How is the pace?', options: ['Fine', 'Too fast'] }

const strip = (page, kind) => page.locator(`.mod-alerts .rx-hint[data-kind="${kind}"]`)
const stripCount = (page) => page.locator('.rx-hint').count()

async function phoneOn(code, kind) {
	const p = new ApiPhone(code)
	await p.req('GET', '/state')
	await p.req('POST', '/react', { kind, on: true })
	return p
}

/** The desk's reaction answers carry three-digit counts on both hint kinds (and come fresh each time). */
async function bigHints(page) {
	await page.route('**/api/1.0/rooms/*/reactions*', async (route) => {
		const url = new URL(route.request().url())
		url.searchParams.delete('v')
		const res = await route.fetch({ url: url.toString() })
		const body = await res.json().catch(() => null)
		if (!body || typeof body !== 'object') return route.fulfill({ response: res })
		body.hints = DESK_HINT_STRESS
		await route.fulfill({ response: res, json: body })
	})
}

export async function deskhint(world) {
	const { code } = await world.room('poll', 'E2E desk hint', [Q1])
	const desk = await world.page('laptop', 'light', { moderator: true, label: 'desk' })
	const screen = await world.page('projector', 'light', { label: 'projector' })
	await desk.goto(APP + '/room/' + code)
	await screen.goto(APP + '/screen/' + code)
	await desk.getByRole('button', { name: 'Start presenting' }).click()
	await closeJoinPanel(desk)
	await until(() => desk.locator('.rx-desk').isVisible(), 'the desk shows the reactions')

	// Four people: no strip. The fifth: a strip at the top.
	const slow = []
	for (let i = 0; i < 4; i++) slow.push(await phoneOn(code, 'slower'))
	await until(async () => (await desk.locator('.rx-desk .rd-item[data-kind="slower"] .rd-count').innerText()) === '4', 'the desk counts four')
	await desk.waitForTimeout(3500)
	expectEqual(await stripCount(desk), 0, 'four people: no strip')
	slow.push(await phoneOn(code, 'slower'))
	await until(() => strip(desk, 'slower').isVisible(), 'five people: the strip', 10000)
	expectEqual(await strip(desk, 'slower').innerText().then((s) => s.replace(/\s+/g, ' ').trim()), '🐢 5 people would like you to slow down OK', 'the strip text')
	const head = await desk.locator('.mod-top').boundingBox()
	const box = await strip(desk, 'slower').boundingBox()
	expect(head && box && box.y >= head.y + head.height - 1 && box.y <= head.y + head.height + 80, 'the strip sits right below the desk header', { head, box })
	await expectLayout(desk, '.pulse-mod', 'a desk hint (laptop light)')

	// Never on the projector: no strip, no text, nothing in its state.
	expectEqual(await screen.locator('.rx-hint').count(), 0, 'no strip on the projector')
	expectEqual(await screen.getByText('would like you to slow down').count(), 0, 'no hint text on the projector')
	const state = await screen.evaluate((u) => fetch(u, { headers: { 'X-Requested-With': 'XMLHttpRequest' } }).then((r) => r.text()), APP + '/s/' + code + '/state?spectate=1').catch(() => '')
	expect(!state.includes('hints'), 'the projector state holds no hints', state.slice(0, 300))

	// One takes it back: the strip goes by itself; five again: it is back.
	await slow[0].req('POST', '/react', { kind: 'slower', on: false })
	await until(async () => (await stripCount(desk)) === 0, 'below five: the strip goes', 10000)
	await slow[0].req('POST', '/react', { kind: 'slower', on: true })
	await until(() => strip(desk, 'slower').isVisible(), 'five again: the strip is back', 10000)

	// "OK" hides it until more people join in.
	await strip(desk, 'slower').getByRole('button', { name: 'OK, hide this hint' }).click()
	await until(async () => (await stripCount(desk)) === 0, 'OK hides the strip')
	await desk.waitForTimeout(3500)
	expectEqual(await stripCount(desk), 0, 'still five: stays hidden')
	slow.push(await phoneOn(code, 'slower'))
	await until(() => strip(desk, 'slower').isVisible(), 'a sixth person: the strip is back', 10000)
	expect((await strip(desk, 'slower').innerText()).includes('6 people'), 'the strip counts six')

	// Five on ❓: a second strip, ❓ first.
	for (let i = 0; i < 5; i++) await phoneOn(code, 'question')
	await until(async () => (await stripCount(desk)) === 2, 'two strips', 10000)
	expectEqual(await desk.locator('.rx-hint').evaluateAll((els) => els.map((e) => e.dataset.kind)), ['question', 'slower'], 'order of the strips')
	expect((await strip(desk, 'question').innerText()).includes('5 people have a question'), 'the question strip text')
	await expectLayout(desk, '.pulse-mod', 'two desk hints (laptop light)')
	expectEqual(await screen.locator('.rx-hint').count(), 0, 'still no strip on the projector')

	// S13.1: three-digit counts on both strips, three sizes.
	const sizes = [
		[{ viewport: { width: 1280, height: 720 } }, 'light', { moderator: true, label: 'desk-720' }],
		['tablet', 'dark', { moderator: true, label: 'desk-tablet' }],
		['phone', 'dark', { moderator: true, label: 'desk-phone' }],
	]
	for (const [device, scheme, opts] of sizes) {
		const p = await world.page(device, scheme, opts)
		await bigHints(p)
		await p.goto(APP + '/room/' + code)
		await until(async () => (await stripCount(p)) === 2, `${opts.label}: two strips`, 15000)
		await expectLayout(p, '.pulse-mod', 'S13.1 two hints with three-digit counts')
		if (device === 'tablet' || device === 'phone') {
			const ok = await p.locator('.rx-hint-ok').first().boundingBox()
			expect(ok && ok.height >= 43.5 && ok.width >= 43.5, `${opts.label}: OK below 44 px`, ok)
		}
		// the main action stays reachable below the strips
		const main = p.locator('.mod-bar').first()
		if (await main.count()) {
			await main.scrollIntoViewIfNeeded()
			expect(await main.isVisible(), `${opts.label}: the action bar stays visible`)
		}
	}
}
deskhint.limit = 240
