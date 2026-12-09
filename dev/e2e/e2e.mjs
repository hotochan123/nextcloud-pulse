#!/usr/bin/env node
// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Browser tests of Pulse. Started by dev/e2e/run.sh inside the Playwright container; see dev/e2e/README.md.
//
//   compose    the moderator composes a poll and a quiz with every question type in the composer
//   poll       the poll runs live: two phones join and answer every type, one changes its vote, reveal
//   quiz       the quiz runs live: names, right and wrong answers, free text graded on the desk, reveal,
//              leaderboard, final standings, CSV export
//   paced      the quiz self-paced (race): a phone plays through and gets its verdict after each question
//   pacedhide  self-paced quiz: the desk hides a free-text answer on the results overview, the end view after
//              the release and the results CSV follow, "Show" brings it back
//   pacedslides slides at own pace: the phone shows a slide as a card (heading, text, portrait image, "Next"),
//              no timer or answers, a closing slide with "I’m done", the desk counts the player finished
//   longq      a question of 1000 characters shows whole in the desk's lists, on the phone and in its answers after
//              a self-paced quiz, and on the results overview (laptop and phone-sized)
//   partial    quiz switch "Partial credit": the composer's switch, "Partly right – 67 %" on a phone live and at own
//              pace, the credit line on the projector (matching of eight long pairs, 400 answers)
//   histtap    scale 1–20 with 400 votes: on a zoomed phone (and desk) a tap on a column shows its value and votes
//              while the counts are left out; a laptop desk where they fit shows nothing
//   layout     desk and phone page on laptop, tablet and phone, light and dark: nothing runs past the screen
//   filter     filter before the projector with a fake AI provider: AI help switch and its phone notice, a
//              flagged word held back until "Show", "Hide" on the desk, a slow check going through after 10 s
//   ai         the AI quiz draft in the composer against a fake text-generation provider (dev/e2e/fakeai)
//   summary    the AI summary on the results overview (fake provider): numbers, key points, top 3, Save in Files
//   themes     "Group with AI" with the fake provider: themes on the desk first, on the projector after "Show
//              themes on projector" (in a quiz after the reveal), "Back to answers", a failing grouping
//   admin      the admin section "Pulse" (allow AI, daily limit) and the AI notice of a fresh account (fake provider)
//   grading    the AI grading suggestion with the fake provider: proposals per open free-text answer, nothing counts
//              before "Accept all", flipping one, the cross afterwards, a failing task, 44 px targets
//   qa         audience questions: a phone asks, the desk releases, the other phone upvotes, the projector shows
//              one, answered and hidden, the tab stays on a new question, stress texts S10, AI flag, CSV
//   reactions  live reactions: six buttons on the phone (lobby, question, result, tab), the desk counts, emojis rise
//              beside the projector stage, the switch "Reactions on projector", the lock after eleven taps
//   deskhint   the desk's strip from five people on ❓ or 🐢 (never on the projector), gone below five, "OK" until more
//              join in, two strips; S13.1 three-digit counts on laptop 1280×720, tablet dark and a 390 px phone
//   deskbar    the desk while presenting: one filled button, header and control bar in one line, the time pill,
//              grading as a choice and an eye per answer, six reactions in a grid, "No connection" after two
//              missed polls; four sizes light and dark
//   slides     a slide between two quiz questions: "Watch the screen" on the phone, heading and text on the
//              projector and in the embed, no "Reveal" on the desk, a vote refused, the summary without it
//   nicknames  "Generated nicknames": three names to pick on the phone in its language (de/en), "Roll again", no free
//              input, a free name refused by the server, the name form inside the screen at zoom 200 %
//   settings   the deck's room settings: the line "How the session runs: …" under the title and its dialog with
//              switches (each works, the line and the server follow, the practice run asks), the deck menu without
//              check items, locks of an open self-paced quiz, 1440, tablet and phone in German: nothing sideways
//   share      sharing a deck: the owner's dialog (laptop, tablet dark), a colleague who edits and runs an own copy,
//              one who may only use it; no code and no results of the owner reach a colleague (adds two accounts)
//   editconflict  owner and colleague save the same question: the later save gets the conflict notice in the
//              composer (who, when, what differs), "Save my version" and "Use the version of …"; 1366 to 390 px
//   knorke     "To Knorke board" against the real Knorke of the stack: free-text answers from the desk (laptop) as
//              notes in a frame on a new board, equal ones with ×n, the hidden one left out; again to the same board
//              as an existing one (a frame right of the first); a word cloud from the results overview on a phone
//   mindmap    "Mind map to Knorke" against the real Knorke and the fake AI: the themes of a word cloud as one mind
//              map on a new board (question, a branch per theme, "Other", the hidden word left out, ×n), the board
//              opens in Knorke; a second one right of the first; six long themes on a phone and a tablet (S12)
//   knorkeheld answers the AI check holds back or still checks stay off a Knorke board (mind map and notes), the
//              dialog says how many under its send button, live while it is open; 120 + 3 on a phone (S11.4)
//   projector  the projector page in windows of the size sweep (stress/sweep.mjs: 1280×720, a 4:3, a 21:9 and a
//              browser window size of this run's sample), light and dark, every question open and revealed,
//              leaderboard and race: nothing runs past the stage
//   deckside   the deck's right column (last round, get questions, access with a small code) and its rows: meta line,
//              "Present from here", Insert below, delete with Undo (after the undo time, on leaving), 1366 to 390 px
//   rowcomposer the composer opens at the row of its question (one open, framed, second click closes), asks before
//              dropping changes, keeps one order for every type, names the votes it resets, says "Not saved" in place
//   typepick   a new question starts with the grid of its types (name + sentence), editing switches the type in a
//              menu keeping what was written, the correct switch is a radio or checkbox, the phone has a bottom bar
//   roomlist   "My rooms" as rows: the state in words ("Running" only with phones in the room, "Open · x of y
//              finished", "Practice run"), last used, last round, results symbol, ⋯, no code; search, filter, order,
//              the "New room" dialog, the landing, the load error and "This room no longer exists"; 1366 to 390 px
//   overview   the summary as an overview: header without a filled button, Export ▾ and ⋯, tiles (participants,
//              content, first place or most chosen, to be graded), jump marks with the share of full marks, 1366
//              to 390 px light and dark, STRESS S23.1
//   stressPoll, stressQuiz, stressBoard
//              the stress catalog (stress/catalog.mjs, STRESS.md) on projector, desk and phone in the sizes of this
//              run's sample of the sweep (stress/sweep.mjs), light and dark: stored as written, nothing past the
//              screen or stage, no text over text, no line cut in part
//
// Output: a line "seed <n>" (the sample of the size sweep), then "ok <case>" or "FAIL <case>: <message>" per case,
// "known <id>: <finding>" for catalog cases marked open, then "E2E <ok>/<failed>". Exit 0 / 1.
// Knobs: PULSE_E2E_ONLY=a,b (cases), PULSE_E2E_REPEAT=n (each case n times), PULSE_E2E_TIMEOUT (s per case,
// default 180; the stress cases 420), PULSE_E2E_SEED=n (replays a sample), PULSE_E2E_SWEEP=all (every size for every
// catalog case), PULSE_E2E_CATALOG=S1.3,S2.2 (some catalog cases), PULSE_E2E_COLLECT=1 (catalog findings as "known",
// for fixing many at once), PULSE_E2E_TRACE=1 (time of each stress step on stderr),
// PULSE_E2E_SELFTEST=fail|overflow|stage|overlap (proves that a red case turns the run red).

