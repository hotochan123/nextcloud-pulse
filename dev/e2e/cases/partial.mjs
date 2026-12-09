// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// partial: the quiz switch "Partial credit" (STRESS.md S8.8). The desk (laptop, light) shows the switch in the
// composer of a multiple-answer, ordering and matching question, not of a single choice; unticking it and saving
// takes it off the stored solution, ticking it again puts it back. Live: a phone (390×844, dark, touch) ticks two
// of the three right answers and after the reveal says "Partly right – 67 %" with its points, inside the screen.
// A matching of eight long pairs with 400 demo votes, revealed: the projector (1280×720 and 1920×1080, light and
// dark) shows "<n> right · <n> partly right – average <n> %" under the result, everything on the stage. Self-paced:
// a phone (390×844, light) gets the band "Partly right – 67 %" with its points and data-verdict "partial".

import { APP, api, expect, expectLayout, screenDevice, until } from '../lib/harness.mjs'
import { expectEqual, pickName, press } from '../lib/flows.mjs'
import { CASES } from '../stress/catalog.mjs'

const MULTI = { type: 'multi', question: 'Which of these are planets?', options: ['Mars', 'Venus', 'Earth', 'Moon', 'Sun'], correctIndexes: [0, 1, 2], partialCredit: true, timeLimit: 60 }
const CHOICE = { type: 'choice', question: 'Largest planet?', options: ['Jupiter', 'Mars'], correctIndex: 0, timeLimit: 30 }
const RANK = { type: 'rank', question: 'Inner planets from the sun', options: ['Mercury', 'Venus', 'Earth', 'Mars'], partialCredit: true, timeLimit: 30 }
const S83 = CASES.find((c) => c.id === 'S8.3')
const MATCH8 = { ...S83.q, question: S83.q.question + ' (partial credit)', partialCredit: true, timeLimit: 60 }
const CREDIT = /^\d+ right · \d+ partly right – average \d+ %$/

/** Ticks the options with these labels and sends. */
async function tick(page, labels) {
	for (const label of labels) {
		const btn = page.locator('.choices .choice').filter({ has: page.locator('.choice-label', { hasText: new RegExp('^' + label + '$') }) })
		await until(() => btn.isEnabled(), `"${label}" can be tapped`, 5000, 100)
		await press(btn)
	}
	await press(page.locator('.h-submit .submit-btn'))
}

const partOf = async (code, pollId) => ((await api('GET', '/' + code)).polls.find((p) => p.id === pollId).answerKey || {}).partial === true

async function composerSwitch(desk, code, polls) {
	await desk.goto(APP + '/room/' + code)
	await desk.locator('.deck-q').first().waitFor()
	const sw = desk.locator('[data-partial-credit]')
	for (const [q, want] of [[MULTI, true], [RANK, true], [CHOICE, false]]) {
		await press(desk.locator('.deck-q').filter({ hasText: q.question }))
		await desk.locator('.composer-actions').waitFor()
		expectEqual(await sw.count(), want ? 1 : 0, `composer of "${q.question}": the switch ${want ? 'shows' : 'is absent'}`)
		if (want) expect(await sw.isChecked(), `composer of "${q.question}": the switch is on`)
		await press(desk.locator('.composer-actions').getByRole('button', { name: 'Cancel' }))
	}
	await expectLayout(desk, '.pulse-mod', 'desk deck with partial credit')
	const multiId = polls[0].id
	await press(desk.locator('.deck-q').filter({ hasText: MULTI.question }))
	await sw.uncheck()
	await press(desk.locator('.composer-actions').getByRole('button', { name: 'Save' }))
	await until(async () => !(await partOf(code, multiId)), 'unticked and saved: the solution has no partial credit')
	const row = desk.locator('.deck-item').filter({ hasText: MULTI.question })
	await until(async () => !(await row.innerText()).includes('partial credit'), 'the deck row no longer says "partial credit"')
	await press(desk.locator('.deck-q').filter({ hasText: MULTI.question }))
	await sw.check()
	await press(desk.locator('.composer-actions').getByRole('button', { name: 'Save' }))
	await until(() => partOf(code, multiId), 'ticked and saved: partial credit is back')
	await until(async () => (await row.innerText()).includes('partial credit'), 'the deck row says "partial credit"')
}

