# Stress content for display checks

Questions, options, answers and names that are known to break layouts, or are
likely to: cut-off lines, text over text, text past its box or the stage,
lost differences, wrong direction. Every feature that shows content (projector,
moderator desk, phone, summary, export preview) is checked against this
catalog in the browser E2E, in the sizes of the projector sweep (minimum
1280×720, user decision 2026-11-06) and the phone and tablet sizes, light and
dark, through the overlap and clip check of `dev/e2e/lib/harness.mjs`.

The catalog is data, not a test list: the E2E cases `stressPoll`, `stressQuiz`
and `stressBoard` build rooms from it (`dev/e2e/stress/catalog.mjs`, which also
says how each id below is covered) and run every view through the states that
apply (open, answered, revealed, empty, leaderboard, final standings; the
themes of "Group with AI" in the case `themes`).
A new question type, field or view adds its own cases here in the same job.
Strings below are exact; `×n` means the text repeated n times with a space.

Limits of the server (`lib/Service/DeckService.php`, `Limits.php`): question
1000 characters (a slide heading too), option 200, free-text answer 100, explanation and slide text 500, 2–8
options or pairs, nickname 24, scale range up to 20; audience question 280, its name 32.

## S1 Length at the limit

| id | case | why |
|----|------|-----|
| S1.1 | Question of exactly 1000 characters: `Welche der folgenden Aussagen über Ludwig van Beethoven sind korrekt?` ×14, cut to 1000 | whole question visible (no line clamp, no "…"), in every state and in the smallest window of every kind |
| S1.2 | Question two lines long at 1920 wide, with descenders on the last line: `Welche der folgenden Aussagen über Ludwig van Beethoven sind korrekt?` | the reported bug: descenders of the last line cut |
| S1.3 | Eight options of exactly 200 characters each, `Option n: ` + `Lorem ipsum dolor sit amet, gypsy jugglers quietly yapping` ×n, cut to 200 | tallest possible option list |
| S1.4 | Eight options: `A`, `Ja`, then one of 200 characters, then five of 3 characters | one long row among short ones, uneven heights |
| S1.5 | Explanation of 500 characters on S1.1 with eight 200-character options, revealed | everything at its limit at the same time |
| S1.6 | Room title of the longest the composer allows, words of 30 letters | header, tabs, "My rooms" |
| S1.7 | Question of one character: `?`; options `1` and `2` | the opposite: tiny content must not stretch or centre oddly |

## S2 Words that do not break

| id | case | why |
|----|------|-----|
| S2.1 | Question `Wer trägt die Donaudampfschifffahrtsgesellschaftskapitänsmützenabzeichenherstellerinnung?` | one word wider than a phone |
| S2.2 | Option `https://example.com/pulse/a/very/long/path/without/any/break/points/at/all/index.html?query=1234567890` | URL, no spaces |
| S2.3 | Option `100 000 000 000 €` with no-break spaces (U+00A0) between the groups | no-break spaces stop wrapping |
| S2.4 | Option `WWWWWWWWWWWWWWWWWWWWWWWW` and one `MMMMMMMMMMMMMMMMMMMMMMMM` (24 wide capitals) | widest glyphs |
| S2.5 | Free-text answer of 100 characters without a space: `a` ×100 joined | answer tiles and the desk list |
| S2.6 | Word-cloud entry of 100 characters without a space | the cloud's biggest word wider than the stage |
| S2.7 | Nickname `WWWWWWWWWWWWWWWWWWWWWWWW` (24) | leaderboard, podium, live players |
| S2.8 | The longest generated nickname, `Schmetterling 99` (16), as a pick on the phone's name form ("Generated nicknames"), 320 px wide and at zoom 200 %, German | the three picks and "Roll again" wrap inside the screen, nothing cut |

## S3 Tall and unusual glyphs

| id | case | why |
|----|------|-----|
| S3.1 | Question `Gypsy jugglers quietly yapping: g j p q y – ÄÖÜ Ångström Ÿ` | ascenders, descenders, accents above capitals, against tight line heights |
| S3.2 | Option `Z̴̢͎a̷̛͓l̶̨̛g̸̡̛o̵̢̧ text` (combining marks above and below) | glyphs far outside the line box |
| S3.3 | Options `👩‍👩‍👧‍👦 Familie`, `🇩🇪🇫🇷🇮🇹`, `👍🏽👍🏿`, and an option that is only `🎉` | emoji sequences, flags, skin tones, emoji alone |
| S3.4 | Question in Vietnamese `Người ta nói tiếng Việt ở những quốc gia nào?` | stacked diacritics |
| S3.5 | Option `x² + y² = z²  ∑∫√∞ ≠ ≤ ≥` | maths symbols from fallback fonts |

