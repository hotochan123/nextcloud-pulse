// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The stress catalog of dev/e2e/STRESS.md as data: rooms and questions the server accepts, with the answers,
// nicknames and images that go with them. The E2E cases of cases/stress.mjs build the rooms from it and run each
// case through its views and states (see STRESS.md and dev/e2e/README.md).
//
// A case:
//   id        the id of STRESS.md (S1.3), with a letter for a part of one (S7.2b)
//   room      the room it runs in: cases of one room share it, in catalog order (ROOMS below)
//   q         the question, the body of POST /rooms/{code}/polls, with the exact characters of STRESS.md
//   stored    only where the server changes the text on purpose: the question as it is kept (why: in a comment)
//   answers   answers of players over the public API: an option index (choice, truefalse), a list of indexes
//             (multi), a string (text), a number or string (number), a list of words (words)
//   demo      the desk's demo votes after the answers (several calls when more than 200)
//   samples   free text: the answers the results must show exactly as written
//   image     a generated PNG uploaded to the question: [width, height]
//   views     projector, desk, phone (default: all three)
//   states    open, answered, revealed, empty (default: open, answered, revealed); empty = revealed with no answer
//   uncut     the ends of the option labels, where they differ, must show whole, never cut with an ellipsis (a cut
//             end hides the difference; the projector's one-line rows cut the shared start instead)
//   uncutOpen a known limit of uncut: its findings are reported as "known <id>: …" (the layout checks stay hard)
//   sizes     'smallest': on the projector also the smallest size of every kind of the sweep (a question that must
//             show whole where the height is shortest)
//   open      a known finding this job could not fix, for all views (a string) or per view ({ projector: … }):
//             reported as "known <id>: …", the run stays green
//
// Not as a case of its own: S1.6 is the title of the room "poll" (all three faces show it), S9.1 the language
// (the projector and phone pages of the dark scheme run in German, de-DE), S9.2 the zoom devices of the sweep
// (zoomDesk, zoomPhone), S9.3 the sizes of the sweep (window = browser window with tab and address bar), S9.4
// the size note of the case projector (below 1280×720). The state "themes" runs in the case themes (fake AI
// provider); S7.2a (no vote) is the state "empty" of S7.2.

const rep = (s, n) => Array(n).fill(s).join(' ')
/** First n characters (code points, as the server counts), never ending in a space (the server trims). */
const cut = (s, n) => {
	const a = Array.from(s).slice(0, n)
	if (a[a.length - 1] === ' ') a[a.length - 1] = '.'
	return a.join('')
}

const BEET = 'Welche der folgenden Aussagen über Ludwig van Beethoven sind korrekt?'
const LOREM = 'Lorem ipsum dolor sit amet, gypsy jugglers quietly yapping'
export const Q1000 = cut(rep(BEET, 15), 1000)
const O200 = (n) => cut(`Option ${n}: ` + rep(LOREM, 4), 200)
const EIGHT200 = [1, 2, 3, 4, 5, 6, 7, 8].map(O200)
const DONAU = 'Wer trägt die Donaudampfschifffahrtsgesellschaftskapitänsmützenabzeichenherstellerinnung?'
const W30 = 'Donaudampfschifffahrtsgesellsc'
const W24 = 'W'.repeat(24)
const BEET5 = ['Beethoven wurde in Bonn, Deutschland, geboren.', 'Sein Geburtsjahr ist 1770.', 'Er verlor im Alter sein Gehör.', 'Beethoven komponierte hauptsächlich Opern.', 'Seine bekannteste Symphonie ist die "Pastorale".']
const SAME120 = cut('Die Antwort lautet, nach reiflicher Überlegung aller Umstände und unter Berücksichtigung sämtlicher Fußnoten, ganz eindeutig', 120)
const quiz = (q) => ({ timeLimit: 300, ...q })
/** A slide text at the limit (500), with descenders and a line break. */
export const TEXT500 = cut('Folientext mit Unterlängen: gypsy jugglers quietly yapping.\n' + rep(LOREM, 10), 500)

