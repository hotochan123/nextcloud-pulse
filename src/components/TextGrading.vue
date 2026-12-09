<!--
  - SPDX-FileCopyrightText: 2026 hotochan123
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="text-grading">
		<!-- The live desk: one block "Grade answers" with its count and, at the end, the AI action. -->
		<div v-if="desk" class="tg-head">
			<h3 class="tg-title">{{ t('pulse', 'Grade answers') }}</h3>
			<span class="tg-meta">{{ t('pulse', '{count} different', { count: distinctCount }) }} · {{ openCount ? t('pulse', '{count} open', { count: openCount }) : t('pulse', 'all graded') }}</span>
			<span v-if="$slots.actions" class="tg-head-end"><slot name="actions" /></span>
		</div>
		<!-- The results page: grading afterwards is a task (A4). How many are left, counted down live. -->
		<div v-if="summary && results.answers.length && openCount" class="pulse-notice is-warn tg-task">
			<PulseIcon name="warning" size="1.1em" class="pulse-notice-ico" />
			<span><strong class="tg-task-count" aria-live="polite">{{ n('pulse', '%n answer not graded yet', '%n answers not graded yet', openCount) }}</strong><span v-if="quiz" class="tg-task-txt">{{ t('pulse', 'What you mark as correct now also counts for the leaderboard.') }}</span></span>
		</div>
		<div v-else-if="summary && results.answers.length" class="pulse-notice is-success tg-task is-done">
			<PulseIcon name="check" size="1.1em" class="pulse-notice-ico" />
			<span aria-live="polite">{{ t('pulse', 'All answers graded.') }}</span>
		</div>
		<div v-if="!keyless && acceptedList.length" class="tg-accepted">
			<span class="tg-accepted-label">{{ t('pulse', 'Accepted:') }}</span>
			<span v-for="a in acceptedList" :key="a" class="pulse-chip is-success tg-chip">{{ a }}</span>
		</div>
		<ul v-if="results.answers.length" class="tg-list" :class="{ 'is-acting': !readonly }">
			<li v-for="a in rows" :key="a.norm" class="tg-row" :class="['is-' + a.status, a.mod ? 'mod-' + a.mod : '', { 'is-open': summary && isOpen(a) }]" :tabindex="isHeld(a) ? -1 : undefined">
				<span class="tg-count">{{ a.count }}×</span>
				<!-- Held back by the AI (F13): the text stays covered until "View" — the
				     laptop may be mirrored. Nothing of it in the DOM before, not in labels either. -->
				<span v-if="covered(a)" class="tg-text tg-covered">{{ t('pulse', 'Held back by the AI') }}<span v-if="summary && isOpen(a)" class="tg-open"> · {{ t('pulse', 'open') }}</span><small class="tg-note is-held">{{ t('pulse', 'Content hidden in case your screen is mirrored') }}</small></span>
				<span v-else-if="isHeld(a)" class="tg-text">{{ a.sample }}<span v-if="summary && isOpen(a)" class="tg-open"> · {{ t('pulse', 'open') }}</span><small class="tg-note is-held">{{ t('pulse', 'Only visible here, not on the projector') }}</small></span>
				<span v-else class="tg-text">{{ a.sample }}<span v-if="summary && isOpen(a)" class="tg-open"> · {{ t('pulse', 'open') }}</span><small v-if="!readonly && moderatable && modNote(a.mod)" class="tg-note" :class="'is-' + a.mod">{{ modNote(a.mod) }}</small></span>

				<!-- interactive: grade as a choice (D4), not as filled buttons — the desk
				     has one filled button, its main action (E14). Shape + word + colour. -->
				<span v-if="!readonly || (moderatable && a.mod)" class="tg-actions">
					<button v-if="covered(a)" type="button" class="pulse-btn is-tertiary is-sm tg-peek" @click="peek(a, $event)"><PulseIcon name="eye" size="1em" /> {{ t('pulse', 'View') }}</button>
					<!-- AI grading suggestion: a proposal only, flipped with one tap; it counts
					     once the moderator accepts it (GradingSuggestion) -->
					<button v-if="!readonly && aiSuggest && typeof a.ai === 'boolean' && isOpen(a)" type="button" class="tg-ai" :class="a.ai ? 'is-right' : 'is-wrong'" :disabled="busy" :title="t('pulse', 'Flip AI suggestion')" :aria-label="suggestionLabel(a) + ' – ' + t('pulse', 'Flip AI suggestion')" @click="$emit('flip', a.sample)"><PulseIcon name="sparkle" size="1em" /> {{ suggestionLabel(a) }}</button>
					<PulseSegmented v-if="!readonly"
						class="tg-grade"
						variant="grade"
						:model-value="gradeValue(a.status)"
						:options="gradeOptions"
						:disabled="busy"
						:label="t('pulse', 'Grading for {answer}', { answer: shownName(a) })"
						@update:model-value="(ok) => $emit('grade', a.sample, ok)" />
					<!-- filter before the projector (moderated rooms; the server sends a.mod) -->
					<ModerationControls v-if="moderatable && a.mod" compact :state="a.mod" :label="shownName(a)" :busy="busy" @moderate="(act) => $emit('moderate', a.sample, act)" />
				</span>
				<!-- read-only: status as a badge (shape+colour+text), openly visible -->
				<span v-if="readonly" class="tg-status" :class="'is-' + a.status">
					<template v-if="a.status === 'accepted'"><PulseIcon name="check" size="1em" /> {{ t('pulse', 'correct') }}</template>
					<template v-else-if="a.status === 'rejected'"><PulseIcon name="close" size="1em" /> {{ t('pulse', 'wrong') }}</template>
					<template v-else>{{ t('pulse', 'open') }}</template>
				</span>
			</li>
		</ul>
		<p v-else class="tg-empty">{{ t('pulse', 'No answers yet.') }}</p>
		<!-- How grading counts: there when needed, not a paragraph in the way (L7). -->
		<details v-if="!readonly" class="tg-help">
			<summary class="tg-help-sum">{{ t('pulse', 'How does grading count?') }}</summary>
			<p class="tg-help-txt">{{ t('pulse', 'Identical spellings of an accepted answer count automatically. What you mark as correct gives everyone with this answer the points – also later in the results.') }}</p>
		</details>
		<p v-if="moreCount" class="tg-more">{{ t('pulse', '+{count} more', { count: moreCount }) }}</p>
		<p class="tg-total">{{ n('pulse', '%n mention', '%n mentions', results.total) }}<span v-if="results.answers.length"> · {{ t('pulse', '{count} different', { count: distinctCount }) }}</span></p>
	</div>
