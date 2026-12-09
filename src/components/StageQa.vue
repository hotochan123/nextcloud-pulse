<!--
  - SPDX-FileCopyrightText: 2026 hotochan123
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section class="scr-qa" :data-len="sizeClass" :aria-label="t('pulse', 'Question from the audience')">
		<p class="scr-qa-eyebrow">{{ t('pulse', 'Question from the audience') }}</p>
		<blockquote class="scr-qa-text" dir="auto">{{ qa.text }}</blockquote>
		<p class="scr-qa-foot">
			<span v-if="qa.name" class="scr-qa-name" dir="auto">{{ qa.name }}</span>
			<span class="scr-qa-votes" :aria-label="t('pulse', '{count} votes', { count: qa.votes })"><span aria-hidden="true">▲</span> {{ qa.votes }}</span>
		</p>
	</section>
</template>

<script>
/*
 * Projector: the audience question the moderator put on it. Its text (at most
 * 280 characters) sets the type size by rule: three steps by length, each in
 * units of the smaller side of the 16:9 frame, so the longest text fits the
 * 1280×720 minimum and every larger or other-shaped window alike.
 */
import { t } from '../util/l10n.js'
import { qaSizeClass } from '../util/qa.js'

export default {
	name: 'StageQa',
	props: {
		qa: { type: Object, required: true },
	},
	computed: {
		sizeClass() {
			return qaSizeClass(this.qa.text)
		},
	},
	methods: { t },
}
</script>

<style scoped>
.scr-qa {
	/* 1 unit = 1 % of the width of the largest 16:9 box that fits the window */
	--u: min(1vw, 1.7778vh);
	/* the page grid has rows for head, stage and meta while a question runs: span them all */
	grid-row: 1 / -1; grid-column: 1 / -1;
	margin: auto; align-self: center; justify-self: center;
	width: 100%; max-width: 92vw; min-width: 0; min-height: 0;
	max-height: 100%; overflow: hidden;
	display: flex; flex-direction: column; gap: calc(2 * var(--u));
	box-sizing: border-box; padding: calc(2 * var(--u)) calc(4 * var(--u));
	border-radius: var(--pulse-r-card); background: var(--pulse-bar-track);
}
.scr-qa-eyebrow {
	margin: 0; color: var(--pulse-primary); font-weight: 800; letter-spacing: 0.12em; text-transform: uppercase;
	font-size: calc(1.6 * var(--u));
}
.scr-qa-text {
	margin: 0; font-weight: 800; line-height: 1.2; overflow-wrap: anywhere; text-wrap: balance;
	padding-bottom: 0.12em;
	font-size: calc(4.6 * var(--u));
}
.scr-qa[data-len="m"] .scr-qa-text { font-size: calc(3.5 * var(--u)); }
.scr-qa[data-len="l"] .scr-qa-text { font-size: calc(2.7 * var(--u)); }
.scr-qa-foot {
	margin: 0; display: flex; align-items: center; justify-content: space-between; gap: calc(2 * var(--u));
	font-size: calc(2 * var(--u)); color: var(--pulse-text-2); min-width: 0;
}
.scr-qa-name { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.scr-qa-votes { margin-left: auto; font-weight: 800; color: var(--pulse-text); font-variant-numeric: tabular-nums; white-space: nowrap; }
</style>