## S4 Scripts and direction

| id | case | why |
|----|------|-----|
| S4.1 | Question `ما هي عاصمة ألمانيا؟` with options `برلين`, `Berlin (DE)`, `בֶּרְלִין` | right-to-left text and mixed direction in one list |
| S4.2 | Question `日本の首都はどこですか？東京、大阪、京都の中から一つ選んでください。` ×3 | CJK without spaces: line breaking anywhere |
| S4.3 | Nicknames `محمد`, `山田太郎`, `Zoë`, `ʕ•ᴥ•ʔ` | names in the leaderboard and on the phone |
| S4.5 | Three right-to-left options with the same start (`برلين هي عاصمة ألمانيا الاتحادية الكبيرة الخيار …`), differing in their last word | the kept end must stand after the start in reading order, on the left |
| S4.4 | Free-text answers mixing scripts: `Berlin`, `برلين`, `ベルリン`, `БЕРЛИН` | answer tiles, grouping, CSV |

## S5 Text that looks like markup

| id | case | why |
|----|------|-----|
| S5.1 | Question `<b>Fett?</b> **Stern** \`Code\` &amp; &lt;script&gt;alert(1)&lt;/script&gt;` | must show literally, never as markup |
| S5.2 | Option `{{ room.code }}` and option `${code}` | template syntax must stay text |
| S5.3 | Question with a line break and leading, trailing and doubled spaces: `  Zeile eins\nZeile  zwei  ` | white space in the question |
| S5.4 | Option with soft hyphens (U+00AD) and zero-width spaces (U+200B) inside a long word | hidden break points |

## S6 Nearly the same

| id | case | why |
|----|------|-----|
| S6.1 | Eight options with the same first 120 characters, differing only at the end (`… Variante 1` … `… Variante 8`) | a cut label hides the only difference |
| S6.2 | Options `0`, `O`, `o`, `Ο` (Greek), `О` (Cyrillic) | look-alikes stay apart in results and CSV |
| S6.4 | Three options with the same start of 30 characters (`Ich bin der Meinung, dass wir …`) and long different ends of 57–70 characters | a long distinguishing end must not push the shared start out of the row |
| S6.3 | Free-text answers `Berlin`, `berlin`, ` Berlin `, `Berlín` | grouping and tiles |

## S7 Numbers and results at the extremes

| id | case | why |
|----|------|-----|
| S7.1 | Number question: target `123456789.123`, tolerance `0.001`; answers `-0.0001`, `999999999999`, `1e6`, `1,5` | number width and format in results |
| S7.2 | Results: 0 votes; 1 vote; all votes on one option (100 % next to 0 %); all options equal; 1000 votes (four-digit counters) | bars, percentages, counters |
| S7.3 | Leaderboard: 60 players, ties on every place, one player with 0 points, one with the highest possible score | rows, ranks, podium |
| S7.4 | Free text: one answer given 50 times next to 40 single answers | 12× tile next to many 1× tiles |
| S7.5 | Word cloud: 300 distinct words; one word with all mentions; all words with the same count | cloud layout at both ends |

## S8 Per question type

| id | case | why |
|----|------|-----|
| S8.1 | True/false with S1.1 as the question | short options under a maximal question |
| S8.2 | Ordering (rank) with eight 200-character options | drag rows on the phone, result order |
| S8.3 | Matching with eight pairs, each side 100 characters, one side S2.1 | two columns on a phone |
| S8.4 | Scale with range 20, and aspects and axis or corner labels of the longest allowed length with words of 30 letters | ticks and labels crowd |
| S8.4d | Scale 1–20 with 400 votes, so the counts above the 20 columns have two digits, on the phone and zoomed | counts and axis numbers wider than a column; the label of a tapped column inside the screen (case `histtap`) |
| S8.5 | Image question with S1.1, once with a tall portrait image (600×2000) and once with a panorama (3000×400) | image and text share the stage |
| S8.6 | Word cloud with up to 5 words per answer, each word 30 letters | |
| S8.7 | Slide with S1.1 as the heading and a text of 500 characters (a line break, descenders), no image | heading and text share the stage; both show whole |
| S8.7b | Slide with S1.2 as the heading, the 500-character text and a tall portrait image (600×2000), in a quiz, the last entry (the quiz ends on it) | image, heading and text beside each other; final standings after a slide |
| S8.7c | Slide as S8.7b with a panorama (3000×400), in a poll | wide image above little height |
| S8.7d | Slide with the heading `?` and no text | tiny content must not stretch or centre oddly |
| S8.7e | Slide with S5.1 as the heading and a text `<i>kursiv</i> {{ room.code }}` + line break + `Zeile  zwei` + empty line + `<script>alert(1)</script>` | markup and template syntax stay text, line breaks show |
| S8.7f | Slide with S1.1 as the heading, the 500-character text and a tall portrait image (600×2000) in a self-paced quiz: the phone shows it as a card with "Next" (case `pacedslides`) | heading, text and image on a 390 px phone with the button in reach |
| S8.8 | Matching as S8.3 with "Partial credit" on and 400 answers, revealed: the line "… right · … partly right – average … %" with three-digit counts under the result (case `partial`) | an extra line on a full stage |

