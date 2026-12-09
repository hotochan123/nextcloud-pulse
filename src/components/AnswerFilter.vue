<!--
  - SPDX-FileCopyrightText: 2026 hotochan123
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="answer-filter">
		<div class="af-bar">
			<h3 class="af-head">{{ t('pulse', 'Words on the projector') }}</h3>
			<span class="af-meta">{{ n('pulse', '%n word', '%n words', shownWords) }} · {{ n('pulse', '%n mention', '%n mentions', shownMentions) }}</span>
		</div>
		<!-- Held back by the AI first, covered until "View" (F13): the laptop may be mirrored. -->
		<ul v-if="rows.length" class="af-list">
			<li v-for="it in rows" :key="it.key" class="af-row" :class="'is-' + it.state" :tabindex="isHeld(it) ? -1 : undefined">
				<span class="af-count">{{ it.count }}×</span>
				<span v-if="covered(it)" class="af-text af-covered">{{ t('pulse', 'Held back by the AI') }}<small class="af-note">{{ t('pulse', 'Content hidden in case your screen is mirrored') }}</small></span>
				<span v-else class="af-text">{{ it.label }}<small v-if="isHeld(it)" class="af-note">{{ t('pulse', 'Only visible here, not on the projector') }}</small></span>
				<button v-if="covered(it)" type="button" class="pulse-btn is-tertiary is-sm af-peek" @click="peek(it, $event)"><PulseIcon name="eye" size="1em" /> {{ t('pulse', 'View') }}</button>
				<ModerationControls v-if="!readonly" :state="it.state" :label="covered(it) ? t('pulse', 'the held-back answer') : it.label" :busy="busy" @moderate="(a) => $emit('moderate', it.label, a)" />
			</li>
		</ul>
		<p v-else class="af-empty">{{ t('pulse', 'No answers yet.') }}</p>
		<p v-if="!readonly" class="af-hint">{{ t('pulse', 'Hide a word and it leaves the projector and the word cloud; it stays in the CSV, marked.') }}</p>
	</div>
</template>

<script>
// Word cloud on the desk: the word list is the desk's view of the cloud (the
// preview shows the cloud itself), every word with its filter state. Never projected.
import ModerationControls from './ModerationControls.vue'
import PulseIcon from './ui/PulseIcon.vue'
import { t } from '../util/l10n.js'

export default {
	name: 'AnswerFilter',
	components: { ModerationControls, PulseIcon },
	props: {
		// results.moderation.items of the moderator results ({key, label, count, state})
		items: { type: Array, required: true },
		busy: { type: Boolean, default: false },
		// Without the filter (no moderation block): the list only, no buttons.
		readonly: { type: Boolean, default: false },
	},
	emits: ['moderate'],
	data() {
		// Held-back words the moderator chose to look at; the desk keys this per question.
		return { peeked: {} }
	},
	computed: {
		rows() {
			return [...this.items.filter((it) => it.state === 'held'), ...this.items.filter((it) => it.state !== 'held')]
		},
		// What the projector shows: neither hidden nor held back.
		visible() {
			return this.items.filter((it) => it.state !== 'hidden' && it.state !== 'held')
		},
		shownWords() {
			return this.visible.length
		},
		shownMentions() {
			return this.visible.reduce((sum, it) => sum + (it.count || 0), 0)
		},
	},
	methods: {
		t,
		isHeld(it) {
			return !this.readonly && it.state === 'held'
		},
		covered(it) {
			return this.isHeld(it) && !this.peeked[it.key]
		},
		peek(it, ev) {
			const row = ev && ev.currentTarget && ev.currentTarget.closest ? ev.currentTarget.closest('li') : null
			this.peeked = { ...this.peeked, [it.key]: true }
			if (row) this.$nextTick(() => row.focus({ preventScroll: true }))
		},
	},
}
</script>

<style scoped>
.af-bar { display: flex; flex-wrap: wrap; align-items: baseline; gap: 0.3em 0.75em; margin: 0 0 0.5em; }
.af-head { font-size: 1em; margin: 0; }
.af-meta { font-size: 0.85em; color: var(--pulse-text-2); }
.af-hint { font-size: 0.85em; color: var(--pulse-text-2); margin: 0.6em 0 0; }
.af-list { list-style: none; margin: 0; padding: 0; }
.af-row { display: flex; flex-wrap: wrap; align-items: center; gap: 0.5em 0.75em; padding: 0.4em 0.25em; border-bottom: 1px solid var(--pulse-border); }
.af-row:focus-visible { outline: 2px solid var(--pulse-primary); outline-offset: -2px; }
.af-count { flex: 0 0 auto; min-width: 3ch; text-align: right; color: var(--pulse-text-2); font-variant-numeric: tabular-nums; font-weight: 700; }
/* a word keeps a readable width; the buttons move to the next line in a narrow panel */
.af-text { flex: 1 1 8em; min-width: 6em; font-weight: 600; overflow-wrap: anywhere; }
.af-covered { font-style: italic; color: var(--pulse-text-2); }
.af-note { display: block; font-size: 0.8em; font-weight: 400; font-style: normal; color: var(--pulse-warning); }
.af-row.is-hidden .af-text { text-decoration: line-through; opacity: 0.6; }
.af-row.is-held { background: var(--pulse-warning-soft); }
.af-empty { color: var(--pulse-text-2); font-size: 0.85em; }
</style>
