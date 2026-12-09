<!--
  - SPDX-FileCopyrightText: 2026 hotochan123
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Pulse features in detail

What Pulse does, for presenters. The short overview is in the
[README](../README.md#features); settings, limits and security notes for
administrators are in [`ADMIN.md`](ADMIN.md).

## Roles and room modes

- Two roles: **moderator** (signed in to Nextcloud) and **participant**
  (public, no account). Participants join through `/apps/pulse/s/{code}`, the
  QR code or the join form.
- Two room modes: **poll** (anonymous) and **quiz** (nickname, countdown,
  leaderboard).
- Nicknames are unique in a room (case, invisible characters and lookalikes
  count as the same name). With the quiz room's switch **"Generated
  nicknames"** (deck settings and live menu, off by default, live and self-paced)
  nobody types a name: the joining phone offers three generated names such as
  "Eiche 42" or "Maple 42" in the phone's language (German for German, English
  otherwise), "Roll again" shows three others, and the server accepts only names
  made from these lists: a word that names no person (over 80 elements, stones,
  weather words, trees and friendly animals per language) and a number from 10
  to 99, without numbers used as hate codes (14, 18, 28, 88 …). Names only need
  to be unique within the room. That keeps offensive names, which "AI help" does not
  check, off the leaderboard. A name that is taken meanwhile gives a message and
  three new names. Players who joined before the switch went on keep their name
  but cannot change it to a free one.

## Sharing a deck with colleagues

