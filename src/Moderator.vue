<!--
  - SPDX-FileCopyrightText: 2026 hotochan123
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="pulse-mod" :class="{ 'is-fs': isFullscreen, 'is-live': liveFrame, 'is-desk': phase === 'present' || phase === 'leaderboard', 'is-start': phase === 'start' }">
		<!--
		  Start screen. With rooms of my own: "My rooms" with its head, search and
		  filter (R2) and "New room" as a dialog (R3). Without any: the landing with
		  three separate buttons (F8, E20); "Join a room" otherwise sits in ⋯ of the
		  head (F27). Until GET /rooms answered neither shows (no flash of the landing).
		-->
		<section v-if="phase === 'start'" class="start" :class="{ 'is-landing': landing }">
			<div v-if="landing" class="start-intro start-landing">
				<p class="eyebrow">Pulse</p>
				<h1>{{ t('pulse', 'Live polls and quizzes for your talk') }}</h1>
				<p class="lede">{{ t('pulse', 'Build a deck of questions, project code and QR, and click through it during your talk.') }}</p>
				<div class="landing-kinds">
					<div class="landing-kind">
						<h2><PulseIcon name="poll" size="1.05em" /> {{ t('pulse', 'Poll') }}</h2>
						<p>{{ t('pulse', 'anonymous, multiple choice / word cloud / scale.') }}</p>
					</div>
					<div class="landing-kind">
						<h2><PulseIcon name="quiz" size="1.05em" /> {{ t('pulse', 'Quiz') }}</h2>
						<p>{{ t('pulse', 'with names, correct answer, countdown & leaderboard.') }}</p>
					</div>
				</div>
				<div class="landing-acts">
					<button type="button" class="pulse-btn is-lg landing-new" :class="newRoomOpen ? 'is-secondary' : 'is-primary'" @click="openNewRoom">
						<PulseIcon name="plus" size="1.05em" /> {{ t('pulse', 'Create your first room') }}
					</button>
					<button type="button" class="pulse-btn is-secondary landing-import" @click="importDialog = 'new'">
						<PulseIcon name="upload" size="1em" /> {{ t('pulse', 'Import a deck') }}
					</button>
					<a class="pulse-btn is-tertiary landing-join" :href="joinPagePath" target="_blank" rel="noopener">
						<PulseIcon name="login" size="1em" /> {{ t('pulse', 'Join a room') }}
					</a>
				</div>
			</div>
			<RoomList v-if="roomsState !== 'loading' && (!landing || sharedRooms.length)"
				:rooms="myRooms"
				:shared="sharedRooms"
				:listed="!landing"
				:load-error="roomsState === 'error'"
				:dialog-open="newRoomOpen"
				:join-href="joinPagePath"
				:menu-for="roomMenu"
				:now-server="nowSec + paceSkew"
				@new="openNewRoom"
				@import="importDialog = 'new'"
				@reload="fetchMyRooms"
				@open="openRoom"
				@rename="openRoomToRename"
				@results="openRoomResults"
				@open-shared="openShared" />
			<ShareDialog v-if="shareCode" :code="shareCode" @close="closeShare" />
		</section>

		<!-- A room deleted, or a share taken back (§5a): one calm page, one way back.
		     Never its code, its title or its content — which of the two it was stays open. -->
		<section v-else-if="phase === 'gone'" class="room-gone">
			<div class="room-gone-card">
				<h1>{{ t('pulse', 'This room no longer exists') }}</h1>
				<p>{{ t('pulse', 'It was deleted, or its sharing was withdrawn. Questions and results cannot be reached here any more.') }}</p>
				<button ref="goneBack" type="button" class="pulse-btn is-primary room-gone-back" @click="goHome">{{ t('pulse', 'To my rooms') }}</button>
			</div>
		</section>

		<!-- Summary (A1–A3): a calm header without a filled button (F23), tiles,
		     jump marks, then the leaderboard and every question with its results. -->
		<section v-else-if="phase === 'summary'" class="summary-view">
			<header class="sum-head">
				<button class="pulse-btn is-secondary sum-back summary-back" :aria-label="summaryToPace ? t('pulse', 'Back to progress') : t('pulse', 'Back to the deck')" @click="summaryBack">
					<PulseIcon name="back" size="1.1em" /><span class="sum-back-txt">{{ summaryToPace ? t('pulse', 'Back to progress') : t('pulse', 'Deck') }}</span>
				</button>
				<div class="sum-title">
					<p class="sum-room" dir="auto">{{ roomTitle || t('pulse', 'Untitled') }}</p>
					<h2>{{ t('pulse', 'Summary') }}</h2>
				</div>
				<div class="sum-acts">
					<!-- AI summary: only while the room's switch "AI help" is on; opens and closes the panel. -->
					<button v-if="room && room.aiAvailable && room.aiHelp" ref="aiSummaryBtn" class="pulse-btn is-secondary ai-summary-btn" :aria-expanded="aiSummary ? 'true' : 'false'" @click="toggleAiSummary"><PulseIcon name="sparkle" size="1em" /> {{ t('pulse', 'Summary with AI') }}</button>
					<PulseMenu class="sum-export" :items="summaryExportItems" :text="t('pulse', 'Export')" :label="t('pulse', 'Export')" />
					<a v-if="savedFile" class="pulse-btn is-secondary files-open-link" :href="savedFile.url" target="_blank" rel="noopener" :title="savedFile.name"><PulseIcon name="folder" size="1em" /> {{ t('pulse', 'Open in Files') }}</a>
					<PulseMenu class="sum-more" :items="summaryMoreItems" :label="t('pulse', 'More actions')" />
				</div>
			</header>
			<!-- Saving into Files failed (§5a): no file came into being; the download still works. -->
			<div v-if="filesError" class="pulse-notice is-warn sum-files-err" role="alert">
				<PulseIcon name="warning" size="1.1em" class="pulse-notice-ico" />
				<span class="sum-files-err-txt"><strong>{{ t('pulse', 'Saving to Files did not work. No file was created.') }}</strong>{{ filesError }}</span>
				<span class="sum-files-err-acts">
					<a class="pulse-btn is-secondary is-sm" :href="exportUrl" download>{{ t('pulse', 'Download CSV') }}</a>
					<button class="pulse-btn is-tertiary is-sm" :disabled="filesBusy" @click="saveToFiles">{{ t('pulse', 'Try again') }}</button>
				</span>
			</div>
			<!-- While the quiz is open, this page shows the solutions — do not mirror it. -->
			<p v-if="isPaced && paceState === 'open'" class="pulse-notice is-warn summary-warn"><PulseIcon name="lock" size="1.1em" class="pulse-notice-ico" /><span><b class="summary-warn-head">{{ t('pulse', 'Only for you') }}</b> {{ t('pulse', 'This page shows the solutions — do not mirror it while the quiz is open.') }}</span></p>
			<div :id="sumAnchor('overview')" ref="sumOverview" class="sum-overview" tabindex="-1">
				<SummaryTiles :summary="summary" :overview="summaryOverview" :board="summaryBoard" :quiz="isQuiz" :anchor="sumAnchor" @jump="summaryJump" />
			</div>
			<div class="sum-body">
				<aside v-if="summary.length" class="sum-toc-col">
					<SummaryToc :summary="summary" :quiz="isQuiz" :anchor="sumAnchor" @jump="summaryJump" />
				</aside>
				<div class="sum-main">
					<!-- The AI summary on top of the content (A5); closing it gives the focus back to its button. -->
					<AiSummaryPanel v-if="aiSummary && room" :key="room.code" :code="room.code" @notice="onAiNoticeMissing(openAiSummary)" @close="closeAiSummary" />
					<details v-if="summary.length" class="sum-toc-m">
						<summary class="sum-toc-sum">{{ t('pulse', 'Jump to …') }}</summary>
						<SummaryToc :summary="summary" :quiz="isQuiz" :anchor="sumAnchor" @jump="summaryJump" />
					</details>
					<section v-if="isQuiz" :id="sumAnchor('board')" class="sum-blk sum-board">
						<h3 class="summary-q" tabindex="-1">{{ t('pulse', 'Leaderboard') }}</h3>
						<Leaderboard v-if="summaryBoard.length" grouped :rows="summaryBoard" :limit="10" />
						<p v-else class="deck-empty">{{ t('pulse', 'no round yet') }}</p>
					</section>
					<div v-if="summary.length" class="summary-list">
						<section v-for="(item, i) in summary" :id="sumAnchor(i)" :key="item.poll.id" class="summary-item">
							<h3 class="summary-q" tabindex="-1">
								<span class="summary-num">{{ i + 1 }}</span>
								<span class="summary-qtext" dir="auto">{{ item.poll.question }}</span>
								<span class="summary-type">{{ typeLabel(item.poll.type) }}</span>
							</h3>
							<!-- Self-paced: hide an answer from the end view, the AI summary (and back) -->
							<TextGrading v-if="item.poll.type === 'text'" summary :quiz="isQuiz" :results="item.results" :moderatable="isPaced && !!item.results.moderation" :busy="moderating" @grade="(ans, ok) => gradeSummaryAnswer(item, ans, ok)" @moderate="(ans, act) => moderateSummaryAnswer(item, ans, act)" />
							<ResultsView v-else :results="item.results" :correct-id="item.poll.correctOption || ''" :correct-ids="((item.poll.answerKey || {}).correct) || []" :answer-key="item.poll.answerKey || null" :explanation="item.poll.explanation || ''" />
							<KnorkeExport :enabled="knorke" :poll="item.poll" :results="item.results" :room-title="roomTitle" revealed />
							<p v-if="item.poll.type === 'text' && item.poll.explanation" class="summary-explain"><span class="summary-explain-lbl">{{ t('pulse', 'Explanation') }}</span> {{ item.poll.explanation }}</p>
						</section>
					</div>
					<p v-else class="deck-empty">{{ t('pulse', 'No questions in the deck yet.') }}</p>
				</div>
			</div>
		</section>

		<!-- Deck editor: create and sort questions, set up the flow (§9.6 — stays) -->
		<section v-else-if="phase === 'deck'" class="present">
			<div class="present-main">
				<!-- ── DECK EDITOR ─────────────────────────────────────────── -->
				<div class="deck-head" :class="{ 'is-paced': isPaced }">
					<button class="pulse-btn is-secondary is-icon deck-back" :title="t('pulse', 'My rooms')" :aria-label="t('pulse', 'My rooms')" @click="goHome"><PulseIcon name="chevron" size="1.1em" class="ic-flip" /></button>
					<h2 v-if="!renaming" class="deck-title">
						<span class="deck-title-txt" :class="{ 'is-untitled': !roomTitle }">{{ roomTitle || (isQuiz ? t('pulse', 'Your quiz') : t('pulse', 'Your deck')) }}</span>
						<button v-if="!shared" class="pulse-btn is-secondary is-icon is-xs" :title="t('pulse', 'Name the room — helps you find it again under “My rooms”')" :aria-label="t('pulse', 'Name the room')" @click="startRename"><PulseIcon name="edit" size="1em" /></button>
					</h2>
					<form v-else class="deck-rename" @submit.prevent="saveRename">
						<input ref="renameInput" v-model="renameDraft" class="pinput deck-rename-input" type="text" maxlength="80" :placeholder="t('pulse', 'Room name (optional)')" :aria-label="t('pulse', 'Room name')" @keyup.esc="cancelRename">
						<button class="pulse-btn is-primary is-sm" type="submit">{{ t('pulse', 'Save') }}</button>
						<button class="pulse-btn is-secondary is-sm" type="button" @click="cancelRename">{{ t('pulse', 'Cancel') }}</button>
					</form>
					<span class="pulse-chip deck-mode" :class="isQuiz ? 'is-quiz' : 'is-accent'"><PulseIcon :name="isQuiz ? 'quiz' : 'poll'" size="1em" /> {{ isPaced ? t('pulse', 'Quiz · self-paced') : isQuiz ? t('pulse', 'Quiz') : t('pulse', 'Poll') }}</span>
					<span v-if="deckStateChip" class="pulse-chip deck-state" :class="deckStateChip.cls"><span v-if="deckStateChip.dot" class="pulse-chip-dot" />{{ deckStateChip.label }}</span>
					<span class="deck-head-spacer" />
					<PulseMenu v-if="!shared" :items="deckMenu" :label="t('pulse', 'More actions')" />
					<button v-if="shared && deck.length" type="button" class="pulse-btn is-secondary shared-export" @click="exportTarget = { sharedId: shared.id, quiz: isQuiz }"><PulseIcon name="download" size="1em" /> {{ t('pulse', 'Export deck') }}</button>
					<!-- Empty deck: the header has no primary action, the empty state in the
					     middle carries it. While a form is open, the header steps
					     back — the filled button then belongs to the form (R1), including
					     the "Open quiz" dialog in self-paced mode. -->
					<button v-if="deckPrimary" ref="deckPrimary" class="pulse-btn deck-head-primary" :class="deckQuiet ? 'is-secondary' : 'is-primary'" @click="deckPrimary.act()"><PulseIcon :name="deckPrimary.icon" size="1em" /> {{ deckPrimary.label }}</button>
				</div>
				<!-- How the session runs: the room's settings in words, "Change" opens
				     them as a dialog (own rooms only; a colleague's deck has none). -->
				<p v-if="!shared && settingsWords.length" class="pulse-settings-line">
					<span class="pulse-settings-label">{{ t('pulse', 'How the session runs') }}:</span>
					<span v-for="(w, i) in settingsWords" :key="i" class="pulse-settings-word">{{ w }}</span>
					<button type="button" class="pulse-btn is-tertiary is-sm pulse-settings-change" @click="settingsOpen = true">{{ t('pulse', 'Change') }}</button>
				</p>
				<div v-if="isPractice" class="pulse-notice is-warn practice-banner">
					<PulseIcon name="warning" size="1.1em" class="pulse-notice-ico" />
					<span class="practice-text">{{ t('pulse', 'Practice run active — votes do not count towards the leaderboard.') }}</span>
					<!-- Ending it here, with the same confirmation as the menu switch. -->
					<button type="button" class="pulse-btn is-secondary is-sm practice-end" :disabled="!!practiceEndLock" :aria-describedby="practiceEndLock ? 'pulse-practice-lock' : null" @click="togglePractice">{{ t('pulse', 'End practice run') }}</button>
					<span v-if="practiceEndLock" id="pulse-practice-lock" class="practice-lock">{{ practiceEndLock }}</span>
				</div>
				<!-- Self-paced from opening on: the frozen order stays until the
				     reset. While the quiz is open, resetting is not possible yet —
				     hence the intermediate step "close first" there. -->
				<p v-if="shared" class="pulse-notice is-info shared-note"><PulseIcon name="users" size="1.1em" class="pulse-notice-ico" /><span>{{ shared.access === 'edit' ? t('pulse', 'Shared by {name}: you may run it as your own room and edit its questions. Results stay with whoever ran a round.', { name: shared.ownerName }) : t('pulse', 'Shared by {name}: you may run it as your own room. Results stay with whoever ran a round.', { name: shared.ownerName }) }}</span></p>
				<p v-if="deckLocked" class="pulse-notice is-info deck-lock-note"><PulseIcon name="lock" size="1.1em" class="pulse-notice-ico" /><span>{{ paceState === 'open' ? t('pulse', 'Close the quiz, then reset it to edit the questions.') : t('pulse', 'The questions are locked since the quiz was opened. Reset the room to edit them.') }}</span></p>

				<div v-if="deck.length" class="deck-list-head">
					<h3 class="deck-list-title">{{ t('pulse', 'Questions') }}</h3>
					<button v-if="!deckReadOnly" ref="newQuestion" type="button" class="pulse-btn is-secondary is-sm deck-new-q" @click="openTypePick()"><PulseIcon name="plus" size="1em" /> {{ t('pulse', 'New question') }}</button>
				</div>
				<!-- While the composer is open the rows stay put: dragging would carry the
				     open form along (K5). -->
				<draggable v-if="deck.length" v-model="deck" tag="ol" class="deck-list" item-key="id"
					handle=".drag-handle" :animation="150" :disabled="deckReadOnly || composing" @end="onReorder">
					<template #item="{ element: p, index: i }">
					<li class="deck-item" :class="{ 'is-current': p.id === currentId, 'is-open': composerSpot === 'p' + p.id }" :data-row-id="p.id">
						<span v-if="!deckReadOnly" class="drag-handle" :class="{ 'is-off': composing }" aria-hidden="true" :title="composing ? null : t('pulse', 'Drag to reorder')"><PulseIcon name="drag" size="1.1em" /></span>
						<span class="deck-num">{{ i + 1 }}</span>
						<div class="deck-body">
							<button class="deck-q" :title="deckReadOnly ? null : t('pulse', 'Edit')" :disabled="deckReadOnly" :aria-expanded="deckReadOnly ? null : (showComposer && editingId === p.id ? 'true' : 'false')" @click="toggleRow(p)">{{ p.question }}</button>
							<span class="deck-type"><span v-for="(m, k) in rowMeta(p)" :key="k" class="deck-meta">{{ m }}</span></span>
						</div>
						<span v-if="p.id === currentId" class="pulse-chip is-accent deck-current-chip">{{ t('pulse', 'Current') }}</span>
						<button v-if="!isPaced && !shared" class="pulse-btn is-tertiary is-icon is-sm deck-play" :title="t('pulse', 'Present from here')" :aria-label="t('pulse', 'Present from question {number}', { number: i + 1 })" @click="present(p.id)"><PulseIcon name="play" size="1em" /></button>
						<PulseMenu v-if="!deckReadOnly" :ref="(m) => setRowMenu(p.id, m)" :data-poll-id="p.id" :items="rowMenu(p, i)" :label="t('pulse', 'More actions for this question')" small />
						<!-- The composer opens here: editing this question, or "Insert below" it. -->
						<div v-if="composerSpot === 'p' + p.id" id="pulse-composer-spot" class="composer-spot" />
					</li>
					</template>
				</draggable>
				<!-- An empty deck that may get questions IS the type choice (D10); the
				     composer of the first question then opens below. -->
				<template v-else-if="!deckReadOnly">
					<TypeGrid v-if="!composing" class="deck-first-pick" first :options="typeOptions" :show-file="mayImportHere" :show-ai="mayAiDraft"
						@pick="pickType" @file="importDialog = 'room'" @ai="withAiNotice(openAiDialog)" />
				</template>
				<div v-else class="empty-state">
					<PulseIcon :name="isQuiz ? 'quiz' : 'poll'" size="2.4em" class="empty-ico" />
					<p class="empty-title">{{ t('pulse', 'No questions yet') }}</p>
				</div>
				<!-- A new question at the end (or the first one) opens below the list. -->
				<div v-if="composerSpot === 'end'" id="pulse-composer-spot" class="composer-spot composer-spot--end" />
				<button v-else-if="deck.length && !deckReadOnly" class="pulse-btn is-secondary add-btn" @click="openTypePick()"><PulseIcon name="plus" size="1em" /> {{ t('pulse', 'Add question at the end') }}</button>

				<!-- Composer: one instance, moved to the place it belongs (composerSpot)
				     — in the row of the question, below it, or at the end of the list.
				     The key opens it afresh when the place changes. -->
				<Teleport v-if="composerSpot" :key="composerSpot + (typePick ? ':pick' : '')" to="#pulse-composer-spot" defer>
				<!-- A new question starts with its type (D10), in the place its composer opens. -->
				<TypeGrid v-if="typePick" :options="typeOptions" :show-file="mayImportHere" :show-ai="mayAiDraft" autofocus
					@pick="pickType" @close="closeTypePick" @file="importDialog = 'room'" @ai="withAiNotice(openAiDialog)" />
				<div v-else ref="composer" class="composer" :class="{ 'is-open': composerSpot === 'end' }">
					<!-- Fixed order for every type (K6): type · vote warning · question ·
					     image · the type's own part · time + partial credit · explanation ·
					     save/cancel. The type is a menu (K7): switching keeps the text,
					     image, time and explanation, as the draft holds every field. -->
					<div class="composer-head">
						<PulseMenu class="composer-type" :items="typeMenu" :text="t('pulse', 'Type: {type}', { type: typeLabel(draft.type) })" :label="t('pulse', 'Question type')" small />
					</div>
					<!-- Someone saved this question while it was open here (409): who,
					     when, what differs; the buttons below pick one version. -->
					<div v-if="conflict" class="pulse-notice is-warn composer-conflict" role="alert">
						<PulseIcon name="warning" size="1.1em" class="pulse-notice-ico" />
						<span><strong class="composer-conflict-who">{{ conflict.time ? t('pulse', '{name} changed this question at {time}', { name: conflict.name, time: conflict.time }) : t('pulse', '{name} changed this question', { name: conflict.name }) }}</strong>
							{{ conflict.fields ? t('pulse', 'while you were editing it. Different from your version: {fields}. Decide which version counts – both together is not possible.', { fields: conflict.fields }) : t('pulse', 'while you were editing it. Decide which version counts – both together is not possible.') }}</span>
					</div>
					<p v-if="!editingId && insertBelowNumber" class="pulse-notice is-info composer-insert-note"><PulseIcon name="plus" size="1.1em" class="pulse-notice-ico" /><span>{{ t('pulse', 'Will be inserted below question {number}.', { number: insertBelowNumber }) }}</span></p>
					<!-- Own room: only when the question has answers, with their number.
					     A colleague cannot change a question with answers at all. -->
					<p v-if="editingId && shared" class="pulse-notice is-warn edit-note"><PulseIcon name="warning" size="1.1em" class="pulse-notice-ico" /><span>{{ t('pulse', 'A question that is running or has answers in the room of its owner cannot be changed here.') }}</span></p>
					<p v-else-if="editVotes > 0" class="pulse-notice is-warn edit-note"><PulseIcon name="warning" size="1.1em" class="pulse-notice-ico" /><span>{{ n('pulse', 'Saving resets the %n vote of this question.', 'Saving resets the %n votes of this question.', editVotes) }}</span></p>

					<!-- The question grows with its text up to six lines, then scrolls. It stays
					     one paragraph: Enter moves on to the first answer, pasted line breaks
					     become spaces (as in the one-line field before). No maxlength: the
					     server rejects an overlong question with a message. -->
					<div class="q-field">
						<label class="q-lbl" for="pulse-question">{{ isSlide(draft.type) ? t('pulse', 'Heading') : t('pulse', 'Question') }}</label>
						<textarea id="pulse-question" ref="qInput" :value="draft.question" class="pinput pinput--q" rows="1"
							:placeholder="isSlide(draft.type) ? t('pulse', 'Heading …') : t('pulse', 'Your question …')"
							@input="onQuestionInput" @keydown.enter.exact="onQuestionEnter" />
						<span class="q-count" :class="{ 'is-full': draft.question.length >= questionMax }" aria-live="polite">{{ draft.question.length }} / {{ questionMax }}</span>
					</div>

					<!-- Image for the question (optional). Uploaded on save and
					     re-encoded + downscaled on the server. -->
					<div class="img-row">
						<div v-if="draft.imagePreview" class="img-preview">
							<img :src="draft.imagePreview" :alt="t('pulse', 'Preview of the question image')">
							<button class="pulse-btn is-secondary is-icon is-sm img-drop" :title="t('pulse', 'Remove image')" :aria-label="t('pulse', 'Remove image')" @click="clearImage"><PulseIcon name="close" size="1.05em" /></button>
						</div>
						<label class="pulse-btn is-secondary is-sm img-pick">
							<PulseIcon name="image" size="1em" /> {{ draft.imagePreview ? t('pulse', 'Replace image') : t('pulse', 'Add image') }}
							<input ref="imageInput" class="img-input" type="file" accept="image/png,image/jpeg,image/gif,image/webp" @change="pickImage">
						</label>
						<span class="img-hint">{{ t('pulse', 'PNG, JPEG, GIF or WebP · up to 5 MB') }}</span>
					</div>

					<!-- The text fields below stop at the length DeckService keeps: it cuts
					     longer text silently on save, and the composer closes without a hint.
					     The question above has no maxlength on purpose (an overlong one is
					     rejected with a message). dev/unit/composer-limits.test.mjs keeps the
					     numbers in step with the PHP. -->
					<!-- Multiple choice + multiple answers: options -->
					<template v-if="draft.type === 'choice' || draft.type === 'multi' || draft.type === 'rank'">
						<p v-if="draft.type === 'rank'" class="quiz-hint">{{ isQuiz ? t('pulse', 'Enter the answers in the CORRECT order — that is the solution. On the phone they appear shuffled.') : t('pulse', 'The audience sorts these answers. The order here is only the starting line-up.') }}</p>
						<p v-else-if="isQuiz" class="quiz-hint">{{ draft.type === 'multi' ? t('pulse', 'Mark all correct answers:') : t('pulse', 'Mark the correct answer:') }}</p>
						<!-- Correct switch (D11): a radio per answer (multiple choice) or a
						     checkbox (multiple answers); the word only from 760 px, the
						     answer field keeps its width on the phone. -->
						<div class="opt-list" :role="hasCorrect ? (draft.type === 'multi' ? 'group' : 'radiogroup') : null" :aria-label="hasCorrect ? t('pulse', 'Correct answer') : null">
						<div v-for="(opt, i) in draft.options" :key="i" class="opt-row">
							<button v-if="hasCorrect" type="button" class="pulse-correct" :class="{ 'is-on': isOptCorrect(i), 'is-multi': draft.type === 'multi' }"
								:role="draft.type === 'multi' ? 'checkbox' : 'radio'" :aria-checked="isOptCorrect(i) ? 'true' : 'false'"
								:tabindex="draft.type === 'multi' || isOptCorrect(i) || (i === 0 && !draft.options.some((o, k) => isOptCorrect(k))) ? 0 : -1"
								:aria-label="t('pulse', 'Mark answer {letter} as correct', { letter: String.fromCharCode(65 + i) })"
								@click="toggleCorrect(i)" @keydown="onCorrectKey($event, i, draft.options.length)">
								<span class="pulse-correct-box"><PulseIcon v-if="isOptCorrect(i)" name="check" size="0.95em" /></span>
								<span class="pulse-correct-txt" aria-hidden="true">{{ t('pulse', 'correct') }}</span>
							</button>
							<span v-if="draft.type === 'rank'" class="opt-rank-pos" aria-hidden="true">{{ i + 1 }}</span>
							<input v-model="draft.options[i]" ref="optionInputs" class="pinput" type="text" maxlength="200" :placeholder="draft.type === 'rank' ? t('pulse', '{number}. answer', { number: i + 1 }) : t('pulse', 'Option {number}', { number: i + 1 })">
							<button v-if="draft.options.length > 2" class="pulse-btn is-secondary is-icon" :title="t('pulse', 'Remove option')" :aria-label="t('pulse', 'Remove option')" @click="removeOption(i)"><PulseIcon name="close" size="1.05em" /></button>
						</div>
						</div>
						<button v-if="draft.options.length < 8" class="pulse-btn is-tertiary is-sm composer-add" @click="addOption"><PulseIcon name="plus" size="1em" /> {{ draft.type === 'rank' ? t('pulse', 'Add step') : t('pulse', 'Add answer') }}</button>
					</template>

					<!-- Matching: one pair per row. The right side appears shuffled on the phone. -->
					<template v-else-if="draft.type === 'match'">
						<p class="quiz-hint">{{ isQuiz ? t('pulse', 'Each row is one correct pair — on the phone the right-hand column appears shuffled.') : t('pulse', 'Each row is one pair. The audience assigns the right column to the left one; there is no right or wrong.') }}</p>
						<div v-for="(pair, i) in draft.pairs" :key="i" class="pair-row">
							<span class="opt-rank-pos" aria-hidden="true">{{ i + 1 }}</span>
							<input v-model="pair.left" ref="optionInputs" class="pinput" type="text" maxlength="100" :placeholder="t('pulse', 'Item {number}', { number: i + 1 })">
							<PulseIcon name="arrow-right" size="1.1em" class="pair-arrow" />
							<input v-model="pair.right" class="pinput" type="text" maxlength="100" :placeholder="t('pulse', 'Belongs to {number}', { number: i + 1 })">
							<button v-if="draft.pairs.length > 2" class="pulse-btn is-secondary is-icon" :title="t('pulse', 'Remove pair')" :aria-label="t('pulse', 'Remove pair')" @click="removePair(i)"><PulseIcon name="close" size="1.05em" /></button>
						</div>
						<button v-if="draft.pairs.length < 8" class="pulse-btn is-tertiary is-sm composer-add" @click="addPair"><PulseIcon name="plus" size="1em" /> {{ t('pulse', 'Add pair') }}</button>
					</template>

					<!-- True/false -->
					<template v-else-if="draft.type === 'truefalse'">
						<p class="quiz-hint">{{ t('pulse', 'Which one is correct?') }}</p>
						<!-- The same correct switch as multiple choice (D11), one radio per statement. -->
						<div class="tf-pick" role="radiogroup" :aria-label="t('pulse', 'Correct answer')">
							<div v-for="(word, i) in [t('pulse', 'True'), t('pulse', 'False')]" :key="i" class="opt-row tf-row">
								<button type="button" class="pulse-correct" :class="{ 'is-on': draft.correctIndex === i }" role="radio"
									:aria-checked="draft.correctIndex === i ? 'true' : 'false'" :tabindex="draft.correctIndex === i || (i === 0 && draft.correctIndex !== 0 && draft.correctIndex !== 1) ? 0 : -1" :aria-label="word"
									@click="toggleCorrect(i)" @keydown="onCorrectKey($event, i, 2)">
									<span class="pulse-correct-box"><PulseIcon v-if="draft.correctIndex === i" name="check" size="0.95em" /></span>
									<span class="pulse-correct-txt" aria-hidden="true">{{ t('pulse', 'correct') }}</span>
								</button>
								<span class="tf-word">{{ word }}</span>
							</div>
						</div>
					</template>

					<!-- Number guess -->
					<template v-else-if="draft.type === 'number'">
						<div class="num-fields">
							<label class="words-hint">{{ t('pulse', 'Correct number') }}
								<input v-model="draft.target" class="pinput" type="number" inputmode="decimal" :placeholder="t('pulse', 'e.g. 1969')">
							</label>
							<label class="words-hint">{{ t('pulse', '± tolerance') }}
								<input v-model="draft.tolerance" class="pinput" type="number" inputmode="decimal" min="0" placeholder="0">
							</label>
						</div>
						<p class="quiz-hint">{{ t('pulse', 'Anyone within number ± tolerance counts as correct.') }}</p>
					</template>

					<!-- Free text -->
					<template v-else-if="draft.type === 'text'">
						<p class="quiz-hint">{{ t('pulse', 'Accepted answer(s) — you can approve further spellings later during the reveal:') }}</p>
						<div v-for="(a, i) in draft.answers" :key="i" class="opt-row">
							<input v-model="draft.answers[i]" ref="optionInputs" class="pinput" type="text" maxlength="100" :placeholder="i === 0 ? t('pulse', 'Correct answer') : t('pulse', 'Another accepted answer')">
							<button v-if="draft.answers.length > 1" class="pulse-btn is-secondary is-icon" :title="t('pulse', 'Remove answer')" :aria-label="t('pulse', 'Remove answer')" @click="removeAnswer(i)"><PulseIcon name="close" size="1.05em" /></button>
						</div>
						<button v-if="draft.answers.length < 8" class="pulse-btn is-tertiary is-sm composer-add" @click="addAnswer"><PulseIcon name="plus" size="1em" /> {{ t('pulse', 'Add answer') }}</button>
					</template>

					<!-- Scale (poll) — mode Single | Spectrum | Compass -->
					<template v-else-if="draft.type === 'scale'">
						<div class="submode">
								<span class="submode-arrow" aria-hidden="true">▸</span>
								<span class="submode-key">{{ t('pulse', 'Scale mode') }}</span>
								<PulseSegmented v-model="draft.scaleMode" :options="scaleModeOptions" :label="t('pulse', 'Scale mode')" class="submode-seg" />
							</div>
						<!-- Single/Spectrum: shared maximum X -->
						<label v-if="draft.scaleMode !== 'compass'" class="words-hint">{{ draft.scaleMode === 'spectrum' ? t('pulse', 'Scale 0 to') : t('pulse', 'Scale 1 to') }}
							<input v-model.number="draft.scaleMax" class="pinput pinput--num" type="number" min="2" max="20" step="1">
						</label>
						<!-- Single: optional pole labels at 1 and X -->
						<template v-if="draft.scaleMode === 'single'">
							<input v-model="draft.minLabel" class="pinput" type="text" maxlength="40" :placeholder="t('pulse', 'Label for 1 (optional, e.g. “disagree”)')">
							<input v-model="draft.maxLabel" class="pinput" type="text" maxlength="40" :placeholder="t('pulse', 'Label for {max} (optional, e.g. “fully agree”)', { max: draft.scaleMax })">
						</template>
						<!-- Spectrum: 3–8 aspects, one slider each from 0 to X -->
						<template v-else-if="draft.scaleMode === 'spectrum'">
							<p class="quiz-hint">{{ t('pulse', 'Aspects (3–8) — one slider each from 0 to {max}:', { max: draft.scaleMax }) }}</p>
							<div v-for="(asp, i) in draft.aspects" :key="i" class="aspect-row">
								<span class="aspect-idx">{{ i + 1 }}</span>
								<div class="aspect-fields">
									<input v-model="draft.aspects[i].label" class="pinput" type="text" maxlength="40" :placeholder="t('pulse', 'Aspect name (e.g. pace)')">
									<div class="aspect-poles">
										<input v-model="draft.aspects[i].poleLow" class="pinput pinput--pole" type="text" maxlength="40" :placeholder="t('pulse', 'Pole at 0 (optional)')">
										<input v-model="draft.aspects[i].poleHigh" class="pinput pinput--pole" type="text" maxlength="40" :placeholder="t('pulse', 'Pole at X (optional)')">
									</div>
								</div>
								<button v-if="draft.aspects.length > 3" class="pulse-btn is-secondary is-icon" :title="t('pulse', 'Remove aspect')" :aria-label="t('pulse', 'Remove aspect')" @click="removeAspect(i)"><PulseIcon name="close" size="1.05em" /></button>
							</div>
							<button v-if="draft.aspects.length < 8" class="pulse-btn is-secondary is-sm" @click="addAspect"><PulseIcon name="plus" size="1em" /> {{ t('pulse', 'Aspect') }}</button>
						</template>
						<!-- Compass: framed sections (§4) — axes · range & display · corner labels -->
						<template v-else>
							<div class="sgroup">
								<h4 class="sgroup-head">{{ t('pulse', 'Two axes') }}</h4>
								<div class="sgroup-in">
									<div class="axis-block">
										<p class="quiz-hint">{{ t('pulse', 'X axis (horizontal) — title + both poles (required)') }}</p>
										<input v-model="draft.axisX.title" class="pinput" type="text" maxlength="40" :placeholder="t('pulse', 'Title of the X axis (e.g. practical ↔ theoretical)')">
										<div class="aspect-poles">
											<input v-model="draft.axisX.poleLow" class="pinput pinput--pole" type="text" maxlength="40" :placeholder="t('pulse', 'Pole on the left (−)')">
											<input v-model="draft.axisX.poleHigh" class="pinput pinput--pole" type="text" maxlength="40" :placeholder="t('pulse', 'Pole on the right (+)')">
										</div>
									</div>
									<div class="axis-block">
										<p class="quiz-hint">{{ t('pulse', 'Y axis (vertical) — title + both poles (required)') }}</p>
										<input v-model="draft.axisY.title" class="pinput" type="text" maxlength="40" :placeholder="t('pulse', 'Title of the Y axis (e.g. alone ↔ together)')">
										<div class="aspect-poles">
											<input v-model="draft.axisY.poleLow" class="pinput pinput--pole" type="text" maxlength="40" :placeholder="t('pulse', 'Pole at the bottom (−)')">
											<input v-model="draft.axisY.poleHigh" class="pinput pinput--pole" type="text" maxlength="40" :placeholder="t('pulse', 'Pole at the top (+)')">
										</div>
									</div>
								</div>
							</div>
							<div class="sgroup">
								<h4 class="sgroup-head">{{ t('pulse', 'Range & display') }}</h4>
								<div class="sgroup-in">
									<div class="two-col">
										<label class="words-hint words-hint--col">{{ t('pulse', 'Range ± (per axis −R … +R)') }}
											<input v-model.number="draft.range" class="pinput pinput--num" type="number" min="2" max="20" step="1">
										</label>
										<label class="words-hint words-hint--col">{{ t('pulse', 'Heat map from … votes') }}
											<input v-model.number="draft.heatmapThreshold" class="pinput pinput--num" type="number" min="2" max="9999" step="1">
										</label>
									</div>
								</div>
							</div>
							<div class="sgroup">
								<h4 class="sgroup-head">{{ t('pulse', 'Quadrant corner labels') }} <span class="sgroup-opt">· {{ t('pulse', 'optional') }}</span></h4>
								<div class="sgroup-in">
									<p class="quiz-hint">{{ t('pulse', 'They label the four quadrants of the field — placed as on the projector.') }}</p>
									<div class="corner-grid">
										<label class="corner-cell"><span class="corner-lbl">{{ t('pulse', 'Top left') }}</span><input v-model="draft.cornerLabels[2]" class="pinput pinput--pole" type="text" maxlength="40" :placeholder="t('pulse', 'e.g. practical & together')"></label>
										<label class="corner-cell"><span class="corner-lbl">{{ t('pulse', 'Top right') }}</span><input v-model="draft.cornerLabels[3]" class="pinput pinput--pole" type="text" maxlength="40" :placeholder="t('pulse', 'e.g. theoretical & together')"></label>
										<label class="corner-cell"><span class="corner-lbl">{{ t('pulse', 'Bottom left') }}</span><input v-model="draft.cornerLabels[0]" class="pinput pinput--pole" type="text" maxlength="40" :placeholder="t('pulse', 'e.g. practical & alone')"></label>
										<label class="corner-cell"><span class="corner-lbl">{{ t('pulse', 'Bottom right') }}</span><input v-model="draft.cornerLabels[1]" class="pinput pinput--pole" type="text" maxlength="40" :placeholder="t('pulse', 'e.g. theoretical & alone')"></label>
									</div>
								</div>
							</div>
						</template>
					</template>
					<!-- Word cloud (poll) -->
					<template v-else-if="draft.type === 'words'">
						<label class="words-hint">{{ t('pulse', 'Up to') }}
							<select v-model.number="draft.maxWords" class="pinput pinput--sel">
								<option v-for="n in 5" :key="n" :value="n">{{ n }}</option>
							</select>
							{{ t('pulse', 'words per person') }}</label>
					</template>

					<!-- Slide: a short text below the heading (plain text, line breaks kept). -->
					<div v-else-if="draft.type === 'slide'" class="explain-field">
						<p class="quiz-hint">{{ t('pulse', 'A slide shows heading, text and image on the projector between questions. Phones say “Watch the screen”; nobody answers.') }}</p>
						<label class="explain-lbl" for="pulse-slide-text">{{ t('pulse', 'Text') }} <span class="sgroup-opt">· {{ t('pulse', 'optional') }}</span></label>
						<textarea id="pulse-slide-text" v-model="draft.text" class="pinput pinput--area" rows="4" :maxlength="slideTextMax"
							:placeholder="t('pulse', 'A few lines for the projector …')" />
						<span class="explain-count" :class="{ 'is-full': draft.text.length >= slideTextMax }" aria-live="polite">{{ draft.text.length }} / {{ slideTextMax }}</span>
					</div>

					<!-- Time and partial credit in one row (a slide has neither). Partial
					     credit: a partly right answer earns its share of the points; no
					     percent fields, the share follows from the answer. -->
					<div v-if="isQuiz && !isSlide(draft.type)" class="composer-settings">
						<label class="words-hint quiz-time">{{ t('pulse', 'Time per question') }}
							<select v-model.number="draft.timeLimit" class="pinput pinput--sel">
								<!-- A value from an import (or the API) that is not in the list gets
								     its own option, selected, instead of an empty field. -->
								<option v-for="o in timeOptions(draft.timeLimit)" :key="o.value" :value="o.value">{{ o.imported ? t('pulse', '{seconds} s (from import)', { seconds: o.value }) : o.value + ' s' }}</option>
							</select>
						</label>
						<label v-if="partialTypes.includes(draft.type)" class="partial-field">
							<input v-model="draft.partialCredit" type="checkbox" class="partial-check" data-partial-credit>
							<span class="partial-text"><span class="partial-lbl">{{ t('pulse', 'Partial credit') }}</span>
								<span class="quiz-hint partial-hint">{{ t('pulse', 'Part of the points for a partly right answer') }}</span></span>
						</label>
					</div>

					<!-- Quiz only: why the answer is correct. Shown with the solution
					     (projector, phones, summary) — never before the reveal. Folded
					     away as a button while empty. -->
					<div v-if="isQuiz && !isSlide(draft.type) && (explainOpen || draft.explanation)" class="explain-field">
						<label class="explain-lbl" for="pulse-explain">{{ t('pulse', 'Explanation') }} <span class="sgroup-opt">· {{ t('pulse', 'optional') }}</span></label>
						<textarea id="pulse-explain" ref="explainInput" v-model="draft.explanation" class="pinput pinput--area" rows="3" :maxlength="explainMax"
							:placeholder="t('pulse', 'Why is this the correct answer? Shown together with the solution.')" />
						<span class="explain-count" :class="{ 'is-full': draft.explanation.length >= explainMax }" aria-live="polite">{{ draft.explanation.length }} / {{ explainMax }}</span>
					</div>
					<button v-else-if="isQuiz && !isSlide(draft.type)" type="button" class="pulse-btn is-tertiary is-sm composer-add explain-open" @click="openExplain"><PulseIcon name="plus" size="1em" /> {{ t('pulse', 'Add explanation') }}</button>

					<!-- Saving failed: said here, above the buttons; the input stays. -->
					<p v-if="saveError" class="composer-error" role="alert"><PulseIcon name="warning" size="1.1em" class="composer-error-ico" /><span>{{ saveError }}</span></p>
					<div class="composer-actions" :class="{ 'is-conflict': conflict }">
						<button class="pulse-btn is-primary" :disabled="busy" @click="saveQuestion">{{ busy ? '…' : (conflict ? t('pulse', 'Save my version') : (saveError ? t('pulse', 'Save again') : (editingId ? t('pulse', 'Save') : t('pulse', 'Add to the deck')))) }}</button>
						<button v-if="conflict" class="pulse-btn is-secondary composer-theirs" :disabled="busy" @click="useTheirs">{{ t('pulse', 'Use the version of {name}', { name: conflict.name }) }}</button>
						<button class="pulse-btn" :class="conflict ? 'is-tertiary' : 'is-secondary'" @click="closeComposer">{{ t('pulse', 'Cancel') }}</button>
					</div>
				</div>
				</Teleport>
				<!-- A deleted question, offered back for a few seconds; the time stands
				     still while the pointer or the focus is on it. -->
				<div v-if="undoRow" class="deck-undo" role="status" @mouseenter="pauseUndo" @mouseleave="resumeUndo" @focusin="pauseUndo" @focusout="resumeUndo">
					<span class="deck-undo-txt">{{ t('pulse', 'Question {number} deleted.', { number: undoRow.number }) }}</span>
					<button ref="undoBtn" type="button" class="pulse-btn is-secondary is-sm deck-undo-btn" @click="undoDelete">{{ t('pulse', 'Undo') }}</button>
				</div>
				<!-- Phone (K8): start and "+" fixed at the bottom, under the thumb. It
				     replaces the header's primary button below 760 px (CSS), so there is
				     still exactly one filled button; it steps back like the header's. -->
				<div v-if="deckPrimary || deckPhoneStart || !deckReadOnly" class="deck-phone-bar">
					<button v-if="deckPrimary" type="button" class="pulse-btn deck-phone-start" :class="deckQuiet ? 'is-secondary' : 'is-primary'" @click="deckPrimary.act()"><PulseIcon :name="deckPrimary.icon" size="1em" /> {{ deckPrimary.label }}</button>
					<button v-else-if="deckPhoneStart" type="button" class="pulse-btn is-secondary deck-phone-start" disabled><PulseIcon name="play" size="1em" /> {{ deckPhoneStart }}</button>
					<button v-if="!deckReadOnly" type="button" class="pulse-btn is-secondary is-icon deck-phone-add" :title="t('pulse', 'New question')" :aria-label="t('pulse', 'New question')" @click="openTypePick()"><PulseIcon name="plus" size="1.1em" /></button>
				</div>
			</div>

			<!-- Right column: last round, getting questions, access. A colleague's deck
			     shows neither the last round nor access: its code would open the
			     owner's rounds, its results stay with the owner. -->
			<DeckSide v-if="deckSideShown"
				:show-round="!shared"
				:last-round="room.lastRound || null"
				:show-fetch="!deckReadOnly"
				:show-ai="aiAvailable && isQuiz && !shared"
				:show-access="!shared"
				:can-share="!shared"
				:code="shared ? '' : spacedCode"
				:join-path="shared ? '' : joinPath"
				:join-url-base="shared ? '' : joinUrlBase"
				:join-url-code="shared ? '' : joinUrlCode"
				@summary="openSummary('deck')"
				@import="importDialog = 'room'"
				@ai="withAiNotice(openAiDialog)"
				@copy="copyJoin"
				@share="shareCode = room.code">
				<!-- Self-paced: the status line instead of "● live" — who is already here,
				     even before opening. It also keeps the window up to date (deadline,
				     second tab). -->
				<template #status>
					<span v-if="!isPaced" class="conn" role="status" :class="{ 'is-off': !online }">{{ online ? t('pulse', '● live') : t('pulse', '● offline — connecting …') }}</span>
					<PaceDeckStatus v-else
						:key="room.code"
						:code="room.code"
						:win="room.window"
						@counts="paceCounts = $event"
						@skew="paceSkew = $event"
						@window="onPaceWindow"
						@gone="onPaceGone"
						@not-paced="refreshRoom()" />
				</template>
			</DeckSide>
			<PaceOpenDialog v-if="paceDialog"
				:room="room"
				:skew="paceSkew"
				mode="open"
				@done="onPaceDone"
				@conflict="onPaceConflict"
				@end-practice="endPracticeThenOpen"
				@cancel="paceDialog = null" />
			<AiDraftDialog v-if="aiDialog && room"
				:code="room.code"
				@added="onAiAdded"
				@done="onAiDone"
				@conflict="onAiConflict"
				@notice="onAiNoticeMissing(openAiDialog)"
				@cancel="aiDialog = false" />
		</section>

		<!-- Self-paced from opening on: progress per person and ONE
		     primary action (close, release …), with its own /progress fetch. -->
		<PaceRun v-else-if="phase === 'pace'"
			:key="room.code"
			:room="room"
			:join-url-full="joinUrlFull"
			:join-path="joinPath"
			:focus-title="paceFocus"
			@room="onPaceRoom"
			@window="onPaceWindow"
			@skew="paceSkew = $event"
			@go="onPaceGo"
			@reset="resetRoom"
			@end-practice="endPracticeThenOpen"
			@copy="copyJoin"
			@reload="loadRoom(room.code)" />

		<!--
		  Presentation and final standings (§9): ONE frame — header, canvas
		  preview next to the private panel, control bar with exactly ONE
		  primary action. Before, six equally weighted buttons stood side by side,
		  the most prominent one was the destructive one ("Finish"), and the most
		  frequent action — advancing and revealing — had no button at all
		  but hid in chevrons (N9).
		-->
		<section v-else class="mod-live">
			<!-- Header (L4): where, what kind, what state in words, how long, who is
			     connected, joining — one line on a laptop, one line on a phone. -->
			<header class="mod-top">
				<span class="mod-pos">{{ headPos }}</span>
				<!-- What may give way: the type (cut with an ellipsis) and the group of
				     chips and title, which shrinks and clips. Position, state, time,
				     "connected", Join and the menu never do, so they stay whole and reachable. -->
				<span v-if="headType" class="pulse-chip is-neutral mod-type"><span class="mod-ell">{{ headType }}</span></span>
				<span v-if="headState" class="pulse-chip mod-state" :class="headState.cls"><span v-if="headState.dot" class="pulse-chip-dot" /><PulseIcon v-else :name="headState.icon" size="1em" /> {{ headState.label }}</span>
				<!-- Time as a pill m:ss (D2, E8); the projector keeps its ring. -->
				<span v-if="showCountdown" class="pulse-timer mod-timer" :class="{ 'is-urgent': quizRemaining <= 10 }" role="timer" :aria-label="t('pulse', 'Time left')"><PulseIcon name="timer" size="1em" /><span class="mod-timer-v">{{ clock }}</span></span>
				<span class="mod-chips">
					<span v-if="isPractice" class="pulse-chip is-warning mod-practice" :title="t('pulse', 'Practice run')"><PulseIcon name="warning" size="1em" /><span class="mod-chip-txt"> {{ t('pulse', 'Practice run') }}</span></span>
					<span v-if="isRevealAtEnd" class="pulse-chip is-accent mod-xchip"><PulseIcon name="check_ring" size="1em" /> {{ t('pulse', 'Reveal at the end') }}</span>
					<span v-if="isQuiz && room && room.joinsLocked" class="pulse-chip is-locked mod-xchip"><PulseIcon name="lock" size="1em" /> {{ t('pulse', 'Joining locked') }}</span>
					<span v-if="roomTitle" class="mod-room" :title="roomTitle">{{ roomTitle }}</span>
				</span>
				<span class="mod-spacer" />
				<span class="mod-conn" :title="t('pulse', '{count} participants active in the last few seconds', { count: presentCount })"><PulseIcon name="users" size="1em" /> {{ t('pulse', '{count} connected', { count: presentCount }) }}</span>
				<!-- The code lives in the join button now, not on its own (L4). -->
				<button v-if="room" class="pulse-btn is-secondary is-sm mod-join" :aria-expanded="joinOpen ? 'true' : 'false'" @click="toggleJoin"><PulseIcon name="qr" size="1.05em" /><span class="mod-join-lbl">{{ t('pulse', 'Join · {code}', { code: spacedCode }) }}</span><span class="mod-join-sr">{{ t('pulse', 'Join') }}</span></button>
				<!-- Overflow menu: everything needed once or twice per session,
				     instead of glowing permanently next to the work area. -->
				<PulseMenu :items="menuItems" :label="t('pulse', 'More actions')" small />
			</header>
			<!-- Below the header: what the moderator must know now. The live region
			     is always in the document, so "Connected again" is announced. -->
			<div class="mod-alerts">
				<!-- Connection lost (F28): after two missed polls, not after one hiccup. -->
				<div v-if="!online" class="pulse-notice is-warn mod-offline" role="alert">
					<PulseIcon name="warning" size="1.1em" class="pulse-notice-ico" />
					<span class="mod-offline-text"><strong>{{ t('pulse', 'No connection for {seconds} s', { seconds: offlineSecs }) }}</strong>{{ t('pulse', 'Pulse keeps trying. Phones still answer; their answers show up here once the connection is back. Numbers below: as of {seconds} s ago.', { seconds: offlineSecs }) }}</span>
					<button class="pulse-btn is-secondary is-sm mod-reconnect" @click="reconnectNow">{{ t('pulse', 'Reconnect now') }}</button>
				</div>
				<p class="mod-back-online" role="status"><template v-if="reconnected"><PulseIcon name="check" size="1em" /> {{ t('pulse', 'Connected again') }}</template></p>
				<!-- Many people on ❓ or 🐢: a strip for the moderator only (the header never reaches the projector). -->
				<ReactionHints v-if="room && !isPaced" :hints="rxHintsShown" @ok="okRxHint" />
			</div>

			<!-- Task bar (D1): what waits for the moderator, counted live from the polls; a click
			     jumps to the block. Not in fullscreen: that is the projected mode. -->
			<div v-if="!isFullscreen" ref="tasks" class="pulse-tasks" tabindex="-1" role="region" :aria-label="t('pulse', 'Waiting for you')">
				<template v-if="tasks.length">
					<span class="pulse-tasks-lbl">{{ t('pulse', 'Waiting for you') }}</span>
					<button v-for="task in tasks"
						:key="task.key"
						type="button"
						class="pulse-task"
						:class="{ 'is-ai': task.key === 'ai' }"
						:data-task="task.key"
						@click="jumpTo(task.target)">
						<span class="pulse-task-n"><PulseIcon v-if="task.key === 'ai'" name="sparkle" size="1em" />{{ task.count }}</span> {{ task.label }}
					</button>
				</template>
				<span v-else class="pulse-tasks-none"><PulseIcon name="check" size="1em" /> {{ t('pulse', 'Nothing is waiting for you.') }}</span>
				<span class="pulse-tasks-private"><PulseIcon name="lock" size="1em" /> {{ t('pulse', 'Everything except the preview stays with you – none of it goes to the projector.') }}</span>
			</div>

			<!-- The page scrolls as a whole (L6): no column keeps a scroll box of its own.
			     From 1200 px the work area and a 380 px side column; below, one column. -->
			<div class="mod-body" :class="{ 'is-single': isFullscreen || (phase === 'leaderboard' && !(room && !isPaced)) }">
				<!-- Final standings: the same frame, a different work area. No preview —
				     after finish() (/end) the room sees the same standings. Only the
				     interim standings via the menu stay with the moderator (header: "Leaderboard"). -->
				<template v-if="phase === 'leaderboard'">
					<div class="mod-work mod-standings">
						<h2 class="mod-standings-head"><PulseIcon name="ranking" size="1em" /> {{ quizOver ? t('pulse', 'Final standings') : t('pulse', 'Leaderboard') }}</h2>
						<Leaderboard v-if="leaderboard.length" grouped compact :rows="leaderboard" :podium="true" :limit="30" />
						<p v-else class="deck-empty">{{ t('pulse', 'No points yet — nobody has played along.') }}</p>
						<!-- Removing a name that should not stand here — also after the end.
						     Not in fullscreen: that is the mode that gets projected. -->
						<LivePlayers v-if="isQuiz && room && !isFullscreen"
							class="mod-standings-players"
							:code="room.code"
							:joins-locked="!!room.joinsLocked"
							@room="onPaceRoom"
							@removed="onPlayerRemoved"
							@conflict="refreshRoom(true)" />
					</div>
					<!-- Audience questions go on after the quiz: release, projector, answered. -->
					<aside v-if="room && !isPaced && !isFullscreen" class="mod-side">
						<div ref="blkQa" class="mod-blk"><QaDesk :code="room.code" @count="onQaCount" /></div>
					</aside>
				</template>
				<template v-else>
					<!-- The work area: the state the room does NOT see. In fullscreen it is not
					     hidden but not in the document at all — fullscreen is exactly the
					     mode that gets projected. Security, not looks (§9.3). -->
					<div v-if="!isFullscreen" class="mod-work">
						<template v-if="currentPoll">
							<p v-if="results && results.moderation && results.moderation.unavailable" class="pulse-notice is-warn mod-ai-down" role="status"><PulseIcon name="warning" size="1.1em" class="pulse-notice-ico" /><span>{{ t('pulse', 'AI check not available right now') }}</span></p>
							<ThemeGroups v-if="results && results.moderation && results.moderation.groups && (results.moderation.aiHelp || results.moderation.groups.shown)" :groups="results.moderation.groups" :busy="moderating" @group="groupAnswers">
								<KnorkeExport :key="'knm-' + currentPoll.id" mode="mindmap" :enabled="knorke" :poll="currentPoll" :results="results" :room-title="roomTitle" />
							</ThemeGroups>
							<!-- Content by question type (L7). Free text: one block "Grade answers"
							     with the AI action in its head. Keyed per question: what the
							     moderator uncovered (F13) is covered again on the next one. -->
							<div v-if="currentPoll.type === 'text'" ref="blkGrade" class="mod-blk">
								<TextGrading v-if="results" :key="'tg-' + currentPoll.id" desk :results="results" :moderatable="!!(results && results.moderation)" :busy="moderating" :ai-suggest="aiSuggest" @grade="gradeAnswer" @moderate="moderateAnswer" @flip="(ans) => suggestGrading('flip', ans)">
									<template v-if="aiSuggest" #actions>
										<GradingSuggestion :grading="results.moderation.grading" :busy="moderating" @suggest="(action) => startGradingSuggestion(action)" />
									</template>
								</TextGrading>
							</div>
							<p v-else-if="isSlide(currentPoll.type)" class="mod-private-empty">{{ t('pulse', 'A slide is on the screen. Phones say “Watch the screen”; nobody answers.') }}</p>
							<!-- Word cloud: only the word list — the preview already shows the cloud. -->
							<div v-else-if="currentPoll.type === 'words'" ref="blkFilter" class="mod-blk">
								<AnswerFilter v-if="results" :key="'af-' + currentPoll.id" :items="wordItems" :readonly="!results.moderation" :busy="moderating" @moderate="moderateAnswer" />
							</div>
							<!-- Choice: the distribution as desk rows (D7), the same grammar as projector and summary. -->
							<section v-else-if="isChoiceType" class="mod-sec mod-dist">
								<div class="mod-sec-h">
									<h3 class="mod-sec-title">{{ isRevealed ? t('pulse', 'Result') : t('pulse', 'Live distribution') }}</h3>
									<span class="mod-sec-meta">{{ n('pulse', '%n vote', '%n votes', resultsTotal) }} · {{ currentPoll.type === 'multi' ? t('pulse', '100% = everyone who answered') : t('pulse', '100% = all votes') }}</span>
								</div>
								<ResultsView desk :results="results" :correct-id="currentPoll.correctOption || ''" :correct-ids="((currentPoll.answerKey || {}).correct) || []" :answer-key="currentPoll.answerKey || null" />
							</section>
							<ResultsView v-else dense :results="results" :correct-id="currentPoll.correctOption || ''" :correct-ids="((currentPoll.answerKey || {}).correct) || []" :answer-key="currentPoll.answerKey || null" />
							<KnorkeExport :key="'knx-' + currentPoll.id" :enabled="knorke" :poll="currentPoll" :results="results" :room-title="roomTitle" :revealed="isRevealed" />
						</template>
						<p v-else class="mod-private-empty">{{ t('pulse', 'No question yet — the room shows the code and waits.') }}</p>
						<!-- Standings while presenting (D5, F15): ties as one group, labelled
						     with the question they stand at — from question 1 on. -->
						<section v-if="showDeskStandings" class="mod-sec mod-private-lb">
							<div class="mod-sec-h">
								<h3 class="mod-sec-title">{{ t('pulse', 'Leaderboard') }}</h3>
								<span v-if="standingsNote" class="mod-sec-meta">{{ standingsNote }}</span>
							</div>
							<Leaderboard grouped :rows="leaderboard" :limit="5" />
						</section>

						<!-- Demo/test tool: fill the active question with many votes (preview) -->
						<div v-if="demoMode && !(currentPoll && isSlide(currentPoll.type))" class="demo-bar" role="group" :aria-label="t('pulse', 'Test tool: demo votes')">
							<span class="pulse-chip is-warning demo-chip"><span class="pulse-chip-dot" /> {{ t('pulse', 'Demo mode') }}</span>
							<span class="demo-hint">{{ t('pulse', 'only to check the display — real votes stay') }}</span>
							<span class="demo-spacer" />
							<label class="demo-lbl">{{ t('pulse', 'Number') }}
								<input v-model.number="demoCount" class="pinput pinput--num demo-count" type="number" min="1" max="200" step="5" :aria-label="t('pulse', 'Number of demo votes')">
							</label>
							<button class="pulse-btn is-secondary is-sm" :disabled="demoBusy" @click="seedDemo"><PulseIcon name="plus" size="1em" /> {{ t('pulse', 'Create votes') }}</button>
							<button class="pulse-btn is-danger is-sm" :disabled="demoBusy" @click="clearDemo"><PulseIcon name="trash" size="1em" /> {{ t('pulse', 'Clear demo') }}</button>
						</div>
					</div>
					<!-- Side column: preview, audience questions, reactions, participants. -->
					<aside class="mod-side">
						<!-- Canvas preview instead of a replica: the same page as
						     /screen/{code}, scaled down to 16:9. A rebuild would be a
						     second truth that drifts apart; this way the moderator
						     sees what the room sees. Read-only — the direction
						     "projector mirrors the moderator" stays forbidden.
						     A <details>: on a phone it starts closed and stands last. -->
						<details class="mod-pv" :open="pvOpen || isFullscreen" @toggle="onPreviewToggle">
							<summary class="mod-pv-sum"><PulseIcon name="beamer" size="1.05em" /> {{ t('pulse', 'On the projector') }}<span class="mod-pv-end">{{ t('pulse', 'Preview') }}</span></summary>
							<div ref="canvas" class="mod-canvas">
								<div class="mod-canvas-in" :style="canvasStyle">
									<iframe v-if="room" ref="frame" class="mod-frame" :style="frameStyle" :src="screenPath" :title="t('pulse', 'Preview of the projector view')" @load="postDeskFeed" />
								</div>
							</div>
						</details>
						<template v-if="!isFullscreen">
							<!-- Audience questions: release, projector, answered (moderated rooms). -->
							<div v-if="room && !isPaced" ref="blkQa" class="mod-blk"><QaDesk :code="room.code" @count="onQaCount" /></div>
							<!-- Live reactions: the counts, whether or not the projector shows them. -->
							<ReactionsDesk v-if="room && !isPaced" ref="rxDesk" :key="'rx-' + room.code" :code="room.code" @hints="onRxHints" />
							<!-- Anyone with the code can put a name on the podium: remove it here (L1). -->
							<LivePlayers v-if="isQuiz && room"
								:code="room.code"
								:joins-locked="!!room.joinsLocked"
								@room="onPaceRoom"
								@removed="onPlayerRemoved"
								@conflict="refreshRoom(true)" />
						</template>
					</aside>
				</template>
			</div>

			<!-- Control bar (L4): back · the main button · next only while the question
			     runs (F14) · a sentence what the main button does (D6) · who answered. -->
			<footer class="mod-bar">
				<div class="mod-bar-btns">
					<button class="pulse-btn is-secondary mod-prev" :class="{ 'mod-hide-phone': primary.key === 'results' }" :aria-label="t('pulse', 'Back')" :disabled="!canPrev || (phase === 'leaderboard' && quizOver)" @click="prev"><PulseIcon name="back" size="1em" /><span class="mod-side-txt">{{ t('pulse', 'Back') }}</span></button>
					<!-- The only filled button on the screen, and it knows what is
					     up next (§9.1). Colored as destructive only at the final standings. -->
					<button class="pulse-btn mod-primary is-lg" :class="primary.danger ? 'is-danger is-solid' : 'is-primary'" :disabled="!online || busy" :aria-describedby="online ? undefined : 'mod-say'" @click="runPrimary">
						<PulseIcon :name="primary.icon" size="1.05em" /> {{ primary.label }}
					</button>
					<button v-if="primary.key === 'results'" class="pulse-btn is-secondary mod-todeck" @click="backToDeck"><PulseIcon name="back" size="1em" /> {{ t('pulse', 'Back to the deck') }}</button>
					<button v-if="showNext" class="pulse-btn is-secondary mod-next" :aria-label="primary.key === 'reveal' ? t('pulse', 'Next without revealing') : t('pulse', 'Next')" @click="next"><span class="mod-side-txt">{{ t('pulse', 'Next') }}</span><PulseIcon name="chevron" size="1em" /></button>
				</div>
				<div class="mod-bar-info">
					<span v-if="advanceIn !== null" class="pulse-chip is-accent auto-next" role="status"><PulseIcon name="timer" size="1em" /> {{ advanceLabel }} {{ t('pulse', 'in {seconds} s', { seconds: advanceIn }) }}</span>
					<button v-if="advanceIn !== null" class="pulse-btn is-secondary is-sm" @click="cancelAdvance">{{ t('pulse', 'Stop') }}</button>
					<span id="mod-say" class="pulse-say mod-say" :title="say">{{ say }}</span>
					<!-- The number sits next to what it refers to: answers of the connected (D20). -->
					<span v-if="showMeter" class="mod-meter"><span class="mod-meter-txt">{{ answeredLine }}</span><span v-if="meter.length" class="mod-meter-dots" aria-hidden="true"><i v-for="(on, i) in meter" :key="i" :class="{ 'is-on': on }" /></span></span>
				</div>
			</footer>

			<!-- Joining is a state, not a column (D20): open as long as
			     nobody is connected — that is when it is needed —, then
			     collapsed once and reachable via the button in the header.
			     The link sits only here, not permanently. -->
			<div v-if="joinOpen" class="mod-joinwrap" @click.self="joinOpen = false">
				<aside class="mod-joinpanel" role="dialog" :aria-label="t('pulse', 'Join in')">
					<div class="mod-join-head">
						<h2>{{ t('pulse', 'Join in') }}</h2>
						<button class="pulse-btn is-secondary is-icon is-sm" :title="t('pulse', 'Close')" :aria-label="t('pulse', 'Close')" @click="joinOpen = false"><PulseIcon name="close" size="1.05em" /></button>
					</div>
					<div class="qr-card mod-join-qr"><QrCode :value="joinUrlFull" /></div>
					<span class="join-hint">{{ t('pulse', 'Join in — code at') }} <b>{{ joinBase }}</b></span>
					<span class="join-code">{{ spacedCode }}</span>
					<div class="join-link">
						<a class="join-url" :href="joinPath" target="_blank" rel="noopener"><span class="join-url-base">{{ joinUrlBase }}</span><span class="join-url-code">{{ joinUrlCode }}</span></a>
						<button class="pulse-btn is-secondary is-icon is-xs join-copy" :title="t('pulse', 'Copy join link')" :aria-label="t('pulse', 'Copy join link')" @click="copyJoin"><PulseIcon name="copy" size="1em" /></button>
					</div>
				</aside>
			</div>
		</section>
		<!-- The deck's room settings (below the confirmations a switch may open). -->
		<RoomSettingsDialog v-if="settingsOpen && phase === 'deck' && !shared && room"
			ref="roomSettings"
			:sections="roomSettingsSections"
			@change="onSettingChange"
			@close="settingsOpen = false" />
		<ShareDialog v-if="shareCode && phase !== 'start'" :code="shareCode" @close="closeShare" />
		<!-- The AI notice, once per account before its first AI use (any phase). -->
		<AiNoticeDialog v-if="aiNoticeAsk"
			@confirmed="onAiNoticeConfirmed"
			@cancel="aiNoticeAsk = null" />
		<!-- Deck files: export (own room or a deck shared with me) and import (new room or this deck). -->
		<DeckExportDialog v-if="exportTarget"
			:code="exportTarget.code || ''"
			:shared-id="exportTarget.sharedId || 0"
			:quiz="!!exportTarget.quiz"
			@close="exportTarget = null" />
		<NewRoomDialog v-if="newRoomOpen"
			:busy="busy"
			:error="newRoomError"
			@create="createRoom"
			@import="newRoomFromFile"
			@close="newRoomOpen = false" />
		<DeckImportDialog v-if="importDialog"
			:room="importDialog === 'room' && room ? { code: room.code, mode: room.mode, sharedId: shared ? shared.id : 0 } : null"
			@room="onDeckImportedRoom"
			@added="onDeckImportedPolls"
			@conflict="onDeckImportConflict"
			@close="importDialog = null" />
	</div>
</template>

<script>
/*
 * Section references (§…) and review IDs (B1, R3, …) point to the design notes
 * of the redesign and of the self-paced quiz, which are not in the public
 * repository (see "References in code comments" in docs/DEVELOPMENT.md).
 */
import axios from '@nextcloud/axios'
import { getRequestToken } from '@nextcloud/auth'
import { MOD_TIMEOUT, aiApi, roomsApi, roomApi, pollImage, participantPage, joinPage, screenPage, roomPage, home, addinManifest, openProjector, filesLink, sharedListApi, sharedApi, sharedPollImage } from './util/routes.js'
import { t, n } from './util/l10n.js'
import { showError, showSuccess, serverMessage } from './toast.js'
import { conflictView } from './util/edit-conflict.js'
import draggable from 'vuedraggable'
import ResultsView from './components/ResultsView.vue'
import QrCode from './components/QrCode.vue'
import DeckSide from './components/DeckSide.vue'
import { pendingDelete, withoutWaiting, restoreRow, focusAfterRemove, placeBelow, metaParts } from './util/deck-rows.js'
import Leaderboard from './components/Leaderboard.vue'
import LivePlayers from './components/LivePlayers.vue'
import TextGrading from './components/TextGrading.vue'
import AnswerFilter from './components/AnswerFilter.vue'
import QaDesk from './components/QaDesk.vue'
import ReactionsDesk from './components/ReactionsDesk.vue'
import ReactionHints from './components/ReactionHints.vue'
import { hintView } from './util/reactions.js'
import ThemeGroups from './components/ThemeGroups.vue'
import GradingSuggestion from './components/GradingSuggestion.vue'
import KnorkeExport from './components/KnorkeExport.vue'
import { loadState } from '@nextcloud/initial-state'
import PulseIcon from './components/ui/PulseIcon.vue'
import PulseSegmented from './components/ui/PulseSegmented.vue'
import TypeGrid from './components/TypeGrid.vue'
import PulseMenu from './components/ui/PulseMenu.vue'
import { pulseConfirm } from './util/confirm.js'
import { questionMaxOf, timeOptions, composerSpot, draftKey } from './util/composer-fields.js'
import { formatCode, remainingSecs, paceStateChip } from './util/format.js'
import { deskFeedMessage, intakeReference } from './util/desk-feed.js'
import { formatClock, connectionAfter, offlineSeconds, nextItemLabel, deskSay, answeredText, meterDots, RECONNECTED_MS } from './util/desk-bar.js'
import { csvUrl, downloadCsv } from './util/csv.js'
import { deskTasks } from './util/tasks.js'
import { isPacedRoom, windowState, progressCounts } from './util/pace.js'
import { QUESTION_TYPES, EXPLANATION_MAX, SLIDE_TEXT_MAX, isSlide, emptyDraft, typeOptionsFor, scaleModeLabel, typeLabel, answerHint, lossText } from './util/question-types.js'
import { PARTIAL_TYPES } from './util/partial-credit.js'
import pollingMixin from './mixins/polling.js'
import PaceOpenDialog from './components/PaceOpenDialog.vue'
import PaceDeckStatus from './components/PaceDeckStatus.vue'
import PaceRun from './components/PaceRun.vue'
import AiDraftDialog from './components/AiDraftDialog.vue'
import DeckExportDialog from './components/DeckExportDialog.vue'
import DeckImportDialog from './components/DeckImportDialog.vue'
import AiSummaryPanel from './components/AiSummaryPanel.vue'
import SummaryTiles from './components/SummaryTiles.vue'
import SummaryToc from './components/SummaryToc.vue'
import AiNoticeDialog from './components/AiNoticeDialog.vue'
import ShareDialog from './components/ShareDialog.vue'
import RoomList from './components/RoomList.vue'
import { isGoneStatus } from './util/room-list.js'
import NewRoomDialog from './components/NewRoomDialog.vue'
import RoomSettingsDialog from './components/RoomSettingsDialog.vue'
import { roomSettings, settingsLine } from './util/room-settings.js'

export default {
	name: 'Moderator',
	mixins: [pollingMixin],
	components: { RoomList, NewRoomDialog, SummaryTiles, SummaryToc, TypeGrid, ResultsView, QrCode, DeckSide, Leaderboard, LivePlayers, TextGrading, AnswerFilter, QaDesk, ReactionsDesk, ReactionHints, ThemeGroups, GradingSuggestion, PulseIcon, PulseSegmented, PulseMenu, draggable, PaceOpenDialog, PaceDeckStatus, PaceRun, AiDraftDialog, AiSummaryPanel, AiNoticeDialog, ShareDialog, RoomSettingsDialog, KnorkeExport, DeckExportDialog, DeckImportDialog },
	data() {
		return {
			// Knorke is enabled for this account: "To Knorke board" (KnorkeExport)
			knorke: loadState('pulse', 'knorke', false) === true,
			phase: 'start', // 'start' | 'gone' (room no longer exists) | 'deck' | 'present' | 'summary' | 'leaderboard' | 'pace' (run view, self-paced)
			roomsState: 'loading', // GET /rooms: 'loading' (first answer pending) | 'ok' | 'error'
			newRoomOpen: false,    // the "New room" dialog (R3)
			newRoomError: '',      // the server's answer to a failed create, shown in the dialog
			lastLoadStatus: 0,     // HTTP status of the last failed loadRoom (0: network)
			room: null,
			myRooms: [],
			sharedRooms: [], // decks colleagues shared with me (GET /api/1.0/shared)
			shared: null,    // the deck open is a colleague's: { id, access: 'use'|'edit', ownerName }
			shareCode: '',   // ShareDialog is open for this room of mine
			settingsOpen: false, // the deck's room settings dialog
			settingBusy: false,  // a setting's request is running
			summary: [],
			leaderboard: [],
			deck: [],
			currentId: 0,
			showComposer: false,
			// The type grid of a new question (D10), open in the composer's place;
			// typePickFrom = the button that opened it, the focus goes back there.
			typePick: false,
			typePickFrom: null,
			// The draft as it opened (draftKey): leaving asks only after a real change.
			draftSnap: '',
			// Saving failed: the text above the buttons, the button says "Save again".
			saveError: '',
			// The explanation field unfolded while still empty.
			explainOpen: false,
			editingId: 0,
			// Edit stamp of the question in the composer (its `version` when it opened,
			// sent back on save); null for a new question.
			editVersion: null,
			// The server refused a save: someone saved the question meanwhile
			// (util/edit-conflict.js conflictView), null otherwise.
			conflict: null,
			insertAfterId: 0, // "Insert below": the new question goes under this one (0 = at the end)
			undoRow: null,    // a deleted question still offered back: { poll, index, number }
			results: null,
			presentCount: 0,
			demoMode: /(?:\?|&)demo=/.test(window.location.search),
			demoCount: 25,
			demoBusy: false,
			moderating: false,
			online: true,
			missedPolls: 0,     // results polls failed in a row (connection, F28)
			offlineSince: null, // ms of the first of them
			reconnected: false, // "Connected again" for a moment
			reconnectedTimer: null,
			busy: false,
			filesBusy: false,  // summary: saving the CSV into Files
			savedFile: null,   // summary: { name, url } of the file just saved
			aiSummary: false,  // summary: the AI summary panel is open
			filesError: '',    // summary: saving into Files failed (the server's reason)
			summaryOverview: null, // summary: { participants, slides } (/summary/overview), null while missing
			summaryBoard: [],  // summary: the quiz leaderboard for "First place" and its block
			isFullscreen: false,
			joinOpen: false,   // join panel — a state, not a column (§9.4)
			frameScale: 0.5,   // scale of the canvas preview (1280×720 -> box)
			// The preview is a <details>: open from 760 px, closed (and last) on a phone (L6).
			pvOpen: typeof window === 'undefined' || !window.matchMedia || !window.matchMedia('(max-width: 759px)').matches,
			qaFresh: 0,        // new audience questions, reported by QaDesk (task bar)
			tickTimer: null,
			advanceTimer: null,  // auto-advance after the timer ends
			advanceAtSec: 0,     // local target second (0 = nothing scheduled)
			polling: false,
			resVersion: '',
			serverSkew: 0,
			nowSec: Math.floor(Date.now() / 1000),
			renaming: false,   // deck header: inline rename open?
			renameDraft: '',
			draft: emptyDraft(),
			explainMax: EXPLANATION_MAX,
			questionMax: questionMaxOf(loadState('pulse', 'questionMax', 1000)),
			partialTypes: PARTIAL_TYPES,
			slideTextMax: SLIDE_TEXT_MAX,
			// ── Self-paced quiz ──
			// ── AI quiz draft (AiDraftDialog) ──
			aiAvailable: false,  // the admin allows AI and a text-generation provider is set up (GET /api/1.0/ai)
			aiNoticeOk: false,  // this account confirmed the AI notice (GET /api/1.0/ai)
			rxHints: [],  // the desk hints of the server (five or more people on ❓ or 🐢)
			rxHintsOk: {}, // kind → count at "OK": hidden until more people hold it
			aiNoticeAsk: null,  // AiNoticeDialog is open; the AI action to run after "Understood"
			aiDialog: false,     // the draft dialog is open
			// ── Deck files (DeckExportDialog, DeckImportDialog) ──
			exportTarget: null,  // {code} of an own room or {sharedId} of a colleague’s deck, and quiz (Moodle XML offered)
			importDialog: null,  // 'new' (as a new room) | 'room' (into this deck)
			paceDialog: null,    // null | 'open' — the "open quiz" dialog in the deck
			paceFocus: false,    // the next run view puts the focus on its title
			paceCounts: null,    // last counts from PaceDeckStatus (confirmation texts)
			paceSkew: 0,         // server time − laptop time in s (from /progress)
			paceBusy: false,     // switching in progress (count, confirm, send)
			summaryFrom: 'deck', // where the summary was opened from ('deck' | 'pace')
		}
	},
	computed: {
		rxHintsShown() {
			return hintView(this.rxHints, this.rxHintsOk).show
		},
		// AI grading suggestion on the desk: free text of a live quiz, while "AI help" is on.
		aiSuggest() {
			const m = this.results && this.results.moderation
			return !!(m && m.aiHelp && m.grading)
		},
		// Freely chosen room name; empty = the UI falls back to "Your deck/quiz".
		roomTitle() {
			return (this.room && this.room.title) || ''
		},
		isQuiz() {
			return !!this.room && this.room.mode === 'quiz'
		},
		// The landing: only once the list came back empty (F8).
		landing() {
			return this.roomsState === 'ok' && !this.myRooms.length
		},
		// Composer segmented control for the scale mode (poll): single vs. spectrum.
		scaleModeOptions() {
			return [
				{ value: 'single', label: t('pulse', 'Single') },
				{ value: 'spectrum', label: t('pulse', 'Spectrum') },
				{ value: 'compass', label: t('pulse', 'Compass') },
			]
		},
		// Composer segmented control: question types per mode (util/question-types.js).
		typeOptions() {
			return typeOptionsFor(this.isQuiz)
		},
		// The composer's type menu (K7): one radio entry per type of the mode.
		typeMenu() {
			return this.typeOptions.map((o) => ({ key: o.value, label: o.label, radio: true, checked: this.draft.type === o.value, act: () => { this.draft.type = o.value } }))
		},
		// Composer or type grid open: the rows stay put, the header steps back.
		composing() {
			return this.showComposer || this.typePick
		},
		// Answers with a correct switch (D11): quiz, multiple choice or multiple answers.
		hasCorrect() {
			return this.isQuiz && (this.draft.type === 'choice' || this.draft.type === 'multi')
		},
		// Questions from a deck file: own room, or a colleague's deck with edit rights.
		mayImportHere() {
			return !this.shared || this.shared.access === 'edit'
		},
		// AI quiz draft: in a quiz with a text-generation provider, own rooms only.
		mayAiDraft() {
			return !!this.aiAvailable && this.isQuiz && !this.shared
		},
		// Phone bar of an empty deck: the start it will have, shown off (K8).
		deckPhoneStart() {
			if (this.deck.length) return ''
			if (this.shared) return t('pulse', 'Run as my own room')
			return this.isPaced ? t('pulse', 'Open quiz …') : t('pulse', 'Start presenting')
		},
		isPractice() {
			return !!this.room && !!this.room.practice
		},
		isRevealAtEnd() {
			return !!this.room && !!this.room.revealAtEnd
		},
		// ── Self-paced quiz (stage 4) ───────────────────────────────────────
		// Every new branch hangs off this; moderated, everything stays as before.
		isPaced() {
			return isPacedRoom(this.room)
		},
		// Window state against the server time: a deadline that is just expiring
		// closes the deck immediately — the next fetch merely confirms it.
		// Moderated: '' (and then without depending on the seconds tick).
		paceState() {
			return this.isPaced ? windowState(this.room.window, this.nowSec + this.paceSkew) : ''
		},
		// From opening until the reset: no creating, editing, deleting or
		// sorting questions (otherwise the server says 409).
		deckLocked() {
			return this.isPaced && !!this.paceState && this.paceState !== 'draft'
		},
		// The right column: own room always, a colleague's deck only to get questions.
		deckSideShown() {
			return !!this.room && (!this.shared || !this.deckReadOnly)
		},
		// Where the composer opens: in a row, below the list, or nowhere (K5).
		composerSpot() {
			if (this.deckReadOnly) return ''
			return composerSpot({ open: this.composing, editingId: this.editingId, insertAfterId: this.insertAfterId, deck: this.deck })
		},
		// Answers of the question being edited in the own room (roomView `votes`):
		// saving resets them, so the composer says how many.
		editVotes() {
			if (!this.editingId || this.shared) return 0
			const p = this.deck.find((q) => q.id === this.editingId)
			return (p && Number(p.votes)) || 0
		},
		// "Will be inserted below question n" while the composer adds there.
		insertBelowNumber() {
			if (!this.insertAfterId) return 0
			return this.deck.findIndex((p) => p.id === this.insertAfterId) + 1
		},
		// No editing at all: the self-paced lock, or a colleague's deck shared with "use".
		deckReadOnly() {
			return this.deckLocked || (!!this.shared && this.shared.access !== 'edit')
		},
		// State chip in the deck header — none in draft.
		deckStateChip() {
			return this.deckLocked ? this.paceChip(this.room.window) : null
		},
		// "· 30s ·" per row only when the time actually applies (open without a timer: no).
		showRowLimit() {
			return !this.isPaced || this.paceState === 'draft' || !!(this.room.window && this.room.window.timed)
		},
		spacedCode() {
			return this.room ? formatCode(this.room.code) : ''
		},
		joinPath() {
			return this.room ? participantPage(this.room.code) : ''
		},
		joinUrl() {
			return this.room ? window.location.host + this.joinPath : ''
		},
		// The join link in two parts: the address may wrap, the code never does.
		joinUrlBase() {
			const url = this.joinUrl
			return url.slice(0, url.length - this.joinUrlCode.length)
		},
		joinUrlCode() {
			return this.room && this.joinUrl.endsWith(this.room.code) ? this.room.code : ''
		},
		// The menu switch's lock, for "End practice run" in the banner.
		practiceEndLock() {
			const lock = this.paceLock(false)
			return lock.disabled ? lock.hint : ''
		},
		joinUrlFull() {
			return this.room ? window.location.origin + this.joinPath : ''
		},
		joinBase() {
			return window.location.host + joinPage()
		},
		joinPagePath() {
			return joinPage()
		},
		// With the request token in the query: an <a download> sends no header,
		// and without the token the route answered with 412 (util/csv.js).
		exportUrl() {
			return this.room ? csvUrl(this.room.code) : ''
		},
		// Opened from the run view: going back leads there, not into the deck.
		summaryToPace() {
			return this.isPaced && this.summaryFrom === 'pace'
		},
		// Summary "Export ▾": the results CSV (self-paced its unambiguous name,
		// next to the run view's two other CSVs), the same CSV into Files, the deck file.
		summaryExportItems() {
			return [
				{ key: 'csv', label: this.isPaced ? t('pulse', 'Results per question (CSV)') : t('pulse', 'Download CSV'), icon: 'download', act: () => downloadCsv(this.room.code) },
				{ key: 'files', label: t('pulse', 'Save CSV in Files'), icon: 'folder', disabled: this.filesBusy, act: this.saveToFiles },
				{ key: 'deck', label: t('pulse', 'Export deck'), icon: 'download', act: () => { this.exportTarget = { code: this.room.code, quiz: this.isQuiz } } },
			]
		},
		// Summary ⋯: the next round — a copy without results, or emptying this room.
		summaryMoreItems() {
			return [
				{ key: 'copy', label: t('pulse', 'Create as new copy'), icon: 'copy', disabled: this.busy, act: () => this.duplicateRoom(this.room) },
				{ key: 'clear', label: t('pulse', 'Clear room …'), icon: 'reset', danger: true, act: this.summaryClear, ...this.paceLock(false) },
			]
		},
		currentIndex() {
			return this.deck.findIndex((p) => p.id === this.currentId)
		},
		currentPoll() {
			return this.currentIndex >= 0 ? this.deck[this.currentIndex] : null
		},
		canPrev() {
			return this.currentIndex > 0
		},
		canNext() {
			return this.currentIndex >= 0 && this.currentIndex < this.deck.length - 1
		},
		resultsTotal() {
			return this.results ? this.results.total : 0
		},
		// ── Content by question type (L7) ───────────────────────────────────
		isChoiceType() {
			// true/false is a choice with two options (its tally says "choice")
			return !!this.currentPoll && ['choice', 'truefalse', 'multi'].includes(this.currentPoll.type)
		},
		// The word list: the filter's items, or — without the filter — the words of the tally.
		wordItems() {
			const r = this.results
			if (!r) return []
			if (r.moderation && Array.isArray(r.moderation.items)) return r.moderation.items
			return (r.results || []).map((w) => ({ key: w.word, label: w.word, count: w.count, state: 'visible' }))
		},
		// Standings while presenting a quiz, from question 1 on (F15); with
		// "Reveal at the end" only once the server sends any.
		showDeskStandings() {
			return this.isQuiz && (this.leaderboard.length > 0 || !this.isRevealAtEnd)
		},
		standingsNote() {
			if (!this.currentPoll || isSlide(this.currentPoll.type)) return ''
			const number = this.currentIndex + 1
			return this.isRevealed
				? t('pulse', 'Standings after question {number}', { number })
				: t('pulse', 'Standings during question {number}', { number })
		},
		// ── Quiz ────────────────────────────────────────────────────────────
		quizStatus() {
			return this.currentPoll ? this.currentPoll.status : 'active'
		},
		quizRemaining() {
			return this.isQuiz ? remainingSecs(this.results, this.nowSec, this.serverSkew) : null
		},
		// Seconds until auto-advance (null = nothing scheduled).
		advanceIn() {
			return this.advanceAtSec ? Math.max(0, this.advanceAtSec - this.nowSec) : null
		},
		// What autoAdvance is about to do — after the last question of a practice run there
		// are no final standings, only the reveal (with "Reveal at the end").
		advanceLabel() {
			if (this.canNext) return t('pulse', 'Next question')
			return this.isPractice ? t('pulse', 'Reveal') : t('pulse', 'Final standings')
		},

		// ── Presentation view (§9) ──────────────────────────────────────────
		// Presentation, final standings and the self-paced run view share
		// one frame: full height, their own header and footer, no page margin
		// from .pulse-mod.
		liveFrame() {
			return this.phase === 'present' || this.phase === 'leaderboard' || this.phase === 'pace'
		},
		// Revealed = the server has released the question. The same rule as
		// StateService::publicState — not a second, local "already shown".
		// With "Reveal at the end" only 'ended' counts: a 'locked' arises there
		// only when the switch was flipped after revealing, and it is hidden from
		// the room.
		isRevealed() {
			if (!this.currentPoll) return false
			const st = this.currentPoll.status
			return this.isQuiz && this.isRevealAtEnd ? st === 'ended' : st === 'locked' || st === 'ended'
		},
		showCountdown() {
			return this.isQuiz && !this.isRevealed && this.quizRemaining !== null
		},
		// ── Header and control bar while presenting (L4) ───────────────────
		clock() {
			return formatClock(this.quizRemaining)
		},
		headType() {
			return this.phase === 'present' && this.currentPoll && !isSlide(this.currentPoll.type) ? typeLabel(this.currentPoll.type) : ''
		},
		// The state in words, never by colour alone.
		headState() {
			if (this.phase === 'leaderboard') {
				return this.quizOver ? { label: t('pulse', 'Quiz finished'), cls: 'is-quiz', icon: 'ranking' } : null
			}
			if (this.phase !== 'present' || !this.currentPoll || isSlide(this.currentPoll.type)) return null
			return this.isRevealed
				? { label: t('pulse', 'Revealed'), cls: 'is-neutral', icon: 'check' }
				: { label: t('pulse', 'Answers coming in'), cls: 'is-live', dot: true }
		},
		offlineSecs() {
			return offlineSeconds(this.offlineSince, this.nowSec * 1000)
		},
		// "Next" beside the main button only while the question runs (F14), and
		// in the interim standings, the one other way on to the next question.
		showNext() {
			if (!this.canNext || this.primary.key === 'next') return false
			return this.primary.key === 'reveal' || (this.phase === 'leaderboard' && !this.quizOver)
		},
		say() {
			const i = this.currentIndex
			const nextPoll = i >= 0 && i + 1 < this.deck.length ? this.deck[i + 1] : null
			return deskSay(this.primary.key, {
				type: this.currentPoll ? this.currentPoll.type : '',
				quiz: this.isQuiz,
				next: nextItemLabel(nextPoll, i + 1),
				offline: !this.online,
			})
		},
		showMeter() {
			return this.phase === 'present' && !!this.currentPoll && !isSlide(this.currentPoll.type)
		},
		meterRef() {
			return intakeReference(this.presentCount, this.resultsTotal)
		},
		answeredLine() {
			return answeredText(this.resultsTotal, this.meterRef)
		},
		meter() {
			return meterDots(this.resultsTotal, this.meterRef)
		},
		headPos() {
			// Final standings only once the quiz has ended — in the middle these are
			// interim standings that only the moderator sees.
			if (this.phase === 'leaderboard') return this.quizOver ? t('pulse', 'Final standings') : t('pulse', 'Leaderboard')
			if (!this.currentPoll) return t('pulse', 'No question yet')
			const pos = { number: this.currentIndex + 1, total: this.deck.length }
			return isSlide(this.currentPoll.type) ? t('pulse', 'Slide {number} of {total}', pos) : t('pulse', 'Question {number} of {total}', pos)
		},
		// The canvas preview shows the real projector page (same-origin), not
		// a rebuild: two truths would otherwise drift apart.
		screenPath() {
			return this.room ? screenPage(this.room.code) : ''
		},
		canvasStyle() {
			return { width: Math.round(1280 * this.frameScale) + 'px', height: Math.round(720 * this.frameScale) + 'px' }
		},
		/*
		 * The task bar (D1): what waits for the moderator, from the data the desk polls
		 * anyway. One button per kind with a fixed key, so a focused button stays while
		 * its number changes.
		 */
		tasks() {
			const list = deskTasks({
				poll: this.phase === 'present' ? this.currentPoll : null,
				results: this.results,
				aiSuggest: this.aiSuggest,
				qaFresh: this.qaFresh,
			})
			return list.map((task) => ({ ...task, label: this.taskLabel(task) }))
		},
		frameStyle() {
			return { transform: 'scale(' + this.frameScale + ')' }
		},
		/*
		 * THE primary action (§9.1) — the only filled button, and it knows what is
		 * up next. Before, the most frequent action had no button at all,
		 * while the destructive one glowed permanently.
		 */
		primary() {
			if (this.phase === 'leaderboard') {
				// Without a running question there is nothing to finish (/end would go nowhere).
				// Final standings (E15): on to the results; back to the deck is the secondary way.
				if (this.quizOver) return { key: 'results', label: t('pulse', 'To the results'), icon: 'ranking', act: () => this.openSummary('deck') }
				return !this.currentPoll
					? { key: 'deck', label: t('pulse', 'Back to the deck'), icon: 'back', act: this.backToDeck }
					: { key: 'end', label: t('pulse', 'Finish quiz'), icon: 'check', act: this.finish, danger: true }
			}
			if (!this.currentPoll) {
				return { key: 'add', label: t('pulse', 'Add a question'), icon: 'plus', act: this.addQuestion }
			}
			// A slide has nothing to reveal: the next step is the next question or the end.
			const slide = isSlide(this.currentPoll.type)
			// "Reveal at the end": questions are not revealed one by one, it just moves on.
			if (this.isQuiz && this.isRevealAtEnd) {
				if (this.canNext) return { key: 'next', label: t('pulse', 'Next question'), icon: 'play', act: this.next }
				// Practice run: reveal yes — that is what it is for, you check the questions —,
				// final standings no. Afterwards the same button ends the run.
				if (this.isPractice) {
					return this.isRevealed
						? { key: 'finish', label: t('pulse', 'Finish'), icon: 'check', act: this.finish }
						: { key: 'reveal', label: t('pulse', 'Reveal'), icon: 'eye', act: this.revealLast }
				}
				return { key: 'end', label: t('pulse', 'Reveal & final standings'), icon: 'ranking', act: this.finish }
			}
			if (!this.isRevealed && !slide) {
				return { key: 'reveal', label: t('pulse', 'Reveal'), icon: 'eye', act: () => this.setLock(true) }
			}
			if (this.canNext) {
				return { key: 'next', label: t('pulse', 'Next question'), icon: 'play', act: this.next }
			}
			if (this.isQuiz && !this.isPractice) {
				// finish, not openLeaderboard: with this one click the final standings
				// should show on the projector and the phones, not just here.
				return { key: 'standings', label: t('pulse', 'Show final standings'), icon: 'ranking', act: this.finish }
			}
			return { key: 'finish', label: t('pulse', 'Finish'), icon: 'check', act: this.finish }
		},
		// Quiz over = the last question is 'ended' (set by /end).
		quizOver() {
			return this.deck.some((p) => p.status === 'ended')
		},
		/*
		 * Deck menu (⋯): only what is needed once or twice per session, in
		 * three groups: view (full screen, projector, leaderboard), passing on
		 * (share, export, add-in, summary) and the danger action at the end.
		 * The room's settings are no longer check marks here: they stand in
		 * words under the title and change in their own dialog (roomSettings).
		 */
		deckMenu() {
			const items = []
			const paced = this.isPaced
			items.push({ key: 'fs', label: this.isFullscreen ? t('pulse', 'Exit full screen') : t('pulse', 'Full screen'), icon: 'fullscreen', act: this.toggleFullscreen })
			if (this.room) {
				items.push({ key: 'beamer', label: t('pulse', 'Projector'), icon: 'beamer', act: this.openBeamer })
			}
			// Self-paced mode has no interim standings to show.
			if (this.isQuiz && !this.isPractice && this.deck.length && !paced) {
				items.push({ key: 'lb', label: this.quizOver ? t('pulse', 'Final standings') : t('pulse', 'Leaderboard'), icon: 'ranking', act: this.openLeaderboard })
			}
			if (this.room) {
				items.push({ key: 'share', label: t('pulse', 'Share with colleagues'), icon: 'users', act: () => { this.shareCode = this.room.code } })
			}
			if (this.deck.length) {
				items.push({ key: 'export', label: t('pulse', 'Export deck'), icon: 'download', act: () => { this.exportTarget = { code: this.room.code, quiz: this.isQuiz } } })
			}
			if (this.room) {
				items.push({ key: 'addin', label: t('pulse', 'PowerPoint add-in'), icon: 'copy', act: this.downloadAddin })
			}
			if (this.deck.length) {
				items.push({ key: 'summary', label: t('pulse', 'Summary'), icon: 'poll', act: this.openSummary })
				items.push({ key: 'reset', label: paced ? t('pulse', 'Reset quiz') : t('pulse', 'Reset votes'), icon: 'reset', act: this.resetRoom, danger: true, ...this.paceLock(false) })
			}
			return items
		},
		// The room's settings as the deck's dialog shows them (util/room-settings.js).
		roomSettingsSections() {
			return roomSettings(this.room, this.paceState)
		},
		// …and in words, for the line under the deck title.
		settingsWords() {
			return settingsLine(this.roomSettingsSections)
		},
		/*
		 * THE primary action in the deck header. Moderated: "Start presenting"; self-paced:
		 * "Open quiz …" (draft) — presenting is a 409 there. After
		 * opening, "Show progress" leads back to the run view. Empty
		 * deck: none.
		 */
		deckPrimary() {
			if (!this.deck.length) return null
			// A colleague's deck runs only as a copy in the own account.
			if (this.shared) return { key: 'run', label: t('pulse', 'Run as my own room'), icon: 'play', act: this.runShared }
			if (!this.isPaced) return { key: 'present', label: t('pulse', 'Start presenting'), icon: 'play', act: this.startPresenting }
			if (this.paceState === 'draft') return { key: 'open', label: t('pulse', 'Open quiz …'), icon: 'play', act: this.openPaceDialog }
			return { key: 'progress', label: t('pulse', 'Show progress'), icon: 'users', act: this.showProgress }
		},
		// The run view belongs to an opened self-paced room. If it is still
		// up while the room was reset (draft), switched over or changed from
		// a second tab, it goes back to the deck.
		paceRunStale() {
			return this.phase === 'pace' && (!this.isPaced || this.paceState === 'draft')
		},
		// While a form is open, the filled button belongs to it (R1).
		deckQuiet() {
			return this.composing || this.renaming || !!this.paceDialog || this.settingsOpen
		},
		/*
		 * Overflow menu: everything needed once or twice per session.
		 * "Finish" sits down here while the quiz is running — a red button
		 * next to the work area either gets ignored over 90 minutes
		 * or hit by accident.
		 */
		menuItems() {
			const items = []
			// Open again: polls only. A quiz question whose solution every
			// phone has seen stays revealed (DeckService::setCurrent).
			const slide = !!this.currentPoll && isSlide(this.currentPoll.type)
			if (this.phase === 'present' && this.isRevealed && !this.isRevealAtEnd && !this.isQuiz && !slide) {
				items.push({ key: 'reopen', label: t('pulse', 'Open again'), icon: 'reset', act: () => this.setLock(false) })
			}
			if (this.phase === 'present' && this.currentPoll && !slide) {
				items.push({ key: 'reset', label: t('pulse', 'Reset this question'), icon: 'reset', act: this.resetCurrent })
			}
			// Once everyone is in, new names stay out; whoever is playing gets back in.
			if (this.isQuiz && this.room) {
				items.push({ key: 'lock', label: t('pulse', 'Lock joining'), checked: !!this.room.joinsLocked, act: this.toggleJoinsLocked })
				items.push({ key: 'nicknames', label: t('pulse', 'Generated nicknames'), checked: !!this.room.generatedNames, act: this.toggleGeneratedNames })
			}
			if (this.room && this.room.aiAvailable) {
				items.push({ key: 'aihelp', label: t('pulse', 'AI help'), icon: 'flag', checked: !!this.room.aiHelp, act: this.toggleAiHelp })
			}
			if (this.room && !this.isPaced) {
				items.push({ key: 'reactions', label: t('pulse', 'Reactions on projector'), checked: this.room.reactionsOnScreen !== false, act: this.toggleReactions })
			}
			items.push({ key: 'fs', label: this.isFullscreen ? t('pulse', 'Exit full screen') : t('pulse', 'Full screen'), icon: 'fullscreen', act: this.toggleFullscreen })
			items.push({ key: 'beamer', label: t('pulse', 'Projector'), icon: 'beamer', act: this.openBeamer })
			if (this.isQuiz && !this.isPractice && this.phase !== 'leaderboard') {
				items.push({ key: 'lb', label: t('pulse', 'Leaderboard'), icon: 'ranking', act: this.openLeaderboard })
			}
			items.push({ key: 'summary', label: t('pulse', 'Summary'), icon: 'poll', act: this.openSummary })
			items.push({ key: 'deck', label: t('pulse', 'Overview'), icon: 'edit', act: this.backToDeck })
			items.push({ key: 'home', label: t('pulse', 'My rooms'), icon: 'chevron', act: this.goHome })
			if (this.phase === 'present') {
				items.push({ key: 'finish', label: this.isQuiz ? t('pulse', 'Finish quiz') : t('pulse', 'Finish'), icon: 'close', act: this.finish, danger: true })
			}
			return items
		},
	},
	watch: {
		// A focused task that is done goes away: the focus stays in the task bar instead of falling to the page.
		tasks: {
			flush: 'pre',
			handler(now) {
				const el = typeof document !== 'undefined' ? document.activeElement : null
				const key = el && el.classList && el.classList.contains('pulse-task') ? el.dataset.task : ''
				if (!key || now.some((task) => task.key === key)) return
				this.$nextTick(() => { if (this.$refs.tasks) this.$refs.tasks.focus({ preventScroll: true }) })
			},
		},
		// A question set from outside the field (edit, AI draft) fits its height too.
		'draft.question'() {
			this.$nextTick(() => this.fitQuestion())
		},
		// Another room: its hints and their "OK" start afresh.
		'room.code'() {
			this.rxHints = []
			this.rxHintsOk = {}
			this.settingsOpen = false
			this.flushDelete()
		},
		// The preview's scale depends on the box, the box on the phase.
		phase(v, old) {
			this.$nextTick(this.fitFrame)
			// Back in the own deck after a talk, the results or a run: the room anew,
			// so that "Last round" counts the round just played.
			if (v === 'deck' && ['present', 'leaderboard', 'summary', 'pace'].includes(old) && this.room && !this.shared) this.refreshRoom(true)
			if (v !== 'pace') this.paceFocus = false
			// The settings dialog belongs to the deck.
			if (v !== 'deck') this.settingsOpen = false
			// A delete still offered back goes through once the deck is left.
			if (v !== 'deck') this.flushDelete()
		},
		// Room no longer self-paced (switched over, other tab): old
		// numbers and an open dialog belong to the previous state.
		isPaced(v) {
			if (!v) {
				this.paceCounts = null
				this.paceDialog = null
			}
		},
		paceRunStale(v) {
			if (v) this.phase = 'deck'
		},
		// The timer ending (transition to 0, exactly once) drives the quiz on by
		// itself — no more manual clicking needed:
		//  · Reveal per question: reveal first (answer + leaderboard), show briefly,
		//    then automatically on to the next question (or final standings after the last).
		//  · Reveal at the end: a short breather, then straight on.
		// The scheduled jump can be cancelled via "Stop" (advanceIn/cancelAdvance).
		quizRemaining(val, old) {
			if (!(this.isQuiz && val === 0 && old > 0 && this.phase === 'present' && this.currentId)) {
				return
			}
			if (this.isRevealAtEnd) {
				// Already revealed (practice run: "Reveal" clicked before time ran out) -> nothing
				// left to do; otherwise the timer would end the run unasked.
				if (!this.isRevealed) this.scheduleAdvance(2)
			} else if (this.quizStatus !== 'locked') {
				this.setLock(true)
				// Free text needs manual grading -> no automatic advance.
				// Practice run after the last question: there are no final standings, the
				// moderator ends the run themselves ("Finish").
				const text = !!this.currentPoll && this.currentPoll.type === 'text'
				if (!text && (this.canNext || !this.isPractice)) this.scheduleAdvance(8)
			}
		},
	},
	created() {
		// Deliberately outside data(): Vue should not wrap the observer in a
		// reactive proxy.
		// The ⋯ menu of each deck row by question id (setRowMenu): the rows are a
		// slot of the draggable list, where a ref collects no list.
		this.rowMenus = {}
		this.canvasRo = null
		this.canvasWatched = null
		// Deck order saves started so far (onReorder). Tells a read-back of the
		// order whether a newer move has overtaken it; nothing renders it.
		this.reorderSeq = 0
		// A deleted deck question waits here while "Undo" is offered (util/deck-rows.js).
		this.deleter = pendingDelete({ commit: (item) => this.commitDelete(item) })
	},
	async mounted() {
		document.addEventListener('fullscreenchange', this.onFsChange)
		document.addEventListener('visibilitychange', this.onPollVisibility)
		document.addEventListener('keydown', this.onEscape)
		window.addEventListener('pagehide', this.onPageHide)
		window.addEventListener('resize', this.fitFrame)
		this.observeCanvas()
		this.fetchAiAvailable()
		this.tickTimer = setInterval(() => {
			this.nowSec = Math.floor(Date.now() / 1000)
			this.postDeskFeed()
		}, 500)
		const m = window.location.pathname.match(/\/room\/([A-Za-z0-9]{6})$/)
		if (m) {
			// Deep link/refresh -> load the room; if that fails, normal start + list.
			const ok = await this.loadRoom(m[1])
			if (!ok && this.roomGone()) this.showGone()
			else if (!ok) this.fetchMyRooms()
		} else {
			this.fetchMyRooms()
		}
	},
	updated() {
		this.observeCanvas()
	},
	beforeUnmount() {
		this.pollStopped = true
		this.stopPolling()
		if (this.tickTimer) clearInterval(this.tickTimer)
		clearTimeout(this.reconnectedTimer)
		clearTimeout(this.flashTimer)
		document.removeEventListener('fullscreenchange', this.onFsChange)
		document.removeEventListener('visibilitychange', this.onPollVisibility)
		document.removeEventListener('keydown', this.onEscape)
		window.removeEventListener('pagehide', this.onPageHide)
		this.deleter.flush()
		window.removeEventListener('resize', this.fitFrame)
		if (this.canvasRo) this.canvasRo.disconnect()
	},
	methods: {
		// Deck labels (util/question-types.js), called by the template.
		scaleModeLabel,
		typeLabel,
		answerHint,
		isSlide,
		// Composer: is option i marked as correct (choice = radio, multi = multiple)?
		isOptCorrect(i) {
			return this.draft.type === 'multi' ? this.draft.correctIndexes.includes(i) : this.draft.correctIndex === i
		},
		toggleCorrect(i) {
			if (this.draft.type === 'multi') {
				const at = this.draft.correctIndexes.indexOf(i)
				if (at >= 0) this.draft.correctIndexes.splice(at, 1)
				else this.draft.correctIndexes.push(i)
			} else {
				this.draft.correctIndex = i
			}
		},
		addPair() {
			if (this.draft.pairs.length < 8) this.draft.pairs.push({ left: '', right: '' })
		},
		removePair(i) {
			if (this.draft.pairs.length > 2) this.draft.pairs.splice(i, 1)
		},
		addAnswer() {
			if (this.draft.answers.length < 8) this.draft.answers.push('')
		},
		removeAnswer(i) {
			this.draft.answers.splice(i, 1)
		},
		addAspect() {
			if (this.draft.aspects.length < 8) this.draft.aspects.push({ label: '', poleLow: '', poleHigh: '' })
		},
		removeAspect(i) {
			if (this.draft.aspects.length > 3) this.draft.aspects.splice(i, 1)
		},
		api(code, suffix = '') {
			// A colleague's deck: the same deck routes, named by the room id (never the code).
			if (this.shared) return sharedApi(this.shared.id, suffix)
			return roomApi(code, suffix)
		},

		// ── My rooms ────────────────────────────────────────────────────────
		// The results symbol of a row: the room opens straight in its summary.
		async openRoomResults(code) {
			if (!(await this.openRoom(code)) || this.shared) return
			await this.openSummary(this.isPaced ? 'pace' : 'deck')
		},
		async fetchMyRooms() {
			this.fetchSharedRooms()
			try {
				const { data } = await axios.get(roomsApi())
				this.myRooms = Array.isArray(data) ? data : []
				this.roomsState = 'ok'
			} catch (e) {
				// No list: a notice where it would be, "New room" stays (§5a).
				this.roomsState = 'error'
			}
		},
		async fetchSharedRooms() {
			try {
				const { data } = await axios.get(sharedListApi())
				this.sharedRooms = data
			} catch (e) {
				// no list -> no "Shared with me"
			}
		},
		// A colleague's deck as the deck view's room: no code, no cursor, no
		// window and no switches — the deck view then offers only what a
		// colleague may do (deckReadOnly, deckPrimary, no join panel).
		sharedAsRoom(data) {
			return { code: '', title: data.title, mode: data.mode, pace: data.pace, timed: data.timed, feedback: data.feedback, revealAtEnd: data.revealAtEnd, activePollId: 0, practice: false, window: null, polls: data.polls || [] }
		},
		async openShared(r) {
			try {
				const { data } = await axios.get(sharedApi(r.id), { timeout: MOD_TIMEOUT })
				this.stopPolling()
				this.shared = { id: data.id, access: data.access, ownerName: data.ownerName }
				this.room = this.sharedAsRoom(data)
				this.deck = this.room.polls
				this.currentId = 0
				this.cancelComposer()
				this.editingId = 0
				this.paceDialog = null
				this.phase = 'deck'
			} catch (e) {
				if (isGoneStatus(e && e.response && e.response.status)) {
					this.showGone()
					return
				}
				showError(serverMessage(e, t('pulse', 'This deck is no longer shared with you.')))
				this.fetchSharedRooms()
			}
		},
		// "Run as my own room": the server copies the deck into my account
		// (without the owner's rounds), then the copy opens like any of my rooms.
		async runShared() {
			if (!this.shared || this.busy) return
			this.busy = true
			try {
				const { data } = await axios.post(sharedApi(this.shared.id, '/copy'))
				this.shared = null
				showSuccess(t('pulse', 'Copied into your rooms.'))
				await this.openRoom(data.code)
			} catch (e) {
				showError(serverMessage(e, t('pulse', 'Could not copy the deck.')))
			} finally {
				this.busy = false
			}
		},
		/*
		 * A setting flipped in the deck's settings dialog: the same request (and
		 * confirmation) as the menu switch had. A confirmation or the AI notice
		 * takes the focus while it is open; afterwards it returns to the setting.
		 */
		async onSettingChange(key) {
			const item = this.roomSettingsSections.flatMap((sec) => sec.items).find((it) => it.key === key)
			if (!item || item.hint || this.settingBusy) return
			this.settingBusy = true
			try {
				const act = {
					pace: this.togglePace,
					reveal: this.toggleRevealAtEnd,
					practice: this.togglePractice,
					lock: this.toggleJoinsLocked,
					nicknames: this.toggleGeneratedNames,
					reactions: this.toggleReactions,
					aihelp: this.toggleAiHelp,
				}[key]
				if (act) await act()
			} finally {
				this.settingBusy = false
				this.$nextTick(() => { if (this.$refs.roomSettings) this.$refs.roomSettings.focusSetting(key) })
			}
		},
		closeShare() {
			this.shareCode = ''
			this.fetchMyRooms()
		},
		// Load a room by code and jump into the editor/presentation. Used by
		// the deep-link refresh and "My rooms".
		async loadRoom(code) {
			try {
				const { data } = await axios.get(roomApi(code))
				this.shared = null
				this.room = data
				this.deck = data.polls || []
				this.currentId = data.activePollId || 0
				this.paceDialog = null
				this.paceCounts = null
				window.history.replaceState(null, '', roomPage(code))
				// Self-paced: never the presentation (every cursor action is a 409
				// there), not even with an empty deck — and no results polling: in
				// draft PaceDeckStatus fetches the numbers, afterwards the run view does.
				if (isPacedRoom(data)) {
					this.phase = windowState(data.window) === 'draft' ? 'deck' : 'pace'
					return true
				}
				if (this.currentId !== 0) {
					this.phase = 'present'
					this.startPolling()
				} else if (!this.deck.length) {
					// §9.8: empty deck -> presentation view with "Add a question".
					this.phase = 'present'
				} else {
					this.phase = 'deck'
				}
				return true
			} catch (e) {
				this.lastLoadStatus = (e && e.response && e.response.status) || 0
				return false
			}
		},
		// The last loadRoom failed because the room is gone (not a network hiccup).
		roomGone() {
			return isGoneStatus(this.lastLoadStatus)
		},
		// "This room no longer exists": nothing of the room stays, not even in the address.
		showGone() {
			this.stopPolling()
			this.room = null
			this.shared = null
			this.deck = []
			this.currentId = 0
			this.cancelComposer()
			this.paceDialog = null
			this.paceCounts = null
			this.newRoomOpen = false
			this.phase = 'gone'
			window.history.replaceState(null, '', home())
			this.$nextTick(() => { if (this.$refs.goneBack) this.$refs.goneBack.focus() })
		},
		async openRoom(code) {
			if (!(await this.loadRoom(code))) {
				if (this.roomGone()) {
					this.showGone()
					return false
				}
				showError(t('pulse', 'Room not found — it may have been deleted.'))
				this.fetchMyRooms()
				return false
			}
			return true
		},
		// "Set title" of an untitled room: open it in the deck (an empty, idle room
		// would open on its presentation) and start renaming at once.
		async openRoomToRename(code) {
			if (!(await this.openRoom(code)) || this.shared) return
			if (this.phase === 'present' && !this.currentId) this.backToDeck()
			if (this.phase === 'deck') this.startRename()
		},
		// Join deep link to the clipboard (§5b). Fallback for older
		// browsers/no Clipboard API (e.g. http context): a temporary text field.
		async copyJoin() {
			const url = this.joinUrlFull
			try {
				if (navigator.clipboard && window.isSecureContext) {
					await navigator.clipboard.writeText(url)
				} else {
					const ta = document.createElement('textarea')
					ta.value = url
					ta.style.position = 'fixed'
					ta.style.opacity = '0'
					document.body.appendChild(ta)
					ta.select()
					document.execCommand('copy')
					document.body.removeChild(ta)
				}
				showSuccess(t('pulse', 'Join link copied.'))
			} catch (e) {
				showError(t('pulse', 'Could not copy the link.'))
			}
		},
		// Copy a room as a template: the server creates the copy with the same
		// questions (without votes). We stay on the list — the copy shows up
		// there as the newest entry.
		async duplicateRoom(r) {
			if (this.busy) return
			this.busy = true
			try {
				const { data } = await axios.post(this.api(r.code, '/duplicate'))
				await this.fetchMyRooms()
				showSuccess(t('pulse', 'Copy created: {room}', { room: data.title || t('pulse', 'Untitled') }))
			} catch (e) {
				// Caps and the rate limit say why (400/429 with a message).
				showError(serverMessage(e, t('pulse', 'Could not copy the room.')))
			} finally {
				this.busy = false
			}
		},
		async deleteRoom(r) {
			// By its title, never its code: the laptop may be on the projector.
			let text = r.title
				? t('pulse', 'The room “{title}” will be deleted, with all its questions and votes. This cannot be undone.', { title: r.title })
				: t('pulse', 'This untitled room will be deleted, with all its questions and votes. This cannot be undone.')
			// Self-paced, open or closed: count first who is in —
			// a running homework would otherwise be gone with one click, answers and all.
			const listed = r.pace === 'self' && r.window ? windowState(r.window, this.nowSec + this.paceSkew) : ''
			if (listed === 'open' || listed === 'closed') {
				const counts = await this.fetchCounts(r.code, true)
				const state = (counts && counts.state) || listed
				if (state === 'open' && counts && counts.joined > 0) {
					text += ' ' + n('pulse', 'The quiz is open and %n person has joined — their answers are lost too.', 'The quiz is open and %n people have joined — their answers are lost too.', counts.joined)
				} else if (state === 'closed') {
					const loss = lossText(counts, 'closed')
					if (loss) text += ' ' + loss
				}
			}
			if (!await pulseConfirm({
				title: t('pulse', 'Really delete this room?'),
				text,
				confirmLabel: t('pulse', 'Delete permanently'),
				cancelLabel: t('pulse', 'Cancel'),
				danger: true,
			})) return
			try {
				await axios.delete(this.api(r.code))
				this.myRooms = this.myRooms.filter((x) => x.code !== r.code)
			} catch (e) {
				showError(t('pulse', 'Could not delete the room.'))
			}
		},

		// ── Question image ──────────────────────────────────────────────────
		// URL for the moderator image; the file name is appended as ?v= so that a
		// replaced image does not come from the browser cache.
		modImageUrl(poll) {
			if (!this.room || !poll || !poll.image) return ''
			if (this.shared) return sharedPollImage(this.shared.id, poll.id, poll.image)
			return pollImage(this.room.code, poll.id, poll.image)
		},
		pickImage(ev) {
			const file = ev.target.files && ev.target.files[0]
			if (!file) return
			if (file.size > 5 * 1024 * 1024) { showError(t('pulse', 'Please choose an image of up to 5 MB.')); return }
			this.draft.imageFile = file
			this.draft.imagePreview = URL.createObjectURL(file)
			this.draft.imageRemove = false
		},
		clearImage() {
			this.draft.imageFile = null
			this.draft.imagePreview = ''
			// An image that was already saved is only deleted on save.
			this.draft.imageRemove = !!this.draft.imageExisting
			if (this.$refs.imageInput) this.$refs.imageInput.value = ''
		},
		// After saving the question: upload or remove the image. Returns the
		// updated question (with the new image file name).
		async syncImage(poll) {
			try {
				const base = this.api(this.room.code, '/polls/' + poll.id + '/image')
				if (this.draft.imageFile) {
					const form = new FormData()
					form.append('image', this.draft.imageFile)
					const { data } = await axios.post(base, form)
					return data
				}
				if (this.draft.imageRemove) {
					const { data } = await axios.delete(base)
					return data
				}
			} catch (e) {
				showError(serverMessage(e, t('pulse', 'The image could not be saved.')))
			}
			return poll
		},

		// ── Rename ──────────────────────────────────────────────────────────
		startRename() {
			this.renameDraft = this.roomTitle
			this.renaming = true
			this.$nextTick(() => { if (this.$refs.renameInput) this.$refs.renameInput.focus() })
		},
		cancelRename() {
			this.renaming = false
		},
		async saveRename() {
			const title = this.renameDraft.trim()
			this.renaming = false
			if (!this.room || title === this.roomTitle) return
			try {
				const { data } = await axios.post(this.api(this.room.code, '/title'), { title })
				// Take over only the title: applyRoom would clear results/leaderboard.
				this.room = { ...this.room, title: data.title }
				const row = this.myRooms.find((r) => r.code === this.room.code)
				if (row) row.title = data.title
			} catch (e) {
				showError(t('pulse', 'Could not rename the room.'))
			}
		},

		// ── Reset / practice run ────────────────────────────────────────────
		// Takes a fresh roomView (the server returns it after a reset/switch)
		// and mirrors it locally: new deck, votes/leaderboard gone, cursor at 0.
		applyRoom(data) {
			this.room = data
			this.deck = withoutWaiting(data.polls || [], this.deleter.item)
			this.currentId = data.activePollId || 0
			this.results = null
			this.leaderboard = []
			this.resVersion = ''
			// The room rests after being cleared -> if we were presenting, back to the deck.
			if (this.currentId === 0) {
				this.stopPolling()
				if (this.phase === 'present') this.phase = 'deck'
			}
		},
		// counts: optional counts (the run view has its own), otherwise
		// the last ones from PaceDeckStatus. The menu passes no argument.
		async resetRoom(counts) {
			let text = t('pulse', 'All votes, participants and the leaderboard in this room will be deleted. The questions stay.')
			if (this.isPaced) {
				const known = counts && typeof counts === 'object' && 'joined' in counts ? counts : this.paceCounts
				const loss = lossText(known, this.paceState)
				text = t('pulse', 'All participants, answers and the leaderboard are deleted, and the quiz goes back to preparation — you can edit the questions and open it again. The questions stay.') + (loss ? ' ' + loss : '')
			}
			if (!await pulseConfirm({
				title: t('pulse', 'Reset the room?'),
				text,
				confirmLabel: t('pulse', 'Reset'),
				cancelLabel: t('pulse', 'Cancel'),
				danger: true,
			})) return
			try {
				const { data } = await axios.post(this.api(this.room.code, '/reset'))
				this.applyRoom(data)
			} catch (e) {
				this.failWrite(e, t('pulse', 'Could not reset the room.'))
			}
		},
		async toggleRevealAtEnd() {
			// A pure flow flag — clears nothing. The server returns a fresh roomView.
			const on = !this.isRevealAtEnd
			try {
				const { data } = await axios.post(this.api(this.room.code, '/reveal'), { on })
				this.applyRoom(data)
			} catch (e) {
				this.failWrite(e, t('pulse', 'Could not switch the reveal mode.'))
			}
		},
		// Returns whether it was switched (endPracticeThenOpen then reopens
		// the dialog).
		async togglePractice() {
			const on = !this.isPractice
			let text = on
				? t('pulse', 'The votes, participants and leaderboard collected so far will be cleared — the questions stay.')
				: t('pulse', 'Everything is reset for the real run: the test votes and test participants are cleared.')
			// Switching on in self-paced mode clears real results — say so with a number.
			if (on && this.isPaced) {
				const loss = lossText(this.paceCounts, this.paceState)
				if (loss) text += ' ' + loss
			}
			if (!await pulseConfirm({
				title: on ? t('pulse', 'Start the practice run?') : t('pulse', 'End the practice run?'),
				text,
				confirmLabel: on ? t('pulse', 'Start practice run') : t('pulse', 'End practice run'),
				cancelLabel: t('pulse', 'Cancel'),
				danger: true,
			})) return false
			try {
				const { data } = await axios.post(this.api(this.room.code, '/practice'), { on })
				this.applyRoom(data)
				return true
			} catch (e) {
				this.failWrite(e, t('pulse', 'Could not switch the practice run.'))
				return false
			}
		},

		// ── Self-paced quiz: deck, switches, opening (§0.9, §1.1–1.5) ──
		/*
		 * Locks from table §1.3 as menu fields: open -> disabled with "Close the
		 * quiz first.", closed (only where closedToo) -> disabled with "Release or
		 * reset first." — an unreleased homework should not vanish through
		 * a switch. Moderated: never locked.
		 */
		paceLock(closedToo) {
			if (!this.isPaced) return {}
			if (this.paceState === 'open') return { disabled: true, hint: t('pulse', 'Close the quiz first.') }
			if (closedToo && this.paceState === 'closed') return { disabled: true, hint: t('pulse', 'Release or reset first.') }
			return {}
		},
		// State chip of a window (deck header §1.4, room list §1.9) — the
		// deadline counts against the server time. In the list a draft is simply
		// called "Self-paced"; the deck header shows no chip for it.
		paceChip(win) {
			return paceStateChip(win, this.nowSec + this.paceSkew)
		},
		/*
		 * Counts for destructive confirmations — one request, no loop.
		 * Self-paced via /progress (without a version), moderated via the
		 * leaderboard (one row per person). Error -> null: the confirmation
		 * then comes without numbers, but always as "danger".
		 */
		async fetchCounts(code, paced) {
			try {
				if (paced) {
					const { data } = await axios.get(this.api(code, '/progress'), { timeout: MOD_TIMEOUT })
					return progressCounts(data)
				}
				const { data } = await axios.get(this.api(code, '/leaderboard'), { timeout: MOD_TIMEOUT })
				return { joined: Array.isArray(data) ? data.length : 0 }
			} catch (e) {
				return null
			}
		},
		/*
		 * A write call failed: show the server message instead of a generic text
		 * (it says WHY). A 409 means the room is in a different state on the
		 * server than here — reload; when sorting, this also restores the order
		 * that vuedraggable had already changed locally.
		 */
		// Desk hints: a fresh answer of the reaction panel; below five, "OK" is forgotten.
		onRxHints(hints) {
			this.rxHints = hints
			this.rxHintsOk = hintView(hints, this.rxHintsOk).dismissed
		},
		okRxHint(h) {
			this.rxHintsOk = { ...this.rxHintsOk, [h.kind]: h.count }
		},
		failWrite(e, fallback) {
			showError(serverMessage(e, fallback))
			if (e?.response?.status === 409) this.refreshRoom(true)
		},
		/*
		 * 409 on a cursor action of the presentation (show, page, reveal,
		 * finish): the room now runs self-paced — moderated rooms never
		 * get the 409 (RoomApiController::paced). Then show the server
		 * message and reload the room instead of staying in the outdated
		 * presentation with a generic text. true = handled.
		 */
		staleLive(e) {
			if (e?.response?.status !== 409 || !this.room) return false
			showError(serverMessage(e, t('pulse', 'Could not switch.')))
			this.stopPolling()
			this.loadRoom(this.room.code)
			return true
		},
		/*
		 * Reload the room WITHOUT a phase change (deck stays deck). If the deck
		 * gets locked while the composer is open, the composer closes — with the
		 * reason as a toast, unless the caller has already shown the server
		 * message (quiet). Errors stay silent: the next action shows them.
		 */
		async refreshRoom(quiet = false) {
			if (!this.room) return
			const code = this.room.code
			const moves = this.reorderSeq
			try {
				const { data } = await axios.get(this.api(code), { timeout: MOD_TIMEOUT })
				if (!this.room || this.room.code !== code) return
				this.room = this.shared ? this.sharedAsRoom(data) : data
				// A question was moved while this was loading: the order read here is
				// older than the one on the screen. That move's own save settles it
				// (and reads the order back if it fails); taking this one would undo
				// the move on the screen only.
				if (moves === this.reorderSeq) this.deck = withoutWaiting(data.polls || [], this.deleter.item)
				if (this.deckLocked && this.composing) {
					this.cancelComposer()
					if (!quiet) showError(t('pulse', 'The questions are locked since the quiz was opened. Reset the room to edit them.'))
				} else if (this.showComposer && this.editingId && !this.deck.some((p) => p.id === this.editingId)) {
					// The question being edited was deleted elsewhere: its row and its
					// composer go (composerSpot has no place for it any more).
					this.cancelComposer()
				}
			} catch (e) {
				// silent
			}
		},
		// Take over the room JSON from a /pace call — without applyRoom (that
		// stops polling and clears results, neither of which exists here).
		onPaceRoom(data) {
			this.room = data
			this.deck = withoutWaiting(data.polls || [], this.deleter.item)
			// Whoever opened it themselves knows why the form closes.
			if (this.deckLocked && this.composing) this.cancelComposer()
			// A draft belongs in the deck. Otherwise the view stays where it is:
			// "Lock joining" in the deck menu should not jump into the run view.
			if (windowState(data.window) === 'draft') this.phase = 'deck'
		},
		// Fresh window from /progress. If the state changes, reload the room
		// too (join lock, window in the room JSON, deck lock).
		onPaceWindow(w) {
			if (!this.room || !w) return
			const before = this.room.window ? this.room.window.state : ''
			this.room.window = w
			if (w.state !== before) this.refreshRoom()
		},
		onPaceGone() {
			showError(t('pulse', 'Room not found — it may have been deleted.'))
			this.goHome()
		},
		openPaceDialog() {
			this.paceDialog = 'open'
		},
		// Freshly opened: on into the run view — that is where the link to share is.
		onPaceDone(data) {
			this.paceDialog = null
			this.onPaceRoom(data)
			if (windowState(data.window) !== 'draft') this.enterPace()
		},
		showProgress() {
			this.enterPace()
		},
		// Clicking into the run view: the trigger (dialog, "Show progress",
		// "Back to progress") disappears with the old view, and focus would fall
		// on <body>. PaceRun then puts it on its title.
		enterPace() {
			this.paceFocus = true
			this.phase = 'pace'
		},
		// Run view menu: overview (deck), summary, my rooms.
		onPaceGo(p) {
			if (p === 'deck') this.phase = 'deck'
			else if (p === 'summary') this.openSummary('pace')
			else if (p === 'home') this.goHome()
		},
		// ── AI quiz draft ───────────────────────────────────────────────────
		// Once per page: is a text-generation provider set up? Any error = no AI button.
		async fetchAiAvailable() {
			try {
				const { data } = await axios.get(aiApi(), { timeout: MOD_TIMEOUT })
				this.aiAvailable = data?.available === true
				this.aiNoticeOk = data?.notice === true
			} catch (e) {
				this.aiAvailable = false
			}
		},
		// ── The AI notice (AiNoticeDialog) ──────────────────────────────────
		// Run an AI action; before the account confirmed the notice, ask first.
		withAiNotice(action) {
			if (this.aiNoticeOk) action()
			else this.aiNoticeAsk = action
		},
		// The server says the notice is missing (confirmed nowhere yet, or a
		// stale page): close what asked and offer the notice again.
		onAiNoticeMissing(action) {
			this.aiNoticeOk = false
			this.aiDialog = false
			this.aiSummary = false
			this.aiNoticeAsk = action
		},
		onAiNoticeConfirmed() {
			const action = this.aiNoticeAsk
			this.aiNoticeOk = true
			this.aiNoticeAsk = null
			if (action) action()
		},
		openAiDialog() {
			this.aiDialog = true
		},
		openAiSummary() {
			this.aiSummary = true
		},
		// One drafted question got into the deck (the dialog adds them one by one).
		onAiAdded(poll) {
			this.deck.push(poll)
		},
		onAiDone(count) {
			this.aiDialog = false
			this.cancelComposer()
			showSuccess(n('pulse', '%n question added', '%n questions added', count))
		},
		onAiConflict(message) {
			showError(message)
			this.aiDialog = false
			this.refreshRoom(true)
		},
		// A deck file became a new room: open it (the list learns of it on the way back).
		async onDeckImportedRoom(room) {
			this.importDialog = null
			this.fetchMyRooms()
			if (room && room.code) await this.openRoom(room.code)
		},
		// Questions of a deck file at the end of this deck.
		onDeckImportedPolls(polls) {
			this.importDialog = null
			for (const p of polls || []) this.deck.push(p)
			this.cancelComposer()
		},
		onDeckImportConflict(message) {
			showError(message)
			this.importDialog = null
			this.refreshRoom(true)
		},
		// 409 from the dialog: someone else was faster (second tab, add-in).
		onPaceConflict(message) {
			showError(message)
			this.paceDialog = null
			this.refreshRoom(true)
		},
		// "End practice run" in the dialog: first the dialog goes away (no confirmation
		// on top of a form), then reopen without the practice run.
		async endPracticeThenOpen() {
			this.paceDialog = null
			if (await this.togglePractice()) this.paceDialog = 'open'
		},
		/*
		 * Moderated ↔ self-paced (§1.2). Clears the room — but it only asks
		 * when something gets lost in the process: with nobody joined (and in
		 * self-paced mode only in draft) it switches immediately.
		 */
		async togglePace() {
			if (!this.room || this.paceBusy) return
			this.paceBusy = true
			try {
				const paced = this.isPaced
				const on = !paced
				const code = this.room.code
				const counts = paced ? this.paceCounts : await this.fetchCounts(code, false)
				const quiet = !!counts && counts.joined === 0 && (!paced || this.paceState === 'draft')
				if (!quiet) {
					const text = on
						? t('pulse', 'Everyone works through the questions on their own phone, at their own pace — you open and close the quiz instead of presenting it. Participants, answers and the leaderboard collected so far are cleared; the questions stay.')
						: t('pulse', 'You present the questions one by one again. Participants, answers and the leaderboard collected so far are cleared; the questions stay.')
					const loss = lossText(counts, paced ? this.paceState : 'draft')
					if (!await pulseConfirm({
						title: on ? t('pulse', 'Switch to self-paced?') : t('pulse', 'Switch to moderated?'),
						text: loss ? text + ' ' + loss : text,
						confirmLabel: on ? t('pulse', 'Switch to self-paced') : t('pulse', 'Switch to moderated'),
						cancelLabel: t('pulse', 'Cancel'),
						danger: true,
					})) return
				}
				const { data } = await axios.post(this.api(code, '/pace'), { action: 'set', pace: on ? 'self' : 'live' }, { timeout: MOD_TIMEOUT })
				this.applyRoom(data)
				this.phase = 'deck'
			} catch (e) {
				this.failWrite(e, t('pulse', 'Could not switch the pace.'))
			} finally {
				this.paceBusy = false
			}
		},
		// Lock joining: whoever is already in can still get back in.
		async toggleJoinsLocked() {
			if (!this.room) return
			const on = !this.room.joinsLocked
			try {
				const { data } = await axios.post(this.api(this.room.code, '/pace'), { action: on ? 'lockJoins' : 'unlockJoins' }, { timeout: MOD_TIMEOUT })
				this.onPaceRoom(data)
			} catch (e) {
				this.failWrite(e, t('pulse', 'Could not change joining.'))
			}
		},
		// A player was removed (LivePlayers): show the leaderboard without them
		// right away instead of on the next change.
		onPlayerRemoved() {
			if (this.phase === 'leaderboard') {
				this.reloadLeaderboard()
				return
			}
			this.resVersion = ''
			this.fetchResults()
		},
		// Like openLeaderboard, but without touching the phase or the polling.
		async reloadLeaderboard() {
			if (!this.room) return
			try {
				const { data } = await axios.get(this.api(this.room.code, '/leaderboard'), { timeout: MOD_TIMEOUT })
				if (Array.isArray(data)) this.leaderboard = data
			} catch (e) {
				// stays as it is; the next opening fetches it again
			}
		},

		// ── Presentation view (§9) ──────────────────────────────────────────
		runPrimary() {
			this.primary.act()
		},
		toggleJoin() {
			this.joinOpen = !this.joinOpen
		},
		onEscape(e) {
			if (e.key !== 'Escape') return
			if (this.joinOpen) this.joinOpen = false
		},
		// Empty stage: the way back into the deck with the composer open (§9.8).
		addQuestion() {
			this.backToDeck()
			this.openTypePick()
		},
		/*
		 * Scale of the canvas preview: the projector page computes in vw/vh and
		 * therefore needs its real kiosk (1280×720) — it is scaled down via
		 * transform, not via the window size. Otherwise the iframe would hold a
		 * different layout than the room, and the preview would be worthless.
		 */
		fitFrame() {
			const box = this.$refs.canvas
			if (!box) return
			const k = Math.min(box.clientWidth / 1280, box.clientHeight / 720)
			if (k > 0.05 && Math.abs(k - this.frameScale) > 0.002) this.frameScale = k
		},
		/*
		 * The box also changes size without a window event: the private
		 * panel goes, fullscreen comes. With fullscreen the new geometry only
		 * exists AFTER the repaint — a fitFrame() in the same tick still
		 * measures the old one. The ResizeObserver measures when the time comes.
		 */
		observeCanvas() {
			const box = this.$refs.canvas || null
			if (box === this.canvasWatched) return
			if (this.canvasRo) this.canvasRo.disconnect()
			this.canvasWatched = box
			if (box && window.ResizeObserver) {
				if (!this.canvasRo) this.canvasRo = new window.ResizeObserver(() => this.fitFrame())
				this.canvasRo.observe(box)
			}
			this.fitFrame()
		},

		// ── Task bar (D1) and the page that scrolls (L6) ────────────────────
		taskLabel(task) {
			switch (task.key) {
			case 'grade': return n('pulse', 'Grade answer', 'Grade answers', task.count)
			case 'ai': return n('pulse', 'Check AI suggestion', 'Check AI suggestions', task.count)
			case 'held': return t('pulse', 'Held back by the AI')
			case 'qa': return n('pulse', 'Release audience question', 'Release audience questions', task.count)
			default: return ''
			}
		},
		onQaCount(count) {
			this.qaFresh = count
		},
		onPreviewToggle(e) {
			if (this.isFullscreen) return
			this.pvOpen = !!(e && e.target && e.target.open)
			if (this.pvOpen) this.$nextTick(this.fitFrame)
		},
		// Scroll the page so that el starts 12 px below the top; the app root when
		// it scrolls (Nextcloud), else the window. Smooth unless reduced motion.
		scrollToEl(el) {
			const reduce = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches)
			const behavior = reduce ? 'auto' : 'smooth'
			const root = this.$el
			const scroller = root && root.scrollHeight > root.clientHeight + 1 ? root : null
			if (scroller) {
				const top = el.getBoundingClientRect().top - scroller.getBoundingClientRect().top + scroller.scrollTop - 12
				scroller.scrollTo({ top: Math.max(0, top), behavior })
			} else {
				window.scrollTo({ top: Math.max(0, el.getBoundingClientRect().top + window.scrollY - 12), behavior })
			}
		},
		/*
		 * A task jumps to its block: scroll the page to it (no scrollIntoView, which
		 * also scrolls Nextcloud's own containers), then focus its first button
		 * without scrolling again. In Nextcloud the app root scrolls, not the window.
		 */
		jumpTo(target) {
			const ref = { grade: 'blkGrade', suggest: 'blkSuggest', filter: 'blkFilter', qa: 'blkQa' }[target]
			let blk = ref && this.$refs[ref]
			if (Array.isArray(blk)) blk = blk[0]
			if (!blk && target === 'suggest') blk = this.$refs.blkGrade
			if (!blk) return
			this.scrollToEl(blk)
			// Grading: the first answer, not the AI action in the block head.
			const first = (target === 'grade' && blk.querySelector('.tg-list button:not([disabled])'))
				|| blk.querySelector('button:not([disabled]), summary, [tabindex="0"]')
			if (first) first.focus({ preventScroll: true })
			blk.classList.remove('is-flash')
			// restart the highlight, also on a second jump to the same block
			void blk.offsetWidth
			blk.classList.add('is-flash')
			clearTimeout(this.flashTimer)
			this.flashTimer = setTimeout(() => blk.classList.remove('is-flash'), 1400)
		},

		// ── Fullscreen ──────────────────────────────────────────────────────
		toggleFullscreen() {
			if (document.fullscreenElement) {
				document.exitFullscreen()
			} else if (this.$el.requestFullscreen) {
				this.$el.requestFullscreen().catch(() => {})
			}
		},
		onFsChange() {
			this.isFullscreen = document.fullscreenElement === this.$el
			// Switching to fullscreen changes the geometry only after the
			// repaint, and without a window event nothing reports it by
			// itself — hence a few re-measurements instead of one.
			this.$nextTick(this.fitFrame)
			for (const ms of [120, 350, 800]) setTimeout(this.fitFrame, ms)
		},

		// ── Room ────────────────────────────────────────────────────────────
		openNewRoom() {
			this.newRoomError = ''
			this.newRoomOpen = true
		},
		// "Import from file …" of the dialog: the deck file becomes the new room.
		newRoomFromFile() {
			this.newRoomOpen = false
			this.importDialog = 'new'
		},
		// "Create room" of the dialog (R3): a title is required there; on an
		// error (caps, rate limit) the dialog stays open with the input.
		async createRoom({ title, mode }) {
			if (this.busy) return
			this.busy = true
			this.newRoomError = ''
			try {
				const { data } = await axios.post(roomsApi(), { mode, title })
				this.newRoomOpen = false
				this.room = data
				this.deck = []
				this.currentId = 0
				this.paceDialog = null
				this.paceCounts = null
				this.phase = 'deck'
				// the empty deck is the type grid (D10): no composer before a type
				this.showComposer = false
				this.typePick = false
				this.draft = emptyDraft()
				// a fresh composer: nothing of an earlier one (snapshot, error, unfolded explanation)
				this.draftSnap = draftKey(this.draft)
				this.saveError = ''
				this.explainOpen = false
				window.history.replaceState(null, '', roomPage(data.code))
			} catch (e) {
				// Caps and the rate limit say why (400/429 with a message).
				this.newRoomError = serverMessage(e, t('pulse', 'The room could not be created.'))
			} finally {
				this.busy = false
			}
		},

		// ── Composer / building the deck ────────────────────────────────────
		// afterId: "Insert below" that question (a new question only; 0 = at the end).
		// It opens in the row of the question (K5); an open composer with changes
		// asks first (F18). Editing the question that is open already keeps it.
		async openComposer(poll = null, afterId = 0) {
			if (poll && poll.id && this.showComposer && this.editingId === poll.id) {
				this.focusComposer()
				return
			}
			if (!await this.mayLeaveComposer()) return
			this.typePick = false
			this.insertAfterId = poll && poll.id ? 0 : afterId
			if (poll && poll.id) {
				this.editingId = poll.id
				this.editVersion = Number.isInteger(poll.version) ? poll.version : null
				const d = emptyDraft()
				d.type = poll.type
				d.question = poll.question
				d.timeLimit = poll.timeLimit || 30
				d.explanation = poll.explanation || ''
				const spec = QUESTION_TYPES[poll.type]
				if (spec) spec.toDraft(poll, poll.answerKey || {}, d)
				d.imageExisting = poll.image || ''
				d.imagePreview = poll.image ? this.modImageUrl(poll) : ''
				this.draft = d
			} else {
				this.editingId = 0
				this.editVersion = null
				this.draft = emptyDraft()
			}
			this.draftSnap = draftKey(this.draft)
			this.saveError = ''
			this.conflict = null
			this.explainOpen = false
			this.showComposer = true
			this.focusComposer()
		},
		// Focus the question field; with seven questions the form could open below
		// the fold, then the page moves to it (no scrollIntoView, as jumpTo).
		focusComposer() {
			this.$nextTick(() => {
				const el = this.$refs.composer
				if (el) {
					const top = el.getBoundingClientRect().top
					const head = document.querySelector('#header')
					const min = head ? head.getBoundingClientRect().bottom : 0
					if (top < min || top > window.innerHeight - 120) this.scrollToEl(el)
				}
				this.fitQuestion()
				if (this.$refs.qInput) this.$refs.qInput.focus({ preventScroll: true })
			})
		},
		// Changed since it opened? (A composer opened by "new room" counts from an empty draft.)
		composerDirty() {
			return this.showComposer && draftKey(this.draft) !== (this.draftSnap || draftKey(emptyDraft()))
		},
		// true = the open composer may go: nothing changed, or the user discards it.
		async mayLeaveComposer() {
			if (!this.composerDirty()) return true
			return await pulseConfirm({
				title: t('pulse', 'Discard your changes?'),
				text: t('pulse', 'The changes to this question are not saved yet.'),
				confirmLabel: t('pulse', 'Discard'),
				cancelLabel: t('pulse', 'Keep editing'),
				danger: true,
			}) === true
		},
		// Click on the question of a row: open it there, a second click closes it.
		toggleRow(p) {
			if (this.showComposer && this.editingId === p.id) this.closeComposer()
			else this.openComposer(p)
		},
		// Closing by the user (Cancel, second click): asks after a change, then the
		// focus goes back to the question of the row it was open in.
		async closeComposer() {
			if (!await this.mayLeaveComposer()) return
			const id = this.editingId || this.insertAfterId
			this.cancelComposer()
			this.$nextTick(() => {
				const q = id && this.$el.querySelector && this.$el.querySelector(`.deck-item[data-row-id="${id}"] .deck-q`)
				if (q) q.focus({ preventScroll: true })
			})
		},
		openExplain() {
			this.explainOpen = true
			this.$nextTick(() => { if (this.$refs.explainInput) this.$refs.explainInput.focus() })
		},
		// Closing by the app (saved, deck locked, question gone): no question asked.
		cancelComposer() {
			this.showComposer = false
			this.typePick = false
			this.editingId = 0
			this.editVersion = null
			this.conflict = null
			this.insertAfterId = 0
			this.saveError = ''
			this.explainOpen = false
		},
		// A new question starts with the type grid (D10) where its composer will
		// open: below question afterId, or at the end. An empty deck shows the grid
		// as its empty state already; there it only takes the focus.
		async openTypePick(afterId = 0) {
			const from = document.activeElement
			if (!await this.mayLeaveComposer()) return
			this.cancelComposer()
			if (!this.deck.length) {
				this.$nextTick(() => {
					const b = this.$el.querySelector && this.$el.querySelector('.deck-first-pick .pulse-type')
					if (b) b.focus()
				})
				return
			}
			this.insertAfterId = afterId
			this.typePickFrom = from && from !== document.body ? from : null
			this.typePick = true
		},
		// A type picked: the composer of a new question of that type opens in the
		// grid's place. Nothing typed yet, so leaving it asks nothing.
		pickType(type) {
			const d = emptyDraft()
			d.type = type
			this.typePick = false
			this.editingId = 0
			this.draft = d
			this.draftSnap = draftKey(d)
			this.saveError = ''
			this.explainOpen = false
			this.showComposer = true
			this.focusComposer()
		},
		// × or Escape on the grid: the focus goes back to where it came from (or,
		// when that button is gone, to the row below which it was, or "New question").
		closeTypePick() {
			const back = this.typePickFrom
			const after = this.insertAfterId
			this.typePick = false
			this.insertAfterId = 0
			this.typePickFrom = null
			this.$nextTick(() => {
				const q = (sel) => (this.$el.querySelector ? this.$el.querySelector(sel) : null)
				const el = (back && back.isConnected ? back : null)
					|| (after ? q(`.deck-item[data-row-id="${after}"] .deck-q`) : q('.add-btn'))
					|| this.$refs.newQuestion
				if (el) el.focus({ preventScroll: true })
			})
		},
		// Arrow keys in a radio group of correct switches move the mark along, as
		// in any radio group (multiple answers are checkboxes: Space only).
		onCorrectKey(e, i, count) {
			if (this.draft.type === 'multi') return
			const step = { ArrowDown: 1, ArrowRight: 1, ArrowUp: -1, ArrowLeft: -1 }[e.key]
			if (!step) return
			e.preventDefault()
			const to = (i + step + count) % count
			this.toggleCorrect(to)
			const group = e.target.closest('[role="radiogroup"]')
			this.$nextTick(() => {
				const b = group && group.querySelectorAll('.pulse-correct')[to]
				if (b) b.focus()
			})
		},
		addOption() {
			if (this.draft.options.length < 8) this.draft.options.push('')
		},
		removeOption(i) {
			this.draft.options.splice(i, 1)
			// Keep the correct-answer mark in step (choice: radio).
			if (this.draft.correctIndex === i) this.draft.correctIndex = 0
			else if (this.draft.correctIndex > i) this.draft.correctIndex--
			// … and the multiple marks (multi).
			this.draft.correctIndexes = this.draft.correctIndexes
				.filter((x) => x !== i)
				.map((x) => (x > i ? x - 1 : x))
		},
		timeOptions,
		onQuestionInput(e) {
			const el = e.target
			const flat = el.value.replace(/\r\n?|\n/g, ' ')
			if (flat !== el.value) {
				const pos = el.selectionStart
				el.value = flat
				el.setSelectionRange(pos, pos)
			}
			this.draft.question = flat
			this.fitQuestion()
		},
		onQuestionEnter(e) {
			if (e.isComposing) return
			e.preventDefault()
			this.focusFirstOption()
		},
		// Height = content, at most six lines (then the field scrolls).
		fitQuestion() {
			const el = this.$refs.qInput
			if (!el) return
			// NC styles textareas with a fixed height: set ours as important inline.
			el.style.setProperty('height', 'auto', 'important')
			const cs = getComputedStyle(el)
			const line = parseFloat(cs.lineHeight) || 26
			const border = parseFloat(cs.borderTopWidth) + parseFloat(cs.borderBottomWidth)
			const max = Math.ceil(line * 6 + parseFloat(cs.paddingTop) + parseFloat(cs.paddingBottom) + border)
			const want = el.scrollHeight + border
			el.style.setProperty('height', Math.min(want, max) + 'px', 'important')
			el.style.overflowY = want > max ? 'auto' : 'hidden'
		},
		focusFirstOption() {
			// the first in document order (refs in a v-for keep no order)
			const els = [].concat(this.$refs.optionInputs || [])
			const el = els.reduce((a, b) => (a && !(a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_PRECEDING) ? a : b), null)
			if (el) el.focus()
		},
		async saveQuestion() {
			const type = this.draft.type
			const body = { type, question: this.draft.question.trim() }
			if (!body.question) {
				showError(isSlide(type) ? t('pulse', 'Please enter a heading.') : t('pulse', 'Please enter a question.'))
				return
			}
			if (this.isQuiz && !isSlide(type)) {
				body.timeLimit = this.draft.timeLimit
				// Left out when empty: the server stores none (and removes an old one
				// on edit). It trims and caps as well (DeckService::EXPLANATION_MAX).
				const explanation = (this.draft.explanation || '').trim()
				if (explanation) body.explanation = explanation
			}
			let ok = true
			const fail = (m) => { showError(m); ok = false }
			const spec = QUESTION_TYPES[type]
			if (spec) spec.toBody(this.draft, body, this.isQuiz, fail)
			if (!ok) return
			this.saveError = ''
			this.busy = true
			try {
				if (this.editingId) {
					// The version it opened with (or, after a conflict, the one the
					// user chose to overwrite): someone saving in between -> 409.
					if (this.editVersion !== null) body.version = this.editVersion
					let { data } = await axios.put(this.api(this.room.code, '/polls/' + this.editingId), body)
					this.conflict = null
					data = await this.syncImage(data)
					const idx = this.deck.findIndex((p) => p.id === this.editingId)
					if (idx >= 0) this.deck[idx] = data
					// Is the edited question running right now? Reload the results (the votes were cleared).
					if (this.editingId === this.currentId) this.fetchResults()
				} else {
					let { data } = await axios.post(this.api(this.room.code, '/polls'), body)
					data = await this.syncImage(data)
					this.deck.push(data)
					// "Insert below": the server appends; move it under its anchor and
					// save the order as after a drag.
					if (this.insertAfterId) {
						const placed = placeBelow(this.deck, data.id, this.insertAfterId)
						if (placed !== this.deck) {
							this.deck = placed
							this.onReorder()
						}
					}
				}
				this.cancelComposer()
				this.draft = emptyDraft()
			} catch (e) {
				// A conflict reloads the room (it may close the composer): a toast as
				// before. Anything else stays in the open composer, above its buttons,
				// with the input kept: no answer at all means the connection.
				// An edit conflict is not a room state: the composer stays with the
				// input, the row shows the version saved meanwhile, and the notice
				// lets the user pick one (no merging).
				if (e?.response?.status === 409 && e.response.data?.conflict) this.showConflict(e.response.data)
				else if (e?.response?.status === 409) this.failWrite(e, t('pulse', 'Could not save.'))
				else this.saveError = e?.response ? serverMessage(e, t('pulse', 'Could not save.')) : t('pulse', 'Not saved – no connection. Your input stays here.')
			} finally {
				this.busy = false
			}
		},
		// 409 of an edit conflict: the deck row takes the version saved meanwhile,
		// "Save my version" sends the input again against that version.
		showConflict(body) {
			const view = conflictView(body, Date.now())
			const cur = view.current
			if (cur && cur.id === this.editingId) {
				const idx = this.deck.findIndex((p) => p.id === cur.id)
				if (idx >= 0) this.deck[idx] = { ...this.deck[idx], ...cur }
				this.editVersion = Number.isInteger(cur.version) ? cur.version : null
			}
			this.saveError = ''
			this.conflict = view
			// The notice stands on top of the composer: whoever pressed Save at its
			// bottom would see only the new buttons. Bring it into view (the focus
			// stays on the button, the alert is read out anyway).
			this.$nextTick(() => {
				const el = this.$el.querySelector && this.$el.querySelector('.composer-conflict')
				if (!el) return
				const top = el.getBoundingClientRect().top
				const head = document.querySelector('#header')
				const min = head ? head.getBoundingClientRect().bottom : 0
				if (top < min || top > window.innerHeight - 80) this.scrollToEl(el)
			})
		},
		// "Use the version of …": the composer closes without asking (the row
		// already shows that version), the focus goes back to its question.
		useTheirs() {
			const id = this.editingId
			const name = this.conflict ? this.conflict.name : ''
			this.cancelComposer()
			this.draft = emptyDraft()
			showSuccess(t('pulse', 'Version of {name} applied', { name }))
			this.$nextTick(() => {
				const q = id && this.$el.querySelector && this.$el.querySelector(`.deck-item[data-row-id="${id}"] .deck-q`)
				if (q) q.focus({ preventScroll: true })
			})
		},
		async onReorder() {
			// vuedraggable has already re-sorted this.deck -> persist the order.
			const seq = ++this.reorderSeq
			try {
				await axios.post(this.api(this.room.code, '/deck/order'), { order: this.deck.map((p) => p.id) })
			} catch (e) {
				this.failWrite(e, t('pulse', 'Could not save the order.'))
				// failWrite reloads only on a 409. After any other failure (a question
				// deleted in another tab -> 404, a 5xx, the network) the server kept its
				// order while the screen shows the new one, and the next move that gets
				// through would save the failed one along with it. So read the order
				// back — unless a newer move is already on its way: it sends the whole
				// order again and settles it either way.
				if (e?.response?.status === 409 || seq !== this.reorderSeq) return
				// Rows moving back can take the focus with them (a moved node drops
				// it to <body>); then it returns to the ⋯ of the question that had
				// it, as after ↑/↓.
				const had = Object.values(this.rowMenus).find((m) => m.$el.contains(document.activeElement))
				const id = had ? had.$el.dataset.pollId : ''
				await this.refreshRoom()
				this.$nextTick(() => {
					const now = document.activeElement
					if (!id || (now && now !== document.body)) return
					const menu = this.rowMenuOf(id)
					if (menu) menu.focusTrigger()
				})
			}
		},
		// The ⋯ menu of the question row with this poll id (focus returns there after a move).
		rowMenuOf(id) {
			return Object.values(this.rowMenus).find((m) => m.$el.dataset.pollId === id)
		},
		setRowMenu(id, menu) {
			if (menu) this.rowMenus[id] = menu
			else delete this.rowMenus[id]
		},
		// Deck row: "Present from here" as a quiet icon, the rest hangs off the ⋯ (R5),
		// on a phone "Present from here" only there.
		rowMenu(p, i) {
			const items = [{ key: 'edit', label: t('pulse', 'Edit'), icon: 'edit', act: () => this.openComposer(p) }]
			if (!this.isPaced && !this.shared) items.push({ key: 'present', label: t('pulse', 'Present from here'), icon: 'play', act: () => this.present(p.id) })
			items.push(
				{ key: 'below', label: t('pulse', 'Insert below'), icon: 'plus', act: () => this.openTypePick(p.id) },
				{ key: 'up', label: t('pulse', 'Move up'), icon: 'arrow-up', disabled: i === 0, act: () => this.moveQuestion(i, -1) },
				{ key: 'down', label: t('pulse', 'Move down'), icon: 'arrow-down', disabled: i === this.deck.length - 1, act: () => this.moveQuestion(i, 1) },
				{ key: 'del', label: t('pulse', 'Delete question'), icon: 'trash', act: () => this.deleteQuestion(p), danger: true },
			)
			return items
		},
		// Meta line of a deck row: type · time · solution · with image.
		rowMeta(p) {
			const slide = isSlide(p.type)
			const quiz = this.isQuiz && !slide
			return metaParts({
				type: p.type === 'scale' ? typeLabel(p.type) + ' · ' + scaleModeLabel(p) : typeLabel(p.type),
				time: quiz && this.showRowLimit ? t('pulse', '{seconds} s', { seconds: p.timeLimit }) : '',
				solution: quiz ? answerHint(p) : '',
				image: p.image ? t('pulse', 'with image') : '',
			})
		},
		// Room card: the card itself opens the room (R6), the rest lives here.
		roomMenu(r) {
			return [
				{ key: 'share', label: t('pulse', 'Share with colleagues'), icon: 'users', act: () => { this.shareCode = r.code } },
				{ key: 'copy', label: t('pulse', 'Copy'), icon: 'copy', disabled: this.busy, act: () => this.duplicateRoom(r) },
				{ key: 'export', label: t('pulse', 'Export deck'), icon: 'download', act: () => { this.exportTarget = { code: r.code, quiz: r.mode === 'quiz' } } },
				{ key: 'del', label: t('pulse', 'Delete room'), icon: 'trash', act: () => this.deleteRoom(r), danger: true },
			]
		},
		// ↑/↓ sorting (accessible, in addition to dragging): swap the question with its
		// neighbor and persist the new order just like after a drag.
		moveQuestion(i, dir) {
			const j = i + dir
			if (j < 0 || j >= this.deck.length) return
			const arr = this.deck.slice()
			const tmp = arr[i]
			arr[i] = arr[j]
			arr[j] = tmp
			this.deck = arr
			this.onReorder()
			// Without a mouse the thread would otherwise break: the question now sits one row
			// further on, its menu closed on the click, and the focus would fall back
			// to the top of the page. So move along with it — found by the question's
			// id, not by position: refs inside a v-for keep the order their rows were
			// created in, and Vue does not re-sort them when keyed rows move. The j-th menu
			// would be the neighbor that just swapped places (after a drag, any row),
			// and the next ↑/↓ press would move that one instead.
			const id = String(tmp.id)
			this.$nextTick(() => {
				const menu = this.rowMenuOf(id)
				if (menu) menu.focusTrigger()
			})
		},
		// Delete without asking (F19): the row goes at once and "Undo" stays offered
		// for a few seconds; only then the server deletes (util/deck-rows.js). The
		// address is taken now: leaving the room in between still deletes there.
		deleteQuestion(poll) {
			const index = this.deck.findIndex((p) => p.id === poll.id)
			if (index < 0 || !this.room) return
			const url = this.api(this.room.code, '/polls/' + poll.id)
			const item = { poll, index, number: index + 1, code: this.room.code, url, current: this.currentId === poll.id }
			this.deleter.start(item) // a delete still waiting goes through first
			this.deck = this.deck.filter((p) => p.id !== poll.id)
			if (item.current) this.currentId = 0
			if (this.editingId === poll.id) this.cancelComposer()
			if (this.insertAfterId === poll.id) this.insertAfterId = 0
			this.undoRow = item
			// Keep the keyboard in the list: the ⋯ of the row now at that place.
			const focusId = String(focusAfterRemove(this.deck, index))
			this.$nextTick(() => {
				const menu = this.rowMenuOf(focusId)
				if (menu) menu.focusTrigger()
				else if (this.$refs.undoBtn) this.$refs.undoBtn.focus()
			})
		},
		async commitDelete(item) {
			// undoRow is the reactive copy of the item: compare by question
			if (this.undoRow && this.undoRow.poll.id === item.poll.id) this.undoRow = null
			const here = () => !!this.room && this.room.code === item.code
			try {
				const url = item.url
				await axios.delete(url)
			} catch (e) {
				showError(serverMessage(e, t('pulse', 'Could not delete the question.')))
				// The question is still there: show it again.
				if (here()) this.refreshRoom(true)
			}
		},
		undoDelete() {
			const item = this.deleter.undo()
			this.undoRow = null
			if (!item || !this.room || this.room.code !== item.code) return
			this.deck = restoreRow(this.deck, item)
			if (item.current && !this.currentId) this.currentId = item.poll.id
			// Orders saved meanwhile left it out: save the whole order again.
			this.onReorder()
			const id = String(item.poll.id)
			this.$nextTick(() => {
				const menu = this.rowMenuOf(id)
				if (menu) menu.focusTrigger()
			})
		},
		pauseUndo() {
			this.deleter.pause()
		},
		resumeUndo() {
			this.deleter.resume()
		},
		// Leaving the deck (another view, another room, home) deletes at once.
		flushDelete() {
			this.deleter.flush()
		},
		// Closing the tab within the undo time: one last request that outlives the
		// page. Should it not arrive, the question stays — never the other way round.
		onPageHide() {
			const item = this.deleter.undo()
			this.undoRow = null
			if (!item) return
			try {
				fetch(item.url, { method: 'DELETE', keepalive: true, credentials: 'same-origin', headers: { requesttoken: getRequestToken() || '' } })
			} catch (e) {
				// the page is going away; nothing left to tell
			}
		},

		// ── Navigation / cursor ─────────────────────────────────────────────
		async setCurrentApi(pollId) {
			await axios.post(this.api(this.room.code, '/current'), { pollId })
			// In a quiz the server restarts the timer and opens the question -> mirror
			// that locally. Any earlier final standings ('ended') are thereby over; the
			// server turns them back into a revealed question (unmarkEnded).
			// A poll does not touch the status when paging (paused stays paused).
			const idx = this.deck.findIndex((p) => p.id === pollId)
			if (this.isQuiz && idx >= 0) this.deck[idx].status = 'active'
			if (this.isQuiz && pollId) {
				this.deck.forEach((p) => { if (p.id !== pollId && p.status === 'ended') p.status = 'locked' })
			}
		},
		// Shared cursor change for "Show" and paging.
		async selectPoll(pollId) {
			await this.setCurrentApi(pollId)
			this.currentId = pollId
			this.resVersion = ''
		},
		async present(pollId) {
			try {
				await this.selectPoll(pollId)
				this.phase = 'present'
				this.startPolling()
			} catch (e) {
				if (!this.staleLive(e)) showError(t('pulse', 'Could not start the question.'))
			}
		},
		startPresenting() {
			if (this.deck.length) this.present(this.deck[0].id)
		},
		async goto(pollId) {
			this.cancelAdvance() // a manual change cancels a scheduled auto-advance
			try {
				await this.selectPoll(pollId)
				this.results = null
				// From the interim leaderboard: the room is now on the question,
				// so the moderator is too (including polling for the timer and auto-advance).
				if (this.phase === 'leaderboard') {
					this.phase = 'present'
					this.startPolling()
					return
				}
				this.fetchResults()
			} catch (e) {
				if (!this.staleLive(e)) showError(t('pulse', 'Could not switch.'))
			}
		},
		next() {
			if (this.canNext) this.goto(this.deck[this.currentIndex + 1].id)
		},
		prev() {
			if (this.canPrev) this.goto(this.deck[this.currentIndex - 1].id)
		},
		// ── Auto-advance after the timer ends ───────────────────────────────
		// On to the next question; after the last one do exactly what the
		// respective "last question" button does (depends on the mode).
		autoAdvance() {
			if (this.canNext) { this.next(); return }
			// After the last question the same as the primary button: final standings on all
			// screens at once. A practice run has none — with "Reveal at the end" it
			// reveals once; the moderator finishes the run themselves.
			if (!this.isPractice) this.finish()
			else if (this.isRevealAtEnd && !this.isRevealed) this.revealLast()
		},
		scheduleAdvance(seconds) {
			this.cancelAdvance()
			this.advanceAtSec = Math.floor(Date.now() / 1000) + seconds
			this.advanceTimer = setTimeout(() => {
				this.advanceTimer = null
				this.advanceAtSec = 0
				this.autoAdvance()
			}, seconds * 1000)
		},
		cancelAdvance() {
			if (this.advanceTimer) { clearTimeout(this.advanceTimer); this.advanceTimer = null }
			this.advanceAtSec = 0
		},
		backToDeck() {
			this.stopPolling()
			this.phase = 'deck'
		},
		// The projector page of this room, in a new window.
		openBeamer() {
			if (!this.room) return
			openProjector(this.room.code)
		},
		/*
		 * Fetch the Office manifest of this instance. The server fills in the
		 * addresses (AddinController) — nothing has to be changed by hand
		 * any more, and that was exactly the source of errors before.
		 */
		downloadAddin() {
			window.location.href = addinManifest()
			showSuccess(t('pulse', 'Manifest downloaded. Register it in PowerPoint once — see the add-in guide in the Pulse README.'))
		},
		// Back to the Pulse overview (start screen with "My rooms").
		goHome() {
			this.stopPolling()
			this.room = null
			this.shared = null
			this.deck = []
			this.currentId = 0
			this.results = null
			this.leaderboard = []
			this.summary = []
			this.cancelComposer()
			this.paceDialog = null
			this.paceCounts = null
			this.phase = 'start'
			window.history.replaceState(null, '', home())
			this.fetchMyRooms()
		},
		// Load final standings/summary: stop polling, fetch the data, set the phase.
		async loadPhase(endpoint, key, errMsg) {
			if (!this.room) return
			this.stopPolling()
			try {
				const { data } = await axios.get(this.api(this.room.code, endpoint))
				this[key] = data
				this.phase = key
			} catch (e) {
				showError(errMsg)
			}
		},
		/*
		 * The summary: its questions (/summary) set the phase; the overview
		 * numbers and, in a quiz, the leaderboard come alongside. If one of
		 * those fails, the page still shows and the tile says "–".
		 */
		async openSummary(from) {
			this.summaryFrom = from === 'pace' ? 'pace' : 'deck'
			this.savedFile = null
			this.aiSummary = false
			this.filesError = ''
			if (!this.room) return
			const code = this.room.code
			this.stopPolling()
			try {
				// all three before the page shows, so no tile flips from "–" to its number
				const [summary, overview, board] = await Promise.all([
					axios.get(this.api(code, '/summary')).then((r) => r.data),
					axios.get(this.api(code, '/summary/overview')).then((r) => (r.data && typeof r.data === 'object' ? r.data : null), () => null),
					this.isQuiz ? axios.get(this.api(code, '/leaderboard')).then((r) => (Array.isArray(r.data) ? r.data : []), () => []) : Promise.resolve([]),
				])
				if (!this.room || this.room.code !== code) return
				this.summary = summary
				this.summaryOverview = overview
				this.summaryBoard = board
				this.phase = 'summary'
			} catch (e) {
				showError(t('pulse', 'Could not load the summary.'))
			}
		},
		// The id of a summary block: 'overview', 'board' or a question's index.
		sumAnchor(key) {
			return 'pulse-sum-' + (typeof key === 'number' ? 'q' + (key + 1) : key)
		},
		// A jump mark or tile: scroll the page to the block (no scrollIntoView),
		// then put the focus on its heading without scrolling again.
		summaryJump(key) {
			const el = document.getElementById(this.sumAnchor(key))
			if (!el) return
			this.scrollToEl(el)
			const target = el.matches('[tabindex="-1"]') ? el : el.querySelector('[tabindex="-1"]')
			if (target) target.focus({ preventScroll: true })
		},
		toggleAiSummary() {
			if (this.aiSummary) this.aiSummary = false
			else this.withAiNotice(this.openAiSummary)
		},
		// The panel closed itself (Close, Cancel, Escape): the focus goes back to its button.
		closeAiSummary() {
			this.aiSummary = false
			this.$nextTick(() => {
				const btn = this.$refs.aiSummaryBtn
				if (btn && btn.focus) btn.focus({ preventScroll: true })
			})
		},
		// Save the summary's CSV into the moderator's Files; the server picks a
		// free name ("… (2).csv"). A Files problem stays as a notice under the
		// header (no file came into being), with the download as a way out.
		async saveToFiles() {
			if (!this.room || this.filesBusy) return
			this.filesBusy = true
			const code = this.room.code
			try {
				const { data } = await axios.post(this.api(code, '/export/files'), null, { timeout: MOD_TIMEOUT })
				if (this.phase !== 'summary' || !this.room || this.room.code !== code) return
				this.filesError = ''
				this.savedFile = { name: data.name, url: filesLink(data.fileId) }
				showSuccess(t('pulse', 'Saved in Files: {name}', { name: data.path }))
			} catch (e) {
				if (this.phase !== 'summary' || !this.room || this.room.code !== code) return
				this.filesError = serverMessage(e, t('pulse', 'Could not save the file in your Files.'))
			} finally {
				this.filesBusy = false
			}
		},
		// Summary ⋯ "Clear room …": the room's own reset (with its confirmation),
		// then the summary again, now empty.
		async summaryClear() {
			const code = this.room && this.room.code
			await this.resetRoom()
			if (this.phase === 'summary' && this.room && this.room.code === code) await this.openSummary(this.summaryFrom)
		},
		// Back to where the summary came from. If the room has meanwhile become a
		// draft again (reset in a second tab), it belongs in the deck.
		summaryBack() {
			if (this.summaryToPace && this.paceState !== 'draft') this.enterPace()
			else this.phase = 'deck'
		},
		openLeaderboard() {
			return this.loadPhase('/leaderboard', 'leaderboard', t('pulse', 'Could not load the leaderboard.'))
		},
		async finish() {
			// Finishing the quiz means: set the running question to 'ended' and
			// leave the cursor where it is. Only then does the projector show the final standings —
			// with a cleared cursor (setCurrent 0) it would fall back into the lobby. This applies
			// to both reveal modes; "Reveal at the end" needs it anyway so that
			// the participants now see the reveal + final standings.
			if (this.isQuiz && !this.isPractice) {
				// If /end fails, the room stays on the last question — then don't
				// pretend the final standings are up everywhere, stay here instead.
				if (!await this.postEnd()) return
				this.stopPolling()
				this.openLeaderboard()
				return
			}
			// Poll and practice run: no final standings -> room back to the lobby,
			// moderator back to the deck.
			try {
				await this.setCurrentApi(0)
			} catch (e) {
				// carry on even if setting it fails
			}
			this.stopPolling()
			this.currentId = 0
			this.phase = 'deck'
		},

		// Practice run with "Reveal at the end", last question: reveal once so that
		// everyone can check their answers (without a leaderboard — the server hides
		// it in a practice run). The moderator stays on the question; "Finish"
		// then sends the room to the lobby. Only the primary button and auto-advance
		// call this — "Finish quiz" in the menu finishes immediately, even mid-deck.
		async revealLast() {
			this.cancelAdvance()
			if (!await this.postEnd()) return
			this.resVersion = ''
			this.fetchResults()
		},

		// POST /end and mirror the state locally: the running question is
		// now 'ended' (quizOver/isRevealed depend on it).
		async postEnd() {
			try {
				await axios.post(this.api(this.room.code, '/end'))
			} catch (e) {
				if (!this.staleLive(e)) showError(t('pulse', 'Could not finish the quiz.'))
				return false
			}
			if (this.currentIndex >= 0) this.deck[this.currentIndex].status = 'ended'
			return true
		},

		// ── Controlling the current question ────────────────────────────────
		async setLock(lock) {
			const verb = lock ? 'lock' : 'unlock'
			try {
				await axios.post(this.api(this.room.code, '/polls/' + this.currentId + '/' + verb))
				if (this.currentIndex >= 0) {
					this.deck[this.currentIndex].status = lock ? 'locked' : 'active'
				}
				// Make reveal/pause visible immediately (don't wait for the next tick).
				this.resVersion = ''
				this.fetchResults()
			} catch (e) {
				if (!this.staleLive(e)) showError(lock ? t('pulse', 'Could not reveal.') : t('pulse', 'Could not resume.'))
			}
		},
		async resetCurrent() {
			try {
				await axios.post(this.api(this.room.code, '/polls/' + this.currentId + '/reset'))
				this.fetchResults()
			} catch (e) {
				showError(t('pulse', 'Could not reset.'))
			}
		},
		// ── Demo/test mode: fill the active question with synthetic votes ──
		async seedDemo() {
			if (this.demoBusy || !this.room || !this.currentId) return
			this.demoBusy = true
			try {
				const { data } = await axios.post(this.api(this.room.code, '/demo'), { count: this.demoCount })
				this.resVersion = ''
				this.fetchResults()
				showSuccess(t('pulse', '{seeded} demo votes created — {total} in total now.', { seeded: data.seeded, total: data.total }))
			} catch (e) {
				showError(serverMessage(e, t('pulse', 'Could not create demo votes.')))
			} finally {
				this.demoBusy = false
			}
		},
		async clearDemo() {
			if (this.demoBusy || !this.room) return
			this.demoBusy = true
			try {
				const { data } = await axios.delete(this.api(this.room.code, '/demo'))
				this.resVersion = ''
				this.fetchResults()
				showSuccess(data.removed ? t('pulse', '{count} demo votes removed.', { count: data.removed }) : t('pulse', 'There are no demo votes.'))
			} catch (e) {
				showError(t('pulse', 'Could not remove the demo votes.'))
			} finally {
				this.demoBusy = false
			}
		},
		// Grade free text (presentation reveal): answer ✓/✗ -> the server re-grades
		// all identical spellings and returns fresh results + leaderboard.
		async gradeAnswer(answer, correct) {
			try {
				const { data } = await axios.post(this.api(this.room.code, '/polls/' + this.currentId + '/grade'), { answer, correct })
				this.results = data
				if (data.leaderboard) this.leaderboard = data.leaderboard
				this.resVersion = ''
			} catch (e) {
				showError(serverMessage(e, t('pulse', 'Could not grade.')))
			}
		},
		// Filter before the projector: hide an answer (and every equal one) or
		// show it again; the server answers with fresh results.
		async moderateAnswer(answer, action) {
			if (this.moderating) return
			this.moderating = true
			try {
				const { data } = await axios.post(this.api(this.room.code, '/polls/' + this.currentId + '/moderate'), { answer, action })
				this.results = data
				this.resVersion = ''
			} catch (e) {
				showError(serverMessage(e, t('pulse', 'Could not change the answer.')))
			} finally {
				this.moderating = false
			}
		},
		// "Group with AI": start, show the themes on the projector, or take them back.
		// Starting is an AI use: the notice comes first.
		groupAnswers(action) {
			if (action === 'start') this.withAiNotice(() => this.sendGroup(action))
			else this.sendGroup(action)
		},
		async sendGroup(action) {
			if (this.moderating) return
			this.moderating = true
			try {
				const { data } = await axios.post(this.api(this.room.code, '/polls/' + this.currentId + '/group'), { action })
				this.results = data
				this.resVersion = ''
			} catch (e) {
				if (e?.response?.data?.notice === true) {
					this.onAiNoticeMissing(() => this.sendGroup(action))
					return
				}
				showError(serverMessage(e, t('pulse', 'Could not group the answers.')))
				this.resVersion = ''
			} finally {
				this.moderating = false
			}
		},
		// AI grading suggestion: starting is an AI use, the notice comes first.
		startGradingSuggestion(action) {
			if (action === 'start') this.withAiNotice(() => this.suggestGrading(action))
			else this.suggestGrading(action)
		},
		// AI grading suggestion: start, flip one proposal, accept all (grades, so
		// the leaderboard comes back as with a tick or cross).
		async suggestGrading(action, answer = '') {
			if (this.moderating) return
			this.moderating = true
			try {
				const { data } = await axios.post(this.api(this.room.code, '/polls/' + this.currentId + '/grade-ai'), { action, answer })
				this.results = data
				if (data.leaderboard) this.leaderboard = data.leaderboard
				this.resVersion = ''
			} catch (e) {
				if (e?.response?.data?.notice === true) {
					this.onAiNoticeMissing(() => this.suggestGrading(action, answer))
					return
				}
				showError(serverMessage(e, t('pulse', 'Could not apply the AI suggestion.')))
				this.resVersion = ''
			} finally {
				this.moderating = false
			}
		},
		// The switch "Reactions on projector": off keeps them off the projector,
		// phones still send them and the desk still counts them.
		async toggleReactions() {
			const on = this.room.reactionsOnScreen === false
			try {
				const { data } = await axios.post(this.api(this.room.code, '/reactions'), { onScreen: on })
				this.room.reactionsOnScreen = data.onScreen !== false
				if (this.$refs.rxDesk) this.$refs.rxDesk.apply(data)
			} catch (e) {
				this.failWrite(e, t('pulse', 'Could not switch the reactions.'))
			}
		},
		// The quiz room's switch "Generated nicknames": joining phones pick one of
		// three generated names instead of typing one; names taken before stay.
		async toggleGeneratedNames() {
			try {
				const { data } = await axios.post(this.api(this.room.code, '/nicknames'), { on: !this.room.generatedNames })
				this.applyRoom(data)
			} catch (e) {
				this.failWrite(e, t('pulse', 'Could not switch the generated nicknames.'))
			}
		},
		// The room's switch "AI help" (only offered with a provider set up).
		// Switching it on is an AI use: the notice comes first.
		toggleAiHelp() {
			if (this.room.aiHelp) this.setAiHelp(false)
			else this.withAiNotice(() => this.setAiHelp(true))
		},
		async setAiHelp(on) {
			try {
				const { data } = await axios.post(this.api(this.room.code, '/ai-help'), { on })
				this.applyRoom(data)
				this.resVersion = ''
			} catch (e) {
				if (e?.response?.data?.notice === true) {
					this.onAiNoticeMissing(() => this.setAiHelp(true))
					return
				}
				this.failWrite(e, t('pulse', 'Could not switch the AI help.'))
			}
		},
		// Grade free text from the summary (updates only this question).
		// One request per answer at a time: a second tap (a pen bouncing) is
		// dropped instead of disabling the choice, which would take its focus.
		async gradeSummaryAnswer(item, answer, correct) {
			const key = item.poll.id + '\u0000' + answer
			this.gradingNow = this.gradingNow || new Set()
			if (this.gradingNow.has(key)) return
			this.gradingNow.add(key)
			try {
				const { data } = await axios.post(this.api(this.room.code, '/polls/' + item.poll.id + '/grade'), { answer, correct })
				item.results = { ...data, fullyCorrect: item.results ? item.results.fullyCorrect : null }
				this.refreshSummaryNumbers()
			} catch (e) {
				showError(serverMessage(e, t('pulse', 'Could not grade.')))
			} finally {
				this.gradingNow.delete(key)
			}
		},
		/*
		 * A grade changes who is fully correct and the points: fetch the
		 * summary's shares and the leaderboard again (the tiles and jump marks
		 * read them). Quietly: on a failure the numbers stay as they were.
		 */
		async refreshSummaryNumbers() {
			if (!this.room) return
			const code = this.room.code
			try {
				const [sum, board] = await Promise.all([
					axios.get(this.api(code, '/summary')),
					this.isQuiz ? axios.get(this.api(code, '/leaderboard')) : Promise.resolve({ data: this.summaryBoard }),
				])
				if (this.phase !== 'summary' || !this.room || this.room.code !== code) return
				const fresh = new Map((Array.isArray(sum.data) ? sum.data : []).map((s) => [s.poll.id, s.results]))
				for (const item of this.summary) {
					const r = fresh.get(item.poll.id)
					if (r) item.results = { ...item.results, fullyCorrect: r.fullyCorrect }
				}
				if (Array.isArray(board.data)) this.summaryBoard = board.data
			} catch (e) {
				// keep the numbers shown
			}
		},

		// Self-paced results overview: hide a free-text answer (and every equal
		// one) from the end view and the AI summary, or show it again.
		async moderateSummaryAnswer(item, answer, action) {
			if (this.moderating) return
			this.moderating = true
			try {
				const { data } = await axios.post(this.api(this.room.code, '/polls/' + item.poll.id + '/moderate'), { answer, action })
				item.results = { ...data, fullyCorrect: item.results ? item.results.fullyCorrect : null }
			} catch (e) {
				showError(serverMessage(e, t('pulse', 'Could not change the answer.')))
			} finally {
				this.moderating = false
			}
		},

		/*
		 * The desk is the one source of "N here" and the remaining time while it
		 * presents: its projector preview shows these values instead of counting
		 * on its own (util/desk-feed.js). Posted on every tick and once the frame
		 * has loaded; only while the results poll runs, so only fresh numbers go
		 * out — otherwise the preview falls back to its own poll after a while.
		 */
		postDeskFeed() {
			const frame = this.$refs.frame
			if (!frame || !frame.contentWindow || !this.room || !this.polling || !this.results) return
			const msg = deskFeedMessage(this.room.code, this.presentCount, this.currentId, this.quizRemaining)
			frame.contentWindow.postMessage(msg, window.location.origin)
		},

		// ── Results polling (adaptive + change version) ─────────────────────
		async fetchResults() {
			if (!this.currentId) return
			try {
				const params = this.resVersion ? { v: this.resVersion } : {}
				const res = await axios.get(this.api(this.room.code, '/polls/' + this.currentId + '/results'), { params })
				this.noteConnection(true)
				if (res.status === 204) { // unchanged
					this.idleStreak++
					return
				}
				const data = res.data
				// The room now runs self-paced (another tab switched it
				// over): this presentation is outdated. Take over nothing —
				// self-paced results hide nothing with "Reveal at the end" —,
				// reload the room instead: loadRoom leads into the deck or the
				// run view.
				if (data.pace === 'self' && !this.isPaced) {
					this.stopPolling()
					this.loadRoom(this.room.code)
					return
				}
				this.results = data
				this.presentCount = data.present || 0
				/*
				 * The join panel does NOT open by itself. It used to pop open here
				 * as long as presentCount was 0 — and because that was re-decided on every
				 * results tick (every 1.2 s in a quiz), it sprang open again right after
				 * every close via ×, a click outside or Escape. In a room that was still
				 * empty it could not be closed at all.
				 * The code is shown permanently in the header anyway, and large on the
				 * canvas; whoever needs the QR code gets it via "Join".
				 */
				if (data.serverNow) this.serverSkew = data.serverNow - Math.floor(Date.now() / 1000)
				if (data.leaderboard) this.leaderboard = data.leaderboard
				if (data.version !== undefined) this.resVersion = data.version
				this.idleStreak = 0
				this.postDeskFeed()
			} catch (e) {
				if (e?.response?.status === 404) { this.noteConnection(true); this.results = null; return }
				this.noteConnection(false)
			}
		},
		/*
		 * One results poll more: two failed in a row mean "No connection" (F28) —
		 * one hiccup on a hotel wifi does not. The first good one after that
		 * says "Connected again" for a moment.
		 */
		noteConnection(ok) {
			const c = connectionAfter({ missed: this.missedPolls, since: this.offlineSince }, ok, Date.now())
			this.missedPolls = c.missed
			this.offlineSince = c.since
			this.online = c.online
			if (c.back) {
				this.reconnected = true
				clearTimeout(this.reconnectedTimer)
				this.reconnectedTimer = setTimeout(() => { this.reconnected = false }, RECONNECTED_MS)
			}
		},
		reconnectNow() {
			this.pollOnce()
		},
		pollDelay() {
			if (document.hidden) return null // pause -> onPollVisibility wakes it up
			// Quiz with a running timer or fresh votes -> fast; otherwise back off.
			if (this.isQuiz && !this.isRevealed) return 1200
			return this.idleStreak >= 3 ? 4000 : 1800
		},
		// The moderator polls only in certain phases (question presented) -> gate.
		pollActive() {
			return this.polling
		},
		pollOnce() {
			return this.fetchResults()
		},
		startPolling() {
			this.stopPolling()
			this.polling = true
			this.pollTick()
		},
		stopPolling() {
			this.polling = false
			this.pollClear()
			this.cancelAdvance()
		},
	},
}
</script>

