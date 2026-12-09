<!--
  - SPDX-FileCopyrightText: 2026 hotochan123
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<aside class="present-aside deck-side" :aria-label="t('pulse', 'About the room')">
		<!-- Own room only: the results stay with whoever ran the round. -->
		<section v-if="showRound" class="deck-card deck-card--round">
			<h3 class="deck-card-h">{{ t('pulse', 'Last round') }}</h3>
			<template v-if="lastRound">
				<p class="deck-card-txt">{{ roundDay }} · {{ n('pulse', '%n participant', '%n participants', lastRound.participants) }}</p>
				<div class="deck-card-btns">
					<button type="button" class="pulse-btn is-secondary is-sm deck-card-results" @click="$emit('summary')"><PulseIcon name="poll" size="1em" /> {{ t('pulse', 'To the results') }}</button>
				</div>
			</template>
			<p v-else class="deck-card-txt deck-card-none">{{ t('pulse', 'No round yet') }}</p>
		</section>
		<section v-if="showFetch" class="deck-card deck-card--fetch">
			<h3 class="deck-card-h">{{ t('pulse', 'Get questions') }}</h3>
			<p class="deck-card-txt is-quiet">{{ t('pulse', 'New questions are added at the end of the deck.') }}</p>
			<div class="deck-card-btns">
				<button type="button" class="pulse-btn is-secondary is-sm deck-card-file" @click="$emit('import')"><PulseIcon name="upload" size="1em" /> {{ t('pulse', 'From file') }}</button>
				<button v-if="showAi" type="button" class="pulse-btn is-secondary is-sm deck-card-ai" @click="$emit('ai')"><PulseIcon name="sparkle" size="1em" /> {{ t('pulse', 'Draft with AI') }}</button>
			</div>
		</section>
		<!-- Own room only: a colleague's deck never shows the owner's code. -->
		<section v-if="showAccess" class="deck-card deck-card--access">
			<h3 class="deck-card-h">{{ t('pulse', 'Access') }}</h3>
			<p class="deck-card-txt"><span class="is-quiet">{{ t('pulse', 'Code') }}</span> <span class="deck-card-code">{{ code }}</span></p>
			<!-- The address may wrap, the code at its end never does. -->
			<a class="join-url deck-card-url" :href="joinPath" target="_blank" rel="noopener"><span class="join-url-base">{{ joinUrlBase }}</span><span class="join-url-code">{{ joinUrlCode }}</span></a>
			<div class="deck-card-btns">
				<button type="button" class="pulse-btn is-tertiary is-sm deck-card-copy" @click="$emit('copy')"><PulseIcon name="copy" size="1em" /> {{ t('pulse', 'Copy link') }}</button>
				<button v-if="canShare" type="button" class="pulse-btn is-tertiary is-sm deck-card-share" @click="$emit('share')"><PulseIcon name="share" size="1em" /> {{ t('pulse', 'Share deck') }}</button>
			</div>
			<p class="deck-card-txt is-quiet">{{ t('pulse', 'The QR code and the large code appear under “Join” while you present.') }}</p>
			<slot name="status" />
		</section>
	</aside>
</template>

<script>
/*
 * The deck's right column (owner's deck editor): "Last round", "Get
 * questions" and "Access". Presentational only; Moderator.vue decides which
 * cards show and does the actions:
 *   summary  open the results     import  questions from a deck file
 *   ai       draft with AI        copy    copy the join link
 *   share    share with colleagues
 * The slot `status` (in "Access") takes the connection line or, self-paced,
 * who is already here.
 */
import { t, n } from '../util/l10n.js'
import { fmtRoundDay } from '../util/format.js'
import PulseIcon from './ui/PulseIcon.vue'

export default {
	name: 'DeckSide',
	components: { PulseIcon },
	props: {
		showRound: { type: Boolean, default: false },
		lastRound: { type: Object, default: null },
		showFetch: { type: Boolean, default: false },
		showAi: { type: Boolean, default: false },
		showAccess: { type: Boolean, default: false },
		canShare: { type: Boolean, default: false },
		code: { type: String, default: '' },
		joinPath: { type: String, default: '' },
		joinUrlBase: { type: String, default: '' },
		joinUrlCode: { type: String, default: '' },
	},
	emits: ['summary', 'import', 'ai', 'copy', 'share'],
	computed: {
		roundDay() {
			return this.lastRound ? fmtRoundDay(this.lastRound.at) : ''
		},
	},
	methods: { t, n },
}
</script>

<style scoped>
.deck-side { display: grid; gap: 14px; align-content: start; }
.deck-card { border: 1px solid var(--pulse-border); border-radius: var(--pulse-r-card); background: var(--pulse-bg); padding: 14px 16px; display: grid; gap: 8px; min-width: 0; }
.deck-card-h { margin: 0; font-size: var(--t-body); font-weight: 700; color: var(--pulse-text); }
.deck-card-txt { margin: 0; font-size: var(--t-sm); color: var(--pulse-text); overflow-wrap: anywhere; }
.deck-card-txt.is-quiet, .is-quiet { color: var(--pulse-text-2); }
.deck-card-none { color: var(--pulse-text-2); }
.deck-card-code { font-weight: 700; letter-spacing: 0.06em; white-space: nowrap; font-variant-numeric: tabular-nums; }
.deck-card-url { font-size: var(--t-sm); font-weight: 600; color: var(--pulse-primary); overflow-wrap: anywhere; text-decoration: none; }
.deck-card-url:hover { text-decoration: underline; }
.deck-card-url .join-url-code { white-space: nowrap; }
.deck-card-btns { display: flex; flex-wrap: wrap; gap: 8px; }
@media (max-width: 759px) {
	.deck-card-btns .pulse-btn.is-sm { min-height: 44px; }
}
</style>