import { writeFileSync } from 'node:fs'
import { join } from 'node:path'
import { OUT, SELFTEST, URL_BASE, USER, World, api, expect, login } from './lib/harness.mjs'
import { compose } from './cases/compose.mjs'
import { poll } from './cases/poll.mjs'
import { quiz } from './cases/quiz.mjs'
import { paced } from './cases/paced.mjs'
import { pacedhide } from './cases/pacedhide.mjs'
import { pacedslides } from './cases/pacedslides.mjs'
import { longq } from './cases/longq.mjs'
import { histtap } from './cases/histtap.mjs'
import { layout } from './cases/layout.mjs'
import { projector } from './cases/projector.mjs'
import { filter } from './cases/filter.mjs'
import { ai } from './cases/ai.mjs'
import { summary } from './cases/summary.mjs'
import { themes } from './cases/themes.mjs'
import { admin } from './cases/admin.mjs'
import { grading } from './cases/grading.mjs'
import { qa } from './cases/qa.mjs'
import { reactions } from './cases/reactions.mjs'
import { deskhint } from './cases/deskhint.mjs'
import { slides } from './cases/slides.mjs'
import { nicknames } from './cases/nicknames.mjs'
import { settings } from './cases/settings.mjs'
import { share } from './cases/share.mjs'
import { editconflict } from './cases/editconflict.mjs'
import { knorke } from './cases/knorke.mjs'
import { mindmap } from './cases/mindmap.mjs'
import { knorkeheld } from './cases/knorkeheld.mjs'
import { deckfile } from './cases/deckfile.mjs'
import { partial } from './cases/partial.mjs'
import { deskfix } from './cases/deskfix.mjs'
import { deckside } from './cases/deckside.mjs'
import { presence } from './cases/presence.mjs'
import { deskbar } from './cases/deskbar.mjs'
import { desktasks } from './cases/desktasks.mjs'
import { deskcontent } from './cases/deskcontent.mjs'
import { rowcomposer } from './cases/rowcomposer.mjs'
import { typepick } from './cases/typepick.mjs'
import { roomlist } from './cases/roomlist.mjs'
import { overview } from './cases/overview.mjs'
import { KNOWN, PLAN, stressBoard, stressPoll, stressQuiz } from './cases/stress.mjs'

