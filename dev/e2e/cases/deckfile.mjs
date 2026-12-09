// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// deckfile: export and import of a deck file (.pulse). A quiz with every quiz type, a picture and an explanation,
// built over the API. On the laptop (light) the room card's "Export deck" shows the notice about the solutions,
// "Download" gives a ZIP with deck.json; "Import a deck" (⋯ of "My rooms") on the start page reads it into a preview with every
// question ticked, "Create room with 8 questions" opens the new room with the same deck (compared over the API,
// solutions by position, picture there). In a poll room's composer "Add questions from file" adds the poll types
// at the end and says the quiz types cannot go in; "Import as new quiz room" makes a quiz of the whole file. The
// stress rooms of the catalog (poll, quiz) go through export and import over the API and come back the same.
// The preview with the stress questions S14 (STRESS.md) on the laptop and on phones of 390 and 360 px (dark):
// nothing past the screen, Tab stays in the dialog, Escape closes it.
// Other tools: the spreadsheet template "Excel (XLSX)" downloaded from the dialog and read back gives a quiz room
// with its two questions; a GIFT file with essays (S15) lists them as "Not supported" with the reason and counts
// only the question that gets in, on phones of 390 and 360 px (dark), the template buttons reached by Tab.
// Moodle XML: a quiz room's card exports it (format choice, notice on what is left out, an .xml read back with every
// question), a poll room offers no format choice; a Moodle file with two categories (S16) shows one head per
// category and the notice, Space on a head leaves the category out, and the room gets only the other one.

import { readFileSync } from 'node:fs'
import { APP, appFetch, api, expect, expectLayout, until, uploadImage } from '../lib/harness.mjs'
import { expectEqual, openDeckImport } from '../lib/flows.mjs'
import { CASES as STRESS, DECKFILE_STRESS, GIFT_STRESS, MOODLE_STRESS, ROOMS } from '../stress/catalog.mjs'
import { stripes } from '../stress/png.mjs'

const QUIZ = [
	{ type: 'choice', question: 'Capital of France?', options: ['Berlin', 'Paris', 'Rome'], correctIndex: 1, timeLimit: 20, explanation: 'Paris since 987.' },
	{ type: 'truefalse', question: 'The earth is flat.', correctIndex: 1, timeLimit: 10 },
	{ type: 'multi', question: 'Primes?', options: ['2', '4', '5'], correctIndexes: [0, 2], timeLimit: 30 },
	{ type: 'number', question: 'Moon landing?', target: 1969, tolerance: 2, timeLimit: 40 },
	{ type: 'text', question: 'Capital of Italy?', answers: ['Rome', 'Roma'], timeLimit: 30 },
	{ type: 'rank', question: 'Small to big', options: ['Mouse', 'Cat', 'Horse'], timeLimit: 30 },
	{ type: 'match', question: 'Countries', pairs: [{ left: 'DE', right: 'Berlin' }, { left: 'FR', right: 'Paris' }], timeLimit: 30 },
	{ type: 'slide', question: 'Break', text: 'Coffee\nTen minutes' },
]

/** A question as the composer would send it, with solutions by position, for comparing two decks. */
function shape(p) {
	const labels = (list) => (list || []).map((o) => o.label)
	const at = (id) => (p.options || []).findIndex((o) => String(o.id) === String(id))
	const key = p.answerKey || {}
	const out = { type: p.type, question: p.question, options: labels(p.options), image: !!p.image, timeLimit: p.timeLimit, explanation: p.explanation || '' }
	if (p.correctOption) out.correct = at(p.correctOption)
	if (key.correct) out.correct = key.correct.map(at).sort()
	if (key.order) out.order = key.order.map(at)
	if (key.accepted) out.accepted = key.accepted
	if ('target' in key) out.number = [key.target, key.tolerance]
	if (p.match) {
		const targets = Object.fromEntries(p.match.targets.map((t) => [t.id, t.label]))
		out.pairs = p.match.items.map((it, i) => [it.label, key.map ? targets[key.map[it.id]] : p.match.targets[i].label])
	}
	if (p.scale) out.scale = { ...p.scale, aspects: (p.scale.aspects || []).map((a) => [a.label, a.poleLow, a.poleHigh]) }
	if (p.slide) out.slide = p.slide
	if (p.type === 'words') out.maxWords = p.maxWords
	return out
}

async function exportBytes(code) {
	const r = await appFetch('GET', '/api/1.0/rooms/' + code + '/deck')
	expect(r.status === 200, 'export answers 200', r.status)
	return Buffer.from(await r.arrayBuffer())
}

