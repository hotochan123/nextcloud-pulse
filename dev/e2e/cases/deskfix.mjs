// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// deskfix: the small desk fixes of the desk overhaul, step 0.
// - A room without a title is "Untitled" in "My rooms" (never its code as the title); "Set title" opens the
//   deck with the name field focused, and the saved title shows in the list.
// - The join link keeps the room code on one line (laptop and phone).
// - A time limit outside the list (120 s, as from an import) shows as "120 s (from import)", selected, and
//   saving keeps it; "Add image" carries the image icon.
// - The question is a labelled textarea with a counter: 1000 characters (STRESS.md S1.1) grow it to six lines
//   at most, Enter adds no line break but moves to the first answer, a pasted line break becomes a space.
// - The practice run banner ends the practice run (secondary button, with the confirmation).
// - Dark mode: --pulse-meta on the desk resolves to the dark readout value (#c3d2e4) with
//   data-themes="dark", with the default theme on a dark system and with data-themes="" on a dark system, and
//   reads at least 4.5:1 on the desk.
// - Self-paced run view (1366×768): the side column shows a fade at its lower edge while more lies below and
//   none at the end; the bar labels of the projector preview read at least 4.5:1 on fill and on track, light
//   and dark.
// - The deck with the composer open at 1366×768, 1440×900, 820×1180 and 390×844, the run view at all but the
//   phone size (its table scrolls in a box of its own there), light and dark: nothing scrolls sideways or runs past the edge, the background follows the scheme.

import { APP, ApiPhone, api, expect, expectLayout, expectScheme, until } from '../lib/harness.mjs'
import { expectEqual } from '../lib/flows.mjs'

const spaced = (code) => code.replace(/(.{3})(.{3})/, '$1 $2')
const LONG = 'Which of these statements about the water cycle is right, considering evaporation, condensation and precipitation? '.repeat(9).slice(0, 1000)
const QUIZ = { type: 'choice', question: 'Capital of France?', options: ['Berlin', 'Paris', 'Rome'], correctIndex: 1, timeLimit: 120 }
const DEVICES = [
	['laptop', 'laptop'],
	['wide', { viewport: { width: 1440, height: 900 } }],
	['tablet', 'tablet'],
	['phone', 'phone'],
]

// WCAG contrast of two "rgb(…)" colours
function contrast(a, b) {
	const lum = (c) => {
		const [r, g, bl] = c.match(/[\d.]+/g).slice(0, 3).map(Number).map((x) => { x /= 255; return x <= 0.03928 ? x / 12.92 : ((x + 0.055) / 1.055) ** 2.4 })
		return 0.2126 * r + 0.7152 * g + 0.0722 * bl
	}
	const [hi, lo] = [lum(a), lum(b)].sort((x, y) => y - x)
	return (hi + 0.05) / (lo + 0.05)
}

// The colour --pulse-meta resolves to inside the desk, and the first opaque background behind the desk
async function metaOnDesk(page) {
	return page.evaluate(() => {
		const root = document.querySelector('.pulse-mod')
		const probe = document.createElement('span')
		probe.style.color = 'var(--pulse-meta)'
		probe.textContent = 'x'
		root.appendChild(probe)
		const color = getComputedStyle(probe).color
		probe.remove()
		let bg = 'rgb(255, 255, 255)'
		for (let el = root; el; el = el.parentElement) {
			const c = getComputedStyle(el).backgroundColor
			const m = c.match(/[\d.]+/g)
			if (m && (m.length < 4 || Number(m[3]) >= 0.5)) { bg = c; break }
		}
		return { color, bg }
	})
}

