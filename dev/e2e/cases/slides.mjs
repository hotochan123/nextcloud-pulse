// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// slides: a live quiz with a slide between two questions (question → slide → question). While the slide runs,
// the phone says "Watch the screen" with no answer field, the projector and the PowerPoint embed (?embed=1) show
// heading and text, the desk offers "Next question" and no "Reveal" or answer counter, and a vote sent to the slide is refused.
// After the slide the second question runs as usual; the summary and the final standings count the two questions
// only. A practice run with "Reveal at the end" whose deck ends on a slide still offers "Reveal" there and releases
// the solutions.

import { APP, ApiPhone, api, expect, expectLayout, screenDevice, until } from '../lib/harness.mjs'
import { answer, closeJoinPanel, pickName, primary, waitQuestion } from '../lib/flows.mjs'

const Q1 = { type: 'choice', question: 'Capital of France?', options: ['Berlin', 'Paris', 'Rome'], correctIndex: 1, timeLimit: 60 }
const SLIDE = { type: 'slide', question: 'Coffee break', text: 'Back at 10:30\nRoom 2 <b>not bold</b>' }
const Q2 = { type: 'truefalse', question: 'The earth is flat.', correctIndex: 1, timeLimit: 60 }

const squash = (s) => (s || '').replace(/\s+/g, ' ').trim()

export async function slides(world) {
	const { code, polls } = await world.room('quiz', 'E2E slides', [Q1, SLIDE, Q2])
	expect(polls[1].type === 'slide' && polls[1].timeLimit === 0, 'the slide is stored without a time limit', polls[1])
	expect(polls[1].slide && polls[1].slide.text === SLIDE.text, 'the slide text is stored as written', polls[1].slide)

	const desk = await world.page('laptop', 'light', { moderator: true, label: 'desk' })
	const beamer = await world.page('projector', 'dark', { label: 'projector' })
	const embed = await world.page(screenDevice({ width: 1264, height: 576 }), 'light', { label: 'embed' })
	const phone = await world.page('phone', 'light', { label: 'phone' })
	await desk.goto(APP + '/room/' + code)
	await beamer.goto(APP + '/screen/' + code)
	await embed.goto(APP + '/screen/' + code + '?embed=1')
	await phone.goto(APP + '/s/' + code)
	await pickName(phone, 'Ada')
	await until(() => phone.locator('.you').first().isVisible(), 'phone joined')
	const other = new ApiPhone(code)
	await other.join('Ben')

	await desk.getByRole('button', { name: 'Start presenting' }).click()
	await closeJoinPanel(desk)

	// question 1
	await waitQuestion(phone, Q1)
	await answer(phone, Q1, true, { quiz: true })
	await primary(desk, 'Reveal')
	await primary(desk, 'Next question')

	// the slide
	await until(async () => squash(await phone.locator('.slide-watch').innerText().catch(() => '')) === 'Watch the screen', 'phone: "Watch the screen"')
	expect(squash(await phone.locator('.slide-q').innerText()) === SLIDE.question, 'phone: the slide heading below')
	const fields = await phone.locator('.pulse-part').locator('.h-submit, .choices, .free-vote, input, textarea, button.submit').evaluateAll((els) => els
		.filter((el) => { const b = el.getBoundingClientRect(); return b.width > 0 && b.height > 0 })
		.map((el) => el.tagName.toLowerCase() + '.' + el.className))
	expect(fields.length === 0, 'phone: nothing to answer on a slide', fields)
	for (const p of [beamer, embed]) {
		await until(async () => squash(await p.locator('.scr-q').first().innerText().catch(() => '')) === SLIDE.question, `${p.e2eLabel}: the slide heading`)
		const text = await p.locator('.scr-slide-text').innerText()
		expect(text.trim() === SLIDE.text, `${p.e2eLabel}: the slide text with its line break, markup as text`, text)
		expect(await p.locator('.scr-slide-text b').count() === 0, `${p.e2eLabel}: no markup rendered`)
		expect(await p.locator('.scr-open, .sopen').count() === 0, `${p.e2eLabel}: no answer options or intake on a slide`)
		await expectLayout(p, '.scr', `${p.e2eLabel} slide`, true)
	}
	await expectLayout(phone, '.pulse-part', 'phone slide', false, { text: true })
	await until(async () => (await desk.locator('.mod-primary').innerText()).trim() === 'Next question', 'desk: "Next question" on the slide')
	expect(await desk.getByRole('button', { name: 'Reveal', exact: true }).count() === 0, 'desk: no "Reveal" on a slide')
	expect(await desk.locator('.mod-meter').count() === 0, 'desk: no answer counter on a slide')
	expect(await desk.locator('.mod-pos').innerText().then((s) => s.trim()) === 'Slide 2 of 3', 'desk: the header names the slide')
	let refused = ''
	try {
		await other.req('GET', '/state')
		await other.req('POST', '/vote', { pollId: polls[1].id, value: 'x' })
	} catch (e) {
		refused = e.message
	}
	expect(/-> 400 /.test(refused) && refused.includes('This slide takes no answers.'), 'a vote on the slide is refused', refused)

	// question 2
	await primary(desk, 'Next question')
	await waitQuestion(phone, Q2)
	await answer(phone, Q2, true, { quiz: true })
	await primary(desk, 'Reveal')
	await primary(desk, 'Show final standings')
	await until(() => desk.locator('.mod-standings-head', { hasText: 'Final standings' }).isVisible(), 'desk shows the final standings')
	await until(async () => (await phone.locator('.big-place-n').innerText().catch(() => '')).trim() === '1', 'phone is on place 1')

	const summary = await api('GET', `/${code}/summary`)
	expect(summary.length === 2 && summary.every((s) => s.poll.type !== 'slide'), 'the summary lists the two questions only', summary.map((s) => s.poll.type))
	const pub = await other.req('GET', '/summary')
	expect(pub.items.length === 2 && pub.items.every((i) => i.poll.type !== 'slide'), 'the public overview lists the two questions only', pub.items.map((i) => i.poll.type))

	// Practice run with "Reveal at the end", the deck ending on a slide: the desk still offers "Reveal" on the
	// last slide, and after it the phones get the solutions in "All results".
	const end = await world.room('quiz', 'E2E slides practice', [Q1, SLIDE])
	await api('POST', `/${end.code}/practice`, { on: true })
	await api('POST', `/${end.code}/reveal`, { on: true })
	const p2 = new ApiPhone(end.code)
	await p2.join('Cleo')
	await desk.goto(APP + '/room/' + end.code)
	await desk.getByRole('button', { name: 'Start presenting' }).click()
	await closeJoinPanel(desk)
	await p2.req('GET', '/state')
	await p2.req('POST', '/vote', { pollId: end.polls[0].id, value: end.polls[0].options[1].id })
	await primary(desk, 'Next question')
	await until(async () => (await desk.locator('.mod-pos').innerText()).trim() === 'Slide 2 of 2', 'desk on the last slide')
	await primary(desk, 'Reveal')
	await until(async () => (await desk.locator('.mod-primary').innerText()).trim() === 'Finish', 'desk: "Finish" after the reveal')
	const after = await p2.req('GET', '/summary')
	expect(after.available === true && after.items.length === 1 && after.items[0].revealed === true, 'practice run ending on a slide: the solutions are released', after)
}