<style scoped>
.pulse-mod {
	/* NC's #content is a row flex container -> without flex/width this root
	   div would stay content-wide and stick to the left (margin:auto would have no room). */
	flex: 1 1 auto;
	width: 100%;
	min-width: 0;
	min-height: 100%;
	/* NC's #content has a fixed height and clips overflow -> this root div
	   has to scroll itself, otherwise e.g. a long room list below the fold
	   is unreachable. max-height binds the height to the flex parent. */
	max-height: 100%;
	overflow-y: auto;
	background: var(--pulse-bg);
	color: var(--pulse-text);
	padding: 40px min(5vw, 64px);
	box-sizing: border-box;
	font-family: var(--font-face, system-ui, -apple-system, sans-serif);
}
.pulse-mod.is-fs { overflow: auto; }
/* Presentation and final standings fill the area themselves (own header/footer) —
   the page margin of .pulse-mod would frame the frame twice. */
.pulse-mod.is-live { padding: 0; overflow: hidden; }
/* Presentation and standings: the page scrolls as a whole (L6), the control bar sticks. */
.pulse-mod.is-desk { overflow-x: hidden; overflow-y: auto; }
/* §9.5: the header block starts 64 px from the window edge (NC header 50 px + 14),
   not at around 150 — the empty space cost the first room card. */