- **"Share with colleagues"** in the ⋯ of a room under "My rooms" (or in
  the deck's menu) opens
  a dialog: type a name to find Nextcloud users and groups (Nextcloud's sharing
  settings apply), pick one, then choose its right per share: **"Use and copy"**
  or **"Also edit"**. A right changes at once; the bin stops sharing. A room
  with shares shows the chip "Shared". At most 100 shares per room.
- Colleagues find the deck under **"Shared with me"** on their start screen
  (title, mode, number of questions, owner, right). Opening it shows the
  questions with their solutions, but no room code, no join panel, no results
  and no menu.
- **"Run as my own room"** copies the deck into the colleague's own rooms and
  opens the copy: they run their own rounds there, like with any of their rooms.
  Later changes to the original do not reach a copy already made.
- With **"Also edit"** a colleague adds, edits, reorders and deletes questions
  and their images in the original deck, as the owner does (an edit resets the
  question's votes in the owner's room, too; images count towards the owner's
  budget; a self-paced quiz locks its questions while it is open). They can
  also **"Add questions from file"**, from their device or their own Files,
  with the same preview; the questions go to the end of the deck, and the owner
  gets no message, as with single changes. Renaming, settings, presenting and
  AI stay with the owner.
- **Editing the same question at once.** When someone else (the owner, a
  colleague, or you in another window) saved a question while it was open in
  your composer, your save is refused and the composer keeps your input. A
  notice on top says who changed it, when, and what differs from your version
  (type, question, answers, solution, time, explanation …). **"Save my
  version"** saves yours over theirs, **"Use the version of …"** closes the
  composer and keeps theirs, "Cancel" leaves as usual. Nothing is merged. Images,
  the order and deleting a question are not part of this check: there the last
  change counts.
- **Results stay with whoever ran a round.** Nobody sees the results, players,
  hidden answers or the code of another person's rounds; a copy leaves out the
  free-text answers the owner's participants gave and the owner marked wrong.

## Exporting and importing decks

- **"Export deck"** (in the ⋯ of a room under "My rooms", in the deck's
  menu, and as a button in a deck shared with you, with either right) saves
  the deck as one file `<room> – Deck <date>.pulse` (a quiz also as Moodle XML,
  see below): **"Download"** or **"Save in
  Files"** (folder "Pulse", never overwriting a file). The file holds the title,
  the mode, the settings (own pace, timed, feedback, reveal at the end,
  generated nicknames) and every question in its order with its options,
  solution, accepted free-text answers, number key, scale, pairs, explanation,
  time limit, slide text and image. It **contains the solutions**; it never
  contains results, votes, players, audience questions, the room code, shares,
  AI switches or the answers marked wrong.
- **"Import a deck"** on the start screen (⋯ of "My rooms", or the landing
  without rooms; also "Import from file …" in "New room") makes a new room of the file's mode
  with its title and settings; **"From file"** next to the type grid of
  an own room, or of a deck shared with you with "Also edit", adds questions at
  the end of its deck. The file comes from the
  device or from your Files (`.pulse`, or a bare `deck.json` without images).
- A **preview** lists every question of the file: the ones that would go in are
  ticked, the others are greyed out with the reason (the composer's own checks:
  options, lengths, a marked answer, the room's space for questions). Untick
  what you do not want, then import. An image that does not pass the image
  checks or the image budget is left out; its question still comes in.
- In a **poll room** the quiz-only types (true/false, multiple answers, number
  guess, free text) cannot go in: the preview says how many and offers
  **"Import as new quiz room"**.
- A file from a newer version of Pulse is refused with a message asking to
  update Pulse.

### Importing from spreadsheets and other tools

The same import (preview, checks, new room or "Add questions from file") also
reads files of other tools. Pulse tells the format from the content, not from
the file name. Such a deck has the default settings and images only from Moodle
XML; its title is the file name without its extension.

- **Spreadsheet (CSV or XLSX).** The import dialog offers Pulse's template
  (**"Spreadsheet template: CSV / Excel (XLSX)"**) with the columns *Question,
  Option A–D, Correct, Time (s)* and two example rows. Columns are found by
  their header in the first 30 rows, so extra columns and notes above the
  header do no harm; more options go into columns *Option E* … *Option H*.
  *Correct* takes letters or numbers (`A`, `A, C`, `2`): one makes a multiple
  choice question, several a question with multiple answers. A file with any
  *Correct* entry becomes a quiz, without one a poll. *Time* is in seconds
  (5–300). CSV may be separated by `;`, `,` or tabs; UTF-8, UTF-16 and
  Windows-1252 (Excel on Windows) are read.
- **Kahoot's spreadsheet template** (XLSX) is read by the same rule: *Question*,
  *Answer 1–4*, *Time limit (sec)* and *Correct answer(s)* (e.g. `1,3`).
- **GIFT** (Moodle's text format), always as a quiz:

  | GIFT | In Pulse |
  |---|---|
  | `{T}`, `{FALSE}` | True/False |
  | `{=right ~wrong}` | Multiple choice; several right answers or partial weights (`~%50%`) give multiple answers |
  | `{=answer =other}` (short answer) | Free text with these accepted answers |
  | `{=a -> 1 =b -> 2}` | Matching |
  | `{#5:0.5}`, `{#1..9}` | Number guess with tolerance |
  | Text `{…}` text (missing word) | The question with a gap `_____` |
  | No answer block (description) | Slide |
  | `{}` (essay) | Not supported: listed in the preview, not imported |

  General feedback (`####`) becomes the explanation; feedback on single
  answers, categories and comments are dropped, HTML becomes plain text.
- **Moodle XML** (the export of Moodle's question bank), always as a quiz. The
  preview groups the questions by their Moodle category: the tick on a
  category's head takes or leaves out all of it, single questions can still be
  unticked; every question goes into the one room.

  | Moodle | In Pulse |
  |---|---|
  | Multiple choice, one answer | Multiple choice (the 100 % answer; other partial answers only with a notice) |
  | Multiple choice, several answers | Multiple answers with partial credit on |
  | True/False | True/False |
  | Short answer | Free text with the 100 % answers accepted |
  | Numerical | Number guess with its tolerance (units dropped) |
  | Matching | Matching with partial credit on (extra wrong answers dropped) |
  | Ordering | Ranking, partial credit on unless graded "all or nothing" |
  | Description | Slide |
  | Essay, Cloze, drag and drop, calculated, random … | Not supported: listed in the preview, not imported |

  Formatting becomes plain text with its line breaks; the general feedback
  becomes the explanation. The first image embedded in the question text
  becomes the question's image. A question with a table, a formula or several
  images shows the notice "Display simplified." in the preview.
- **Export as Moodle XML.** In a quiz room, "Export deck" offers the format
  **"Moodle XML"** besides the Pulse file (download or "Save in Files", the same
  rights): `<room> – Moodle <date>.xml`, one category named after the room.
  The explanation becomes the general feedback, slides become descriptions,
  images go along; time limits, pace and speed points have no place in Moodle
  and are left out (the dialog says so). Moodle scores multiple answers per
  option: right ones add, wrong ones take away a share, as Pulse's partial
  credit does.

## Question types

- **Poll:** multiple choice · word cloud · scale (single/spectrum/compass) ·
  ranking · matching.
- **Quiz:** multiple choice · true/false · multiple answers · number guess ·
  free text (with grading) · ranking · matching.
- **Slide** (in both modes): no question, only a heading, a short text (plain
  text with line breaks, up to 500 characters) and an optional image, for an
  intro, a break or a section title between questions. While it runs, the
  projector (and the PowerPoint embed) shows heading and text fitted to the
  stage like a question, beside the image when there is one; phones say
  "Watch the screen" with the heading below and offer nothing to answer. The
  desk's main action goes straight on ("Next question", or the end after the
  last entry); there is no reveal, no timer and no points. Slides do not show
  in the results, the CSV export, the summary or "All results", and the
  numbering there counts questions only. In a self-paced quiz nobody watches
  a projector, so the phone shows the slide itself when a person gets there:
  a card with heading, text and image (tap to enlarge) and the button "Next"
  ("I’m done" when the deck ends on it). No timer, no points, nothing to
  skip; time on a slide does not count towards the race, and "Question k of
  n", the projector's race, the progress view and the CSV count questions
  only (someone on a slide counts at the question after it).
- A quiz question can carry an optional **explanation** (plain text, up to 500
  characters) that the reveal shows together with the correct answer.
- **Partial credit** (quiz, off by default): multiple answers, ranking and
  matching are all-or-nothing unless the composer's switch "Partial credit" is
  on; there are no percent fields. With it, multiple answers give one share per
  correct option ticked and take one share per wrong option ticked, never below
  0 (as in Moodle); ranking counts the options in their right place, matching
  the right pairs. The points are the speed points times that share. After the
  reveal (self-paced: with the verdict) the phone says "Partly right – 60 %"
  with its points, and the result on projector, desk and phones adds the line
  "3 right · 5 partly right – average 58 %". The leaderboard's "correct" count
  counts full answers only. The self-paced answers CSV has a column "Credit"
  (100%, 0% or the share) and the result "Partly right"; the results CSV adds
  the rows "Fully right" and "Partly right" to such a question. The share is
  fixed when the answer comes in, like its points. Deck files (`.pulse`) and
  copies of a room carry the switch.

## Presenting and results

- **My rooms:** the start screen lists your rooms as rows, newest first: the
  title (or "Untitled" with "Set title"), type, number of questions and the
  state in words; "Last used" (Today, Yesterday or the date, and how long ago);
  "Last round" (how many took part and when: the newest vote and the distinct
  phones that voted, demo votes left out; "no round yet" without one); a
  results button that opens the summary, only when there are results; and ⋯
  with "Share with colleagues", "Copy", "Export deck" and "Delete room". The
  state: **"Running"** only while a question or slide is on the projector and a
  phone was in the room within the last 10 minutes (the cursor alone stays set
  after a talk); **"Open · x of y finished"** for an open self-paced quiz (y =
  players who joined); **"Practice run"** (its votes do not count), or with a
  pulsing dot **"Practice run · running"** while a question is on the projector
  and a phone was in the room within the last 10 minutes (the same rule as
  "Running"), and a self-paced practice run with a pulsing dot **"Practice run ·
  open"** while its quiz is open (a passed deadline counts as closed); a closed or
  released self-paced quiz keeps "Quiz closed" or
  "Results released"; otherwise no chip. The list never shows a room code (it
  may be on the projector); the delete confirmation names the title. A copy is
  "<title> (copy)", of an untitled room "Untitled (copy)". From a list width of
  720 px the row has columns under a header, narrower the dates stack below the
  title.
- **Finding and making rooms:** the head of "My rooms" counts your rooms and has
  ⋯ ("Import a deck", "Join a room") and **"New room"**. Below it: a search
  over the titles (any case; "Untitled" finds the untitled rooms), the filter
  All / Polls / Quiz and the order "Last used" or "Name"; they hold for the
  page only. Without a hit the list says "No room matches „…“" (and "in this
  filter" with a filter set) with "Reset search", which clears both. "New
  room" opens a dialog: a title (required; without one the field says so and
  no room is made), the type (poll or quiz) and "Import from file …"; "Create
  room" opens the new deck with its type grid. A server refusal (such as the
  room limit) stays in the dialog with your input. If the list cannot be
  loaded, a notice with "Load again" stands in its place and "New room" still
  works. Without rooms of your own the start page explains Pulse instead, with
  three buttons: "Create your first room", "Import a deck" and "Join a room";
  decks shared with you follow below it.
- **A room that no longer exists:** opening a deleted room (an old tab, a
  bookmark, a row clicked after deleting it elsewhere) or a deck whose sharing
  was withdrawn shows "This room no longer exists" with the one button "To my
  rooms": no code, no title, no content, and the address goes back to the
  start page. A lost connection keeps the old message and the list.
- **Deck settings:** under the deck title one line says how the session runs,
  in words: "How the session runs: Live, moderated · Reveal after each question ·
  Joining open · Free nicknames · Reactions on the projector · AI help off"
  (only what applies: a poll has no flow or joining settings, a self-paced quiz
  no reveal and no reactions). "Change" opens a dialog with the room's settings
  grouped as flow (live, moderated or at their own pace; reveal after each
  question or at the end; practice run), joining (lock joining, generated
  nicknames) and projector and AI (reactions on projector, AI help), each a
  switch or choice with a sentence on what it does. A change takes effect at
  once (with the same confirmations as before) and the line follows. While a
  self-paced quiz is open, flow and practice run are locked and say why. The
  deck's ⋯ menu holds only full screen, projector, leaderboard, share with
  colleagues, export, PowerPoint add-in, summary and reset votes. A colleague's
  deck shows neither line nor dialog.
- **Deck column:** beside the questions (below them under 1200 px, so on a
  phone title and questions come first) three cards: **Last round** (the day
  of the newest vote and how many took part – everyone with at least one
  vote, test votes not counted – with "To the results", or "No
  round yet"), **Get questions** ("From file", and "Draft with AI" in a quiz
  with AI set up; new questions go to the end) and **Access** (the code,
  small, the join link, "Copy link" and "Share deck"; the QR code and the
  large code appear under "Join" while presenting). A colleague's deck shows
  only "Get questions", and only with "Also edit": never the owner's code or
  last round.
- **Deck rows:** each row shows its question and one line "type · time ·
  solution · with image" (time and solution in a quiz only). A quiet play icon
  ("Present from here") starts the talk at that question; on a phone it is only
  in the row's ⋯, which holds Edit, Present from here, Insert below, Move
  up/down and Delete question. "Insert below" opens the composer and puts the
  new question right under that row. Deleting asks nothing: the row goes at
  once and "Question n deleted. Undo" stays for ten seconds (while the pointer
  or the focus is on it, the time stands still); only then the question and its
  votes are deleted, or at once when the deck is left. Closing the tab in those
  seconds still deletes it where the browser allows; otherwise the question
  stays. "New question" above the list and "Add question at the end" below it
  add a question.
- **Composer at the row:** clicking a question opens the composer inside its
  row, on every screen width; "Insert below" opens it right under that row,
  "New question" and "Add question at the end" below the last row. One row is
  open at a time, framed in the primary colour; a second click on the question
  closes it. Switching to another row or closing asks "Discard your changes?"
  only when something was actually changed. While it is open the rows cannot
  be dragged. The composer keeps one order for every type: type · a warning
  "Saving resets the n votes of this question" (only when the question has
  votes) · question · image · the type's own part ("Add answer", "Add step",
  "Add pair" below its list) · time and partial credit in one row ·
  explanation ("Add explanation" unfolds it) · Save/Cancel; a slide has
  heading, image and text only. When saving fails, the reason stands above
  the buttons ("Not saved – no connection. Your input stays here."), the input
  stays and "Save again" tries once more.
- **Type choice:** a new question starts with a grid of the room's question
  types, each with its name and one sentence (a quiz: multiple choice,
  true/false, multiple answers, number guess, free text, ranking, matching,
  slide; a poll: multiple choice, word cloud, scale, ranking, matching, slide —
  single, spectrum or compass are chosen inside the scale). Next to it are
  "From file" and, in a quiz with AI, "Draft with AI". The grid opens where the
  composer will open; an empty deck shows it as its empty state, also right
  after "Create room" of "New room". Escape or × closes it. A type opens the
  composer with the focus in the question. While editing, the menu button
  "Type: … ▾" switches the type; the question, image, time, explanation and
  what you typed for the other type stay.
- **Correct switch:** in a quiz each answer of a multiple-choice or true/false
  question has a radio switch (arrow keys move the mark), multiple answers a
  checkbox; a ring with a tick and the word "correct" (from 760 px; on a phone
  only the ring, 44 px, named for screen readers).
- **Phone bar:** below 760 px the deck has a bar at the bottom with the start
  button (filled, quiet while the type grid, the composer or a dialog is open)
  and "+" for a new question; the header's start button gives way to it.
- **Desk:** a room without a title is "Untitled" under "My rooms" (never its
  code), and "Set title" opens it with the name field
  ready. In the composer the question is a field that grows with the text up to
  six lines, with a counter against the instance's question length limit
  (`max_question_length`, 1000 by default; a longer question is refused on
  saving). Enter moves on to the first answer. A time per question outside the
  list (from a deck file or the API, 5–300 s) shows as "<n> s (from import)".
  The practice run notice in the deck ends the practice run with "End practice
  run" (the same confirmation as the switch in the deck settings; locked while a self-paced quiz
  is open). The join link wraps only before the code.
