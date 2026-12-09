// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// qa: audience questions on desk, phone and projector. In a live poll a phone (dark, German, touch) sends a question
// in its tab "Questions"; the other phone (a tablet) does not see it until the desk (laptop) releases it; the tablet
// upvotes it, takes the vote back and votes again; a named question of the tablet comes second and goes first once
// it has more votes; "On projector" puts a question on the projector (1920×1080) in place of the running one,
// "Answered" brings the running one back; "Hide" takes a question off the phones. The phone stays in its tab when the
// next question starts and gets a dot on "Question". The stress texts of STRESS.md S10 (280 characters, a word
// without a break, right-to-left, markup) show whole on the projector at 1280×720 and 1920×1080 light and dark, on
// the desk (laptop, tablet dark) and on the phone; targets 44 px. With "AI help" on, the fake provider flags
// "badword" on the desk. The CSV lists the questions with their votes and keeps "=1+1" from running. In a live quiz
// the tab appears after joining, in a self-paced quiz never. Needs the stack of run.sh (fake AI provider).

import { APP, ApiPhone, api, appApi, csvRows, expect, expectLayout, expectNoFormula, expectWholeQuestion, until } from '../lib/harness.mjs'
import { closeJoinPanel, confirmAiNotice, expectEqual, pickName, press, primary, waitQuestion } from '../lib/flows.mjs'
import { QA_STRESS } from '../stress/catalog.mjs'

const Q1 = { type: 'choice', question: 'Ready for questions?', options: ['Yes', 'No'] }
const Q2 = { type: 'choice', question: 'Second round?', options: ['Yes', 'No'] }

/** The smallest box of a locator, in CSS px. */
async function minSide(locator) {
	const b = await locator.boundingBox()
	return b ? Math.min(b.width, b.height) : 0
}

async function expectTargets(page, selector, what) {
	const all = page.locator(selector)
	const n = await all.count()
	expect(n > 0, `${page.e2eLabel} ${what}: no targets`)
	for (let i = 0; i < n; i++) {
		const el = all.nth(i)
		if (!(await el.isVisible())) continue
		const side = await minSide(el)
		expect(side >= 43.5, `${page.e2eLabel} ${what}: target below 44 px`, { i, side })
	}
}

const deskRow = (desk, text) => desk.locator('.qd-row').filter({ has: desk.locator('.qd-q', { hasText: text }) })
const phoneRow = (page, text) => page.locator('.qa-item').filter({ has: page.locator('.qa-q', { hasText: text }) })