## S9 Viewing conditions

| id | case | why |
|----|------|-----|
| S9.1 | UI in German and in English (German labels are longer) | buttons and chips |
| S9.2 | Browser zoom 200 % on the desk and the phone; the system's large text setting on the phone | text grows, boxes must follow |
| S9.3 | Projector in a browser window with tab and address bar, and in full screen | 945 vs 1080 high at 1920 wide |
| S9.4 | Projector below the minimum size (1024×600), light and dark (German), lobby and a question with votes | the size note at the bottom edge must cover nothing, the stage fits above it |

## S10 Audience questions

The server keeps 280 characters of a question and 32 of a name. The case `qa` sends each one, puts it on the
projector and checks it there (1280×720 dark, 1920×1080 light), on the desk (laptop light, tablet dark) and on the
phone (dark, German).

| id | case | why |
|----|------|-----|
| S10.1 | Question of 280 characters (`Welche der folgenden Aussagen über Ludwig van Beethoven sind korrekt?` ×5, cut), name `Donaudampfschifffahrtsgesellsc` (30) | longest question at its biggest type step on the projector, a long name next to the votes |
| S10.2 | Question of 280 characters without a space (`Donaudampfschifffahrtsgesellschaftskapitänsmützenabzeichenherstellerinnung` ×4 joined, cut) | breaking anywhere on stage, desk row and phone card |
| S10.3 | Question `ما هي عاصمة ألمانيا؟ برلين أم Bonn؟`, name `محمد` | right-to-left text with a Latin word, right-to-left name |
| S10.4 | Question ``<b>Fett?</b> **Stern** `Code` &amp; &lt;script&gt;alert(1)&lt;/script&gt; {{ room.code }}`` | markup and template syntax stay text |

## S11 To Knorke board

The case `knorke` sends these and checks the dialog on a laptop (light) and a 390 px phone (dark) and the notes in
the board's snapshot.

| id | case | why |
|----|------|-----|
| S11.1 | Room title of 80 characters (S1.6) and a word-cloud question of 1000 characters (S1.1): the suggested board title | the title field holds "<room> – <question>" cut to 200 characters, the dialog stays on the screen |
| S11.2 | A board of 200 characters without a space (`Donaudampfschifffahrtsgesellschaftskapitänsmützenabzeichenherstellerinnung` ×3 joined, cut) in the list of existing boards | the select stays inside the dialog on a phone |
| S11.3 | Free-text answers `<b>Fett?</b> **Stern** {{ room.code }}` and `a` ×100 | arrive on the board as literal note text, nothing interpreted |
| S11.4 | 120 answers held back by the AI (`badword1` … `badword120`) and 3 still in the check (`slowpokea`, `slowpokeb`, `slowpokec`), the mind map dialog on a 390 px phone (dark), case `knorkeheld` | the hint "120 answers held back by the AI, 3 still in check, not sent. Show or hide them on the desk." under the send button wraps inside the dialog |

## S12 Mind map to Knorke

The case `mindmap` checks the desk with the button "Mind map to Knorke" on a 390 px phone (dark) and a tablet
(light), and the dialog on the phone.

| id | case | why |
|----|------|-----|
| S12.1 | Six themes with titles past the 60-character cut and examples of 40 characters (the cut of a word), the button below them | the theme list and both buttons wrap inside the desk column, nothing runs past the screen |
| S12.2 | The button after sending: "Mind map sent at hh:mm to board" plus a board title of 200 characters without a space | the line wraps inside the button, the button stays inside the desk column |

## S13 Desk hint on reactions

The case `deskhint` checks the strips at the top of the desk on a 1280×720 laptop (light), a tablet (dark) and a
390 px phone (dark).

