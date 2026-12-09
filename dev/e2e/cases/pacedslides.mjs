// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// pacedslides: slides at their own pace (STRESS.md S8.7f). A self-paced race with question, slide, question,
// slide (the last entry). The deck no longer marks slides "Not shown at own pace". A phone (390×844, touch) answers
// the first question, then gets the slide as a card: the 1000-character heading whole, the 500-character text, the
// tall portrait image, no timer, no skip and no answers, "Next" inside the screen and the page not scrolling
// sideways. After the second question the closing slide says "I’m done" and leads to "You’re through!". The desk's
// progress counts the player finished.

import { APP, expect, expectLayout, expectWholeQuestion, until, uploadImage } from '../lib/harness.mjs'
import { QUIZ_QS, answer, deckSetting, expectEqual, pickName, press } from '../lib/flows.mjs'
import { Q1000, TEXT500 } from '../stress/catalog.mjs'
import { stripes } from '../stress/png.mjs'

const QA = QUIZ_QS[0]
const QB = QUIZ_QS[1]
const SLIDE = { type: 'slide', question: Q1000, text: TEXT500 }
const SLIDE2 = { type: 'slide', question: 'Second slide in a row', text: 'Right after the first one' }
const END = { type: 'slide', question: 'Thanks for playing', text: 'See you next week' }

/** Two quick taps on the same spot (finger), `gap` ms apart: the second must not skip what came up. */
async function doubleTap(page, locator, gap) {
	const box = await locator.boundingBox()
	expect(box, 'the button to double-tap is on screen', box)
	const x = box.x + box.width / 2
	const y = box.y + box.height / 2
	await page.touchscreen.tap(x, y)
	await page.waitForTimeout(gap)
	await page.touchscreen.tap(x, y)
}

export async function pacedslides(world) {
	const { code, polls } = await world.room('quiz', 'E2E slides at own pace', [QA, SLIDE, SLIDE2, QB, END])
	await uploadImage(code, polls[1].id, stripes(600, 2000))
	const desk = await world.page('laptop', 'light', { moderator: true, label: 'desk' })
	const phone = await world.page('phone', 'light', { label: 'phone' })
	await desk.goto(APP + '/room/' + code)
	await deckSetting(desk, 'At their own pace', { role: 'radio' })
	await until(async () => (await desk.locator('.pulse-mod').innerText()).includes('Quiz · self-paced'), 'desk: the deck runs self-paced')
	expectEqual(await desk.getByText('Not shown at own pace').count(), 0, 'the deck no longer marks slides "Not shown at own pace"')
	await desk.getByRole('button', { name: 'Open quiz …' }).click()
	await desk.locator('.pod-submit').click()
	await until(() => desk.locator('.pace-run').isVisible(), 'desk shows the progress view')

	await phone.goto(APP + '/s/' + code)
	await pickName(phone, 'Slidey')
	await press(phone.getByRole('button', { name: 'Start quiz' }))
	await until(async () => (await phone.locator('h1.q').first().innerText().catch(() => '')).trim() === QA.question, 'question 1 on the phone')
	await answer(phone, QA, true, { quiz: true, paced: true })
	await until(() => phone.locator('.h-submit .pace-next').isEnabled(), '"Next question" armed')
	// A double tap on "Next question" lands on the slide and stays there.
	await doubleTap(phone, phone.locator('.h-submit .pace-next'), 250)

	// The slide as a card.
	await until(() => phone.locator('.pace-slide').isVisible(), 'the phone shows the slide as a card')
	await phone.waitForTimeout(800)
	expect(await phone.locator('.pace-slide').isVisible(), 'a double tap on "Next question" does not skip the slide')
	await expectWholeQuestion(phone, '.pulse-part', Q1000, 'slide heading at own pace')
	const text = (await phone.locator('.pace-slide .slide-text').innerText()).trim()
	expect(text.startsWith('Folientext mit Unterlängen') && text.length >= 480, 'the slide text shows', text.slice(0, 80))
	await until(() => phone.locator('.pace-slide .h-img img').evaluate((img) => img.complete && img.naturalWidth > 0), 'the slide image loads')
	// The portrait shows whole: its drawn size keeps the 600×2000 proportions inside the box (no crop).
	const fit = await phone.locator('.pace-slide .h-img img').evaluate((img) => {
		const r = img.getBoundingClientRect()
		const box = img.parentElement.getBoundingClientRect()
		const scale = Math.min(r.width / img.naturalWidth, r.height / img.naturalHeight)
		return { drawnH: img.naturalHeight * scale, boxH: box.height, imgH: r.height, fitContain: getComputedStyle(img).objectFit }
	})
	expect(fit.fitContain === 'contain' && fit.imgH <= fit.boxH + 1 && fit.drawnH <= fit.boxH + 1, 'the portrait image shows whole in its box', fit)
	expectEqual(await phone.locator('.pace-slide .timer').count(), 0, 'no timer on a slide')
	expectEqual(await phone.locator('.pace-skip').count(), 0, 'no "Skip question" on a slide')
	expectEqual(await phone.locator('.pace-slide .choices, .pace-slide .free-vote').count(), 0, 'nothing to answer on a slide')
	const next = phone.locator('.pace-slide .h-submit .pace-next')
	expectEqual((await next.innerText()).trim(), 'Next', 'the slide button')
	const box = await next.boundingBox()
	expect(box && box.y >= 0 && box.y + box.height <= 844 && box.x >= 0 && box.x + box.width <= 390, '"Next" sits inside the screen', box)
	await expectLayout(phone, '.pulse-part', 'slide at own pace', false, { text: true })
	await phone.locator('.pace-slide .h-img').scrollIntoViewIfNeeded()
	await expectLayout(phone, '.pulse-part', 'slide image at own pace', false, { text: true })
	await until(() => next.isEnabled(), 'the slide\'s "Next" armed')
	// A double tap on the slide's "Next" lands on the second slide and stays there.
	await doubleTap(phone, next, 250)
	await until(async () => (await phone.locator('.pace-slide h1.q').innerText().catch(() => '')).trim() === SLIDE2.question, 'the second slide on the phone')
	await phone.waitForTimeout(800)
	expectEqual((await phone.locator('.pace-slide h1.q').innerText()).trim(), SLIDE2.question, 'a double tap on a slide does not skip the slide after it')
	await press(phone.locator('.pace-slide .h-submit .pace-next'))

	// The second question, its clock started with the tap on "Next".
	await until(async () => (await phone.locator('h1.q').first().innerText().catch(() => '')).trim() === QB.question, 'question 2 on the phone')
	expect((await phone.locator('.pace-pos').innerText()).includes('Question 2 of 2'), 'the count knows questions only', await phone.locator('.pace-pos').innerText())
	await answer(phone, QB, true, { quiz: true, paced: true })
	await press(phone.locator('.h-submit .pace-next'))

	// The closing slide: the last entry.
	await until(async () => (await phone.locator('.pace-slide h1.q').innerText().catch(() => '')).trim() === END.question, 'the closing slide on the phone')
	const done = phone.locator('.pace-slide .h-submit .pace-next')
	expectEqual((await done.innerText()).trim(), 'I’m done', 'the button of the last entry')
	await expectLayout(phone, '.pulse-part', 'closing slide at own pace', false, { text: true })
	await press(done)
	await until(() => phone.locator('.pace-card[data-card="through"]').isVisible(), 'the phone is through')

	await until(async () => (await desk.locator('.pace-count').innerText()).includes('1 finished'), 'desk: one player finished')
}
