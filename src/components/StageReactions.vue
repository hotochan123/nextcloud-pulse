<!--
  - SPDX-FileCopyrightText: 2026 hotochan123
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="scr-rx" aria-hidden="true">
		<span v-for="f in flying" :key="f.id" class="scr-rx-emoji" :data-kind="f.kind"
			:style="{ animationDelay: f.delay + 'ms', '--rx-x': f.x }" @animationend="drop(f.id)">{{ f.emoji }}</span>
	</div>
</template>

<script>
/*
 * Projector: live reactions rise briefly from the bottom, each at a random
 * place across the width (util/reactions.js: riseX), inside the page's side
 * padding (--scr-pad), over the stage. The layer takes no clicks. The server
 * sends the room's counts; every increase
 * lets emojis rise (util/reactions.js: risePlan). The first counts after
 * loading are only the baseline. Decoration only: aria-hidden.
 */
import { REACTIONS, risePlan, riseX } from '../util/reactions.js'

const EMOJI = Object.fromEntries(REACTIONS.map(r => [r.kind, r.emoji]))
// Fallback when animationend never comes (a hidden tab pauses animations).
const LIFE_MS = 4000

let seq = 0

export default {
	name: 'StageReactions',
	props: {
		// { heart: n, … } of the room, null = none on the projector
		counts: { type: Object, default: null },
	},
	data() {
		return {
			flying: [],
			seen: null,
			// where the emoji started last, so the next one starts elsewhere
			lastX: null,
		}
	},
	watch: {
		counts: {
			immediate: true,
			handler(next) {
				const plan = risePlan(this.seen, next, this.flying.length)
				this.seen = next ? { ...next } : null
				plan.forEach((kind, i) => {
					const id = ++seq
					const x = riseX(Math.random, this.lastX)
					this.lastX = x
					this.flying.push({ id, kind, emoji: EMOJI[kind], delay: i * 140, x })
					setTimeout(() => this.drop(id), LIFE_MS + i * 140)
				})
			},
		},
	},
	methods: {
		drop(id) {
			const i = this.flying.findIndex(f => f.id === id)
			if (i !== -1) this.flying.splice(i, 1)
		},
	},
}
</script>

<style scoped>
.scr-rx {
	/* the whole page, above the stage; clicks go through to what lies below */
	position: absolute; inset: 0; z-index: 1;
	overflow: hidden;
	pointer-events: none;
	--rx-size: calc(var(--scr-pad) - 8px);
}
.scr-rx-emoji {
	/* --rx-x in [0, 1]: from the left padding to the right one, never past the edge */
	position: absolute; bottom: 4px;
	left: calc(var(--scr-pad) + var(--rx-x, 1) * (100% - 2 * var(--scr-pad) - var(--rx-size)));
	width: var(--rx-size);
	font-size: var(--rx-size); line-height: 1; text-align: center;
	opacity: 0;
	animation: scr-rx-rise 2.5s ease-out both;
}
@keyframes scr-rx-rise {
	0% { opacity: 0; transform: scale(0.6); }
	12% { opacity: 1; transform: translateY(-6vh); }
	80% { opacity: 0.9; }
	100% { opacity: 0; transform: translateY(-60vh); }
}
@media (prefers-reduced-motion: reduce) {
	.scr-rx-emoji { animation: scr-rx-still 1.5s ease-out both; transform: none; }
	@keyframes scr-rx-still {
		0% { opacity: 0; }
		15% { opacity: 1; }
		75% { opacity: 1; }
		100% { opacity: 0; }
	}
}
</style>