| id | case | why |
|----|------|-----|
| S13.1 | Both strips at once with three-digit counts: "❓ 120 people have a question" and "🐢 999 people would like you to slow down" | the text wraps beside the emoji and "OK", both strips stay inside the desk header, the main action stays reachable |

## Design rounds

A design round (OpenDesign or any mock-up) shows its variants with the cases of
this catalog that apply, not only with tidy sample text, from 1280×720 up and on
phone and tablet (user decision 2026-11-06). A variant that only works with
short text is not taken.

## Adding a case

A display bug found by hand becomes a case here first (smallest content that
shows it), then the fix. The E2E runs the whole catalog; a case may set the
views and states it applies to.

## S14 Deck file import preview

The case `deckfile` reads a file with these questions in the import dialog (preview) on a laptop (light) and on
phones of 390 and 360 px (dark).

| id | case | why |
|----|------|-----|
| S14.1 | A question of 1000 characters (S1.1) in the preview list | the whole question wraps inside the dialog, the checkbox stays 22 px beside it |
| S14.2 | Question `Wer trägt die Donaudampfschifffahrtsgesellschaftskapitänsmützenabzeichenherstellerinnung?` (S2.1) | one word wider than the phone breaks inside the list |
| S14.3 | An invalid question whose reason is long: a choice with eight 200-character options (S1.3) but no correct answer in a quiz, next to a question with nine options | the reason line under the question wraps, the disabled row keeps its size |

## S15 Import from other tools (GIFT)

The case `deckfile` reads a GIFT file with these questions in the import dialog on phones of 390 and 360 px (dark).

| id | case | why |
|----|------|-----|
| S15.1 | An essay question (GIFT `{}`, not supported) with a stem of 1000 characters (S1.1) | the row shows "Not supported" and the reason under the wrapped stem, nothing runs past the dialog |
| S15.2 | An essay question with the Danube word (S2.1) | one word wider than the phone breaks inside the list next to the disabled checkbox |

## S16 Import from Moodle (Moodle XML)

The case `deckfile` reads a Moodle XML file with two categories in the import dialog on the laptop and on phones of
390 and 360 px (dark).

| id | case | why |
|----|------|-----|
| S16.1 | A category of 200 characters made of the Danube word (no space) | the group head with its tick and "n of m" breaks inside the dialog, nothing runs past it |
| S16.2 | A single choice with a table and a 50 % answer under the Danube-word stem (S2.1) | the notice "Display simplified. Only the full-mark answer counts in Pulse." stands under the wrapped stem, not over other text |

## S17 Desk content by question type

The case `deskcontent` checks the desk's work area at 1366×768, 1440×900, 820×1180 and 390×844 (light and dark).

| id | case | why |
|----|------|-----|
| S17.1 | Leaderboard on the desk with 14 players tied on one place, twelve of them named with 24 letters without a space (`Donaudampfschifffahrtsga` …), as one rank group and on the compact podium | a group of long names breaks inside its row and its card, the points stay readable |
| S17.2 | A word the AI held back (fake AI: `badword`) next to a word of 30 letters, covered and after "View", on the laptop and a 390 px phone | the covered row and its buttons fit, the word appears only after "View" |

## S18 Deck room settings

The case `settings` checks the line "How the session runs: …" under the deck title and its dialog at 1440×900
(light), 820×1180 and 390×844 (dark, the account in German).

| id | case | why |
|----|------|-----|
| S18.1 | The longest room title (S1.6, words of 30 letters) above the line, every setting of a moderated quiz in words | the line wraps between its words under a title that wraps itself, "Change" stays on screen |
| S18.2 | The dialog in German on a 390 px phone: "Auflösung nach jeder Frage" next to "Auflösung am Ende", every switch with its sentence | the choices wrap inside the dialog, every switch 44 px, the dialog scrolls to "Fertig", nothing sideways |

## S19 Deck rows and right column

The case `deckside` checks the deck's rows and its right column ("Last round", "Get questions", "Access") at
1366×768 (dark), 1440×900 (light), 820×1180 (dark) and 390×844 (light and dark).

| id | case | why |
|----|------|-----|
| S19.1 | The longest room title (S1.6) above a deck of a 1000-character question (S1.1), the Danube word (S2.1) with an image and 120 s, and a right-to-left question (S4.1); every row's meta line "type · time · solution · with image" | rows wrap their question beside the play icon and the ⋯, the meta line wraps between its parts, the column sits right of the list from 1200 px and under it below, nothing sideways, 44 px row actions and no play icon on the phone |