</template>

<script>
/*
 * Section references (§…) point to the design notes of the redesign and of the
 * self-paced quiz, which are not in the public repository (see "References in
 * code comments" in docs/DEVELOPMENT.md).
 */
import PulseIcon from './ui/PulseIcon.vue'
import { t } from '../util/l10n.js'
import ModerationControls from './ModerationControls.vue'
import PulseSegmented from './ui/PulseSegmented.vue'

export default {
	name: 'TextGrading',
	emits: ['flip', 'grade', 'moderate'],
	components: { PulseIcon, ModerationControls, PulseSegmented },
	props: {
		results: { type: Object, required: true },
		// read-only: same look, but without the grading buttons — this way
		// ResultsView (display) and the presentation share ONE free-text building block (§5).
		readonly: { type: Boolean, default: false },
		// Without the answer key: only hides "Accepted:". For grading
		// the self-paced quiz while it is open — the laptop is often connected to the
		// projector, and the list there would give away the solution.
		keyless: { type: Boolean, default: false },
		// A grading request is running: both buttons off, no double tap.
		busy: { type: Boolean, default: false },
		// Hide/show buttons per answer (desk of a moderated room).
		moderatable: { type: Boolean, default: false },
		// Show the AI grading suggestion of each open answer (a.ai, desk only).
		aiSuggest: { type: Boolean, default: false },
		// The live desk: the block head "Grade answers" with its counts and the slot "actions".
		desk: { type: Boolean, default: false },
		// The results page: a notice how many answers wait for a grade and the
		// word "open" at each open row (grading afterwards is a task there).
		summary: { type: Boolean, default: false },
		// A quiz: the notice adds that a grade also counts for the leaderboard.
		quiz: { type: Boolean, default: false },
	},
	data() {
		// Held-back answers the moderator chose to look at (F13), by answer key.
		// The desk keys this component per question, so it starts covered again.
		return { peeked: {} }
	},
	computed: {
		acceptedList() {
			return (this.results && this.results.accepted) || []
		},
		// Public tallies carry the 100 most frequent answer groups
		// (lib/Service/PublicPayload.php), answersTotal counts all of them. The
		// moderator's tally is complete and has no answersTotal.
		distinctCount() {
			return Math.max(this.results.answersTotal || 0, this.results.answers.length)
		},
		moreCount() {
			return this.distinctCount - this.results.answers.length
		},
		// Held back by the AI first: that is what needs a decision (F13).
		rows() {
			const list = this.results.answers || []
			if (!this.moderatable) return list
			return [...list.filter((a) => a.mod === 'held'), ...list.filter((a) => a.mod !== 'held')]
		},
		openCount() {
			return (this.results.answers || []).filter((a) => this.isOpen(a)).length
		},
		gradeOptions() {
			return [
				{ value: true, label: t('pulse', 'Correct'), icon: 'check', tone: 'ok' },
				{ value: false, label: t('pulse', 'Wrong'), icon: 'close', tone: 'no' },
			]
		},
	},
	methods: {
		isOpen(a) {
			return a.status !== 'accepted' && a.status !== 'rejected'
		},
		isHeld(a) {
			return this.moderatable && !this.readonly && a.mod === 'held'
		},
		covered(a) {
			return this.isHeld(a) && !this.peeked[a.norm]
		},
		// The answer as buttons name it: covered, a neutral name instead of the text.
		shownName(a) {
			return this.covered(a) ? t('pulse', 'the held-back answer') : a.sample
		},
		suggestionLabel(a) {
			return a.ai ? t('pulse', 'Suggestion: correct') : t('pulse', 'Suggestion: wrong')
		},
		// Show a held-back answer; the button goes away, so the focus stays on its row.
		peek(a, ev) {
			const row = ev && ev.currentTarget && ev.currentTarget.closest ? ev.currentTarget.closest('li') : null
			this.peeked = { ...this.peeked, [a.norm]: true }
			if (row) this.$nextTick(() => row.focus({ preventScroll: true }))
		},
		// accepted -> Correct, rejected -> Wrong, open -> nothing chosen yet
		// The filter state of an answer in words, under its text (the eye carries it as a shape).
		modNote(state) {
			return {
				pending: t('pulse', 'Checking …'),
				held: t('pulse', 'AI flagged'),
				hidden: t('pulse', 'Hidden'),
			}[state] || ''
		},
		gradeValue(status) {
			return status === 'accepted' ? true : status === 'rejected' ? false : null
		},
	},
}
</script>