const CASES = { compose, poll, quiz, paced, pacedhide, pacedslides, longq, histtap, layout, projector, filter, ai, summary, themes, admin, grading, qa, reactions, deskhint, slides, nicknames, settings, share, editconflict, deckfile, partial, deskfix, deckside, rowcomposer, typepick, roomlist, overview, presence, deskbar, desktasks, deskcontent, knorke, mindmap, knorkeheld, stressPoll, stressQuiz, stressBoard }
const only = (process.env.PULSE_E2E_ONLY || '').split(',').map((s) => s.trim()).filter(Boolean)
const repeat = Math.max(1, Number(process.env.PULSE_E2E_REPEAT) || 1)
const limit = Math.max(10, Number(process.env.PULSE_E2E_TIMEOUT) || 180) * 1000
console.log(`seed ${PLAN.seed}`)

if (!URL_BASE || !USER) {
	console.error('PULSE_E2E_URL and PULSE_E2E_USER are not set: start dev/e2e/run.sh, not this file')
	process.exit(2)
}
for (const name of only) {
	if (!CASES[name]) {
		console.error(`unknown case "${name}" (cases: ${Object.keys(CASES).join(', ')})`)
		process.exit(2)
	}
}

const { chromium } = await import(process.env.PULSE_E2E_PW || 'playwright-core')
let browser
try {
	browser = await chromium.launch()
} catch (e) {
	console.error('chromium did not start: ' + e.message.split('\n')[0])
	process.exit(2)
}
let auth
try {
	auth = await login(browser)
} catch (e) {
	console.error('login failed: ' + e.message.split('\n')[0])
	await browser.close()
	process.exit(2)
}

// What one case leaves for a later one (compose → poll/quiz: the rooms composed in the browser)
const shared = {}
const report = []
let ok = 0
let failed = 0
for (const [name, fn] of Object.entries(CASES)) {
	if (only.length && !only.includes(name)) continue
	for (let run = 1; run <= repeat; run++) {
		const label = repeat > 1 ? `${name}#${run}` : name
		const world = new World(browser, label, auth)
		// a case may need more time than the default (fn.limit, in s), never less than PULSE_E2E_TIMEOUT
		const caseLimit = Math.max(limit, (fn.limit || 0) * 1000)
		const started = Date.now()
		let error = null
		let timer
		try {
			await Promise.race([
				(async () => {
					await fn(world, shared)
					if (SELFTEST === 'fail' && name === 'compose') expect(false, 'self-test: this case is meant to fail')
				})(),
				new Promise((_, reject) => { timer = setTimeout(() => reject(new Error(`case took longer than ${caseLimit / 1000} s`)), caseLimit) }),
			])
		} catch (e) {
			error = e
		} finally {
			clearTimeout(timer)
		}
		const secs = Math.round((Date.now() - started) / 1000)
		if (error) {
			failed++
			const msg = String(error.message || error).split('\n')[0]
			console.log(`FAIL ${label}: ${msg}`)
			await world.screenshots()
			const errs = world.pages.flatMap((p) => p.e2eErrors.map((m) => `${p.e2eLabel}: ${m}`))
			report.push({ case: label, ok: false, secs, message: String(error.stack || error), pageErrors: errs })
		} else {
			ok++
			console.log(`ok ${label} (${secs} s)`)
			report.push({ case: label, ok: true, secs })
		}
		for (const k of KNOWN.splice(0)) console.log(`known ${k}`)
		await world.close()
	}
}
for (const code of shared.leftover || []) await api('DELETE', '/' + code).catch(() => {})
await browser.close()
writeFileSync(join(OUT, 'report.json'), JSON.stringify(report, null, '\t') + '\n')
console.log(`E2E ${ok}/${failed}`)
process.exit(failed ? 1 : 0)
