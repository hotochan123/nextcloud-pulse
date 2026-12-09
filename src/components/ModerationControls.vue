<!--
  - SPDX-FileCopyrightText: 2026 hotochan123
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<span class="mod-ctl" :class="{ 'is-compact': compact }">
		<!-- compact: the row says the state in words under its text (TextGrading) -->
		<span v-if="!compact && state === 'pending'" class="pulse-chip mod-ctl-chip">{{ t('pulse', 'Checking …') }}</span>
		<span v-else-if="!compact && state === 'held'" class="pulse-chip is-warning mod-ctl-chip"><PulseIcon name="flag" size="1em" /> {{ t('pulse', 'AI flagged') }}</span>
		<span v-else-if="!compact && state === 'hidden'" class="pulse-chip mod-ctl-chip is-off"><PulseIcon name="eye" size="1em" /> {{ t('pulse', 'Hidden') }}</span>
		<template v-if="compact">
			<!-- Held by the AI: confirming "keep it off the projector" stays a word button. -->
			<button v-if="state === 'held'"
				class="pulse-btn is-secondary is-sm mod-ctl-btn"
				:disabled="busy"
				:aria-label="t('pulse', 'Hide “{answer}” from the projector', { answer: label })"
				@click="$emit('moderate', 'hide')">
				{{ t('pulse', 'Hide') }}
			</button>
			<!-- One symbol in the row (E9): pressed = not on the projector. -->
			<button class="pulse-btn is-tertiary is-icon is-sm mod-ctl-eye"
				:aria-pressed="offProjector ? 'true' : 'false'"
				:disabled="busy || state === 'pending'"
				:title="offProjector ? t('pulse', 'Show') : t('pulse', 'Hide')"
				:aria-label="offProjector ? t('pulse', 'Show: {answer}', { answer: label }) : t('pulse', 'Hide: {answer}', { answer: label })"
				@click="$emit('moderate', offProjector ? 'show' : 'hide')">
				<PulseIcon :name="offProjector ? 'eye' : 'eye-off'" size="1.15em" />
			</button>
		</template>
		<template v-else>
			<!-- Never filled: the desk has one filled button, its main action (E14). -->
			<button v-for="a in actions"
				:key="a"
				class="pulse-btn is-sm is-secondary mod-ctl-btn"
				:disabled="busy"
				:aria-label="a === 'hide' ? t('pulse', 'Hide “{answer}” from the projector', { answer: label }) : t('pulse', 'Show “{answer}” on the projector', { answer: label })"
				@click="$emit('moderate', a)">
				{{ a === 'hide' ? t('pulse', 'Hide') : t('pulse', 'Show') }}
			</button>
		</template>
	</span>
</template>

<script>
// One answer's filter state and its buttons (desk only, never projected):
// free text in TextGrading (compact: one eye symbol in the row), word cloud in AnswerFilter.
import PulseIcon from './ui/PulseIcon.vue'
import { moderationActions, onProjector } from '../util/moderation.js'

export default {
	name: 'ModerationControls',
	components: { PulseIcon },
	props: {
		state: { type: String, default: 'visible' },
		label: { type: String, default: '' },
		busy: { type: Boolean, default: false },
		compact: { type: Boolean, default: false },
	},
	emits: ['moderate'],
	computed: {
		actions() {
			const { state } = this
			return moderationActions(state)
		},
		offProjector() {
			return !onProjector(this.state)
		},
	},
}
</script>

<style scoped>
.mod-ctl { flex: 0 0 auto; margin-inline-start: auto; display: inline-flex; align-items: center; gap: 0.4em; flex-wrap: wrap; justify-content: flex-end; }
.mod-ctl.is-compact { flex-wrap: nowrap; margin-inline-start: 0; }
.mod-ctl-chip { font-size: 0.8em; }
.mod-ctl-chip.is-off { opacity: 0.8; }
/* 44 px targets for a finger or the S Pen on the tablet desk */
.mod-ctl-btn { min-height: 44px; min-width: 64px; }
.mod-ctl-eye { min-width: 44px; min-height: 44px; }
</style>
