<!--
  - SPDX-FileCopyrightText: 2026 hotochan123
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="rx-bar" role="group" :aria-label="t('pulse', 'Reactions')" :data-compact="compact ? '' : null">
		<!-- Too narrow for six 44 px buttons in a row (zoom 200 %): one button opens them,
		     so the bar does not take the height of the running question. -->
		<button v-if="compact" type="button" class="rx-toggle" :aria-expanded="open ? 'true' : 'false'" aria-controls="rx-row" @click="open = !open">
			<span aria-hidden="true">{{ open ? '✕' : '❤️' }}</span> {{ t('pulse', 'Reactions') }}
		</button>
		<div v-show="!compact || open" id="rx-row" class="rx-row">
			<button v-for="r in reactions" :key="r.kind" type="button" class="rx-btn"
				:class="{ 'is-pop': popped[r.kind], 'is-on': on[r.kind] }" :data-kind="r.kind" :disabled="blocked"
				:aria-pressed="on[r.kind] ? 'true' : 'false'"
				:aria-label="label(r.kind)" :title="label(r.kind)" @click="send(r.kind)">
				<span class="rx-emoji" aria-hidden="true">{{ r.emoji }}</span>
				<span v-if="r.kind === 'slower' && !compact" class="rx-cap" aria-hidden="true">{{ t('pulse', 'Slower') }}</span>
			</button>
		</div>
		<p v-if="blocked" class="rx-note" role="status">{{ t('pulse', 'Slow down a little.') }}</p>
	</div>
</template>

<script>
/*
 * The phone's bar of live reactions: six fixed buttons that work like a
 * like. A tap switches the kind on, a second tap takes it back; the button
 * shows the new state at once. Taps go out one after the other
 * (POST /s/{code}/react with the state the button shows, { kind, on }), the
 * next only after the answer to the one before, so the server sees them in
 * the order of the taps; once no tap waits, the server's answer (the phone's
 * pressed kinds) is what the bar shows. On load the bar reads the phone's
 * own pressed kinds (GET /s/{code}/react). The server allows 10 taps per
 * phone in 10 s; a 429 locks the bar for 5 s.
 */
import axios from '@nextcloud/axios'
import { publicApi } from '../util/routes.js'
import { t } from '../util/l10n.js'
import { REACTIONS } from '../util/reactions.js'

const BLOCK_MS = 5000
const POP_MS = 350
// six 44 px buttons and their gaps
const ROW_PX = 6 * 44 + 5 * 4

export default {
	name: 'ReactionBar',
	props: {
		code: { type: String, required: true },
	},
	data() {
		return {
			reactions: REACTIONS,
			blocked: false,
			popped: {},
			// what the buttons show
			on: {},
			// the taps not sent yet, in order: { kind, on }
			queue: [],
			sending: false,
			tapped: false,
			// the pressed kinds the server answered last
			known: [],
			blockTimer: null,
			compact: false,
			open: false,
		}
	},
	mounted() {
		this.load()
		this.measure()
		window.addEventListener('resize', this.measure)
	},
	beforeUnmount() {
		clearTimeout(this.blockTimer)
		window.removeEventListener('resize', this.measure)
	},
	methods: {
		t,
		measure() {
			const w = this.$el ? this.$el.clientWidth : 0
			this.compact = w > 0 && w < ROW_PX
			if (!this.compact) this.open = false
		},
		label(kind) {
			return {
				heart: t('pulse', 'Love it'),
				like: t('pulse', 'Like'),
				question: t('pulse', 'Question'),
				slower: t('pulse', 'Slower please'),
				laugh: t('pulse', 'Funny'),
				clap: t('pulse', 'Applause'),
			}[kind]
		},
		/** The phone's pressed kinds from a server answer; anything else changes nothing. */
		apply(pressed) {
			if (!Array.isArray(pressed)) return
			this.on = Object.fromEntries(REACTIONS.filter(r => pressed.includes(r.kind)).map(r => [r.kind, true]))
		},
		load() {
			axios.get(publicApi(this.code, '/react')).then((res) => {
				// a tap since then knows better: its answer brings the state
				if (!this.tapped && res && res.data && Array.isArray(res.data.pressed)) {
					this.known = res.data.pressed
					this.apply(this.known)
				}
			}).catch(() => {
				// none shown pressed; the next tap answers with the state
			})
		},
		send(kind) {
			if (this.blocked) return
			this.tapped = true
			const on = !this.on[kind]
			this.on[kind] = on
			this.popped[kind] = true
			setTimeout(() => { this.popped[kind] = false }, POP_MS)
			this.queue.push({ kind, on })
			this.flush()
		},
		/** Send the waiting taps one after the other. */
		flush() {
			if (this.sending || this.queue.length === 0) return
			const tap = this.queue.shift()
			this.sending = true
			axios.post(publicApi(this.code, '/react'), tap).then((res) => {
				this.sending = false
				if (res && res.data && Array.isArray(res.data.pressed)) this.known = res.data.pressed
				// with taps still waiting the buttons keep showing them
				if (this.queue.length === 0) this.apply(this.known)
				this.flush()
			}).catch((e) => {
				this.sending = false
				// the waiting taps are dropped with it: back to the last state the
				// server answered, then read it again
				this.queue = []
				this.apply(this.known)
				if (e && e.response && e.response.status === 429) this.block()
				this.tapped = false
				this.load()
			})
		},
		block() {
			this.blocked = true
			clearTimeout(this.blockTimer)
			this.blockTimer = setTimeout(() => { this.blocked = false }, BLOCK_MS)
		},
	},
}
</script>

