<!--
  - SPDX-FileCopyrightText: 2026 hotochan123
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div v-if="hints.length" class="rx-hints">
		<p v-for="h in hints" :key="h.kind" class="pulse-notice is-warn rx-hint" role="status" :data-kind="h.kind">
			<span class="rx-hint-emoji" aria-hidden="true">{{ emoji(h.kind) }}</span>
			<span class="rx-hint-text">{{ text(h) }}</span>
			<button type="button" class="pulse-btn is-secondary is-sm rx-hint-ok" :aria-label="t('pulse', 'OK, hide this hint')" @click="$emit('ok', h)">{{ t('pulse', 'OK') }}</button>
		</p>
	</div>
</template>

<script>
/*
 * Desk only: a strip per reaction that asks the moderator for something
 * (❓ question, 🐢 slower) once five or more people hold it. The moderator
 * page decides which show (hintView); "OK" hides one until more join in.
 * Never part of the projector.
 */
import { t, n } from '../util/l10n.js'
import { REACTIONS } from '../util/reactions.js'

export default {
	name: 'ReactionHints',
	props: {
		hints: { type: Array, default: () => [] },
	},
	emits: ['ok'],
	methods: {
		t,
		emoji(kind) {
			return (REACTIONS.find((r) => r.kind === kind) || {}).emoji || ''
		},
		text(h) {
			if (h.kind === 'slower') return n('pulse', '%n person would like you to slow down', '%n people would like you to slow down', h.count)
			return n('pulse', '%n person has a question', '%n people have a question', h.count)
		},
	},
}
</script>

<style scoped>
.rx-hints { flex: 1 0 100%; display: flex; flex-direction: column; gap: 6px; min-width: 0; }
.rx-hint { margin: 0; align-items: center; color: var(--pulse-text); border-color: var(--pulse-warning); font-weight: 700; }
.rx-hint-emoji { font-size: 1.4em; line-height: 1; flex: 0 0 auto; }
.rx-hint-text { flex: 1 1 auto; min-width: 0; overflow-wrap: anywhere; }
.rx-hint-ok { flex: 0 0 auto; }
@media (pointer: coarse) {
	.rx-hint-ok { min-height: 44px; min-width: 44px; }
}
</style>