<style scoped>
/* em -> scales with the container font-size (phone/moderator small, projector large). */
.text-grading { width: 100%; font-size: inherit; container-type: inline-size; }
.tg-accepted { display: flex; flex-wrap: wrap; align-items: center; gap: 0.5em; margin-bottom: 0.7em; }
.tg-accepted-label { font-size: 0.85em; color: var(--pulse-text-2); }
.tg-chip { font-size: 0.85em; }
.tg-head { display: flex; flex-wrap: wrap; align-items: center; gap: 0.4em 0.75em; margin: 0 0 0.6em; }
.tg-title { margin: 0; font-size: 1em; }
.tg-meta { font-size: 0.85em; color: var(--pulse-text-2); }
.tg-head-end { margin-inline-start: auto; min-width: 0; }
.tg-task { margin: 0 0 0.8em; }
.tg-task strong { display: block; }
.tg-open { font-size: 0.8em; font-weight: 600; color: var(--pulse-warning); white-space: nowrap; }
.tg-covered { font-style: italic; color: var(--pulse-text-2); }
.tg-peek { flex: 0 0 auto; }
.tg-row:focus-visible { outline: 2px solid var(--pulse-primary); outline-offset: -2px; }
.tg-help { margin-top: 0.6em; font-size: 0.85em; }
.tg-help-sum { cursor: pointer; color: var(--pulse-text-2); min-height: 32px; display: inline-flex; align-items: center; }
.tg-help-sum:focus-visible { outline: 2px solid var(--pulse-primary); outline-offset: 2px; border-radius: var(--pulse-r-el); }
.tg-help-txt { margin: 0.3em 0 0; max-width: 60ch; }
@media (max-width: 759px) { .tg-help-sum { min-height: 44px; } }
.tg-list { list-style: none; margin: 0; padding: 0; }
/* One row per answer (E9): count · text · (AI) · Correct/Wrong · eye. Where the list
   is narrow (the desk's side panel, a phone) the actions take a second line —
   never more; from 560 px of list width everything stands in one line. */