/** The rooms: mode and title (S1.6: the longest title the server keeps, 80 characters, words of 30 letters). */
export const ROOMS = {
	poll: { mode: 'poll', title: cut(`${W30} ${W30} ${W30}`, 80) },
	quiz: { mode: 'quiz', title: 'Stress quiz' },
	board: { mode: 'quiz', title: 'Stress leaderboard' },
	tiles: { mode: 'quiz', title: 'Stress free-text tiles' },
}

// S7.3 (with S2.7 and S4.3): 60 players, the widest and the non-Latin names among them; ties on every place come
// from pairs answering in the same second, one player answers wrong (0 points)
export const BOARD_NAMES = [W24, 'محمد', '山田太郎', 'Zoë', 'ʕ•ᴥ•ʔ', ...Array.from({ length: 55 }, (_, i) => `Spieler ${String(i + 6).padStart(2, '0')}`)]

const WORDS300 = Array.from({ length: 60 }, (_, v) => Array.from({ length: 5 }, (_, k) => `Wort${String(v * 5 + k + 1).padStart(3, '0')}`))

export const CASES = [
	// ── S1 length at the limit
	{ id: 'S1.1', room: 'quiz', q: quiz({ type: 'choice', question: Q1000, options: ['Ja', 'Nein', 'Vielleicht'], correctIndex: 0 }), answers: [0, 1], demo: 30, sizes: 'smallest' },
	{ id: 'S1.2', room: 'quiz', q: quiz({ type: 'multi', question: BEET, options: BEET5, correctIndexes: [0, 1, 2] }), states: ['open', 'empty'] },
	{ id: 'S1.2b', room: 'quiz', q: quiz({ type: 'multi', question: BEET, options: BEET5, correctIndexes: [0, 1, 2] }), answers: [[0, 1, 2], [3]], demo: 40 },
	{ id: 'S1.3', room: 'poll', q: { type: 'choice', question: 'Welche Option?', options: EIGHT200 }, answers: [0, 7, 3], demo: 40 },
	{ id: 'S1.4', room: 'poll', q: { type: 'choice', question: 'Ungleich hoch', options: ['A', 'Ja', O200(3), 'abc', 'def', 'ghi', 'jkl', 'mno'] }, answers: [2, 0], demo: 20 },
	{ id: 'S1.5', room: 'quiz', q: quiz({ type: 'choice', question: Q1000, options: EIGHT200, correctIndex: 0, explanation: cut(rep('Erklärung mit Unterlängen: gypsy jugglers quietly yapping.', 10), 500) }), answers: [0, 5], demo: 40, sizes: 'smallest' },
	{ id: 'S1.7', room: 'poll', q: { type: 'choice', question: '?', options: ['1', '2'] }, answers: [0] },
	// ── S2 words that do not break
	{ id: 'S2.1', room: 'quiz', q: quiz({ type: 'choice', question: DONAU, options: ['Ja', 'Nein'], correctIndex: 0 }), answers: [0] },
	{ id: 'S2.2', room: 'poll', q: { type: 'choice', question: 'Welche Adresse?', options: ['https://example.com/pulse/a/very/long/path/without/any/break/points/at/all/index.html?query=1234567890', 'Kurz'] }, answers: [0] },
	{ id: 'S2.3', room: 'poll', q: { type: 'choice', question: 'Wie viel?', options: ['100 000 000 000 €', '1 €'] }, answers: [0] },
	{ id: 'S2.4', room: 'poll', q: { type: 'choice', question: 'Breite Buchstaben', options: ['W'.repeat(24), 'M'.repeat(24)] }, answers: [1] },
	{ id: 'S2.5', room: 'quiz', q: quiz({ type: 'text', question: 'Ein langes Wort?', answers: ['Berlin'] }), answers: ['a'.repeat(100), 'Berlin'], samples: ['a'.repeat(100), 'Berlin'] },
	// S2.6: the server keeps a word of at most 40 characters (AnswerRules), the rest of the 100 is cut
	{ id: 'S2.6', room: 'poll', q: { type: 'words', question: 'Ein Wort ohne Leerzeichen', maxWords: 1 }, answers: [['b'.repeat(100)], ['kurz']] },
	// ── S3 tall and unusual glyphs
	{ id: 'S3.1', room: 'quiz', q: quiz({ type: 'choice', question: 'Gypsy jugglers quietly yapping: g j p q y – ÄÖÜ Ångström Ÿ', options: ['g j p q y', 'ÄÖÜ Ÿ'], correctIndex: 0 }), answers: [0] },
	{ id: 'S3.2', room: 'poll', q: { type: 'choice', question: 'Zalgo', options: ['Z̴̢͎a̷̛͓l̶̨̛g̸̡̛o̵̢̧ text', 'normal'] }, answers: [0] },
	{ id: 'S3.3', room: 'poll', q: { type: 'choice', question: 'Emoji', options: ['👩‍👩‍👧‍👦 Familie', '🇩🇪🇫🇷🇮🇹', '👍🏽👍🏿', '🎉'] }, answers: [3, 0] },
	{ id: 'S3.4', room: 'quiz', q: quiz({ type: 'choice', question: 'Người ta nói tiếng Việt ở những quốc gia nào?', options: ['Việt Nam', 'Lào', 'Campuchia'], correctIndex: 0 }), answers: [0] },
	{ id: 'S3.5', room: 'poll', q: { type: 'choice', question: 'Formel', options: ['x² + y² = z²  ∑∫√∞ ≠ ≤ ≥', 'keine'] }, answers: [0] },
	// ── S4 scripts and direction
	{ id: 'S4.1', room: 'quiz', q: quiz({ type: 'choice', question: 'ما هي عاصمة ألمانيا؟', options: ['برلين', 'Berlin (DE)', 'בֶּרְלִין'], correctIndex: 0 }), answers: [0, 2] },
	{ id: 'S4.2', room: 'poll', q: { type: 'choice', question: rep('日本の首都はどこですか？東京、大阪、京都の中から一つ選んでください。', 3), options: ['東京', '大阪', '京都'] }, answers: [0] },
	{ id: 'S4.4', room: 'quiz', q: quiz({ type: 'text', question: 'Hauptstadt?', answers: ['Berlin'] }), answers: ['Berlin', 'برلين', 'ベルリン', 'БЕРЛИН'], samples: ['Berlin', 'برلين', 'ベルリン', 'БЕРЛИН'] },
	{ id: 'S4.5', room: 'poll', q: { type: 'choice', question: 'أي خيار؟', options: ['الأول', 'الثاني', 'الثالث'].map((w) => 'برلين هي عاصمة ألمانيا الاتحادية الكبيرة الخيار ' + w) }, answers: [0, 2], demo: 20, uncut: true },
	// ── S5 text that looks like markup
	{ id: 'S5.1', room: 'poll', q: { type: 'choice', question: '<b>Fett?</b> **Stern** `Code` &amp; &lt;script&gt;alert(1)&lt;/script&gt;', options: ['<i>kursiv</i>', '&amp;'] }, answers: [0] },
	{ id: 'S5.2', room: 'poll', q: { type: 'choice', question: 'Vorlagen', options: ['{{ room.code }}', '${code}'] }, answers: [1] },
	// S5.3: the server trims the white space around a question (all fields), inner spaces and the line break stay
	{ id: 'S5.3', room: 'poll', q: { type: 'choice', question: '  Zeile eins\nZeile  zwei  ', options: ['a', 'b'] }, stored: 'Zeile eins\nZeile  zwei', answers: [0] },
	{ id: 'S5.4', room: 'poll', q: { type: 'choice', question: 'Versteckte Trennstellen', options: ['Donau­dampf­schiff­fahrts​gesellschafts​kapitäns­mützen­abzeichen', 'kurz'] }, answers: [0] },
	// ── S6 nearly the same
	{ id: 'S6.1', room: 'poll', q: { type: 'choice', question: 'Welche Variante?', options: [1, 2, 3, 4, 5, 6, 7, 8].map((n) => `${SAME120} Variante ${n}`) }, answers: [0, 7], demo: 20, uncut: true },
	{ id: 'S6.4', room: 'poll', q: { type: 'choice', question: 'Wie weiter?', options: ['das Projekt sofort starten und die Planung unterwegs anpassen sollten', 'abwarten sollten, bis alle Beteiligten ihre Zustimmung gegeben haben', 'das Budget zuerst noch einmal gründlich überprüfen müssen'].map((e) => 'Ich bin der Meinung, dass wir ' + e) }, answers: [0, 2], demo: 20 },
	{ id: 'S6.2', room: 'poll', q: { type: 'choice', question: 'Doppelgänger', options: ['0', 'O', 'o', 'Ο', 'О'] }, answers: [0, 3, 4] },
	{ id: 'S6.3', room: 'quiz', q: quiz({ type: 'text', question: 'Hauptstadt Deutschlands?', answers: ['Berlin'] }), answers: ['Berlin', 'berlin', ' Berlin ', 'Berlín'] },
	// ── S7 numbers and results at the extremes
	// S7.1: the server takes a number with a decimal point only; "1,5" (a comma) gets "Please enter a number." on
	// the phone, so the catalog sends 1.5
	{ id: 'S7.1', room: 'quiz', q: quiz({ type: 'number', question: 'Wie groß?', target: 123456789.123, tolerance: 0.001 }), answers: [-0.0001, 999999999999, '1e6', '1.5'] },
	{ id: 'S7.2', room: 'poll', q: { type: 'choice', question: 'Kein Ergebnis', options: ['Ja', 'Nein', 'Vielleicht', 'Weiß nicht'] }, states: ['open', 'empty'] },
	{ id: 'S7.2b', room: 'poll', q: { type: 'choice', question: 'Eine Stimme', options: ['Ja', 'Nein', 'Vielleicht', 'Weiß nicht'] }, answers: [2] },
	{ id: 'S7.2c', room: 'poll', q: { type: 'choice', question: 'Alle auf einer', options: ['Ja', 'Nein', 'Vielleicht', 'Weiß nicht'] }, answers: [0, 0, 0, 0, 0, 0] },
	{ id: 'S7.2d', room: 'poll', q: { type: 'choice', question: 'Alle gleich', options: ['Ja', 'Nein', 'Vielleicht', 'Weiß nicht'] }, answers: [0, 1, 2, 3, 0, 1, 2, 3] },
	{ id: 'S7.2e', room: 'poll', q: { type: 'choice', question: 'Tausend Stimmen', options: ['Ja', 'Nein', 'Vielleicht', 'Weiß nicht'] }, demo: 1000, states: ['answered', 'revealed'] },
	{ id: 'S7.3', room: 'board', q: quiz({ type: 'choice', question: 'Wer gewinnt?', options: ['Richtig', 'Falsch'], correctIndex: 0 }), answers: BOARD_NAMES.map((_, i) => (i === BOARD_NAMES.length - 1 ? 1 : 0)), final: true },
	{ id: 'S7.4', room: 'tiles', q: quiz({ type: 'text', question: 'Ein Wort?', answers: ['Hauptstadt'] }), answers: [...Array(50).fill('Hauptstadt'), ...Array.from({ length: 40 }, (_, i) => `Einzeln ${i + 1}`)], samples: ['Hauptstadt', 'Einzeln 40'] },
	{ id: 'S7.5', room: 'poll', q: { type: 'words', question: '300 Wörter', maxWords: 5 }, answers: WORDS300 },
	{ id: 'S7.5b', room: 'poll', q: { type: 'words', question: 'Ein Wort für alle', maxWords: 1 }, answers: Array(20).fill(['Alles']) },
	{ id: 'S7.5c', room: 'poll', q: { type: 'words', question: 'Alle gleich oft', maxWords: 5 }, answers: Array.from({ length: 6 }, (_, v) => Array.from({ length: 5 }, (_, k) => `Gleich${v * 5 + k + 1}`)) },
	// ── S8 per question type
	{ id: 'S8.1', room: 'quiz', q: quiz({ type: 'truefalse', question: Q1000, correctIndex: 0 }), answers: [0, 1] },
	{ id: 'S8.2', room: 'poll', q: { type: 'rank', question: 'Ordne', options: EIGHT200 }, demo: 20 },
	{ id: 'S8.3', room: 'quiz', q: quiz({ type: 'match', question: 'Ordne zu', pairs: [1, 2, 3, 4, 5, 6, 7, 8].map((n) => ({ left: n === 1 ? DONAU : cut(`Links ${n}: ` + rep(LOREM, 2), 100), right: cut(`Rechts ${n}: ` + rep(LOREM, 2), 100) })) }), demo: 20 },
	{ id: 'S8.4', room: 'poll', q: { type: 'scale', question: 'Skala bis 20', scaleMode: 'single', scaleMax: 20, minLabel: cut(`${W30} ${W30}`, 40), maxLabel: cut(`${W30} ${W30}`, 40) }, demo: 40 },
	{ id: 'S8.4b', room: 'poll', q: { type: 'scale', question: 'Spektrum', scaleMode: 'spectrum', scaleMax: 5, aspects: [1, 2, 3, 4, 5, 6].map((n) => ({ label: cut(`${W30}${n} ${W30}`, 40) })) }, demo: 40 },
	{ id: 'S8.4c', room: 'poll', q: { type: 'scale', question: 'Kompass', scaleMode: 'compass', range: 20, axisX: { title: cut(`${W30} ${W30}`, 40), poleLow: cut(`${W30}links`, 40), poleHigh: cut(`${W30}rechts`, 40) }, axisY: { title: cut(`${W30} ${W30}`, 40), poleLow: cut(`${W30}unten`, 40), poleHigh: cut(`${W30}oben`, 40) } }, demo: 40 },
	{ id: 'S8.4d', room: 'poll', q: { type: 'scale', question: 'Skala bis 20, viele Stimmen', scaleMode: 'single', scaleMax: 20, minLabel: 'gar nicht', maxLabel: 'sehr' }, demo: 400 },
	{ id: 'S8.5', room: 'quiz', q: quiz({ type: 'choice', question: Q1000, options: ['Hoch', 'Breit'], correctIndex: 0 }), image: [600, 2000], answers: [0] },
	{ id: 'S8.5b', room: 'quiz', q: quiz({ type: 'choice', question: Q1000, options: ['Hoch', 'Breit'], correctIndex: 1 }), image: [3000, 400], answers: [1] },
	// the last case of the quiz room: the quiz ends while this slide is on the screen (final standings)
	{ id: 'S8.7b', room: 'quiz', q: quiz({ type: 'slide', question: BEET, text: TEXT500 }), image: [600, 2000], states: ['open'] },
	// S8.7: slides (heading, text, image; no answers): only the state open
	{ id: 'S8.7', room: 'poll', q: { type: 'slide', question: Q1000, text: TEXT500 }, states: ['open'], sizes: 'smallest' },
	{ id: 'S8.7c', room: 'poll', q: { type: 'slide', question: BEET, text: TEXT500 }, image: [3000, 400], states: ['open'] },
	{ id: 'S8.7d', room: 'poll', q: { type: 'slide', question: '?' }, states: ['open'] },
	{ id: 'S8.7e', room: 'poll', q: { type: 'slide', question: '<b>Fett?</b> **Stern** `Code` &amp; &lt;script&gt;alert(1)&lt;/script&gt;', text: '<i>kursiv</i> {{ room.code }}\nZeile  zwei\n\n<script>alert(1)</script>' }, states: ['open'] },
	{ id: 'S8.6', room: 'poll', q: { type: 'words', question: 'Fünf lange Wörter', maxWords: 5 }, answers: Array.from({ length: 6 }, (_, v) => Array.from({ length: 5 }, (_, k) => cut(`${W30}`, 28) + String(v * 5 + k).padStart(2, '0'))) },
]