- **Presenting:** one filled button, the main action (Reveal, Next question,
  Show final standings …), with a sentence beside it on what it does ("Up next:
  <question>"); "Release", "Show" and the AI buttons on the desk are
  secondary. The header shows in one line the position, the question type, its
  state in words, the time left as a pill m:ss (the projector keeps its ring),
  the room title (cut with an ellipsis), "N connected" and the button "Join ·
  CODE", which opens the QR code and link; the bar shows "Back", the main
  button, "Next" (skipping the reveal, only while the question runs) and "n of
  m answered" with a dot per connected phone (up to 30). On a phone the header
  keeps position, time and a QR button, and the bar one row of buttons below
  the counter. Free-text answers are one row each: count, text, the choice
  "Correct"/"Wrong" and an eye that hides the answer from the projector
  (pressed = hidden). The six reactions stand in a fixed grid. When two
  results polls in a row fail, a warning below the header says since when
  there is no connection, the numbers are those of that moment and phones
  still answer; the main button is disabled with the reason, "Reconnect now"
  tries at once, and "Connected again" shows for a moment once it is back.
- **What waits for you:** a bar under the header of the desk lists what the
  moderator has to deal with, counted live: free-text answers to grade, AI
  grading suggestions to check, answers the AI held back and new audience
  questions to release. A click (or Enter) scrolls to the block and puts the
  focus on its first button; without tasks it says "Nothing is waiting for
  you." The page scrolls as a whole and the control bar stays at the bottom of
  the window. From 1200 px the answers (work area) stand left of a 380 px side
  column with the projector preview, the audience questions, the reactions and
  the participants; below that one column, and on a phone the preview is a
  closed "On the projector" section at the end. Everything except the preview
  stays on the desk; in full screen (the projected mode) only the preview shows.
- **What the work area shows:** a choice question its distribution as result
  rows ("n · p%", the votes in the block head); in a quiz below it the
  leaderboard, labelled "Standings during question n" (after the reveal
  "Standings after question n"), from question 1 on. A tie is one row with the
  names side by side and "3 tied" once (projector and phones keep "shared"). A
  free-text question shows one block "Grade answers" (how many different, how
  many open), the accepted answers, a row per answer with the AI's suggestion
  at open rows ("Suggestion: correct", a tap flips it) and, in the block head,
  "Accept all suggestions", which grades only the answers still open; "How does
  grading count?" is folded away. A word cloud shows only its word list (words
  and mentions the projector shows) – the preview shows the cloud. Answers the
  AI held back stand first and are covered ("Held back by the AI – content
  hidden in case your screen is mirrored") until "View"; "Show" and "Hide" work
  while covered. In the side column "Released" audience questions fold away
  while new ones wait (a toggle of yours stays).
- **Final standings:** the desk's one filled button is "To the results" (the
  summary); "Back to the deck" stands beside it. The podium is compact, one card
  per place, and the other places follow as rank groups.
