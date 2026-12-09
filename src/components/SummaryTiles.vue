<!--
  - SPDX-FileCopyrightText: 2026 hotochan123
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="sum-tiles">
		<div class="pulse-tile sum-tile-people">
			<span class="pulse-tile-k">{{ t('pulse', 'Participants') }}</span>
			<span class="pulse-tile-v">{{ participants === null ? '–' : participants }}</span>
			<span v-if="participants === 0" class="pulse-tile-s">{{ t('pulse', 'no round yet') }}</span>
		</div>
		<div class="pulse-tile sum-tile-content">
			<span class="pulse-tile-k">{{ t('pulse', 'Content') }}</span>
			<span class="pulse-tile-v">{{ questions }}</span>
			<span class="pulse-tile-s">{{ contentLine }}</span>
		</div>
		<div v-if="quiz" class="pulse-tile sum-tile-top">
			<span class="pulse-tile-k">{{ t('pulse', 'First place') }}</span>
			<span class="pulse-tile-v">{{ top ? top.score.toLocaleString() : '–' }}</span>
			<span v-if="top" class="pulse-tile-s sum-tile-names" :title="top.names.join(' · ')">{{ topLine }}</span>
		</div>
		<div v-else class="pulse-tile sum-tile-top">
			<span class="pulse-tile-k">{{ t('pulse', 'Most chosen') }}</span>
			<span class="pulse-tile-v sum-tile-label" :title="most ? most.label : null" dir="auto">{{ most ? most.label : '–' }}</span>
			<span v-if="most" class="pulse-tile-s">{{ t('pulse', 'Question {number}', { number: most.question }) }} · {{ n('pulse', '%n vote', '%n votes', most.count) }}</span>
		</div>
		<!-- Only when something waits: shape (warning symbol) and word, never colour alone. -->
		<div v-if="grade.count > 0" class="pulse-tile is-task sum-tile-task">
			<span class="pulse-tile-k"><PulseIcon name="warning" size="1em" /> {{ t('pulse', 'To be graded') }}</span>
			<span class="pulse-tile-v">{{ grade.count }}</span>
			<span class="pulse-tile-s">{{ t('pulse', 'Free-text answers') }} · <a :href="'#' + anchor(grade.first)" class="sum-tile-jump" @click.prevent="$emit('jump', grade.first)">{{ t('pulse', 'Question {number}', { number: grade.first + 1 }) }}</a></span>
		</div>
	</div>
</template>

<script>
/*
 * The tiles on top of the summary (D15): participants, content, first place
 * (a poll: the most chosen answer) and, only while answers wait for a grade,
 * "To be graded" with a jump to the first question concerned. The numbers
 * come from util/summary-overview.js; a missing one shows "–".
 *
 * Emits `jump` with the index of the question to go to.
 */
import { t, n } from '../util/l10n.js'
import { firstPlace, mostChosen, toGrade } from '../util/summary-overview.js'
import PulseIcon from './ui/PulseIcon.vue'

const NAMES = 3

export default {
	name: 'SummaryTiles',
	components: { PulseIcon },
	props: {
		summary: { type: Array, default: () => [] },
		// /summary/overview, or null while it is missing
		overview: { type: Object, default: null },
		board: { type: Array, default: () => [] },
		quiz: { type: Boolean, default: false },
		anchor: { type: Function, required: true },
	},
	emits: ['jump'],
	computed: {
		participants() {
			return this.overview && typeof this.overview.participants === 'number' ? this.overview.participants : null
		},
		questions() {
			return this.summary.length
		},
		contentLine() {
			const q = n('pulse', '%n question', '%n questions', this.questions)
			const slides = this.overview && this.overview.slides > 0 ? this.overview.slides : 0
			return slides ? q + ' · ' + n('pulse', 'plus %n slide', 'plus %n slides', slides) : q
		},
		top() {
			return firstPlace(this.board)
		},
		topLine() {
			const names = this.top.names
			let line = names.slice(0, NAMES).join(' · ')
			if (names.length > NAMES) line += ' · ' + t('pulse', '+{count} more', { count: names.length - NAMES })
			if (names.length > 1) line += ' · ' + t('pulse', '{count} tied', { count: names.length })
			return line
		},
		most() {
			return mostChosen(this.summary)
		},
		grade() {
			return toGrade(this.summary)
		},
	},
	methods: { t, n },
}
</script>

<style scoped>
.sum-tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px; margin: 0 0 24px; }
.pulse-tile { display: flex; flex-direction: column; gap: 4px; min-width: 0; padding: 14px 16px; border: 1px solid var(--pulse-border); border-radius: var(--pulse-r-card); background: var(--pulse-bg); }
.pulse-tile-k { font-size: 13px; color: var(--pulse-text-2); display: inline-flex; align-items: center; gap: 6px; }
.pulse-tile-v { font-size: 28px; font-weight: 700; line-height: 1.15; color: var(--pulse-text); font-variant-numeric: tabular-nums; }
.pulse-tile-s { font-size: 13px; color: var(--pulse-text-2); overflow-wrap: anywhere; }
.sum-tile-label, .sum-tile-names { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.sum-tile-label { font-size: 22px; }
.pulse-tile.is-task { border-color: var(--pulse-warning); border-width: 2px; padding: 13px 15px; }
.pulse-tile.is-task .pulse-tile-k { color: var(--pulse-text); font-weight: 600; }
.pulse-tile.is-task .pulse-tile-k :deep(svg) { color: var(--pulse-warning); }
.sum-tile-jump { color: var(--pulse-primary); text-decoration: underline; }
@media (max-width: 759px) {
	.sum-tiles { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; }
	.pulse-tile { padding: 10px 12px; }
	.pulse-tile.is-task { padding: 9px 11px; }
	.pulse-tile-v { font-size: 22px; }
	.sum-tile-label { font-size: 18px; }
	.sum-tile-jump { display: inline-block; min-height: 44px; line-height: 44px; }
}
</style>
