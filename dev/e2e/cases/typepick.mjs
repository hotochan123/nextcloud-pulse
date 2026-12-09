// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// typepick: the type choice of the composer and its phone bar (K7–K8). A new question starts with a grid of the
// mode's types, each with its name and one sentence, next to "From file" and "Draft with AI", in the place where its
// composer opens ("New question", "Add question at the end", "Insert below", the empty deck); a type opens the
// composer with the focus in the question, Escape and × close the grid with the focus back. Editing, the menu button
// "Type: … ▾" switches the type with radio entries and keeps question, time, explanation and answers. The correct
// switch is a radio (multiple choice, true/false) or a checkbox (multiple answers), arrow keys move the radio's
// mark, the word "correct" shows from 760 px, below that the switch is 44 px and the answer field at least 220 px
// wide. On a 390 px phone start and "+" sit in a bar at the bottom, the start filled until the grid, the composer or
// the settings dialog opens; nothing of the deck hides behind it. Layout (STRESS S21): the grid with the German names
// at 1366, 1440, 820 and 390 px, light and dark, in a deck of stress questions: no name cut or wrapped, nothing
// sideways.

import { APP, api, expect, expectLayout, until } from '../lib/harness.mjs'
import { expectEqual } from '../lib/flows.mjs'

// The German names of l10n/de.json (the browser container sees only dev/e2e): the longest the grid has to hold.
const DE = { 'Multiple choice': 'Multiple Choice', 'True/False': 'Wahr/Falsch', 'Multiple answers': 'Mehrfachauswahl', 'Number guess': 'Schätzfrage', 'Free text': 'Freitext', Ranking: 'Reihenfolge', Matching: 'Zuordnung', Slide: 'Folie' }
const QUIZ_TYPES = ['Multiple choice', 'True/False', 'Multiple answers', 'Number guess', 'Free text', 'Ranking', 'Matching', 'Slide']
const POLL_TYPES = ['Multiple choice', 'Word cloud', 'Scale', 'Ranking', 'Matching', 'Slide']

const Q1 = { type: 'choice', question: 'Capital of France?', options: ['Berlin', 'Paris', 'Rome'], correctIndex: 1, timeLimit: 45, explanation: 'Paris is the capital since 987.' }
const Q2 = { type: 'number', question: 'Moon landing year?', target: 1969, tolerance: 0, timeLimit: 30 }
const S1_1 = ('Welche der folgenden Aussagen über Ludwig van Beethoven sind korrekt? ').repeat(14).slice(0, 1000)
const S2_1 = 'Wer trägt die Donaudampfschifffahrtsgesellschaftskapitänsmützenabzeichenherstellerinnung?'
const S4_1 = 'ما هي عاصمة ألمانيا؟'

const primaries = (page) => page.locator('.pulse-btn.is-primary:visible').count()
const row = (page, i) => page.locator('.deck-item').nth(i)
const focusedIs = (page, sel) => page.evaluate((s) => !!document.activeElement && document.activeElement.matches(s), sel)

async function openDeck(page, code) {
	await page.goto(APP + '/room/' + code)
	await page.locator('.deck-head').waitFor()
}

/** The open type grid's names, sentences and buttons. */
async function gridOf(page) {
	const grid = page.locator('.pulse-type-pick')
	await grid.waitFor()
	return {
		grid,
		names: (await grid.locator('.pulse-type-name').allInnerTexts()).map((s) => s.trim()),
		hints: (await grid.locator('.pulse-type-hint').allInnerTexts()).map((s) => s.trim()),
	}
}