.pulse-mod.is-start { padding-block-start: 14px; }

/* Start: "My rooms" in one column, as wide as its columns need (R1, R2); the
   landing (no rooms of my own) as a narrower block with "Shared with me" below. */
.start { max-width: 1320px; margin: 0 auto; display: grid; gap: 40px; align-items: start; }
.start.is-landing { max-width: 880px; }
.start-intro { max-width: 720px; min-width: 0; }
.eyebrow { color: var(--pulse-primary); letter-spacing: 0.18em; text-transform: uppercase; font-weight: 700; font-size: 13px; margin: 0 0 12px; }
.start h1 { font-size: clamp(30px, 4.5vw, 48px); margin: 0 0 16px; }
.lede { color: var(--pulse-text-2); font-size: 18px; margin: 0 0 32px; }
/* Landing (F8, E20): the two kinds side by side, then three separate buttons. */
.landing-kinds { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px; margin: 0 0 24px; }
.landing-kind { padding: 14px 16px; border: 1px solid var(--pulse-border); border-radius: var(--pulse-r-card); min-width: 0; }
.landing-kind h2 { display: flex; align-items: center; gap: 8px; margin: 0 0 6px; font-size: 17px; }
.landing-kind p { margin: 0; color: var(--pulse-text-2); font-size: 14px; overflow-wrap: anywhere; }
.landing-acts { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; }
.landing-acts .pulse-btn { text-decoration: none; }
@media (max-width: 759px) {
	.landing-acts .pulse-btn { min-height: 44px; flex: 1 1 100%; justify-content: center; }
}