export async function qa(world) {
	await confirmAiNotice()
	const { code, polls } = await world.room('poll', 'E2E Q&A', [Q1, Q2])
	const desk = await world.page('laptop', 'light', { moderator: true, label: 'desk' })
	const beamer = await world.page('projector', 'light', { label: 'projector' })
	const phone = await world.page('phone', 'dark', { label: 'phone-de', locale: 'de-DE' })
	const tablet = await world.page('tablet', 'light', { label: 'tablet' })
	await desk.goto(APP + '/room/' + code)
	await beamer.goto(APP + '/screen/' + code)
	await phone.goto(APP + '/s/' + code)
	await tablet.goto(APP + '/s/' + code)
	await desk.getByRole('button', { name: 'Start presenting' }).click()
	await closeJoinPanel(desk)
	await waitQuestion(phone, Q1)
	await waitQuestion(tablet, Q1)

	// The tabs, 44 px; the phone asks anonymously.
	await expectTargets(phone, '.qa-tab', 'tabs')
	await press(phone.getByRole('tab', { name: 'Fragen' }))
	await phone.locator('.qa-text').fill('Why is the sky blue?')
	await press(phone.getByRole('button', { name: 'Senden' }))
	await until(() => phone.getByText('Gesendet – deine Frage wartet auf die Moderation.').isVisible(), 'the phone says the question waits')
	await until(() => phoneRow(phone, 'Why is the sky blue?').getByText('Wartet auf Freigabe').isVisible(), 'the author sees it waiting')
	await press(tablet.getByRole('tab', { name: 'Questions' }))
	await until(() => tablet.getByText('No questions yet — be the first.').isVisible(), 'the tablet sees no question before the release')

	// The desk releases it; the tablet votes, takes it back, votes again; the author has no vote button.
	await until(() => deskRow(desk, 'Why is the sky blue?').isVisible(), 'the desk lists the new question')
	await deskRow(desk, 'Why is the sky blue?').getByRole('button', { name: 'Release' }).click()
	await until(() => phoneRow(tablet, 'Why is the sky blue?').isVisible(), 'the tablet sees the released question')
	const voteBtn = (page, text) => phoneRow(page, text).locator('.qa-vote')
	await press(voteBtn(tablet, 'Why is the sky blue?'))
	await until(async () => (await voteBtn(tablet, 'Why is the sky blue?').getAttribute('aria-pressed')) === 'true', 'the vote is on')
	await press(voteBtn(tablet, 'Why is the sky blue?'))
	await until(async () => (await voteBtn(tablet, 'Why is the sky blue?').getAttribute('aria-pressed')) === 'false', 'the vote is taken back')
	await press(voteBtn(tablet, 'Why is the sky blue?'))
	await until(async () => (await voteBtn(tablet, 'Why is the sky blue?').innerText()).includes('1'), 'one vote')
	expectEqual(await voteBtn(phone, 'Why is the sky blue?').count(), 0, 'no vote button on your own question')
	await until(() => phoneRow(phone, 'Why is the sky blue?').getByText('Deine').isVisible(), 'the author sees "Yours"')

	// A named question; two more votes put it first.
	await tablet.locator('.qa-text').fill('And who pays for it?')
	await tablet.locator('.qa-name').fill('Bea')
	await press(tablet.getByRole('button', { name: 'Send' }))
	await until(() => deskRow(desk, 'And who pays for it?').isVisible(), 'the desk lists the named question')
	await deskRow(desk, 'And who pays for it?').getByRole('button', { name: 'Release' }).click()
	for (const name of ['v1', 'v2']) {
		const ph = new ApiPhone(code)
		await ph.req('GET', '/state')
		const list = await ph.req('GET', '/questions')
		await ph.req('POST', '/questions/' + list.items.find((x) => x.text === 'And who pays for it?').id + '/vote', { up: true })
		void name
	}
	await until(async () => (await phone.locator('.qa-q').first().innerText()) === 'And who pays for it?', 'the phone sorts by votes')
	await until(async () => (await desk.locator('.qd-row .qd-q').nth(0).innerText()) === 'And who pays for it?', 'the desk sorts by votes')
	await until(() => phoneRow(phone, 'And who pays for it?').getByText('Bea').isVisible(), 'the name shows')
	await expectTargets(phone, '.qa-vote', 'vote buttons')
	await expectLayout(phone, '.pulse-part', 'questions tab')
	await expectLayout(tablet, '.pulse-part', 'questions tab')
	await expectLayout(desk, '.pulse-mod', 'questions on the desk')

	// Projector: in place of the running question; "Answered" brings that back.
	await deskRow(desk, 'Why is the sky blue?').getByRole('button', { name: 'On projector' }).click()
	await until(() => beamer.locator('.scr-qa').getByText('Why is the sky blue?').isVisible(), 'the projector shows the audience question')
	expectEqual(await beamer.locator('.scr-q').count(), 0, 'the running question is off the projector')
	await expectLayout(beamer, '.scr', 'audience question')
	await until(() => phoneRow(phone, 'Why is the sky blue?').getByText('Auf dem Beamer').isVisible(), 'the phone marks it on the projector')
	await deskRow(desk, 'Why is the sky blue?').getByRole('button', { name: 'Answered' }).click()
	await until(async () => (await beamer.locator('.scr-q').first().innerText().catch(() => '')).trim() === Q1.question, 'the running question is back')
	await until(() => phoneRow(phone, 'Why is the sky blue?').getByText('Beantwortet').isVisible(), 'the phone marks it answered')
	expectEqual(await voteBtn(tablet, 'Why is the sky blue?').count(), 0, 'no vote on an answered question')

	// Hide takes it off the other phones.
	await deskRow(desk, 'And who pays for it?').getByRole('button', { name: 'Hide' }).click()
	await until(async () => (await phoneRow(phone, 'And who pays for it?').count()) === 0, 'hidden: off the phone')
	await until(() => phoneRow(tablet, 'And who pays for it?').getByText('Not shown to the room').isVisible(), 'the author sees it as not shown')

	// The tab stays when the next question starts, with a dot on "Question".
	await api('POST', '/' + code + '/current', { pollId: polls[1].id })
	await until(() => phone.locator('.qa-dot').isVisible(), 'a dot on "Question"')
	expect(await phone.locator('.qa-phone').isVisible(), 'the phone stays in "Questions"')
	await press(phone.locator('#qa-tab-question'))
	await waitQuestion(phone, Q2)
	expectEqual(await phone.locator('.qa-dot').count(), 0, 'the dot goes with the tab')

	// Stress texts (STRESS.md S10) on every face.
	const asker = new ApiPhone(code)
	await asker.req('GET', '/state')
	const tabletDesk = await world.page('tablet', 'dark', { moderator: true, label: 'desk-tablet' })
	const small = await world.page({ viewport: { width: 1280, height: 720 } }, 'dark', { label: 'projector-720' })
	await tabletDesk.goto(APP + '/room/' + code)
	await small.goto(APP + '/screen/' + code)
	await press(phone.getByRole('tab', { name: 'Fragen' }))
	for (const s of QA_STRESS) {
		await asker.req('POST', '/questions', { text: s.text, name: s.name || '' })
		const desk0 = await api('GET', '/' + code + '/questions')
		const item = desk0.items.find((x) => x.text === s.text)
		expect(item, `${s.id}: stored as written`, { want: s.text, got: desk0.items.map((x) => x.text) })
		await api('POST', '/' + code + '/questions/' + item.id, { action: 'release' })
		await api('POST', '/' + code + '/questions/' + item.id, { action: 'screen' })
		for (const p of [beamer, small]) {
			await until(() => p.locator('.scr-qa-text').getByText(s.text, { exact: true }).isVisible(), `${p.e2eLabel} ${s.id} on the projector`)
			await expectWholeQuestion(p, '.scr', s.text, s.id + ' on the projector')
			await expectLayout(p, '.scr', s.id + ' on the projector')
		}
		for (const p of [phone, desk, tabletDesk]) {
			const root = p === phone ? '.pulse-part' : '.pulse-mod'
			await until(async () => (await p.locator(p === phone ? '.qa-q' : '.qd-q').getByText(s.text, { exact: true }).count()) > 0, `${p.e2eLabel} ${s.id} listed`)
			await expectWholeQuestion(p, root, s.text, s.id)
			await expectLayout(p, root, s.id)
		}
	}
	await expectTargets(tabletDesk, '.qa-desk .qd-btn', 'desk buttons')

	// AI help: the fake provider flags "badword".
	await desk.locator('.mod-top').getByRole('button', { name: 'More actions' }).click()
	await desk.getByRole('menu').getByRole('menuitemcheckbox', { name: 'AI help' }).click()
	if (await desk.getByRole('menu').isVisible()) await desk.keyboard.press('Escape')
	await until(async () => (await api('GET', '/' + code)).aiHelp === true, 'AI help is on')
	await asker.req('POST', '/questions', { text: 'what a badword question' })
	await until(() => deskRow(desk, 'what a badword question').getByText('Flagged by AI').isVisible(), 'the desk marks the flagged question', 30000)
	await asker.req('POST', '/questions', { text: 'a fine question' })
	await until(async () => (await api('GET', '/' + code + '/questions')).items.find((x) => x.text === 'a fine question')?.ai === 'ok', 'a fine question passes the check', 30000)

	// CSV: every question with its votes; formulas stay text.
	await asker.req('POST', '/questions', { text: '=1+1', name: '=HYPERLINK("x")' })
	const rows = csvRows(await appApi('GET', '/api/1.0/rooms/' + code + '/export'))
	const qaRows = rows.filter((r) => /^Q\d+$/.test(r[0]))
	const named = qaRows.find((r) => r[1] === 'And who pays for it?')
	expect(named && named[3] === 'Bea' && named[4] === '2' && named[5] === 'Hidden', 'CSV: the named question with its votes and state', named)
	expectNoFormula(rows, 'CSV with audience questions')

	// A live quiz: the tab after joining. A self-paced quiz: none.
	const quiz = await world.room('quiz', 'E2E Q&A quiz', [{ type: 'choice', question: 'Quiz?', options: ['A', 'B'], correctIndex: 0, timeLimit: 60 }])
	const qp = await world.page('phone', 'light', { label: 'quiz-phone' })
	await qp.goto(APP + '/s/' + quiz.code)
	await qp.locator('.nick-input').waitFor()
	expectEqual(await qp.locator('.qa-tabs').count(), 0, 'no tab before joining')
	await pickName(qp, 'Quinn')
	await until(() => qp.getByRole('tab', { name: 'Questions' }).isVisible(), 'the tab after joining')
	// A question on the projector gives way to the final standings; the desk keeps its questions there.
	const qdesk = await world.page('laptop', 'light', { moderator: true, label: 'quiz-desk' })
	const qbeam = await world.page('projector', 'dark', { label: 'quiz-projector' })
	await qdesk.goto(APP + '/room/' + quiz.code)
	await qbeam.goto(APP + '/screen/' + quiz.code)
	await qdesk.getByRole('button', { name: 'Start presenting' }).click()
	await closeJoinPanel(qdesk)
	const quizAsker = new ApiPhone(quiz.code)
	await quizAsker.req('GET', '/state')
	await quizAsker.req('POST', '/questions', { text: 'Is this the end?' })
	const qitem = (await api('GET', '/' + quiz.code + '/questions')).items[0]
	await api('POST', '/' + quiz.code + '/questions/' + qitem.id, { action: 'release' })
	await api('POST', '/' + quiz.code + '/questions/' + qitem.id, { action: 'screen' })
	await until(() => qbeam.locator('.scr-qa').isVisible(), 'the quiz projector shows the audience question')
	await primary(qdesk, 'Reveal')
	await primary(qdesk, 'Show final standings')
	await until(() => qdesk.locator('.mod-standings-head', { hasText: 'Final standings' }).isVisible(), 'the desk shows the final standings')
	await until(async () => (await qbeam.locator('.scr-qa').count()) === 0, 'the final standings take the projector')
	await until(() => qdesk.locator('.mod-side .qa-desk').getByText('Is this the end?').isVisible(), 'the desk keeps its questions at the final standings')
	await expectLayout(qdesk, '.pulse-mod', 'final standings with questions')
	const self = await world.room('quiz', 'E2E Q&A self', [{ type: 'choice', question: 'Self?', options: ['A', 'B'], correctIndex: 0, timeLimit: 60 }])
	await api('POST', '/' + self.code + '/pace', { action: 'set', pace: 'self' })
	const sp = await world.page('phone', 'light', { label: 'self-phone' })
	await sp.goto(APP + '/s/' + self.code)
	await sp.locator('.nick-input').waitFor()
	await pickName(sp, 'Sam')
	await sp.waitForTimeout(1500)
	expectEqual(await sp.locator('.qa-tabs').count(), 0, 'no tab in a self-paced quiz')
}
qa.limit = 420