- **Here and time left:** "N here" counts the phones that have polled in the
  last 15 seconds (three of their poll intervals), so one late poll does not
  make the number jump. The desk header ("N connected"), the desk's counter ("7 of N
  answered") and the projector preview on the desk show this one number, and the
  preview counts down with the desk's seconds; the projector counts from the
  same end time of the question. When more people have answered than are
  still here, the counter shows "N answers" instead of "of N".
- A deck of several questions, an image per question, a projector view, QR
  code, practice run, and a summary with CSV export – downloaded, or saved
  straight into your Nextcloud files (folder "Pulse", one new file per save,
  never over an existing file).
- The summary is an overview of the round. Its header has "Deck" (back),
  "Summary with AI" (opens and closes the AI panel), "Export ▾" (Download CSV,
  Save CSV in Files, Export deck) and ⋯ with "Create as new copy" (questions
  without results) and "Clear room …"; no button on it is filled. Tiles on top
  show the participants, the content (questions, plus slides), the first place
  (in a poll: the most chosen answer over all choice questions) and, while
  free-text answers wait for a grade, "To be graded" with a link to the first
  of those questions. Jump marks list the overview, the leaderboard and every
  question with its share of fully correct answers (with partial credit only
  full marks count; "–" where there is no such share, never an estimate; "n
  open" while answers wait); from 1000 px they stand fixed on the left,
  narrower under "Jump to …". A failed save into Files says so under the
  header with "Download CSV" and "Try again". Grading free text afterwards is a
  task there: above the answers a notice counts "n answers not graded yet" (in a
  quiz: what you mark as correct now also counts for the leaderboard), each open
  answer says "open", Correct/Wrong is a choice per answer; notice, tile and
  jump mark count down with each grade, and "All answers graded." ends it.
- Below 1280×720 the projector view shows a slim band at the bottom edge,
  "Window too small – everything shows cleanly from 1280×720"; the page ends
  above it, so it covers nothing. It goes away by itself once the window is
  large enough, and its ✕ hides it until the page is reloaded. The PowerPoint
  embed (which opens the page with `?embed=1`) and the desk's previews (the
  page in a frame) never show it.