/* "This room no longer exists": a calm card, one button. */
.room-gone { display: grid; place-items: start center; padding: 48px 0; }
.room-gone-card { max-width: 560px; width: 100%; box-sizing: border-box; padding: 28px 24px; border: 1px solid var(--pulse-border); border-radius: var(--pulse-r-card); background: var(--pulse-bg); }
.room-gone-card h1 { margin: 0 0 10px; font-size: 24px; line-height: 1.25; }
.room-gone-card p { margin: 0 0 20px; color: var(--pulse-text-2); }
@media (max-width: 759px) {
	.room-gone { padding: 16px 0; }
	.room-gone-back { min-height: 44px; width: 100%; justify-content: center; }
}

.shared-note { margin: 0 0 12px; }
/* Centered two-column layout */
.present { display: flex; gap: 40px; align-items: flex-start; max-width: 1180px; margin: 0 auto; }
.present-main { flex: 1; min-width: 0; }
.present-aside {
	flex: 0 0 320px;
	min-width: 0;
	position: sticky;
	top: 40px;
}
/* Below 1200 px the column goes under the list: title and questions come first
   (on a phone above all); its cards then sit side by side as far as they fit. */
@media (max-width: 1199px) {
	.present { flex-direction: column; align-items: stretch; }
	/* As a column with align-items: flex-start the deck took the width of its widest row (a long
	   question does not wrap), and on a phone the whole desk scrolled sideways. */
	.present-main { width: 100%; }
	.present-aside { flex-basis: auto; width: 100%; position: static; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); }
}
@media (max-width: 759px) {
	.present-aside { grid-template-columns: minmax(0, 1fr); }
}