async function importAsRoom(bytes, name = 'deck.pulse') {
	const form = new FormData()
	form.append('file', new Blob([bytes]), name)
	const r = await appFetch('POST', '/api/1.0/import', form)
	const data = await r.json()
	expect(r.status === 201, 'import answers 201', data)
	return data
}

async function sameDeck(fromCode, toCode, label) {
	const a = (await api('GET', '/' + fromCode)).polls.map(shape)
	const b = (await api('GET', '/' + toCode)).polls.map(shape)
	expectEqual(b, a, label)
}

/** The import dialog with a file of the device, until its preview shows. */
async function preview(page, opener, file, count) {
	await opener()
	const dialog = page.getByRole('dialog')
	await dialog.waitFor()
	await dialog.locator('input[type="file"]').setInputFiles(file)
	await until(async () => await dialog.locator('.dfi-q').count() === count, `preview with ${count} questions`, 30000)
	return dialog
}

async function tabStaysInside(page, dialog, what) {
	for (let i = 0; i < 12; i++) {
		await page.keyboard.press('Tab')
		const inside = await dialog.evaluate((d) => d.contains(document.activeElement))
		expect(inside, `${what}: Tab stays in the dialog (${i + 1})`)
	}
}

export async function deckfile(world) {
	// the source quiz, with a picture on its first question
	const src = await world.room('quiz', 'Deck file quiz', QUIZ)
	await uploadImage(src.code, src.polls[0].id, stripes(320, 200))
	const pollRoom = await world.room('poll', 'Deck file poll', [{ type: 'words', question: 'One word', maxWords: 1 }])

	const page = await world.page('laptop', 'light', { moderator: true, label: 'desk' })
	await page.goto(APP + '/')

	// Export from the room card: the notice about the solutions, a ZIP with deck.json
	const card = page.locator('.myroom', { hasText: 'Deck file quiz' })
	await card.getByRole('button', { name: /^Actions for / }).click()
	await page.getByRole('menuitem', { name: 'Export deck' }).click()
	const exp = page.getByRole('dialog', { name: 'Export deck' })
	await exp.waitFor()
	expect((await exp.textContent()).includes('The file contains the solutions.'), 'export dialog names the solutions')
	await expectLayout(page, '.dfx', 'export dialog laptop')
	const [download] = await Promise.all([page.waitForEvent('download'), exp.getByRole('button', { name: 'Download' }).click()])
	const path = await download.path()
	const bytes = readFileSync(path)
	expect(bytes.subarray(0, 2).toString() === 'PK', 'the download is a ZIP')
	expect(bytes.includes(Buffer.from('deck.json')), 'the ZIP holds deck.json')
	expect(!bytes.includes(Buffer.from(src.code)), 'the file does not carry the room code')
	expect(download.suggestedFilename().endsWith('.pulse'), 'the download is a .pulse file', download.suggestedFilename())
	await exp.waitFor({ state: 'detached' })

	// Import on the start page: preview, then a new room with the same deck
	const file = { name: 'quiz.pulse', mimeType: 'application/zip', buffer: bytes }
	const dialog = await preview(page, () => openDeckImport(page), file, QUIZ.length)
	expectEqual(await dialog.locator('.dfi-check:checked').count(), QUIZ.length, 'every question ticked')
	await expectLayout(page, '.dfi', 'import preview laptop')
	await dialog.getByRole('button', { name: `Create room with ${QUIZ.length} questions` }).click()
	await dialog.waitFor({ state: 'detached' })
	await until(async () => /\/room\/[A-Za-z0-9]{6}/.test(page.url()) && !page.url().includes(src.code), 'the new room opens')
	const newCode = page.url().match(/\/room\/([A-Za-z0-9]{6})/)[1]
	world.track(newCode)
	await until(async () => await page.locator('.deck-item').count() === QUIZ.length, 'the new room shows the deck')
	await sameDeck(src.code, newCode, 'imported deck equals the original')

	// A poll room's type grid ("From file"): the poll types go in, the quiz types are named
	await page.goto(APP + '/room/' + pollRoom.code)
	const opener = page.getByRole('button', { name: 'Add question at the end' })
	await opener.waitFor()
	await opener.click()
	const pd = await preview(page, () => page.locator('.pulse-type-pick').getByRole('button', { name: 'From file', exact: true }).click(), file, QUIZ.length)
	expect((await pd.textContent()).includes('4 quiz questions cannot go into a poll room.'), 'notice on the quiz types')
	expectEqual(await pd.locator('.dfi-check:disabled').count(), 4, 'the quiz types cannot be ticked')
	await pd.getByRole('button', { name: 'Add 4 questions' }).click()
	await pd.waitFor({ state: 'detached' })
	await until(async () => await page.locator('.deck-item').count() === 5, 'four questions added to the poll')
	const pollDeck = (await api('GET', '/' + pollRoom.code)).polls.map((p) => p.type)
	expectEqual(pollDeck, ['words', 'choice', 'rank', 'match', 'slide'], 'poll deck after the import')

	await page.getByRole('button', { name: 'Add question at the end' }).click()
	const pd2 = await preview(page, () => page.locator('.pulse-type-pick').getByRole('button', { name: 'From file', exact: true }).click(), file, QUIZ.length)
	await pd2.getByRole('button', { name: 'Import as new quiz room' }).click()
	await pd2.waitFor({ state: 'detached' })
	await until(async () => /\/room\/[A-Za-z0-9]{6}/.test(page.url()) && !page.url().includes(pollRoom.code), 'the new quiz room opens')
	const quizCode = page.url().match(/\/room\/([A-Za-z0-9]{6})/)[1]
	world.track(quizCode)
	const quizRoom = await api('GET', '/' + quizCode)
	expectEqual([quizRoom.mode, quizRoom.polls.length], ['quiz', QUIZ.length], 'a quiz room with the whole file')

	// The stress rooms of the catalog through export and import (API): the same deck comes back
	for (const roomId of ['poll', 'quiz']) {
		const qs = STRESS.filter((c) => c.room === roomId)
		const room = await world.room(ROOMS[roomId].mode, ROOMS[roomId].title, qs.map((c) => c.q))
		for (const [i, c] of qs.entries()) {
			if (c.image) await uploadImage(room.code, room.polls[i].id, stripes(...c.image))
		}
		const back = await importAsRoom(await exportBytes(room.code))
		world.track(back.room.code)
		expectEqual(back.skipped, [], `stress ${roomId}: nothing skipped`)
		await sameDeck(room.code, back.room.code, `stress ${roomId}: imported deck equals the original`)
	}

	// The preview with the stress questions S14 on the laptop and on phones (dark)
	const stressFile = { name: 'stress.json', mimeType: 'application/json', buffer: Buffer.from(JSON.stringify({ format: 'pulse-deck', version: 1, title: 'S14', mode: 'quiz', questions: DECKFILE_STRESS.map((c) => c.q) })) }
	const views = [
		['laptop', 'light', 'laptop'],
		['phone', 'dark', '390'],
		[{ viewport: { width: 360, height: 740 }, hasTouch: true, isMobile: true, deviceScaleFactor: 3 }, 'dark', '360'],
	]
	for (const [device, scheme, label] of views) {
		const p = await world.page(device, scheme, { moderator: true, label: 'preview-' + label })
		await p.goto(APP + '/')
		const d = await preview(p, () => openDeckImport(p), stressFile, DECKFILE_STRESS.length)
		const valid = await d.locator('.dfi-check').evaluateAll((els) => els.map((el) => !el.disabled))
		expectEqual(valid, [true, true, false, false], `S14 preview ${label}: which questions can go in`)
		await expectLayout(p, '.dfi', `S14 preview ${label}`, false, { text: true })
		const box = await d.locator('.dfi-q-head').first().boundingBox()
		expect(box && box.height >= 44, `S14 preview ${label}: rows at least 44 px`, box)
		const btn = await d.getByRole('button', { name: 'Cancel' }).boundingBox()
		expect(btn && btn.height >= 44, `S14 preview ${label}: Cancel at least 44 px`, btn)
		await tabStaysInside(p, d, `S14 preview ${label}`)
		await p.keyboard.press('Escape')
		await d.waitFor({ state: 'detached' })
	}

	// Other tools: the spreadsheet template, downloaded and read back
	await page.goto(APP + '/')
	await openDeckImport(page)
	const td = page.getByRole('dialog')
	await td.waitFor()
	const [tpl] = await Promise.all([page.waitForEvent('download'), td.getByRole('button', { name: 'Excel (XLSX)' }).click()])
	expectEqual(tpl.suggestedFilename(), 'pulse-questions.xlsx', 'template file name')
	const xlsx = readFileSync(await tpl.path())
	expect(xlsx.subarray(0, 2).toString() === 'PK', 'the template is an XLSX (ZIP)')
	await td.locator('input[type="file"]').setInputFiles({ name: 'pulse-questions.xlsx', mimeType: '', buffer: xlsx })
	await until(async () => await td.locator('.dfi-q').count() === 2, 'template preview with 2 questions', 30000)
	expectEqual((await td.locator('.dfi-name').textContent()).trim(), 'pulse-questions', 'title from the file name')
	await td.getByRole('button', { name: 'Create room with 2 questions' }).click()
	await td.waitFor({ state: 'detached' })
	await until(async () => /\/room\/[A-Za-z0-9]{6}/.test(page.url()) && !page.url().includes(pollRoom.code), 'the template room opens')
	const tplCode = page.url().match(/\/room\/([A-Za-z0-9]{6})/)[1]
	world.track(tplCode)
	const tplRoom = await api('GET', '/' + tplCode)
	expectEqual([tplRoom.mode, tplRoom.polls.map((p) => p.type)], ['quiz', ['choice', 'multi']], 'template room: a quiz with its two questions')

	// A GIFT file with essays (S15) on phones (dark)
	const giftFile = { name: 'unit.gift', mimeType: '', buffer: Buffer.from(GIFT_STRESS.map((c) => c.gift).join('\n\n')) }
	for (const [device, label] of [['phone', '390'], [{ viewport: { width: 360, height: 740 }, hasTouch: true, isMobile: true, deviceScaleFactor: 3 }, '360']]) {
		const p = await world.page(device, 'dark', { moderator: true, label: 'gift-' + label })
		await p.goto(APP + '/')
		await openDeckImport(p)
		const gd = p.getByRole('dialog')
		await gd.waitFor()
		for (const name of ['CSV', 'Excel (XLSX)']) {
			const b = await gd.getByRole('button', { name }).boundingBox()
			expect(b && b.height >= 44, `GIFT : template button  at least 44 px`, b)
		}
		let reached = 0
		for (let i = 0; i < 8 && reached < 2; i++) {
			await p.keyboard.press('Tab')
			if (await gd.evaluate((d) => d.contains(document.activeElement) && /dfi-template-/.test(document.activeElement.className))) reached++
		}
		expectEqual(reached, 2, `GIFT : Tab reaches both template buttons`)
		await expectLayout(p, '.dfi', `GIFT source `, false, { text: true })
		await gd.locator('input[type="file"]').setInputFiles(giftFile)
		await until(async () => await gd.locator('.dfi-q').count() === GIFT_STRESS.length, `GIFT preview `, 30000)
		const metas = await gd.locator('.dfi-q-meta').allTextContents()
		expectEqual(metas.map((m) => m.trim()), ['Not supported', 'Not supported', 'True/False'], `GIFT : types`)
		expectEqual(await gd.locator('.dfi-q-reason').allTextContents(), ['Essay questions are not supported in Pulse.', 'Essay questions are not supported in Pulse.'], `GIFT : reasons`)
		await gd.getByRole('button', { name: 'Create room with 1 question' }).waitFor()
		await expectLayout(p, '.dfi', `S15 preview `, false, { text: true })
		await p.keyboard.press('Escape')
		await gd.waitFor({ state: 'detached' })
	}

	// Moodle XML: export of a quiz room from its card, the file read back over the API
	await page.goto(APP + '/')
	// the imports above made copies of the same name with the same deck: any of them will do
	const qcard = page.locator('.myroom', { hasText: 'Deck file quiz' }).first()
	await qcard.getByRole('button', { name: /^Actions for / }).click()
	await page.getByRole('menuitem', { name: 'Export deck' }).click()
	const mexp = page.getByRole('dialog', { name: 'Export deck' })
	await mexp.waitFor()
	await mexp.getByLabel('Moodle XML').check()
	expect((await mexp.textContent()).includes('Moodle has no time limits, pace or speed points'), 'the Moodle export says what is left out')
	await expectLayout(page, '.dfx', 'Moodle export dialog laptop')
	const [mdl] = await Promise.all([page.waitForEvent('download'), mexp.getByRole('button', { name: 'Download' }).click()])
	expect(mdl.suggestedFilename().endsWith('.xml'), 'the Moodle download is an .xml file', mdl.suggestedFilename())
	const mbytes = readFileSync(await mdl.path())
	expect(mbytes.subarray(0, 5).toString() === '<?xml', 'the Moodle download is XML')
	await mexp.waitFor({ state: 'detached' })
	const mback = await importAsRoom(mbytes, mdl.suggestedFilename())
	world.track(mback.room.code)
	expectEqual([mback.added, mback.skipped], [QUIZ.length, []], 'the Moodle file read back gives every question')

	// a poll room offers no Moodle XML
	const pcard = page.locator('.myroom', { hasText: 'Deck file poll' }).first()
	await pcard.getByRole('button', { name: /^Actions for / }).click()
	await page.getByRole('menuitem', { name: 'Export deck' }).click()
	const pexp = page.getByRole('dialog', { name: 'Export deck' })
	await pexp.waitFor()
	expectEqual(await pexp.locator('.dfx-formats').count(), 0, 'no format choice for a poll room')
	await page.keyboard.press('Escape')
	await pexp.waitFor({ state: 'detached' })

	// Moodle XML import (S16): grouped by category, a category left out, on the laptop and phones (dark)
	const moodleFile = { name: 'Moodle Fragen.xml', mimeType: '', buffer: moodleXml([
		['Unit 1', [
			moodleChoice('Q1', '<p>Capital of <b>Austria</b>?</p>', [[100, 'Vienna'], [0, 'Graz']]),
			'<question type="essay"><name><text>Essay</text></name><questiontext format="html"><text>Write.</text></questiontext></question>',
		]],
		[MOODLE_STRESS.longCategory, [
			moodleChoice('Q2', `<p>${MOODLE_STRESS.noticeStem}</p><table><tr><td>1</td></tr></table>`, [[100, 'Ja'], [50, 'Vielleicht'], [0, 'Nein']]),
			'<question type="truefalse"><name><text>TF</text></name><questiontext format="html"><text>Ja?</text></questiontext><answer fraction="100"><text>true</text></answer><answer fraction="0"><text>false</text></answer></question>',
		]],
	]) }
	for (const [device, scheme, label] of views) {
		const p = await world.page(device, scheme, { moderator: true, label: 'moodle-' + label })
		await p.goto(APP + '/')
		const md = await preview(p, () => openDeckImport(p), moodleFile, 4)
		expectEqual((await md.locator('.dfi-group-name').allTextContents()).map((s) => s.trim()), ['Unit 1', MOODLE_STRESS.longCategory], `S16 ${label}: one head per category`)
		expectEqual((await md.locator('.dfi-q-notice').allTextContents()).map((s) => s.trim()), ['Display simplified. Only the full-mark answer counts in Pulse.'], `S16 ${label}: the notice`)
		await expectLayout(p, '.dfi', `S16 preview ${label}`, false, { text: true })
		const head = await md.locator('.dfi-group-head').first().boundingBox()
		expect(head && head.height >= 44, `S16 ${label}: category head at least 44 px`, head)
		// keyboard: Space on the first category's tick leaves its question out
		await md.locator('.dfi-group-check').first().focus()
		await p.keyboard.press('Space')
		await md.getByRole('button', { name: 'Create room with 2 questions' }).waitFor()
		expectEqual(await md.locator('.dfi-group-check').first().isChecked(), false, `S16 ${label}: the category is off`)
		if (label !== 'laptop') {
			await p.keyboard.press('Escape')
			await md.waitFor({ state: 'detached' })
			continue
		}
		await md.getByRole('button', { name: 'Create room with 2 questions' }).click()
		await md.waitFor({ state: 'detached' })
		await until(async () => /\/room\/[A-Za-z0-9]{6}/.test(p.url()), 'the Moodle room opens')
		const mCode = p.url().match(/\/room\/([A-Za-z0-9]{6})/)[1]
		world.track(mCode)
		const mRoom = await api('GET', '/' + mCode)
		expectEqual([mRoom.mode, mRoom.title, mRoom.polls.map((q) => q.type)], ['quiz', 'Moodle Fragen', ['choice', 'truefalse']], 'Moodle room: only the questions of the category kept')
	}
}

/** A Moodle XML file: [category, [question XML …]] in order. */
function moodleXml(groups) {
	const esc = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
	const parts = ['<?xml version="1.0" encoding="UTF-8"?>', '<quiz>']
	for (const [category, questions] of groups) {
		parts.push(`<question type="category"><category><text>$course$/top/${esc(category)}</text></category></question>`, ...questions)
	}
	parts.push('</quiz>')
	return Buffer.from(parts.join('\n'))
}

/** A Moodle single choice: answers as [fraction, text]. */
function moodleChoice(name, html, answers) {
	return `<question type="multichoice"><name><text>${name}</text></name><questiontext format="html"><text><![CDATA[${html}]]></text></questiontext><single>true</single>`
		+ answers.map(([f, t]) => `<answer fraction="${f}"><text>${t}</text></answer>`).join('') + '</question>'
}
deckfile.limit = 600