- The projector view fits every question onto its stage in any window from
  1280×720 up (16:9, 16:10, 4:3, 21:9, a browser window): the text shrinks
  step by step; the question always shows whole (a long one gets smaller
  first, and smaller again before anything would be cut, never with "…"); at the smallest size rows move closer, long options keep one
  line ending in "…" (options that share a long start keep their different
  end and cut the start instead), and free-text answers that do not fit end in
  a tile "+N more". A spectrum radar shows the aspect names at its spokes;
  names too long for that become numbers at the spokes and a list beside the
  chart. Nothing is cut in the middle of a line or covers other text.
- On phones and in the desk's preview a scale result keeps its histogram
  inside the width, also with 20 values and browser zoom: when the numbers
  under the columns do not fit, the axis shows every 2nd, 5th or 10th value
  (always the first and the last), and vote counts too wide for their column
  are left out above the columns (the column heights and the total remain;
  screen readers read value and votes per column). While the counts are left
  out, tapping or clicking a column shows a small label above it with its
  value and votes ("7: 12 votes"); tapping another column moves it, tapping
  the same column, anywhere else or pressing Escape closes it.
- **PowerPoint add-in:** the deck menu entry "PowerPoint add-in" downloads an
  Office manifest that puts the projector view on a slide. The guide is in
  [`office-addin/README.md`](../office-addin/README.md); what the web server
  needs is in [`ADMIN.md`](ADMIN.md#embedding-in-powerpoint).

## Answers to a Knorke board

When [Knorke](https://apps.nextcloud.com/apps/knorke) is installed and enabled for
your account, a revealed free-text or word-cloud question gets a button "To
Knorke board" on the desk (work area) and under the question on the
results overview. It sends a snapshot of the answers as sticky notes to Knorke:

- A small dialog picks a **new board** (preselected; title "<room> – <question>",
  editable) or an **existing board** you may edit (your own or one shared with
  you with the right to edit).
- The notes sit in a new frame headed by the question, in a grid of up to eight
  columns, to the right of what is already on the board. Equal answers (case and
  spaces ignored) become one note with "×n", the most frequent first. Notes get
  Knorke's default colour.
- Hidden answers, answers held back by the AI check (flagged, waiting for "Show"
  or "Hide" on the desk) and answers still in the check (up to 10 seconds) stay
  out; names never go along. When the AI keeps some out, the dialog says so under
  the send button ("2 answers held back by the AI, 1 still in check, not sent.
  Show or hide them on the desk."), with numbers only; the hint and the number of
  notes follow the check while the dialog is open.
- Afterwards the desk says "n notes on board X" with "Open board" (new tab), and
  the button reads "Sent at hh:mm to board X" (remembered in this browser). Sending
  again is allowed and adds another frame.

### Themes as a Knorke mind map

Once "Group with AI" has themes (released to the projector or not), the desk shows
a button "Mind map to Knorke" below them. Through the same dialog it puts one
Knorke mind map on a new or an existing board, to the right of what is already
there:

- the question in the centre, one branch per theme (in the order of the desk),
  the theme's answers as its leaves, the most frequent first;
- answers in no theme (for example ones that came in after the grouping) under a
  last branch "Other";
- equal answers become one leaf with "×n" ("Tea ×2"); hidden answers, answers
  held back by the AI check and answers still in the check stay out, with the
  same hint under the send button; names never go along;
- Knorke's limits of a mind map (500 nodes, 64 KiB) are kept: past them the rarest
  answers are left out, and the dialog says how many.

The mind map is an ordinary Knorke mind map afterwards: colours, layout and
texts can be changed there. The button then reads "Mind map sent at hh:mm to
board X"; sending again adds another mind map.

Without Knorke, nothing of this shows.

## Filter before the projector

In moderated rounds the desk hides any free-text or word-cloud answer with one
tap – it leaves the projector, the word cloud and the phones, stays in the CSV
marked "(hidden)", and "Show" undoes it. In self-paced quizzes the results
overview does the same for free-text answers: a hidden answer leaves the end
view of the phones after the release and the AI summary, stays in both CSV
exports marked "(hidden)", and the score does not change (the AI check below
runs only in moderated rounds).

With the switch **"AI help"** (deck settings and live menu; offered only when an admin has set up a
text-generation provider in Nextcloud's AI settings; off by default, per room)
new answers are first checked by the AI for offensive or unfitting content:
flagged ones wait on the desk ("AI flagged") for "Show" or "Hide"; without an
answer from the AI within 10 seconds they go through unchecked and the desk
says "AI check not available right now". While the switch is on, the phones
say "Free-text answers are evaluated with AI". Nicknames are not checked. What
goes to the AI: see [`ADMIN.md`](ADMIN.md#security-notes).

## Live reactions

In moderated polls and quizzes (not in self-paced ones) the phone shows a bar
of six reaction buttons at the bottom of the page, in the lobby, while a
question runs, after its reveal, at the final standings and in the tab
"Questions": ❤️ "Love it", 👍 "Like", ❓ "Question", 🐢 "Slower please", 😂
"Funny" and 👏 "Applause". In a quiz the bar appears once the phone has joined.
Where six buttons of 44 px do not fit side by side (a phone at 200 % zoom),
one button "Reactions" opens them, so the bar does not take the height of the
running question.

- **Sending:** a reaction works like a like, anonymously: one tap switches it
  on and the button shows as pressed, a second tap takes it back. Each phone
  counts once per reaction, so one guest cannot push a count up alone. The
  phone keeps showing its own reactions after a reload. A phone can tap 10
  times in 10 seconds (taking back included); after that the buttons rest for
  5 seconds and say "Slow down a little."
- **Projector:** each new reaction (not a take-back) rises briefly from the bottom of the
  projector, at a random place across its width, so a burst spreads over the
  picture; it may cross the question for a moment but never takes a click
  (at most 5 of a kind and 12 at once; with reduced motion it appears without
  moving). This also holds for the desk's preview and the PowerPoint embed.
- **Switch:** "Reactions on projector" in the deck settings and the live menu (on by default) keeps
  them off the projector, for example in a serious talk. Phones still send
  them and the desk still counts them.
- **Desk:** the side column of the desk shows for each reaction how many people
  have it pressed, since the start of the room (or its last reset); a count
  that rises lights up briefly.
- **Desk hint:** when 5 or more people hold ❓ "Question" or 🐢 "Slower
  please", a strip at the top of the desk says so, for example "🐢 6 people
  would like you to slow down" (one strip per reaction). Only the moderator
  sees it, never the projector. It goes away by itself when fewer than 5 hold
  the reaction; "OK" hides it until more people hold it than at that moment
  (after a reload of the desk it shows again while it applies).
- Resetting the room, the practice-run switch and deleting the room remove the
  reactions; a copy of the room starts without them.

## Audience questions (Q&A)

In moderated polls and quizzes (not in self-paced ones) the phone has two tabs:
**Question**, the running one, and **Questions**. In a quiz the tabs appear once
the phone has joined. The choice stays when the next question starts; a dot on
"Question" says that a new one is running.

- **Asking:** up to 280 characters, a name of up to 32 characters is optional
  (without one the question is anonymous; the nickname of a quiz is never
  added). A phone can send 10 questions per room, a room holds 300
  besides the ones the desk hid.
- **Release:** a new question shows only on the desk ("Audience questions" in
  the side column, counted in the task bar) and to its author, marked "Waiting for release".
  "Release" shows it on every phone; "Hide" keeps or takes it off the phones
  and the projector (its author sees "Not shown to the room"), "Show" brings
  it back.
- **Votes:** every phone can upvote a released question once (not its own);
  a second tap takes the vote back. Phones and desk sort by votes, older first
  on a tie; answered questions come last and take no more votes.
- **Projector:** "On projector" shows one question in place of the stage (in
  the lobby and while a question runs) with its name and votes; "Off
  projector" or "Answered" brings the stage back. Ending a quiz takes it off
  (the final standings belong to the projector); the desk keeps its questions
  next to the final standings. "Reopen" makes an answered
  question open again.
- **AI help:** while the switch is on, every new question is checked by the
  AI; the desk marks a flagged one "Flagged by AI" (or says "AI check not
  available right now"). Releasing stays the moderator's call. Only the
  question text goes to the AI.
- **CSV:** after the deck, one row per question (`Q1`, `Q2`, …) with its name,
  votes and state. Resetting the room, the practice-run switch and deleting the
  room remove the questions; a copy of the room starts without them.

### Group with AI

Only in polls. While "AI help" is on, a free-text or word-cloud question gets the desk button
"Group with AI": the AI gets the question and sorts the visible answers into 2–6 themes, each with a
short title in the moderator's Nextcloud language that names what its answers
have in common (fewer themes when the answers hardly group). The desk sees
them first – each theme with its number of answers and the most frequent answer
in it as example; answers that came in later are counted as "not in a theme"
until "Group again". "Show themes on projector" puts the theme view on the projector in place of the cloud or the answer
tiles, "Back to answers" takes it off. Hiding an answer later takes it out of
its theme at once. Moderated rounds only. A quiz has no grouping: its questions
have a correct answer, and the AI grading suggestion sorts the answers into right
and wrong instead; themes grouped in a quiz room before are no longer shown.

### AI grading suggestion

While "AI help" is on, a free-text question of a live quiz gets the desk block
"AI grading suggestion" above the answer list. "Suggest grading with AI" sends
the open answers (not yet graded, not hidden) to the AI, which proposes right
or wrong for each: an answer that means the same as an expected answer – a
typo, a synonym, another spelling – counts as right. Each proposal shows as a
dashed "AI: correct" or "AI: wrong" in its row; one tap flips it. Nothing
counts until "Accept all": it grades every answer that is still open with its
proposal, exactly like a tick or cross, and leaves answers you graded by hand
meanwhile alone. Afterwards tick and cross work as always. Answers that came
in later get no proposal until "Suggest again". Not in self-paced quizzes.

## AI quiz draft

"Draft with AI" next to the type grid of a new quiz question (and in the deck's
"Get questions") drafts 5–10 single- and
multiple-choice questions with their correct answers from a topic or a file of
your Nextcloud (text, Markdown, PDF, Word, PowerPoint, OpenDocument; scanned
PDFs have no text to read), in the language of the source. Untick what you do
not want, try again, or add the rest as normal questions. It uses Nextcloud's
own AI (task processing, text generation) and only appears when the admin has
set up a provider for it; Pulse holds no keys.

### Summary with AI

On the results overview (moderated rounds and self-paced quizzes, while the
room's switch "AI help" is on — in a self-paced quiz the switch sits in the deck
settings and only enables this): a Markdown text with every question's result in
numbers (counted by Pulse), 3–5 key points by the AI per free-text and
word-cloud question (hidden answers left out) and, in a quiz, the top 3 of the
leaderboard. The panel opens on top of the results; you edit the text, try again
or close it; "Save in Files" (the one filled button of the page, while there is
a text) puts it into your files (folder "Pulse", "<room name> – Summary
<date>.md", one new file per save). If the AI does not answer, the panel says
that the results themselves are complete and offers "Try again" and "Close" instead of an empty text field.

The AI only gets each question with its number of people who answered and its
answers with their counts, and a key point that names any other number (a sum,
a share, a made-up count) is dropped whole. A broken answer of the AI (a stray
quote, a cut-off end) is read question by question as far as it goes. Where
nothing usable is left for a question, it keeps only its numbers, and a yellow
note above the text says so ("For questions 2 and 4 the AI gave nothing
usable …") with "Generate again", which asks first when you have edited the
text; the note is not part of the saved file. Multiple choice, scale and
ranking show only numbers; a compass shows its number of answers, centre of
gravity and votes per quarter (with the corner labels; points on an axis
counted apart) instead of one line per person, which stays in the CSV export.

### AI settings for admins

Administration settings → "Pulse": "Allow AI in Pulse" (on by default) switches
every AI feature off at once – no AI button and no switch "AI help" anywhere; a
room's switch is kept for when AI comes back. "AI requests per account and day"
(default 30, 0–1000) caps the quiz drafts, groupings, grading suggestions and summaries a moderator
starts; the automatic check of answers for the projector is not counted. Once
the limit is reached, a message says so until the next day. Before an
account's first AI use a fixed notice names every AI feature (quiz draft,
filter, summary, grouping, grading suggestion), says what each sends to the
provider and what never goes; it is confirmed once with "Understood". Below the
switch a note says that the results depend on the model set up in Nextcloud
(Pulse is tested with Mistral Small 4 via Infomaniak; smaller or local models
may give weaker results).

## Self-paced quiz

The flow "At their own pace" in a quiz deck's settings: instead of one question for
everybody, each person works through the deck on their own phone – as a race
in the room or as homework with a deadline. The moderator follows each
person's progress, grades free-text answers and releases the results; the
projector shows the race, never the questions.

1. **Switch:** in the quiz room, "Change" under the deck title → flow "At
   their own pace". This clears
   participants, answers and leaderboard (after asking, once somebody has
   joined); the questions stay. The header shows "Quiz · self-paced".
2. **Open:** "Open quiz …" instead of "Start presenting". In the dialog, choose
   how it ends:
   - "When I close it" = **race**: by default with a timer and feedback after
     every question; closing releases the results at once (or use "Stop without
     releasing" to check free-text answers first).
   - "At a set time" = **homework**, deadline 1 minute to 30 days: by default
     without a timer, results only with the release; the deadline closes the
     quiz by itself, even with no tab open.

   Timer and feedback can be changed in the dialog; a practice run always gives
   feedback at once and never shows a leaderboard. Once the quiz is open, the
   questions are locked until the room is reset.
3. **Progress view** ("Show progress"): for each person the question, answers,
   points and last activity; next to it the join code with QR, a projector
   preview and free-text grading (without the list of accepted answers; slips
   can be undone under "Checked just now"). At the bottom exactly one main
   action: "Close quiz" → check open free-text answers → "Release results". In
   the menu: lock joining, change the end or reopen, show points (with feedback
   at the end), participants and answers as CSV, reset the quiz; people can be
   removed one by one. The page is private – what you project is the projector
   window. Where the side column scrolls on its own (from 1000 px), a fade at its
   upper or lower edge shows that there is more.
4. **Phone:** name → start card → questions. "Next question" appears once the
   answer is final (a few seconds, costs no points); questions without a timer
   can be skipped; a slide shows as a card with "Next". Reloading continues at
   the same place – but only in the same browser: switching devices starts over
   with a new name at question 1.
5. **Projector:** while open, the race (how many people are on which question,
   how many have finished), with a large join block for the first two minutes,
   then – with feedback after every question – the top eight; once closed, only
   the count; once released, the final standings.
6. **Results overview** ("Summary" in the menu): every question with its
   results; free-text answers can be graded there and hidden with one tap
   (see [Filter before the projector](#filter-before-the-projector)).

Limits: at most 300 people per room who have started and 600 who have joined,
and 120 new names per address and room within ten minutes; an instance can
change the last two (all limits: [`ADMIN.md`](ADMIN.md#limits)). Lock joining
once the class is in. Implementation notes with test paths and open points:
[`pace-2026-09/UI.md`](pace-2026-09/UI.md).

## Voting twice

An anonymous voter cookie (no link to a person) discourages double voting;
whoever clears their cookies can vote again (see
[`ADMIN.md`](ADMIN.md#security-notes)).

## Automatic clean-up

A daily background job deletes rooms after 30 days without any activity: no
participant was there, and the owner did nothing with the room – did not open
it, edit the deck, present or look at the results. A deck prepared weeks ahead
therefore stays. Participants alone keep a room alive only while its owner has
used it within the last 180 days, so a room whose code keeps being polled
still goes about 180 days after its owner last used it.

Deleting a Nextcloud account deletes that account's rooms, with their
questions, votes, players and images. The same daily job also deletes the
rooms of accounts that no longer exist – for example ones deleted while Pulse
was disabled, which would otherwise pass to a new account with the same user
ID – and question images that no question refers to any more.

## Languages

English and German. The interface follows the language set in Nextcloud;
numbers are formatted in that language too, also in the CSV export.