.qr-card { background: #fff; border-radius: var(--border-radius-container, 16px); padding: 16px; margin-bottom: 14px; border: 1px solid var(--pulse-border); }
.join-hint { font-size: 12px; color: var(--pulse-text-2); text-transform: uppercase; letter-spacing: 0.1em; }
.join-hint b { color: var(--pulse-text); font-weight: 700; }
.join-code { font-size: clamp(34px, 4vw, 52px); font-weight: 800; letter-spacing: 0.08em; color: var(--pulse-text); font-variant-numeric: tabular-nums; line-height: 1.05; margin: 2px 0 6px; }
/* Short address + copy as one calm line (§5b). */
.join-link { display: flex; align-items: center; gap: 8px; }
.join-url { flex: 1; min-width: 0; font-size: clamp(14px, 1.4vw, 18px); font-weight: 600; color: var(--pulse-primary); overflow-wrap: anywhere; text-decoration: none; }
.join-url-code { white-space: nowrap; }
.join-url:hover { text-decoration: underline; }
.join-copy { flex: 0 0 auto; }
.conn { font-size: 12px; margin-top: 10px; color: var(--pulse-success); }
.conn.is-off { color: var(--pulse-error); }

/* Deck editor */
.deck-head { display: flex; align-items: center; margin-bottom: 20px; gap: 10px; flex-wrap: wrap; }
.deck-head h2 { margin: 0; font-size: 24px; }
/* How the session runs (D8): one line of words under the title, wraps between
   the words only, "Change" at its end. */
.pulse-settings-line { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 8px; margin: -10px 0 16px; font-size: var(--t-sm); color: var(--pulse-text); min-width: 0; }
.pulse-settings-label { color: var(--pulse-text-2); }
.pulse-settings-word { white-space: nowrap; }
.pulse-settings-word + .pulse-settings-word::before { content: "·"; margin-inline-end: 8px; color: var(--pulse-text-2); }
@media (max-width: 759px) {
	.pulse-settings-word { white-space: normal; overflow-wrap: anywhere; }
	.pulse-settings-change { min-height: 44px; }
}
.deck-title { display: inline-flex; align-items: center; gap: 8px; min-width: 0; }
.deck-title-txt { overflow-wrap: anywhere; }
.deck-title-txt.is-untitled { color: var(--pulse-text-2); }
.deck-rename { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
/* Inherits border/focus from .pinput; only the title look and width here. */
.deck-rename-input { font-size: 20px; font-weight: 700; width: min(380px, 60vw); }
.deck-list { list-style: none; margin: 0 0 16px; padding: 0; }
.deck-item {
	display: flex; align-items: center; gap: 14px;
	padding: 12px 16px; margin-bottom: 10px;
	border: 2px solid var(--pulse-border);
}
.drag-handle { cursor: grab; font-size: 18px; line-height: 1; user-select: none; }
.drag-handle:active { cursor: grabbing; }
.deck-item.sortable-chosen { opacity: 0.9; }
.deck-item.sortable-ghost { opacity: 0.4; border-color: var(--pulse-primary); }
.deck-num { font-weight: 800; color: var(--pulse-text-2); font-variant-numeric: tabular-nums; min-width: 20px; }
.edit-note { color: var(--pulse-warning); font-size: 13px; margin: 0 0 14px; }
.deck-body { flex: 1; min-width: 0; display: flex; flex-direction: column; }
.deck-type { font-size: 12px; color: var(--pulse-text-2); display: flex; align-items: center; gap: 0.5em; flex-wrap: wrap; }
/* Meta line of a row: type · time · solution · with image, as words (K4). */
.deck-meta + .deck-meta::before { content: "·"; margin-inline-end: 0.5em; color: var(--pulse-text-2); }
.deck-meta { overflow-wrap: anywhere; }
.deck-play { flex: 0 0 auto; }
.deck-list-head { display: flex; align-items: center; gap: 12px; margin: 0 0 10px; }
.deck-list-title { margin: 0; font-size: var(--t-body); font-weight: 700; flex: 1; min-width: 0; }
.composer-insert-note { margin: 0 0 14px; }
/* Edit conflict (409): above the question, the strong line names who and when;
   a long name without a break point wraps instead of running past the composer. */
.composer-conflict { margin: 0 0 14px; overflow-wrap: anywhere; min-width: 0; }
.composer-conflict-who { display: block; }
.composer-actions.is-conflict { flex-wrap: wrap; }
.composer-actions.is-conflict .pulse-btn { max-width: 100%; min-width: 0; line-height: 1.25; padding-top: 6px; padding-bottom: 6px; white-space: normal; overflow-wrap: anywhere; text-align: center; }
/* "Question n deleted · Undo": bottom centre, above the page, gone after the undo time. */
.deck-undo {
	position: fixed; left: 50%; bottom: 24px; transform: translateX(-50%); z-index: 50;
	display: flex; align-items: center; gap: 12px; max-width: calc(100vw - 24px);
	padding: 8px 8px 8px 16px; border-radius: var(--pulse-r-card);
	background: var(--pulse-bg); color: var(--pulse-text); border: 1px solid var(--pulse-border-strong);
	box-shadow: var(--pulse-shadow-pop); font-size: var(--t-sm);
}
.deck-undo-txt { min-width: 0; overflow-wrap: anywhere; }
@media (max-width: 759px) {
	.deck-play { display: none; }
	.deck-new-q, .deck-undo-btn, .add-btn { min-height: 44px; }
	.deck-item :deep(.pulse-btn.is-sm) { min-height: 44px; }
	.deck-item :deep(.pulse-btn.is-icon.is-sm) { width: 44px; }
}
.pair-row { display: flex; align-items: center; gap: 8px; margin-bottom: 8px; }
.pair-row .pinput { flex: 1 1 0; min-width: 0; }
.pair-arrow { color: var(--pulse-text-2); }
.opt-rank-pos {
	flex: 0 0 auto; min-width: 2em; height: 2em; display: inline-flex; align-items: center; justify-content: center;
	border-radius: var(--pulse-r-pill); background: var(--pulse-fill); color: var(--pulse-text-2); font-weight: 800;
}
.deck-empty { color: var(--pulse-text-2); margin: 8px 0 20px; }
.add-btn { margin-top: 4px; }

/* Quiz composer */
.quiz-hint { font-size: 13px; color: var(--pulse-text-2); margin: 4px 0 8px; }
.quiz-time { margin-top: 6px; }
.partial-field { display: flex; align-items: flex-start; gap: 10px; margin: 10px 0 4px; cursor: pointer; }
.partial-check { width: 20px; height: 20px; margin: 2px 0 0; flex: none; accent-color: var(--pulse-primary); }
.partial-text { display: flex; flex-direction: column; min-width: 0; }
.partial-lbl { font-weight: 600; }
.partial-hint { margin: 2px 0 0; overflow-wrap: anywhere; }
/* Explanation (quiz): label above, counter below on the right. */
.explain-field { display: flex; flex-direction: column; gap: 4px; margin-top: 14px; }
.explain-lbl { font-weight: 700; }
/* NC styles <textarea> globally (fixed width, min-height): let it fill the column and grow by hand. */
.pinput--area { height: auto !important; min-height: 5.2em; margin: 0; resize: vertical; line-height: 1.4; font-family: inherit; }
.explain-count { align-self: flex-end; font-size: 12px; color: var(--pulse-text-2); font-variant-numeric: tabular-nums; }
.explain-count.is-full { color: var(--pulse-warning); font-weight: 700; }
.summary-explain { margin: 8px 0 0; white-space: pre-line; overflow-wrap: anywhere; color: var(--pulse-text); }
.summary-explain-lbl { display: block; font-size: 12px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.06em; color: var(--pulse-text-2); }
/* True/false: two fixed statements, each with its correct switch. */
.tf-pick { margin: 8px 0; }
.tf-word { font-weight: 600; }
.num-fields { display: flex; gap: 20px; flex-wrap: wrap; margin: 6px 0; }
.num-fields .words-hint { flex-direction: column; align-items: flex-start; gap: 4px; }
.num-fields input { width: 140px; }

/* Summary */
/* The page uses the width (A3): jump marks on the left from 1000 px. */
.summary-view { max-width: 1240px; margin: 0 auto; }
.sum-head { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; gap: 8px 14px; align-items: center; margin: 0 0 20px; }
.sum-title { min-width: 0; }
.sum-title h2 { margin: 0; }
.sum-room { margin: 0; font-size: 14px; color: var(--pulse-text-2); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.sum-acts { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; justify-content: flex-end; }
.sum-acts .files-open-link { text-decoration: none; }
.sum-files-err { margin: 0 0 20px; flex-wrap: wrap; }
.sum-files-err-txt { flex: 1 1 240px; min-width: 0; overflow-wrap: anywhere; }
.sum-files-err-acts { display: flex; gap: 8px; flex-wrap: wrap; }
.sum-files-err-acts a { text-decoration: none; }
.sum-overview:focus { outline: none; }
.sum-body { display: grid; grid-template-columns: minmax(0, 1fr); gap: 32px; }
.sum-toc-col { display: none; }
.sum-main { min-width: 0; }
.sum-toc-m { margin: 0 0 24px; border: 1px solid var(--pulse-border); border-radius: var(--pulse-r-card); padding: 4px 8px; }
.sum-toc-sum { min-height: 44px; display: flex; align-items: center; cursor: pointer; font-weight: 600; }
.sum-blk { margin-bottom: 36px; padding-bottom: 28px; border-bottom: 1px solid var(--pulse-border); }
.summary-q:focus { outline: none; }
.summary-q:focus-visible { outline: 2px solid var(--pulse-primary); outline-offset: 4px; }
@media (min-width: 1000px) {
	.sum-body { grid-template-columns: 240px minmax(0, 1fr); }
	.sum-toc-col { display: block; position: sticky; top: 12px; align-self: start; max-height: calc(100vh - 74px); overflow-y: auto; }
	.sum-toc-m { display: none; }
}
@media (max-width: 759px) {
	.sum-head { grid-template-columns: auto minmax(0, 1fr); }
	.sum-acts { grid-column: 1 / -1; justify-content: flex-start; }
	.sum-back .sum-back-txt { display: none; }
	.sum-back { width: 44px; padding: 0; }
	/* everything tappable 44 px on the phone, the menus' triggers too */
	.sum-head .pulse-btn, .sum-head :deep(.pulse-btn), .sum-files-err .pulse-btn { min-height: 44px; }
	.sum-head :deep(.pulse-btn.is-icon) { width: 44px; }
}
.summary-warn { margin: 0 0 24px; }
.summary-warn-head { display: block; }
.summary-item { margin-bottom: 36px; padding-bottom: 28px; border-bottom: 1px solid var(--pulse-border); }
.summary-item:last-child { border-bottom: none; }
.summary-q { font-size: 20px; margin: 0 0 20px; display: flex; align-items: baseline; gap: 10px; flex-wrap: wrap; }
.summary-num { font-weight: 800; color: var(--pulse-text-2); font-variant-numeric: tabular-nums; }
.summary-qtext { flex: 1; min-width: 0; overflow-wrap: anywhere; }
.summary-type { font-size: 12px; font-weight: 400; color: var(--pulse-text-2); }

/* Presentation — status/chips/notice now come from the DS (2nd block).
   Only the layout leftovers remain here. */
.practice-banner { margin: 4px 0 20px; flex-wrap: wrap; align-items: center; }
.practice-text { flex: 1 1 16em; min-width: 0; }
.practice-end { flex: 0 0 auto; }
.practice-lock { flex: 1 1 100%; font-size: var(--t-cap); }
@media (max-width: 759px) { .practice-end { min-height: 44px; } }
/* Demo/test bar (§4): on --pulse-*, warning chip + dashed warning-tinted
   frame = "does not count", actions clearly separated (ghost vs. danger outline). */
.demo-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin-top: 16px; padding: 10px 14px; border: 1px dashed var(--pulse-warning); border-radius: var(--pulse-r-el); background: var(--pulse-warning-soft); }
.demo-chip { flex: 0 0 auto; }
.demo-lbl { display: inline-flex; align-items: center; gap: 7px; font-size: var(--t-sm); font-weight: 700; color: var(--pulse-warning); }
.demo-count { width: 5em; }
.demo-spacer { flex: 1 1 auto; }
.demo-hint { font-size: var(--t-sm); font-weight: 600; color: var(--pulse-warning); }
/* ── Presentation view (§9) ───────────────────────────────────────────────
   Header, alerts, task bar, body, control bar. The page scrolls as a whole (L6):
   no column has a scroll box of its own; the control bar sticks to the bottom. */
.mod-live { position: relative; min-height: 100%; display: flex; flex-direction: column; background: var(--pulse-bg); }
.mod-live > .mod-body { flex: 1 0 auto; }
/* Header (L4): ONE line. What may give way shrinks (the room title with an
   ellipsis), nothing wraps; on a phone the secondary parts go. */
.mod-top { display: flex; align-items: center; gap: 10px; flex-wrap: nowrap; min-width: 0; min-height: 60px; padding: 8px 20px; border-block-end: 1px solid var(--pulse-border); }
.mod-top > * { flex: 0 0 auto; }
.mod-pos { font-size: 16px; font-weight: 700; font-variant-numeric: tabular-nums; white-space: nowrap; }
.mod-top .pulse-chip { white-space: nowrap; }
.mod-top > .mod-chips { flex: 0 1 auto; min-width: 0; overflow: hidden; display: flex; align-items: center; gap: 8px; }
.mod-chips > * { flex: 0 0 auto; }
.mod-top > .mod-type { flex: 0 1 auto; min-width: 3em; }
/* The chip sets line-height 1, so a clipping box that tight cuts descenders: room above and below inside
   the clip, taken back by the margin, so the chip keeps its height. */
.mod-ell { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; padding-block: 0.25em; margin-block: -0.25em; }
.mod-chips > .mod-room { flex: 0 1 auto; }
.mod-room { flex: 0 1 auto; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: var(--pulse-text-2); font-size: var(--t-sm); }
.mod-spacer { flex: 1 1 auto; }
.mod-top > .mod-spacer { flex: 1 1 0; min-width: 0; }
.mod-conn { display: inline-flex; align-items: center; gap: 6px; white-space: nowrap; font-size: var(--t-sm); font-variant-numeric: tabular-nums; }
.mod-join { white-space: nowrap; }
.mod-join-lbl { font-variant-numeric: tabular-nums; }
.mod-join-sr { display: none; }
/* Time pill (D2): m:ss, tabular, never wider than its digits. */
.pulse-timer { display: inline-flex; align-items: center; gap: 6px; height: 32px; padding: 0 12px; border-radius: var(--pulse-r-pill); border: 1px solid var(--pulse-border-strong); font-family: var(--pulse-mono, monospace); font-weight: 700; font-variant-numeric: tabular-nums; white-space: nowrap; color: var(--pulse-text); }
.pulse-timer.is-urgent { color: var(--pulse-error); border-color: var(--pulse-error); background: var(--pulse-error-soft); }
/* Below the header: connection, reaction hints. Empty = no height. */
.mod-alerts { min-width: 0; }
.mod-offline { margin: 0; border-radius: 0; padding: 10px 20px; align-items: center; }
.mod-offline-text strong { margin-block-end: 2px; }
.mod-reconnect { margin-inline-start: auto; flex: 0 0 auto; }
.mod-back-online { margin: 0; }
.mod-back-online:not(:empty) { display: flex; align-items: center; gap: 6px; padding: 6px 20px; color: var(--pulse-success); font-size: var(--t-sm); font-weight: 600; }

/* Task bar (D1): what waits for the moderator. Wraps, never runs past the edge. */
.pulse-tasks:focus { outline: none; }
.pulse-tasks:focus-visible { outline: 2px solid var(--pulse-primary); outline-offset: -2px; }
.pulse-tasks { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 10px; min-width: 0; padding: 10px 20px; background: var(--pulse-hover); border-block-end: 1px solid var(--pulse-border); }
.pulse-tasks-lbl { font-size: var(--t-sm); font-weight: 600; }
.pulse-tasks-none { display: inline-flex; align-items: center; gap: 6px; font-size: var(--t-sm); color: var(--pulse-text); }
.pulse-tasks-private { margin-inline-start: auto; display: inline-flex; align-items: center; gap: 6px; min-width: 0; font-size: var(--t-cap); color: var(--pulse-text-2); }
.pulse-task { display: inline-flex; align-items: center; gap: 8px; min-height: 36px; max-width: 100%; margin: 0; padding: 0 14px 0 6px; border-radius: var(--pulse-r-pill); border: 1px solid var(--pulse-border-strong); background: var(--pulse-bg); color: var(--pulse-text); font: inherit; font-size: var(--t-sm); font-weight: 600; cursor: pointer; }
.pulse-task:hover { background: var(--pulse-fill, var(--pulse-hover)); }
.pulse-task:focus-visible { outline: 2px solid var(--pulse-primary); outline-offset: 2px; }
.pulse-task-n { display: inline-flex; align-items: center; justify-content: center; gap: 3px; min-width: 24px; height: 24px; padding: 0 6px; border-radius: 12px; background: var(--pulse-warning-soft); color: var(--pulse-warning); font-family: var(--pulse-mono, monospace); font-size: var(--t-cap); font-weight: 800; font-variant-numeric: tabular-nums; }
.pulse-task.is-ai .pulse-task-n { background: var(--pulse-ai); color: var(--pulse-ai-on); }

/* Body (L6): from 1200 px the work area and a 380 px side column, below one column. */
.mod-body { display: grid; grid-template-columns: minmax(0, 1fr) 380px; gap: 20px 24px; align-items: start; padding: 16px 20px 24px; }
.mod-body.is-single { grid-template-columns: minmax(0, 1fr); }
@media (max-width: 1199px) { .mod-body { grid-template-columns: minmax(0, 1fr); } }
.mod-work, .mod-side { min-width: 0; display: flex; flex-direction: column; gap: 12px; font-size: 14px; overflow-wrap: anywhere; }
.mod-blk { min-width: 0; border-radius: var(--pulse-r-card); }
.mod-blk.is-flash { outline: 3px solid var(--pulse-primary); outline-offset: 4px; transition: outline-color 0.2s ease; }
@media (prefers-reduced-motion: reduce) { .mod-blk.is-flash { transition: none; } }
/* The preview: a <details>, open from 760 px; on a phone closed and last. */
.mod-pv { min-width: 0; border: 1px solid var(--pulse-border); border-radius: var(--pulse-r-card); padding: 0 12px 12px; }
.mod-pv:not([open]) { padding-block-end: 0; }
.mod-pv-sum { display: flex; align-items: center; gap: 8px; min-height: 44px; cursor: pointer; font-size: var(--t-sm); font-weight: 600; }
.mod-pv-sum:focus-visible { outline: 2px solid var(--pulse-primary); outline-offset: 2px; border-radius: 6px; }
.mod-pv-end { margin-inline-start: auto; font-weight: 400; font-size: var(--t-cap); color: var(--pulse-text-2); }
.mod-canvas { position: relative; min-width: 0; width: 100%; aspect-ratio: 16 / 9; display: grid; place-items: center; }
.mod-canvas-in { position: relative; overflow: hidden; border: 1px solid var(--pulse-border-strong); border-radius: var(--pulse-r-card); background: var(--pulse-screen-bg); }
/* The kiosk computes in vw/vh: the iframe MUST be 1280×720 and is scaled down via
   transform. A smaller window would give a different layout than
   in the room — and with it a preview that proves nothing. */
.mod-frame { width: 1280px; height: 720px; border: 0; transform-origin: top left; display: block; }
.mod-private-empty { color: var(--pulse-text-2); }
.mod-private-lb { margin-top: 8px; }
/* A block of the work area with its head: title, meta in words (L7). */
.mod-sec { min-width: 0; }
.mod-sec-h { display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 12px; margin: 0 0 8px; }
.mod-sec-title { margin: 0; font-size: 1em; }
.mod-sec-meta { font-size: var(--t-sm); color: var(--pulse-text-2); }
.mod-work.mod-standings { display: block; font-size: clamp(16px, 1.6vw, 21px); }
.mod-standings-head { display: flex; align-items: center; gap: 8px; margin: 0 0 12px; font-size: 24px; }
.mod-standings-players { max-width: 480px; margin-block-start: 20px; }

/* Control bar (L4): buttons left, then the sentence, the counter at the right.
   One line from the tablet up; the sentence shortens with an ellipsis. */
.mod-bar { position: sticky; inset-block-end: 0; z-index: 5; background: var(--pulse-bg); display: flex; align-items: center; gap: 12px; flex-wrap: nowrap; min-height: 72px; padding: 10px 20px; border-block-start: 1px solid var(--pulse-border); }
.mod-bar-btns { flex: 0 0 auto; display: flex; align-items: center; gap: 10px; }
/* Nextcloud sizes a disabled <button> down (core: button:disabled); Back on the
   first question stays a 44 px target like its neighbours. */
.mod-bar-btns .pulse-btn { min-height: 44px; }
.mod-bar-btns .pulse-btn.is-lg { min-height: 52px; }
.mod-bar-info { flex: 1 1 auto; min-width: 0; display: flex; align-items: center; gap: 10px; }
.mod-primary { min-width: 200px; }
.mod-say { flex: 1 1 auto; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: var(--t-sm); color: var(--pulse-text); }
.mod-meter { flex: 0 0 auto; margin-inline-start: auto; display: inline-flex; align-items: center; gap: 10px; white-space: nowrap; font-size: var(--t-sm); font-variant-numeric: tabular-nums; }
.mod-meter-dots { display: inline-flex; flex-wrap: nowrap; gap: 4px; }
.mod-meter-dots i { width: 8px; height: 8px; border-radius: 50%; border: 1.5px solid var(--pulse-border-strong); }
.mod-meter-dots i.is-on { background: var(--pulse-primary); border-color: var(--pulse-primary); }
/* Tablet and below: no room for the sentence beside the counter. */
@media (max-width: 1199px) {
	.mod-say { display: none; }
	.mod-meter-dots { display: none; }
}
/* "Reveal at the end" and "Joining locked" stay checked in the ⋯ menu. */
@media (max-width: 1399px) {
	.mod-xchip { display: none; }
}
@media (max-width: 999px) {
	.mod-type { display: none; }
}
/* Phone (E10, E11): header one line, a counter line, then ONE row of buttons. */
@media (max-width: 759px) {
	.mod-top { gap: 8px; padding: 8px 12px; }
	.mod-state, .mod-room, .mod-conn, .mod-join-lbl { display: none; }
	/* On the phone the practice chip is its symbol; the word stays for screen readers. */
	.mod-join-sr, .mod-chip-txt { display: inline; position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
	.mod-practice { padding: 5px 8px; }
	.mod-join { width: 44px; min-height: 44px; padding: 0; }
	.mod-top :deep(.pulse-btn.is-sm) { min-height: 44px; }
	.mod-top :deep(.pulse-btn.is-icon.is-sm) { width: 44px; }
	.mod-bar { flex-wrap: wrap; gap: 8px; padding: 8px 12px 10px; }
	.mod-bar-info { order: -1; flex: 1 0 100%; justify-content: center; }
	.mod-meter { margin-inline-start: 0; font-size: var(--t-cap); }
	.mod-bar-btns { flex: 1 0 100%; gap: 8px; }
	.mod-side-txt { display: none; }
	.mod-prev, .mod-next { width: 44px; padding: 0; flex: 0 0 auto; }
	.mod-primary { flex: 1 1 auto; min-width: 0; padding: 0 16px; font-size: var(--t-body); }
	.mod-bar-info .pulse-btn.is-sm { min-height: 44px; }
	/* The work area's small buttons (grading, View, word filter, AI action) on a finger. */
	.mod-work :deep(.pulse-btn.is-sm) { min-height: 44px; }
	.mod-work :deep(.pulse-btn.is-icon.is-sm) { width: 44px; }
	/* Final standings: "To the results" and "Back to the deck" share the one row. */
	.mod-prev.mod-hide-phone { display: none; }
	.mod-offline { padding: 10px 12px; flex-wrap: wrap; }
	.pulse-tasks { padding: 10px 12px; }
	.pulse-tasks-private { display: none; }
	.pulse-task { min-height: 44px; }
	.mod-body { padding: 14px 12px 20px; gap: 14px; }
	/* The preview closes and goes last on a phone (L6). */
	.mod-pv { order: 9; }
	.mod-reconnect { margin-inline-start: 0; min-height: 44px; }
}

/* Joining: a state instead of a column (§9.4) */
.mod-joinwrap { position: absolute; inset: 0; z-index: 40; display: flex; justify-content: flex-end; background: rgba(0, 0, 0, 0.22); }
/* Column, not flow: hint, code and link are <span>s from the old
   QR column — side by side they ran into each other. */
.mod-joinpanel { width: min(420px, 92vw); padding: 20px; overflow-y: auto; display: flex; flex-direction: column; align-items: stretch; gap: 4px; background: var(--pulse-bg); border-inline-start: 1px solid var(--pulse-border-strong); box-shadow: var(--pulse-shadow-pop); }
.mod-joinpanel .join-code { font-size: 40px; }
.mod-joinpanel .join-hint { line-height: 1.5; }
.mod-join-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 12px; }
.mod-join-head h2 { margin: 0; font-size: 20px; }
.mod-join-qr { margin-bottom: 12px; }

/* Fullscreen = the projected mode: only the canvas. The control bar comes back
   on hover so you can advance without leaving
   fullscreen — no answers are shown there. */
.pulse-mod.is-fs .mod-live { height: 100%; }
.pulse-mod.is-fs .mod-pv { border: 0; border-radius: 0; padding: 0; }
.pulse-mod.is-fs .mod-pv-sum { display: none; }
/* The page has no height of its own to hand down: the canvas takes the whole screen. */
.pulse-mod.is-fs .mod-canvas { position: fixed; inset: 0; width: auto; aspect-ratio: auto; }
.pulse-mod.is-fs .mod-top, .pulse-mod.is-fs .mod-alerts { display: none; }
/* Without the private panel, its 360 px column would otherwise remain — the
   preview would be narrower than the screen in fullscreen. */
.pulse-mod.is-fs .mod-body { padding: 0; grid-template-columns: minmax(0, 1fr); }
.pulse-mod.is-fs .mod-canvas-in { border: 0; border-radius: 0; }
.pulse-mod.is-fs .mod-bar { position: absolute; inset-inline: 0; inset-block-end: 0; background: var(--pulse-bg); transform: translateY(100%); transition: transform 0.15s ease; }
.pulse-mod.is-fs .mod-bar:hover, .pulse-mod.is-fs .mod-bar:focus-within { transform: none; }

/* Quiz presentation: countdown + leaderboard */
/* Transition = tick interval (1 s), so the bar glides continuously instead of
   jumping every second (0.5 s glided only halfway and then stood still). */

/* Composer */
.opt-row { display: flex; gap: 8px; margin-bottom: 10px; align-items: center; }
.words-hint { display: inline-flex; align-items: center; gap: 8px; }
.words-hint--col { flex-direction: column; align-items: flex-start; gap: 4px; }
/* Image row in the composer + image in the presentation */
.img-row { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; margin: 12px 0 4px; }
.img-preview { position: relative; line-height: 0; }
.img-preview img { max-height: 96px; max-width: 200px; border-radius: var(--pulse-r-el); border: 1px solid var(--pulse-border); }
.img-drop { position: absolute; top: -8px; inset-inline-end: -8px; }
.img-pick { cursor: pointer; }
.img-input { position: absolute; width: 1px; height: 1px; opacity: 0; pointer-events: none; }
.img-hint { font-size: 12px; color: var(--pulse-text-2); }
.composer-actions { display: flex; gap: 10px; margin-top: 20px; }
.composer { padding: 20px; border: 1px solid var(--pulse-border); }

/* Type ▸ mode (§4): the scale mode is a sub-choice of "Scale" — indented,
   with a connector and smaller chip switches (not a second segmented control). */
.submode { display: flex; align-items: center; flex-wrap: wrap; gap: 10px; margin: 2px 0 18px; margin-left: 8px; padding-left: 16px; border-left: 2px solid var(--pulse-border-strong); }
.submode-arrow { color: var(--pulse-text-2); font-weight: 800; }
.submode-key { font-size: var(--t-cap); font-weight: 700; color: var(--pulse-text-2); text-transform: uppercase; letter-spacing: 0.06em; }
.submode-seg { margin: 0; }
.submode-seg :deep(.pseg) { padding: 3px; }
.submode-seg :deep(.pseg-item) { font-size: var(--t-cap); padding: 5px 10px; }

/* Framed section groups (§4): strong header on a fill + framed content. */
.sgroup { border: 1px solid var(--pulse-border-strong); border-radius: var(--pulse-r-el); background: var(--pulse-bg); overflow: hidden; margin-bottom: 12px; }
.sgroup-head { margin: 0; padding: 10px 14px; font-size: var(--t-sm); font-weight: 800; background: var(--pulse-fill); color: var(--pulse-text); border-bottom: 1px solid var(--pulse-border); }
.sgroup-opt { font-weight: 600; color: var(--pulse-text-2); }
.sgroup-in { padding: 14px; display: flex; flex-direction: column; gap: 12px; }
/* Axes sit borderless inside the group's frame (the group frames, not each axis). */
.sgroup-in .axis-block { border: 0; padding: 0; margin: 0; }
.two-col { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.corner-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
.corner-cell { display: flex; flex-direction: column; gap: 4px; }
.corner-lbl { font-size: var(--t-cap); font-weight: 700; color: var(--pulse-text-2); }

/* Inputs */
.pinput {
	padding: 11px 14px;
	font-size: 16px;
	width: 100%;
	box-sizing: border-box;
}
/* Uniform, visible focus ring on all input fields (§8). */
.pinput:focus-visible { outline: 2px solid var(--pulse-primary); outline-offset: 1px; border-color: var(--pulse-primary); }
.q-field { display: flex; flex-direction: column; gap: 4px; margin-bottom: 18px; }
.q-lbl { font-weight: 700; }
.pinput--q { font-size: 20px; line-height: 1.3; min-height: 0 !important; margin: 0 !important; resize: none; font-family: inherit; overflow-y: hidden; }
.q-count { align-self: flex-end; font-size: 12px; color: var(--pulse-text-2); font-variant-numeric: tabular-nums; }
.q-count.is-full { color: var(--pulse-warning); font-weight: 700; }
/* NC gives <select> a fixed height globally -> with our padding the line gets
   cut off at the bottom. Lift the fixed height so the box grows with its content. */
.pinput--sel { width: auto; height: auto !important; min-height: 40px; padding: 8px 12px !important; line-height: normal; }
.pinput--num { width: 5.5em; height: auto !important; min-height: 40px; padding: 8px 12px !important; line-height: normal; }
/* Spectrum composer: aspect row (number · name + pole pair · remove) */
.aspect-row { display: flex; align-items: flex-start; gap: 8px; margin-bottom: 10px; }
.aspect-idx { flex: 0 0 auto; width: 24px; min-height: 40px; display: grid; place-items: center; font-weight: 800; color: var(--pulse-text-2); font-variant-numeric: tabular-nums; }
.aspect-fields { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 6px; }
.aspect-poles { display: flex; gap: 6px; }
.aspect-poles .pinput--pole { width: 100%; font-size: var(--t-sm); }
.axis-block { border: 1px solid var(--pulse-border); border-radius: var(--pulse-r-el); padding: 10px 12px; margin-bottom: 10px; display: flex; flex-direction: column; gap: 6px; }

.ic-flip { transform: scaleX(-1); }

</style>

<!-- Additions for steps 4/6/7/8/10/11 — DS-like building blocks + token alignment.
     Second scoped block: new classes + overrides in source order after the
     old rules (same specificity -> the later one wins). -->
<style scoped>


/* Deck editor */
.deck-item { border-radius: var(--pulse-r-card); border-color: var(--pulse-border); background: var(--pulse-hover); }
.deck-item.is-current { border-color: var(--pulse-primary); }
.drag-handle { color: var(--pulse-text-2); display: inline-flex; }
.deck-current-chip { flex: 0 0 auto; font-size: 12px; }
/* Composer at the row (K5): the open row (or the composer at the end) is framed
   in the primary colour; the form takes the full width below the row's line. */
.deck-item { flex-wrap: wrap; }
.deck-item.is-open, .composer.is-open { border-color: var(--pulse-primary); box-shadow: 0 0 0 1px var(--pulse-primary); }
.composer-spot { flex: 1 0 100%; min-width: 0; }
.deck-item .composer { padding: 16px 0 4px; border: 0; border-top: 1px solid var(--pulse-border); border-radius: 0; background: transparent; }
.drag-handle.is-off { opacity: 0.35; cursor: default; }
/* Time and partial credit side by side, below each other when narrow. */
.composer-settings { display: flex; flex-wrap: wrap; align-items: flex-start; gap: 12px 28px; margin: 14px 0 4px; }
.composer-settings .quiz-time { margin-top: 0; }
.composer-settings .partial-field { margin: 0; flex: 1 1 220px; min-width: 0; }
.composer-add { margin-top: 2px; }
.explain-open { margin-top: 12px; }
/* Not saved: symbol + words above the buttons. */
.composer-error { display: flex; align-items: flex-start; gap: 8px; margin: 18px 0 0; color: var(--pulse-error); font-weight: 600; overflow-wrap: anywhere; }
.composer-error-ico { flex: none; margin-top: 2px; }
.composer-error + .composer-actions { margin-top: 10px; }
@media (max-width: 759px) {
	.composer-add, .explain-open, .composer .img-pick, .composer .pulse-btn { min-height: 44px; }
	.composer .pulse-btn.is-icon { min-width: 44px; }
}

/* ── Overviews tidied up (overview design notes, not in the public repository) ───
   Deck header: one row, three controls. Before, nine buttons in three
   groups, wrapping at every width (B1). */
.deck-head-spacer { flex: 1 1 auto; }
.deck-back { flex: 0 0 auto; }
.deck-mode { flex: 0 0 auto; font-size: 12px; }

/* The question IS the edit button (R5) — so the pencil per row goes
   away. Nextcloud styles native <button> globally via element selectors
   and so beats every class: without !important, border, padding and
   min-height would come from there. */
.deck-q {
	display: block;
	width: 100%;
	min-height: 0 !important;
	margin: 0 !important;
	padding: 0 !important;
	border: 0 !important;
	background: transparent !important;
	color: inherit !important;
	font: inherit !important;
	font-weight: 600 !important;
	text-align: start;
	cursor: pointer;
	/* The whole question, wrapped: never cut with an ellipsis. */
	white-space: normal;
	overflow-wrap: anywhere;
}
.deck-q:hover { text-decoration: underline; text-underline-offset: 3px; }
.deck-q:focus-visible { outline: 2px solid var(--pulse-primary); outline-offset: 2px; border-radius: 4px; }

/* Empty state (§4.11): branded + one CTA */
.empty-state { text-align: center; padding: 40px 16px; display: flex; flex-direction: column; align-items: center; gap: 10px; }
.empty-ico { color: var(--pulse-primary); opacity: 0.85; }
.empty-title { font-size: 20px; font-weight: 800; margin: 4px 0 0; }

/* Composer */
.composer { border-radius: var(--pulse-r-card); border-color: var(--pulse-border); background: var(--pulse-hover); }
/* The type menu "Type: … ▾" (K7) heads every composer. */
.composer-head { display: flex; align-items: center; gap: 12px; margin: 4px 0 14px; min-width: 0; }
.composer-type { max-width: 100%; min-width: 0; }
.shared-export { min-height: 44px; }
/* Correct switch (D11): a ring that gets a tick (shape), the frame and text in
   the success color, and the word "correct" from 760 px. Below that only the ring
   stays, so the answer field keeps its width on the phone (E21). */
.pulse-correct {
	appearance: none !important; -webkit-appearance: none;
	flex: 0 0 auto; display: inline-flex; align-items: center; justify-content: center; gap: 8px;
	min-height: 44px; min-width: 44px; padding: 0 12px 0 10px;
	border: 2px solid var(--pulse-border-strong); border-radius: var(--pulse-r-el);
	background: var(--pulse-bg); color: var(--pulse-text-2);
	font: inherit; font-size: var(--t-sm); font-weight: 600; cursor: pointer;
	box-shadow: none; margin: 0;
	transition: border-color 0.1s ease, color 0.1s ease;
}
.pulse-correct:focus-visible { outline: 2px solid var(--pulse-primary); outline-offset: 2px; }
.pulse-correct-box {
	flex: 0 0 auto; display: grid; place-items: center;
	width: 22px; height: 22px; border-radius: 50%;
	border: 2px solid var(--pulse-border-strong); color: var(--pulse-success);
}
.pulse-correct.is-multi .pulse-correct-box { border-radius: var(--pulse-r-el); }
.pulse-correct.is-on { border-color: var(--pulse-success); color: var(--pulse-success); }
.pulse-correct.is-on .pulse-correct-box { border-color: var(--pulse-success); }
@media (max-width: 759px) {
	.pulse-correct { padding: 0; width: 44px; }
	/* the answer keeps at least 220 px on a 390 px phone: narrower frames around
	   the open form and its rows (switch, answer, remove: 44 + answer + 44) */
	.deck-item.is-open { padding-inline: 8px; }
	.composer { padding: 12px 8px; }
	.deck-item .composer { padding: 14px 0 4px; }
	.opt-row { gap: 6px; }
	.pulse-correct-txt { display: none; }
}
@media (prefers-reduced-motion: reduce) { .pulse-correct { transition: none; } }

/* Phone bar of the deck (K8): start and "+" fixed at the bottom below 760 px; the
   header's primary button gives way to it, the page keeps room for it below. */
.deck-phone-bar { display: none; }
@media (max-width: 759px) {
	.deck-phone-bar {
		display: flex; gap: 8px; position: fixed; inset-inline: 0; inset-block-end: 0; z-index: 20;
		padding: 10px 12px calc(10px + env(safe-area-inset-bottom, 0px));
		background: var(--pulse-bg); border-block-start: 1px solid var(--pulse-border);
	}
	.deck-phone-start { flex: 1 1 auto; min-width: 0; min-height: 44px; }
	.deck-phone-add { flex: 0 0 auto; min-height: 44px; width: 44px; }
	.deck-head-primary { display: none; }
	.present:has(.deck-phone-bar) { padding-block-end: 80px; }
	/* "Question n deleted. Undo" stands above the bar, not on top of it */
	.present:has(.deck-phone-bar) .deck-undo { bottom: calc(76px + env(safe-area-inset-bottom, 0px)); }
}


/* Inputs on Pulse tokens */
.pinput { background: var(--pulse-bg) !important; color: var(--pulse-text); border: 2px solid var(--pulse-border-strong); border-radius: var(--pulse-r-el); }
.pinput:focus { border-color: var(--pulse-primary); }
.pinput::placeholder { color: var(--pulse-text-2); }

/* Auto-advance chip in the control bar */
.auto-next { font-variant-numeric: tabular-nums; }

/* ── Self-paced quiz: deck (stage 4.2) ──────────────────────────────────── */
.deck-state { flex: 0 0 auto; font-size: 12px; font-variant-numeric: tabular-nums; }
/* Header in self-paced mode: title and actions on top, the status chips (mode,
   "Open until …") in their own row below. With a long title and a deadline
   chip, "Show progress" would otherwise break alone into the second row. The
   ::after is the line break; the DOM order stays. */
.deck-head.is-paced { row-gap: 4px; }
.deck-head.is-paced::after { content: ''; order: 1; flex-basis: 100%; height: 0; }
.deck-head.is-paced .deck-mode,
.deck-head.is-paced .deck-state { order: 2; }
.deck-lock-note { margin: 4px 0 20px; }
/* Locked question: stays fully readable — NC dims every disabled
   <button> to half opacity, which would look like it was deleted. */
.deck-q:disabled { opacity: 1 !important; cursor: default; }
.deck-q:disabled:hover { text-decoration: none; }

</style>