## S20 Composer at the row

The case `rowcomposer` opens the composer in each row of a stress deck at 1366×768, 1440×900, 820×1180 and
390×844, light and dark.

| id | case | why |
|----|------|-----|
| S20.1 | The composer open in the row of a 1000-character question (S1.1), of the Danube word with a Danube answer and 120 s (S2.1), and of a right-to-left question with Arabic and Hebrew answers (S4.1) | the form takes the full width under the row's line, nothing sideways, the question field stops at six lines, one filled button, every button of the composer 44 px below 760 px |

## S21 Type choice and correct switch

The case `typepick` opens the type grid at the end and in a row of a stress deck (S1.1, S2.1, S4.1) at 1366×768,
1440×900, 820×1180 and 390×844, light and dark, and the composer of the S2.1 question on a 390 px phone.

| id | case | why |
|----|------|-----|
| S21.1 | The type grid with the German type names (the longest, "Mehrfachauswahl", "Überschrift und Text, keine Antwort.") at the end of the deck and below the first row | no name wraps or is cut, the sentences wrap inside their tile, nothing sideways; on the phone one column with 64 px tiles and the bar's start quiet |
| S21.2 | Multiple answers with the Danube answer and three short ones on a 390 px phone | each correct switch 44 px without the word, every answer field at least 220 px wide, nothing sideways |

## S22 Room list rows

The case `roomlist` opens "My rooms" with rooms of the longest title (S1.6), the Danube word as a title (S2.1, cut
to the 80 characters the server keeps), a right-to-left title (S4.1) and an untitled room at 1366×768 (dark),
1440×900 (light), 820×1180 (dark) and 390×844 (light and dark).

| id | case | why |
|----|------|-----|
| S22.1 | Rows of the S1.6, S2.1 and S4.1 titles beside an untitled room with "Set title", rows with a state chip ("Open · 1 of 2 finished", the longer "Practice run · running" and "Practice run · open" with their dot) and a results button | the title wraps inside its column, the columns sit under their header from 1200 px and stack below the title on a tablet and phone, nothing sideways or over other text, one filled button ("New room"), the row's buttons 44 px below 760 px |
| S22.2 | The start page in its other states: a search for the S2.1 word without a hit, the "New room" dialog with its error and with the S1.6 title, the landing (no rooms of my own), the list that could not load and "This room no longer exists" | the sentence of no hit wraps with the search word, the dialog's error and title stay inside it, the landing's three buttons, the notice and the gone page fit; nothing sideways or over other text, one filled button, the head, the tools, the dialog and every button 44 px below 760 px |

## S23 Summary as an overview

The case `overview` opens the summary of a quiz whose title is the longest (S1.6), with a question of 1000
characters (S1.1), the Danube word as a question and an option (S2.1) and a right-to-left question (S4.1), played
by three phones with the widest nickname (24 × W), a Latin one with a diacritic and an Arabic one, at 1366×768
(dark) and 390×844 (light, "Jump to …" opened). Audience questions (S10) and the desk's reaction hints (S13) do
not appear on the summary.

| id | case | why |
|----|------|-----|
| S23.1 | The header with the S1.6 title, the tiles with the widest nickname in "First place", the jump marks and the blocks of the S1.1, S2.1 and S4.1 questions | the title and the jump marks end with an ellipsis on one line, the blocks wrap, nothing sideways or over other text, no filled button |
| S23.2 | A free-text question with three open answers: the Danube word twice (one word of 148 letters), a sentence of 215 characters and a right-to-left sentence, shown with the notice "3 answers not graded yet", the word "open" and the choice Correct/Wrong | the answers wrap inside their row, "· open" and the choice stay inside the block (second line when narrow), nothing sideways |

## S24 Edit conflict in the composer

The case `editconflict` saves question 1 of a shared quiz as a colleague while the owner has it open, then saves
the owner's input, at 1366×768, 1440×900, 820×1180 and 390×844, light and dark. The colleague's display name is
the S2.1 word without its end (58 letters, no break point), the owner's question
the S2.1 question.

| id | case | why |
|----|------|-----|
| S24.1 | The notice on top of the composer: "<58-letter name> changed this question at <time>" and six differing field groups (Type, Question, Answers, Solution, Time, Explanation), with "Save my version", "Use the version of <58-letter name>" and "Cancel" | the name wraps inside the notice and inside its button, nothing sideways or past the composer, one filled button, every button of the composer 44 px below 760 px |