export async function partial(world) {
	const { code, polls } = await world.room('quiz', 'E2E partial credit', [MULTI, RANK, CHOICE, MATCH8])
	const desk = await world.page('laptop', 'light', { moderator: true, label: 'desk' })
	await composerSwitch(desk, code, polls)
	const multiId = polls[0].id
	const matchId = polls[3].id

	// Live: two of three right on a phone.
	const phone = await world.page('phone', 'dark', { label: 'phone' })
	await phone.goto(APP + '/s/' + code)
	await pickName(phone, 'Partly')
	await api('POST', `/${code}/current`, { pollId: multiId })
	await until(async () => (await phone.locator('h1.q').first().innerText().catch(() => '')).trim() === MULTI.question, 'the phone shows the question')
	await tick(phone, ['Mars', 'Venus'])
	await until(async () => (await phone.locator('.h-submit .band.is-ok, .h-submit .fix-bar').count()) > 0, 'the phone sent its answer')
	expectEqual(await phone.locator('.verdict').count(), 0, 'no verdict before the reveal')
	await api('POST', `/${code}/polls/${multiId}/lock`)
	const verdict = phone.locator('.verdict[data-verdict="partial"]')
	await until(() => verdict.isVisible(), 'the phone says partly right after the reveal')
	expectEqual((await verdict.locator('.verdict-text').innerText()).trim(), 'Partly right – 67 %', 'the phone verdict')
	expect(/^\+\d+$/.test((await verdict.locator('.verdict-points').innerText()).trim()), 'the phone shows its points', await verdict.innerText())
	await until(async () => CREDIT.test((await phone.locator('[data-credit]').innerText().catch(() => '')).trim()), 'the phone result shows the credit line')
	await expectLayout(phone, '.pulse-part', 'partly right on a phone', false, { text: true })

	// Projector: matching of eight long pairs, three-digit counts.
	await api('POST', `/${code}/current`, { pollId: matchId })
	for (let left = 400; left > 0; left -= 200) await api('POST', `/${code}/demo`, { count: Math.min(200, left) })
	await api('POST', `/${code}/polls/${matchId}/lock`)
	for (const [size, scheme] of [[{ width: 1280, height: 720 }, 'dark'], [{ width: 1920, height: 1080 }, 'light'], [{ width: 1280, height: 720 }, 'light'], [{ width: 1920, height: 1080 }, 'dark']]) {
		const p = await world.page(screenDevice(size), scheme, { label: `projector-${size.width}-${scheme}` })
		await p.goto(APP + '/screen/' + code)
		const line = p.locator('.scr [data-credit]')
		await until(async () => CREDIT.test((await line.innerText().catch(() => '')).trim()), `${p.e2eLabel}: the credit line shows`)
		const text = (await line.innerText()).trim()
		expect(/^\d{1,3} right · \d{3} partly right/.test(text) || /^\d{3} right/.test(text), `${p.e2eLabel}: counts of 400 answers`, text)
		await expectLayout(p, '.scr', `partial credit on the projector ${size.width}×${size.height} ${scheme}`, true)
	}

	// Self-paced: the band says partly right.
	const self = await world.room('quiz', 'E2E partial credit self-paced', [MULTI])
	await api('POST', `/${self.code}/pace`, { action: 'set', pace: 'self' })
	await api('POST', `/${self.code}/pace`, { action: 'open' })
	const racer = await world.page('phone', 'light', { label: 'racer' })
	await racer.goto(APP + '/s/' + self.code)
	await pickName(racer, 'Racer')
	await press(racer.getByRole('button', { name: 'Start quiz' }))
	await until(async () => (await racer.locator('h1.q').first().innerText().catch(() => '')).trim() === MULTI.question, 'the racer shows the question')
	await tick(racer, ['Mars', 'Earth', 'Moon'])
	const band = racer.locator('.pace-verdict[data-verdict="partial"]')
	await until(() => band.isVisible(), 'the racer gets the partial verdict', 25000)
	expect((await band.innerText()).includes('Partly right – 33 %'), 'the band says partly right', await band.innerText())
	expect(await band.locator('.pace-points').isVisible(), 'the band shows the points')
	await expectLayout(racer, '.pulse-part', 'partly right at own pace', false, { text: true })
}