export async function typepick(world) {
	const room = await world.room('quiz', 'E2E typepick', [Q1, Q2])
	const desk = await world.page('laptop', 'light', { moderator: true, label: 'laptop-light-typepick' })
	await openDeck(desk, room.code)
	const head = desk.locator('.deck-head-primary')

	// ── K7: the grid of a new question ──
	await desk.locator('.deck-list-head').getByRole('button', { name: 'New question' }).click()
	let g = await gridOf(desk)
	expectEqual(g.names, QUIZ_TYPES, 'the quiz types in the grid')
	expect(g.hints.length === 8 && g.hints.every((h) => h.length > 0), 'every type has its sentence', g.hints)
	expect(await g.grid.getByRole('button', { name: 'From file', exact: true }).isVisible(), '"From file" next to the grid')
	await until(() => focusedIs(desk, '.pulse-type[data-type="choice"]'), 'the focus is on the first type')
	expect(await head.evaluate((el) => el.classList.contains('is-secondary')), 'the header start steps back while the grid is open')
	expect(await primaries(desk) <= 1, 'at most one filled button with the grid open')
	expect(await desk.locator('.composer').count() === 0, 'no composer before a type is picked')
	await desk.keyboard.press('Escape')
	await until(() => desk.locator('.pulse-type-pick').count().then((n) => n === 0), 'Escape closes the grid')
	await until(() => focusedIs(desk, '.deck-new-q'), 'the focus is back on "New question"')
	expect(await head.evaluate((el) => el.classList.contains('is-primary')), 'the header start is filled again')

	// "Add question at the end": the grid below the list, a type opens its composer there
	await desk.getByRole('button', { name: 'Add question at the end' }).click()
	await desk.locator('.pulse-type-pick .pulse-type[data-type="number"]').click()
	const composer = desk.locator('.composer')
	await composer.waitFor()
	expectEqual((await composer.locator('.composer-type > button').innerText()).trim(), 'Type: Number guess', 'the composer has the picked type')
	expect(await composer.locator('.num-fields').isVisible(), 'the number fields of the picked type')
	await until(() => focusedIs(desk, '#pulse-question'), 'the focus is in the question field')
	expect(await desk.evaluate(() => { const rows = document.querySelectorAll('.deck-item'); return !rows[rows.length - 1].contains(document.querySelector('.composer')) }), 'the composer is below the list')
	expectEqual(await primaries(desk), 1, 'one filled button with the composer open')
	await composer.getByRole('button', { name: 'Cancel', exact: true }).click()
	await until(() => composer.count().then((n) => n === 0), 'Cancel closes the unchanged composer')

	// "Insert below" question 1: the grid in row 1, × closes it
	await row(desk, 0).getByRole('button', { name: 'More actions for this question' }).click()
	await desk.getByRole('menu').getByRole('menuitem', { name: 'Insert below' }).click()
	await row(desk, 0).locator('.pulse-type-pick').waitFor()
	await row(desk, 0).locator('.pulse-type-pick').getByRole('button', { name: 'Cancel', exact: true }).click()
	await until(() => desk.locator('.pulse-type-pick').count().then((n) => n === 0), '× closes the grid')
	await until(() => focusedIs(desk, '.deck-item:first-child .deck-q'), 'the focus is back on the row of question 1')

	// ── K7: the type menu while editing keeps what was written ──
	await row(desk, 0).locator('.deck-q').click()
	await composer.waitFor()
	const trigger = composer.locator('.composer-type > button')
	expectEqual((await trigger.innerText()).trim(), 'Type: Multiple choice', 'the menu button names the type')
	await trigger.click()
	const items = composer.getByRole('menuitemradio')
	expectEqual((await items.allInnerTexts()).map((s) => s.trim()), QUIZ_TYPES, 'the menu offers the quiz types as radio entries')
	expectEqual(await composer.locator('[role="menuitemradio"][aria-checked="true"]').count(), 1, 'one type is checked')
	expectEqual((await composer.locator('[role="menuitemradio"][aria-checked="true"]').innerText()).trim(), 'Multiple choice', 'the checked type')
	await desk.keyboard.press('Escape')
	await until(() => composer.getByRole('menu').count().then((n) => n === 0), 'Escape closes the menu')
	expect(await composer.isVisible(), 'Escape on the menu leaves the composer open')
	await until(() => focusedIs(desk, '.composer-type > button'), 'the focus is back on the menu button')
	const kept = async () => ({
		question: await desk.locator('#pulse-question').inputValue(),
		time: await composer.locator('.quiz-time select').inputValue(),
		explanation: await desk.locator('#pulse-explain').inputValue(),
		options: await composer.locator('.opt-row input.pinput').evaluateAll((els) => els.map((e) => e.value)),
	})
	const before = await kept()
	expectEqual(before.options, Q1.options, 'the answers before switching')
	await trigger.click()
	await composer.getByRole('menuitemradio', { name: 'Number guess' }).click()
	await composer.locator('.num-fields').waitFor()
	expectEqual((await trigger.innerText()).trim(), 'Type: Number guess', 'switched to number guess')
	expectEqual(await desk.locator('#pulse-question').inputValue(), Q1.question, 'the question stays after a switch')
	await trigger.click()
	await composer.getByRole('menuitemradio', { name: 'Multiple choice' }).click()
	await composer.locator('.opt-row').first().waitFor()
	expectEqual(await kept(), before, 'question, time, explanation and answers are back after switching back')

	// ── D11: the correct switch ──
	const group = composer.getByRole('radiogroup', { name: 'Correct answer' })
	expectEqual(await group.getByRole('radio').count(), 3, 'one radio per answer')
	expectEqual(await group.locator('[aria-checked="true"]').count(), 1, 'one answer marked')
	expectEqual(await group.getByRole('radio').nth(1).getAttribute('aria-checked'), 'true', 'Paris is marked')
	expect(await composer.locator('.pulse-correct-txt').first().isVisible(), 'the word "correct" at 1366 px')
	await group.getByRole('radio').nth(1).focus()
	await desk.keyboard.press('ArrowDown')
	await until(async () => (await group.getByRole('radio').nth(2).getAttribute('aria-checked')) === 'true', 'ArrowDown moves the mark')
	expect(await focusedIs(desk, '.opt-row:nth-child(3) .pulse-correct'), 'and the focus with it')
	await desk.keyboard.press('ArrowUp')
	await until(async () => (await group.getByRole('radio').nth(1).getAttribute('aria-checked')) === 'true', 'ArrowUp moves it back')

	// switching to multiple answers: checkboxes, saving keeps the type and the marks
	await trigger.click()
	await composer.getByRole('menuitemradio', { name: 'Multiple answers' }).click()
	const boxes = composer.getByRole('checkbox', { name: /Mark answer [A-C] as correct/ })
	await until(() => boxes.count().then((n) => n === 3), 'one checkbox per answer')
	await boxes.nth(1).click()
	await boxes.nth(2).click()
	await composer.getByRole('button', { name: 'Save', exact: true }).click()
	await until(() => composer.count().then((n) => n === 0), 'saved')
	const saved = (await api('GET', '/' + room.code)).polls[0]
	expectEqual(saved.type, 'multi', 'the switched type is saved')
	expectEqual(saved.question, Q1.question, 'with its question')
	expectEqual(saved.timeLimit, 45, 'with its time')
	expectEqual(saved.explanation, Q1.explanation, 'with its explanation')
	expectEqual(saved.answerKey.correct.length, 2, 'with the two marked answers')

	// true/false: the same switch, two radios. Reached from multiple choice with answer C marked, neither is
	// marked; the first one still takes the Tab focus, and Space marks it.
	await desk.getByRole('button', { name: 'Add question at the end' }).click()
	await desk.locator('.pulse-type-pick .pulse-type[data-type="choice"]').click()
	await composer.getByRole('button', { name: 'Add answer', exact: true }).click()
	await composer.locator('.pulse-correct').nth(2).click()
	await trigger.click()
	await composer.getByRole('menuitemradio', { name: 'True/False' }).click()
	const tf = composer.getByRole('radiogroup', { name: 'Correct answer' })
	await until(() => tf.getByRole('radio').count().then((n) => n === 2), 'true/false: two radios')
	expectEqual(await tf.locator('[aria-checked="true"]').count(), 0, 'coming from answer C, neither statement is marked')
	expectEqual(await tf.locator('.pulse-correct[tabindex="0"]').count(), 1, 'one statement stays in the Tab order')
	let reached = false
	for (let k = 0; k < 15 && !reached; k++) {
		await desk.keyboard.press('Tab')
		reached = await focusedIs(desk, '.tf-pick .pulse-correct')
	}
	expect(reached, 'Tab reaches the true/false switches')
	await desk.keyboard.press('Space')
	await until(async () => (await tf.getByRole('radio', { name: 'True', exact: true }).getAttribute('aria-checked')) === 'true', 'Space marks "True"')
	await tf.getByRole('radio', { name: 'False', exact: true }).click()
	expectEqual(await tf.getByRole('radio', { name: 'False', exact: true }).getAttribute('aria-checked'), 'true', '"False" is marked')
	await desk.locator('#pulse-question').fill('The moon is made of cheese.')
	await composer.getByRole('button', { name: 'Add to the deck', exact: true }).click()
	await until(async () => (await api('GET', '/' + room.code)).polls.length === 3, 'the true/false question is saved')
	const tfPoll = (await api('GET', '/' + room.code)).polls[2]
	expectEqual(tfPoll.correctOption, tfPoll.options[1].id, 'its solution is "False"')
	expect(await desk.locator('.deck-phone-bar').isVisible() === false, 'no phone bar at 1366 px')

	// a poll has its own six types in the same grid; an empty deck is the grid
	const poll = await world.room('poll', 'E2E typepick poll', [])
	// an empty room opens in the live view: "Add a question" leads to the deck, which is the grid
	await desk.goto(APP + '/room/' + poll.code)
	await desk.getByRole('button', { name: 'Add a question' }).click()
	g = await gridOf(desk)
	expectEqual(g.names, POLL_TYPES, 'the poll types in the grid of the empty deck')
	expectEqual((await desk.locator('.pulse-type-pick-title').innerText()).trim(), 'No questions yet – what do you start with?', 'the empty deck asks for the first type')
	expectEqual(await g.grid.getByRole('button', { name: 'Draft with AI' }).count(), 0, 'no AI draft in a poll')
	await until(() => focusedIs(desk, '.deck-first-pick .pulse-type[data-type="choice"]'), 'the focus is on the first type of the empty deck')
	await g.grid.locator('.pulse-type[data-type="scale"]').click()
	await desk.locator('.composer .submode').waitFor()

	// ── K8: the phone ──
	const phone = await world.page('phone', 'light', { moderator: true, label: 'phone-light-typepick' })
	await openDeck(phone, room.code)
	const bar = phone.locator('.deck-phone-bar')
	const start = bar.locator('.deck-phone-start')
	await bar.waitFor()
	expect(await bar.evaluate((el) => getComputedStyle(el).position === 'fixed' && Math.abs(el.getBoundingClientRect().bottom - innerHeight) < 1), 'the bar sits fixed at the bottom')
	expectEqual((await start.innerText()).trim(), 'Start presenting', 'the bar starts the room')
	expect(await start.evaluate((el) => el.classList.contains('is-primary')), 'start is filled')
	expect(!(await phone.locator('.deck-head-primary').isVisible()), 'the header start gives way to the bar')
	expectEqual(await primaries(phone), 1, 'one filled button on the phone')
	// nothing hides behind the bar: the last element of the deck ends above it
	await phone.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight))
	expect(await phone.evaluate(() => document.querySelector('.add-btn').getBoundingClientRect().bottom <= document.querySelector('.deck-phone-bar').getBoundingClientRect().top + 1), '"Add question at the end" is not covered by the bar')
	await bar.getByRole('button', { name: 'New question' }).click()
	await phone.locator('.pulse-type-pick').waitFor()
	expect(await start.evaluate((el) => el.classList.contains('is-secondary')), 'start steps back while the grid is open')
	expect(await primaries(phone) <= 1, 'at most one filled button with the grid open')
	await phone.locator('.pulse-type-pick .pulse-type[data-type="choice"]').click()
	await phone.locator('.composer').waitFor()
	expect(await start.evaluate((el) => el.classList.contains('is-secondary')), 'start steps back while the composer is open')
	expectEqual(await primaries(phone), 1, 'one filled button with the composer open on the phone')
	await phone.locator('.composer').getByRole('button', { name: 'Cancel', exact: true }).click()
	await until(() => phone.locator('.composer').count().then((n) => n === 0), 'the phone composer closes')
	await phone.locator('.pulse-settings-line').getByRole('button', { name: 'Change', exact: true }).click()
	await phone.getByRole('dialog', { name: 'How the session runs' }).waitFor()
	expect(await start.evaluate((el) => el.classList.contains('is-secondary')), 'start steps back while the settings dialog is open')
	await phone.keyboard.press('Escape')
	await until(() => phone.getByRole('dialog', { name: 'How the session runs' }).count().then((n) => n === 0), 'the dialog closes')
	// "Question n deleted. Undo" stands above the bar: start and "+" stay free to tap
	await row(phone, 2).getByRole('button', { name: 'More actions for this question' }).click()
	await phone.getByRole('menu').getByRole('menuitem', { name: 'Delete question' }).click()
	const undo = phone.locator('.deck-undo')
	await undo.waitFor()
	const gap = await phone.evaluate(() => document.querySelector('.deck-phone-bar').getBoundingClientRect().top - document.querySelector('.deck-undo').getBoundingClientRect().bottom)
	expect(gap >= 0, 'phone: the undo notice does not cover the bar', gap)
	await undo.getByRole('button', { name: 'Undo' }).click()
	await until(() => phone.locator('.deck-item').count().then((n) => n === 3), 'Undo brings the question back')

	// the correct switch on the phone: no word, 44 px, the answer keeps ≥ 220 px
	const s21 = await world.room('quiz', 'E2E typepick stress', [
		{ type: 'choice', question: S1_1, options: ['Ja', 'Nein'], correctIndex: 0, timeLimit: 30 },
		{ type: 'multi', question: S2_1, options: ['Donaudampfschifffahrtsgesellschaftskapitän', 'Du', 'Er', 'Sie'], correctIndexes: [0], timeLimit: 120 },
		{ type: 'choice', question: S4_1, options: ['برلين', 'Berlin (DE)', 'בֶּרְלִין'], correctIndex: 0, timeLimit: 30 },
	])
	await openDeck(phone, s21.code)
	await row(phone, 1).locator('.deck-q').click()
	await phone.locator('.composer').waitFor()
	const sw = await phone.locator('.composer .pulse-correct').evaluateAll((els) => els.map((el) => { const r = el.getBoundingClientRect(); return { w: r.width, h: r.height, word: getComputedStyle(el.querySelector('.pulse-correct-txt')).display !== 'none', label: el.getAttribute('aria-label') } }))
	expect(sw.length === 4 && sw.every((s) => s.w >= 44 && s.h >= 44 && !s.word && /^Mark answer [A-D] as correct$/.test(s.label)), 'phone: 44 px switches without the word, named for screen readers', sw)
	const widths = await phone.locator('.composer .opt-row input.pinput').evaluateAll((els) => els.map((el) => Math.round(el.getBoundingClientRect().width)))
	expect(widths.every((w) => w >= 220), 'phone: every answer field at least 220 px wide', widths)
	await expectLayout(phone, '.pulse-mod', 'phone: composer with the correct switches')

	// ── layout: the grid with the German names, every size, light and dark (STRESS S21) ──
	const SIZES = [['laptop', 'light'], ['laptop', 'dark'], [{ viewport: { width: 1440, height: 900 } }, 'light'], [{ viewport: { width: 1440, height: 900 } }, 'dark'],
		['tablet', 'light'], ['tablet', 'dark'], ['phone', 'light'], ['phone', 'dark']]
	for (const [device, scheme] of SIZES) {
		const p = await world.page(device, scheme, { moderator: true })
		await openDeck(p, s21.code)
		for (const at of ['end', 'row']) {
			if (at === 'end') await p.getByRole('button', { name: 'Add question at the end' }).click()
			else {
				await row(p, 0).getByRole('button', { name: 'More actions for this question' }).click()
				await p.getByRole('menu').getByRole('menuitem', { name: 'Insert below' }).click()
			}
			await p.locator('.pulse-type-pick').waitFor()
			// the German names are the longest; put them in to measure
			const fit = await p.locator('.pulse-type-name').evaluateAll((els, de) => els.map((el) => {
				el.textContent = de[el.textContent.trim()] || el.textContent
				const lh = parseFloat(getComputedStyle(el).lineHeight) || el.getBoundingClientRect().height
				return { name: el.textContent, cut: el.scrollWidth > el.clientWidth + 1, lines: Math.round(el.getBoundingClientRect().height / lh) }
			}), DE)
			expect(fit.every((f) => !f.cut && f.lines <= 1), `${p.e2eLabel} ${at}: every German type name in one line, uncut`, fit)
			await expectLayout(p, '.pulse-mod', `type grid at the ${at} (${p.e2eLabel})`)
			if (await p.locator('.deck-phone-bar').isVisible()) expect(await p.locator('.deck-phone-start').evaluate((el) => el.classList.contains('is-secondary')), `${p.e2eLabel}: start steps back`)
			await p.keyboard.press('Escape')
			await until(() => p.locator('.pulse-type-pick').count().then((n) => n === 0), `${p.e2eLabel}: Escape closes the grid`)
		}
	}
}
