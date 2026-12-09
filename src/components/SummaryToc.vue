<!--
  - SPDX-FileCopyrightText: 2026 hotochan123
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<nav class="pulse-toc" :aria-label="t('pulse', 'Jump to …')">
		<ol class="pulse-toc-list">
			<li>
				<a :href="'#' + anchor('overview')" class="pulse-toc-link" @click.prevent="$emit('jump', 'overview')">
					<span class="pulse-toc-n" /><span class="pulse-toc-t">{{ t('pulse', 'Overview') }}</span><span class="pulse-toc-r" />
				</a>
			</li>
			<li v-if="quiz">
				<a :href="'#' + anchor('board')" class="pulse-toc-link" @click.prevent="$emit('jump', 'board')">
					<span class="pulse-toc-n" /><span class="pulse-toc-t">{{ t('pulse', 'Leaderboard') }}</span><span class="pulse-toc-r" />
				</a>
			</li>
			<li v-for="(item, i) in summary" :key="item.poll.id">
				<a :href="'#' + anchor(i)" class="pulse-toc-link pulse-toc-q" :title="item.poll.question" @click.prevent="$emit('jump', i)">
					<span class="pulse-toc-n">{{ i + 1 }}</span>
					<span class="pulse-toc-t" dir="auto">{{ label(item.poll.question) }}</span>
					<span class="pulse-toc-r" :class="{ 'is-task': rates[i].kind === 'open' }" :aria-label="rateLabel(rates[i])">{{ rateText(rates[i]) }}</span>
				</a>
			</li>
		</ol>
	</nav>
</template>

<script>
/*
 * Jump marks of the summary (D16): overview, leaderboard (quiz) and every
 * question with its share of full marks ("–" without one, "n open" while
 * free-text answers wait). The parent places it as a sticky column from
 * 1000 px and inside a <details> below; it does the scrolling (`jump` with
 * 'overview', 'board' or the question's index).
 */
import { t } from '../util/l10n.js'
import { questionRate, tocLabel } from '../util/summary-overview.js'

export default {
	name: 'SummaryToc',
	props: {
		summary: { type: Array, default: () => [] },
		quiz: { type: Boolean, default: false },
		anchor: { type: Function, required: true },
	},
	emits: ['jump'],
	computed: {
		rates() {
			return this.summary.map((item) => questionRate(item.results))
		},
	},
	methods: {
		t,
		label: tocLabel,
		rateText(r) {
			if (r.kind === 'open') return t('pulse', '{count} open', { count: r.count })
			if (r.kind === 'percent') return r.percent + ' %'
			return '–'
		},
		rateLabel(r) {
			if (r.kind === 'open') return t('pulse', '{count} open', { count: r.count })
			if (r.kind === 'percent') return t('pulse', '{percent} % fully correct', { percent: r.percent })
			return t('pulse', 'no value')
		},
	},
}
</script>

<style scoped>
.pulse-toc-list { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 2px; }
.pulse-toc-link { display: grid; grid-template-columns: 2ch minmax(0, 1fr) auto; gap: 8px; align-items: center; min-height: 36px; padding: 4px 8px; border-radius: var(--pulse-r-el); color: var(--pulse-text); text-decoration: none; font-size: 14px; }
.pulse-toc-link:hover { background: var(--pulse-hover); }
.pulse-toc-link:focus-visible { outline: 2px solid var(--pulse-primary); outline-offset: 1px; }
.pulse-toc-n { color: var(--pulse-text-2); font-variant-numeric: tabular-nums; text-align: end; }
.pulse-toc-t { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.pulse-toc-r { color: var(--pulse-text-2); font-variant-numeric: tabular-nums; white-space: nowrap; font-size: 13px; }
.pulse-toc-r.is-task { color: var(--pulse-text); font-weight: 600; padding: 0 6px; border: 1px solid var(--pulse-warning); border-radius: var(--pulse-r-pill); }
@media (max-width: 759px) {
	.pulse-toc-link { min-height: 44px; }
}
</style>