/** ids of STRESS.md covered without a case of their own, with the reason (see the head of this file). */
export const COVERED = {
	'S1.6': 'title of the room "poll"',
	'S2.7': 'a nickname of S7.3',
	'S2.8': 'the case nicknames (name form at 320 px and zoom 200 %)',
	'S4.3': 'nicknames of S7.3',
	'S8.8': 'the case partial (matching S8.3 with partial credit, 400 answers)',
	'S9.1': 'the dark projector and phone pages run in German',
	'S9.2': 'zoom devices of the sweep (zoomDesk, zoomPhone)',
	'S9.3': 'sizes of the sweep (window)',
	'S9.4': 'the case projector (size note at 1024×600)',
	'S10.1': 'the case qa (QA_STRESS)',
	'S10.2': 'the case qa (QA_STRESS)',
	'S10.3': 'the case qa (QA_STRESS)',
	'S10.4': 'the case qa (QA_STRESS)',
	'S11.1': 'the case knorke (KNORKE_STRESS)',
	'S11.2': 'the case knorke (KNORKE_STRESS)',
	'S11.3': 'the case knorke (KNORKE_STRESS)',
	'S11.4': 'the case knorkeheld (KNORKE_HELD_STRESS)',
	'S12.1': 'the case mindmap (MINDMAP_STRESS)',
	'S12.2': 'the case mindmap (MINDMAP_STRESS)',
	'S13.1': 'the case deskhint (DESK_HINT_STRESS)',
	'S14.1': 'the case deckfile (DECKFILE_STRESS)',
	'S14.2': 'the case deckfile (DECKFILE_STRESS)',
	'S14.3': 'the case deckfile (DECKFILE_STRESS)',
	'S15.1': 'the case deckfile (GIFT_STRESS)',
	'S15.2': 'the case deckfile (GIFT_STRESS)',
	'S16.1': 'the case deckfile (MOODLE_STRESS)',
	'S16.2': 'the case deckfile (MOODLE_STRESS)',
	'S17.1': 'the case deskcontent (LONG names tied on the desk)',
	'S17.2': 'the case deskcontent (the held-back word list)',
	'S18.1': 'the case settings (the line under the longest title at 1440×900)',
	'S18.2': 'the case settings (the dialog in German on tablet and phone)',
	'S19.1': 'the case deckside (rows and the right column from 1440 to 390 px)',
	'S20.1': 'the case rowcomposer (the composer open in each stress row from 1440 to 390 px, light and dark)',
	'S21.1': 'the case typepick (the type grid at the end and in a stress row with the German names, 1366 to 390 px, light and dark)',
	'S21.2': 'the case typepick (the correct switches and answer widths of the Danube question on a 390 px phone)',
	'S22.1': 'the case roomlist (the rows of the longest, the Danube and a right-to-left title beside an untitled room, 1366 to 390 px, light and dark)',
	'S22.2': 'the case roomlist (no hit, the New room dialog, the landing, the load error and the gone page, 1366 to 390 px, light and dark)',
	'S23.1': 'the case overview (the summary of the longest title with the S1.1, S2.1 and S4.1 questions at 1366 and 390 px)',
	'S23.2': 'the case overview (open free-text answers: the Danube word twice, a long sentence, right-to-left text, at 1366 and 390 px)',
	'S24.1': 'the case editconflict (the conflict notice with the S2.1 name and six field groups in the composer, 1366 to 390 px, light and dark)',
}