<style scoped>
.rx-bar {
	flex: none; margin-top: auto;
	padding: 8px 0;
	padding-bottom: max(8px, env(safe-area-inset-bottom, 0px));
	background: var(--pulse-bg);
	min-width: 0;
}
/* six side by side on a phone; at 200 % zoom (or below 284 px) they wrap into a second row */
.rx-row { display: flex; flex-wrap: wrap; justify-content: center; gap: 4px; }
.rx-btn {
	flex: 1 0 44px; min-width: 44px; max-width: 64px; min-height: 48px; margin: 0; padding: 2px 0;
	box-sizing: border-box;
	display: flex; flex-direction: column; align-items: center; justify-content: center;
	border: 2px solid var(--pulse-border); border-radius: var(--pulse-r-card);
	background: var(--pulse-bg); color: var(--pulse-text);
	cursor: pointer; touch-action: manipulation; -webkit-tap-highlight-color: transparent;
	transition: transform 0.15s ease, background-color 0.15s ease;
}
.rx-toggle {
	display: flex; align-items: center; justify-content: center; gap: 6px;
	width: 100%; min-height: 44px; margin: 0; padding: 0 12px; box-sizing: border-box;
	border: 2px solid var(--pulse-border); border-radius: var(--pulse-r-pill);
	background: var(--pulse-bg); color: var(--pulse-text); font: inherit; font-weight: 700;
	cursor: pointer; touch-action: manipulation;
}
.rx-toggle:focus-visible { outline: 3px solid var(--pulse-primary); outline-offset: 2px; }
.rx-bar[data-compact] .rx-row { margin-top: 6px; }
.rx-btn:focus-visible { outline: 3px solid var(--pulse-primary); outline-offset: 2px; }
.rx-btn:disabled { opacity: 0.45; cursor: default; }
.rx-btn.is-pop { transform: scale(1.18); background: var(--pulse-hover); }
/* pressed: own reaction, like a like (border colour and weight, not colour alone) */
.rx-btn.is-on { border-color: var(--pulse-primary); border-width: 3px; background: var(--pulse-primary-soft); }
.rx-btn.is-on.is-pop { background: var(--pulse-primary-soft); }
.rx-emoji { font-size: 24px; line-height: 1.1; }
.rx-cap { font-size: 10px; line-height: 1.1; font-weight: 700; color: var(--pulse-text-2); max-width: 100%; overflow-wrap: anywhere; }
.rx-note { margin: 6px 0 0; font-size: var(--t-sm); font-weight: 600; color: var(--pulse-text-2); text-align: center; }
@media (prefers-reduced-motion: reduce) {
	.rx-btn { transition: none; }
	.rx-btn.is-pop { transform: none; }
}
</style>