.tg-row { display: flex; flex-wrap: wrap; align-items: center; gap: 0.75em; padding: 0.5em 0.25em; border-bottom: 1px solid var(--pulse-border); }
.tg-list.is-acting .tg-row { display: grid; grid-template-columns: 3.2em minmax(0, 1fr); column-gap: 0.75em; row-gap: 0.4em; }
.tg-list.is-acting .tg-row > .tg-actions { grid-column: 2; justify-self: start; flex-wrap: wrap; }
@container (min-width: 560px) {
	.tg-list.is-acting .tg-row { display: flex; flex-wrap: nowrap; }
	.tg-list.is-acting .tg-row > .tg-actions { margin-inline-start: auto; }
}
.tg-count { flex: 0 0 auto; min-width: 3ch; text-align: right; color: var(--pulse-text-2); font-variant-numeric: tabular-nums; font-weight: 700; }
.tg-text { flex: 1 1 auto; min-width: 0; font-weight: 600; overflow-wrap: anywhere; }
.tg-row.is-accepted .tg-text { color: var(--pulse-success); }
.tg-row.is-rejected .tg-text { text-decoration: line-through; opacity: 0.6; }
.tg-row.mod-hidden .tg-text { font-style: italic; color: var(--pulse-text-2); }
.tg-note { display: block; font-size: 0.8em; font-weight: 400; font-style: normal; color: var(--pulse-text-2); }
.tg-note.is-held { color: var(--pulse-warning); font-weight: 600; }
.tg-row.mod-held { background: var(--pulse-warning-soft); }
.tg-ai {
	appearance: none; flex: 0 0 auto; display: inline-flex; align-items: center; gap: 0.3em;
	min-height: 44px; padding: 0 0.7em; border-radius: var(--pulse-r-el); cursor: pointer;
	font-size: 0.85em; font-weight: 700; border: 2px dashed currentColor; background: var(--pulse-bg);
}
.tg-ai.is-right { color: var(--pulse-success); }
.tg-ai.is-wrong { color: var(--pulse-error); }
.tg-ai:focus-visible { outline: 2px solid var(--pulse-primary); outline-offset: 2px; }
.tg-ai:disabled { opacity: 0.55; cursor: default; }
.tg-actions { flex: 0 0 auto; display: flex; align-items: center; gap: 0.5em; }
.tg-grade { font-size: 0.9em; }
/* read-only status badge */
.tg-status { flex: 0 0 auto; display: inline-flex; align-items: center; gap: 0.25em; font-weight: 800; font-size: 0.85em; }
.tg-status.is-accepted { color: var(--pulse-success); }
.tg-status.is-rejected { color: var(--pulse-error); }
.tg-status.is-open { color: var(--pulse-text-2); }
.tg-empty, .tg-total, .tg-more { color: var(--pulse-text-2); font-size: 0.85em; }
.tg-more { margin: 0.5em 0 0; padding-inline-start: 0.25em; }
.tg-total { margin-top: 0.8em; text-align: right; }
</style>