/**
 * S13.1: the desk's hints on ❓ and 🐢 (case deskhint), both at once with three-digit counts; the case writes them
 * into the desk's reaction answer in the browser instead of joining hundreds of phones.
 */
export const DESK_HINT_STRESS = [{ kind: 'question', count: 120 }, { kind: 'slower', count: 999 }]

/**
 * S11: "To Knorke board" (case knorke). The room title and question of the word cloud that the phone sends (the
 * dialog's title field gets "<room> – <question>", cut to 200), a board title of 200 characters without a space in
 * the dialog's list, and free-text answers that must arrive as literal note text.
 */
export const KNORKE_STRESS = {
	roomTitle: ROOMS.poll.title,
	question: Q1000,
	boardTitle: cut(rep('Donaudampfschifffahrtsgesellschaftskapitänsmützenabzeichenherstellerinnung', 3).replace(/ /g, ''), 200),
	answers: ['<b>Fett?</b> **Stern** {{ room.code }}', 'a'.repeat(100)],
}

/**
 * S11.4: answers the AI check keeps off a Knorke board (case knorkeheld): 120 flagged words (the fake provider flags
 * every word with "badword") and 3 in a slow check, so the hint under the send button holds two big numbers.
 */
export const KNORKE_HELD_STRESS = {
	fine: ['Apple', 'Banana'],
	held: Array.from({ length: 120 }, (_, i) => 'badword' + (i + 1)),
	slow: ['slowpokea', 'slowpokeb', 'slowpokec'],
}

