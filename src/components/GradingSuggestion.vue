<!--
  - SPDX-FileCopyrightText: 2026 hotochan123
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<!-- In the head of "Grade answers" (TextGrading slot): one action at a time, never filled. -->
	<div class="grading-suggestion" role="group" :aria-label="t('pulse', 'AI grading suggestion')">
		<button v-if="state === 'ready' && open > 0"
			type="button"
			class="pulse-btn is-sm is-secondary gs-btn gs-accept"
			:disabled="busy"
			@click="$emit('suggest', 'accept')">
			<PulseIcon name="check" size="1em" />
			{{ t('pulse', 'Accept all suggestions') }}
		</button>
		<button v-else
			type="button"
			class="pulse-btn is-sm is-secondary gs-btn gs-start"
			:disabled="busy || state === 'running'"
			@click="$emit('suggest', 'start')">
			<PulseIcon name="sparkle" size="1em" />
			{{ state === 'ready' || state === 'failed' ? t('pulse', 'Suggest again') : t('pulse', 'Suggest grading with AI') }}
		</button>
		<p v-if="state === 'running'" class="gs-status" role="status">{{ t('pulse', 'Checking answers …') }}</p>
		<p v-else-if="state === 'failed'" class="pulse-notice is-warn gs-status" role="status">
			<PulseIcon name="warning" size="1.1em" class="pulse-notice-ico" /><span>{{ t('pulse', 'AI grading suggestion not available right now') }}</span>
		</p>
		<p v-else-if="state === 'ready' && open > 0" class="gs-status">{{ n('pulse', 'Only the %n open answer with a suggestion is graded. Tap a suggestion to flip it.', 'Only the %n open answers with a suggestion are graded. Tap a suggestion to flip it.', open) }}</p>
		<p v-else-if="state === 'ready'" class="gs-status">{{ t('pulse', 'No open answer has a suggestion.') }}</p>
	</div>
</template>

<script>
// AI grading suggestion on the desk (never projected): ask for a proposal per
// open free-text answer and accept them all; single proposals are flipped in
// the answer list (TextGrading).
import PulseIcon from './ui/PulseIcon.vue'

export default {
	name: 'GradingSuggestion',
	components: { PulseIcon },
	props: {
		// results.moderation.grading of the moderator results
		grading: { type: Object, required: true },
		busy: { type: Boolean, default: false },
	},
	emits: ['suggest'],
	computed: {
		state() {
			return this.grading.state || 'idle'
		},
		open() {
			return this.grading.open || 0
		},
	},
}
</script>

<style scoped>
.grading-suggestion { display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-end; gap: 0.4em 0.6em; }
/* 44 px targets for a finger or the S Pen on the tablet desk */
.gs-btn { min-height: 44px; }
.gs-status { flex: 1 0 100%; margin: 0; font-size: 0.85em; color: var(--pulse-text-2); text-align: end; }
</style>