export async function deskfix(world) {
	const untitled = await world.room('quiz', '', [])
	const timed = await world.room('quiz', 'E2E deskfix timed', [QUIZ])
	const practice = await world.room('quiz', 'E2E deskfix practice', [{ ...QUIZ, timeLimit: 30 }])
	await api('POST', `/${practice.code}/practice`, { on: true })
	const paced = await world.room('quiz', 'E2E deskfix paced', Array.from({ length: 14 }, (_, i) => ({
		type: 'choice', question: `Question ${i + 1}: which of these answers would you pick when the question runs long?`, options: ['One', 'Two'], correctIndex: 0, timeLimit: 30,
	})))
	await api('POST', `/${paced.code}/pace`, { action: 'set', pace: 'self' })
	await api('POST', `/${paced.code}/pace`, { action: 'open' })
	const idle = new ApiPhone(paced.code)
	await idle.join('Idle')
	const busy = new ApiPhone(paced.code)
	await busy.join('Busy')
	await busy.next(0)
	await busy.req('POST', '/vote', { pollId: paced.polls[0].id, value: paced.polls[0].options[0].id })

	const desk = await world.page('laptop', 'light', { moderator: true, label: 'laptop-light-desk' })

	// ── E1: "Untitled" + "Set title" ──
	await desk.goto(APP + '/')
	// No code in the list (R1): the newest untitled row is this room (the list is newest first).
	const row = desk.locator('.myroom').filter({ has: desk.locator('.myroom-title.is-untitled') }).first()
	await until(() => row.isVisible(), 'the untitled room in "My rooms"')
	const title = row.locator('.myroom-title')
	expectEqual((await title.innerText()).trim(), 'Untitled', 'untitled room title')
	expect(await title.evaluate((el) => el.classList.contains('is-untitled')), 'untitled title is marked is-untitled')
	for (const t of await desk.locator('.myroom-title').allInnerTexts()) {
		expect(!t.includes(untitled.code) && !t.includes(spaced(untitled.code)), 'no room title is the code', t)
	}
	await row.getByRole('button', { name: 'Set title', exact: true }).click()
	await until(() => desk.locator('.deck-rename-input').isVisible(), 'deck opens with the name field')
	expect(await desk.evaluate(() => document.activeElement?.classList.contains('deck-rename-input')), 'name field has the focus')
	await desk.locator('.deck-rename-input').fill('E2E deskfix titled')
	await desk.locator('.deck-rename-input').press('Enter')
	await until(async () => (await api('GET', '/' + untitled.code)).title === 'E2E deskfix titled', 'title saved')
	await desk.goto(APP + '/')
	const titled = desk.locator('.myroom').filter({ hasText: 'E2E deskfix titled' })
	await until(() => titled.isVisible(), 'title in the list')
	expect(await titled.getByRole('button', { name: 'Set title' }).count() === 0, 'no "Set title" once titled')

	// ── E2: the code of the join link stays on one line ──
	for (const device of ['laptop', 'phone']) {
		const p = device === 'laptop' ? desk : await world.page('phone', 'light', { moderator: true, label: 'phone-light-join' })
		await p.goto(APP + '/room/' + timed.code)
		const code = p.locator('.present-aside .join-url-code')
		await until(() => code.count().then((n) => n === 1), `${device}: join link`)
		expectEqual((await code.textContent()).trim(), timed.code, `${device}: code part of the join link`)
		const lines = await code.evaluate((el) => new Set([...el.getClientRects()].map((r) => Math.round(r.top))).size)
		expectEqual(lines, 1, `${device}: lines of the code in the join link`)
		expect((await p.locator('.present-aside .join-url').getAttribute('href')).endsWith('/s/' + timed.code), `${device}: link target`)
	}

	// ── E5 + E6: imported time limit, image icon ──
	await desk.goto(APP + '/room/' + timed.code)
	await desk.locator('.deck-q').first().click()
	const select = desk.locator('.composer .quiz-time select')
	await until(() => select.isVisible(), 'composer with the time field')
	expectEqual(await select.inputValue(), '120', 'selected time')
	expectEqual((await select.locator('option:checked').innerText()).trim(), '120 s (from import)', 'imported time option')
	expect(await desk.locator('.composer .img-pick svg[data-icon="image"]').count() === 1, '"Add image" has the image icon')
	await desk.locator('.composer').getByRole('button', { name: 'Save', exact: true }).click()
	await until(() => desk.locator('.composer').count().then((n) => n === 0), 'composer closes')
	expectEqual((await api('GET', '/' + timed.code)).polls[0].timeLimit, 120, 'time limit after saving unchanged')

	// ── E22 + E23: the question field ──
	await desk.getByRole('button', { name: 'Add question at the end' }).click()
	await desk.locator('.pulse-type-pick .pulse-type[data-type="choice"]').click()
	const q = desk.locator('.composer textarea#pulse-question')
	await until(() => q.isVisible(), 'question textarea')
	expectEqual((await desk.locator('.composer label[for="pulse-question"]').innerText()).trim(), 'Question', 'question label')
	expectEqual((await desk.locator('.composer .q-count').innerText()).trim(), '0 / 1000', 'counter empty')
	const oneLine = await q.evaluate((el) => el.getBoundingClientRect().height)
	await q.fill(LONG)
	expectEqual((await desk.locator('.composer .q-count').innerText()).trim(), '1000 / 1000', 'counter full')
	const size = await q.evaluate((el) => {
		const cs = getComputedStyle(el)
		return { h: el.getBoundingClientRect().height, line: parseFloat(cs.lineHeight), scrolls: el.scrollHeight > el.clientHeight + 1 }
	})
	expect(size.h > oneLine + size.line, 'the field grows with its text', `${size.h} vs ${oneLine}`)
	expect(size.h <= oneLine + 5 * size.line + 2, 'the field stops at six lines', `${size.h} > ${oneLine} + 5 × ${size.line}`)
	expect(size.scrolls, 'beyond six lines the field scrolls')
	await q.fill('First line\nsecond line')
	expectEqual(await q.inputValue(), 'First line second line', 'a pasted line break becomes a space')
	await q.press('End')
	await q.press('Enter')
	expect(!(await q.inputValue()).includes('\n'), 'Enter adds no line break')
	expect(await desk.evaluate(() => !!document.activeElement?.closest('.composer') && document.activeElement.id !== 'pulse-question'), 'Enter moves on to the first answer')
	for (const t of await desk.locator('.composer button').allInnerTexts()) expect(t.trim() !== 'AI', 'no button labelled only "AI"')
	await desk.locator('.composer').getByRole('button', { name: 'Cancel', exact: true }).click()
	// the field was changed: leaving asks first (F18)
	await desk.getByRole('dialog').getByRole('button', { name: 'Discard', exact: true }).click()
	await until(() => desk.locator('.composer').count().then((n) => n === 0), 'composer closes after discarding')

	// ── E18: end the practice run at its banner ──
	await desk.goto(APP + '/room/' + practice.code)
	const banner = desk.locator('.practice-banner')
	await until(() => banner.isVisible(), 'practice banner')
	const end = banner.getByRole('button', { name: 'End practice run', exact: true })
	expect(await end.evaluate((el) => el.classList.contains('is-secondary') && !el.classList.contains('is-primary')), '"End practice run" is secondary')
	await end.click()
	const dialog = desk.getByRole('dialog')
	await until(() => dialog.isVisible(), 'confirmation')
	await dialog.getByRole('button', { name: 'End practice run', exact: true }).click()
	await until(() => banner.count().then((n) => n === 0), 'banner gone')
	expectEqual((await api('GET', '/' + practice.code)).practice, false, 'practice run off on the server')

	// ── E19: dark readout on the desk ──
	const dark = await world.page('laptop', 'dark', { moderator: true, label: 'laptop-dark-desk' })
	await dark.goto(APP + '/room/' + timed.code)
	await until(() => dark.locator('.deck-list').isVisible(), 'dark deck')
	const DARK_READOUT = 'rgb(195, 210, 228)'
	const real = await metaOnDesk(dark)
	expectEqual(real.color, DARK_READOUT, '--pulse-meta on the dark desk (theme as set)')
	expect(contrast(real.color, real.bg) >= 4.5, '--pulse-meta reads on the dark desk', `${real.color} on ${real.bg}`)
	for (const themes of ['dark', 'default', '']) {
		await dark.evaluate((v) => document.body.setAttribute('data-themes', v), themes)
		expectEqual((await metaOnDesk(dark)).color, DARK_READOUT, `--pulse-meta on the desk with data-themes="${themes}" on a dark system`)
	}
	expectEqual((await metaOnDesk(desk)).color, 'rgb(51, 70, 94)', '--pulse-meta on the light desk unchanged')

	// ── E17 + E12: run view, side column and preview ──
	for (const [page, scheme] of [[desk, 'light'], [dark, 'dark']]) {
		await page.goto(APP + '/room/' + paced.code)
		await until(() => page.locator('.pace-run').isVisible(), `${scheme}: run view`)
		const side = page.locator('.pace-side')
		await until(() => side.evaluate((el) => el.classList.contains('has-more-below')), `${scheme}: fade below while more lies below`)
		expect(await side.evaluate((el) => el.scrollHeight > el.clientHeight), `${scheme}: the side column scrolls (test premise)`)
		await side.evaluate((el) => { el.scrollTop = el.scrollHeight })
		await until(() => side.evaluate((el) => !el.classList.contains('has-more-below') && el.classList.contains('has-more-above')), `${scheme}: at the end no fade below, one above`)
		const frame = page.frameLocator('.pace-preview iframe')
		await until(() => frame.locator('.pace-race-row').count().then((n) => n >= 3), `${scheme}: race rows in the preview`)
		const rows = await frame.locator('.pace-race-row').evaluateAll((els) => els.map((el) => {
			const fill = el.querySelector('.srow-fill')
			const track = el.querySelector('.srow-track')
			return {
				label: el.querySelector('.srow-text--track .srow-label')?.textContent,
				fillBg: getComputedStyle(fill).backgroundColor,
				fillInk: getComputedStyle(el.querySelector('.srow-text--fill')).color,
				trackBg: getComputedStyle(track).backgroundColor,
				trackInk: getComputedStyle(el.querySelector('.srow-text--track')).color,
				hasFill: fill.getBoundingClientRect().width > 0,
			}
		}))
		for (const r of rows) {
			if (r.hasFill) expect(contrast(r.fillInk, r.fillBg) >= 4.5, `${scheme}: preview "${r.label}" on its fill`, `${r.fillInk} on ${r.fillBg}`)
			expect(contrast(r.trackInk, r.trackBg) >= 4.5, `${scheme}: preview "${r.label}" on its track`, `${r.trackInk} on ${r.trackBg}`)
		}
		expect(rows.some((r) => r.hasFill), `${scheme}: at least one filled bar (test premise)`)
	}

	// ── Acceptance sizes: deck with the composer open, run view ──
	for (const [name, device] of DEVICES) {
		for (const scheme of ['light', 'dark']) {
			const p = await world.page(device, scheme, { moderator: true, label: `${name}-${scheme}-sizes` })
			await p.goto(APP + '/room/' + timed.code)
			await p.locator('.deck-q').first().click()
			await until(() => p.locator('.composer textarea#pulse-question').isVisible(), `${name} ${scheme}: composer`)
			await p.locator('.composer textarea#pulse-question').fill(LONG)
			await expectLayout(p, '.pulse-mod', `${name} ${scheme}: deck with the composer`)
			await expectScheme(p, '.pulse-mod', scheme, `${name} ${scheme}: deck with the composer`)
			// The run view on a phone keeps its table in a box that scrolls sideways on purpose (the
			// run view is unchanged apart from its side column and preview): checked from the tablet up.
			if (name === 'phone') { await p.close(); continue }
			await p.goto(APP + '/room/' + paced.code)
			await until(() => p.locator('.pace-run').isVisible(), `${name} ${scheme}: run view`)
			await expectLayout(p, '.pulse-mod', `${name} ${scheme}: run view`)
			await expectScheme(p, '.pulse-mod', scheme, `${name} ${scheme}: run view`)
			await p.close()
		}
	}
}
deskfix.limit = 300