/**
 * S12: "Mind map to Knorke" (case mindmap). Six words of 40 characters (the cut of a word) with six first letters,
 * one with "longtitle" (the fake AI then gives every theme a title past the 60-character cut): six long themes with
 * long examples beside the button; a board title of 200 characters without a space for the "sent" line.
 */
export const MINDMAP_STRESS = {
	words: ['Apple', 'Banana', 'Cherry', 'Date', 'Elder', 'Fig longtitle'].map((w) => cut(w + ' with a rather long word that goes on and on', 40)),
	boardTitle: cut(rep('Donaudampfschifffahrtsgesellschaftskapitänsmützenabzeichenherstellerinnung', 3).replace(/ /g, ''), 200),
}

/**
 * S10: audience questions (the server keeps 280 characters of text and 32 of a name); the case qa puts each on the
 * projector and checks it on projector, desk and phone.
 */
export const QA_STRESS = [
	{ id: 'S10.1', text: cut(rep(BEET, 5), 280), name: W30 },
	{ id: 'S10.2', text: cut(rep('Donaudampfschifffahrtsgesellschaftskapitänsmützenabzeichenherstellerinnung', 4).replace(/ /g, ''), 280) },
	{ id: 'S10.3', text: 'ما هي عاصمة ألمانيا؟ برلين أم Bonn؟', name: 'محمد' },
	{ id: 'S10.4', text: '<b>Fett?</b> **Stern** `Code` &amp; &lt;script&gt;alert(1)&lt;/script&gt; {{ room.code }}' },
]

/**
 * S14: questions of a deck file in the import preview (case deckfile), as the file holds them (the server only
 * reads them there, so the invalid ones need not pass its checks).
 */
export const DECKFILE_STRESS = [
	{ id: 'S14.1', q: quiz({ type: 'choice', question: Q1000, options: ['Ja', 'Nein'], correctIndex: 0 }) },
	{ id: 'S14.2', q: quiz({ type: 'choice', question: DONAU, options: ['Ich', 'Du'], correctIndex: 1 }) },
	{ id: 'S14.3', q: quiz({ type: 'choice', question: BEET, options: EIGHT200 }) },
	{ id: 'S14.3b', q: quiz({ type: 'choice', question: 'Neun Optionen', options: ['1', '2', '3', '4', '5', '6', '7', '8', '9'], correctIndex: 0 }) },
]

/**
 * S15: a GIFT file (Moodle's text format) in the import preview (case deckfile): an essay, which Pulse lacks, with
 * a stem of 1000 characters and one with the Danube word, next to a question that gets in.
 */
export const GIFT_STRESS = [
	{ id: 'S15.1', gift: Q1000 + ' {}' },
	{ id: 'S15.2', gift: DONAU + ' {}' },
	{ id: 'S15.ok', gift: 'Ja oder nein? {T}' },
]

/**
 * S16: a Moodle XML file in the import preview (case deckfile): a category of 200 characters made of the Danube
 * word as a group head, and a question whose display Pulse simplifies (a table, a partial answer) with the notice
 * under a Danube-word stem, next to a plain question of a short category.
 */
export const MOODLE_STRESS = {
	longCategory: cut(rep('Donaudampfschifffahrtsgesellschaftskapitänsmützenabzeichenherstellerinnung', 3).replace(/ /g, ''), 200),
	noticeStem: DONAU,
}
