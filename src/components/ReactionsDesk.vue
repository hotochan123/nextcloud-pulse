<!--
  - SPDX-FileCopyrightText: 2026 hotochan123
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section class="rx-desk" :aria-label="t('pulse', 'Reactions')">
		<h3 class="rd-head">{{ t('pulse', 'Reactions') }}</h3>
		<ul class="rd-list">
			<li v-for="r in reactions" :key="r.kind" class="rd-item" :class="{ 'is-up': lit[r.kind] }" :data-kind="r.kind"
				:aria-label="t('pulse', '{name}: {count}', { name: label(r.kind), count: counts[r.kind] || 0 })" :title="label(r.kind)">
				<span class="rd-emoji" aria-hidden="true">{{ r.emoji }}</span>
				<span class="rd-count" aria-hidden="true">{{ counts[r.kind] || 0 }}</span>
			</li>
		</ul>
		<p v-if="loaded && !onScreen" class="rd-off">{{ t('pulse', 'Not shown on the projector') }}</p>
	</section>
</template>

<script>
/*
 * Desk: how many people have each live reaction pressed right now in a
 * moderated room (each phone counts once per kind), since the start (or the
 * last reset), whether or not they show on the projector. Polls
 * /api/1.0/rooms/{code}/reactions every 3 s while visible, 204 = unchanged.
 * A count that went up lights up for a second. Emits 'hints' with the
 * server's hints (five or more people on ❓ or 🐢) after each fresh answer,
 * and none when it goes away; the moderator page shows them at the top.
 */
import axios from '@nextcloud/axios'
import { roomApi, MOD_TIMEOUT } from '../util/routes.js'
import { t } from '../util/l10n.js'
import { REACTIONS } from '../util/reactions.js'

const EVERY = 3000
const LIT_MS = 1000

export default {
	name: 'ReactionsDesk',
	props: {
		code: { type: String, required: true },
	},
	data() {
		return { reactions: REACTIONS, counts: {}, onScreen: true, version: '', loaded: false, lit: {}, timer: null, gone: false }
	},
	mounted() {
		document.addEventListener('visibilitychange', this.onVisibility)
		this.fetch()
	},
	emits: ['hints'],
	beforeUnmount() {
		this.gone = true
		this.$emit('hints', [])
		document.removeEventListener('visibilitychange', this.onVisibility)
		clearTimeout(this.timer)
	},
	methods: {
		t,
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
		onVisibility() {
			if (!document.hidden) this.fetch()
		},
		schedule() {
			clearTimeout(this.timer)
			if (this.gone || document.hidden) return
			this.timer = setTimeout(this.fetch, EVERY)
		},
		async fetch() {
			try {
				const res = await axios.get(roomApi(this.code, '/reactions'), { params: this.version ? { v: this.version } : {}, timeout: MOD_TIMEOUT })
				if (res.status === 200 && res.data) this.apply(res.data)
			} catch (e) {
				// the next round tries again
			}
			this.schedule()
		},
		apply(data) {
			const next = data.counts || {}
			if (this.loaded) {
				for (const { kind } of REACTIONS) {
					if ((next[kind] || 0) > (this.counts[kind] || 0)) {
						this.lit[kind] = true
						setTimeout(() => { this.lit[kind] = false }, LIT_MS)
					}
				}
			}
			this.counts = next
			this.onScreen = data.onScreen !== false
			this.version = data.version || ''
			this.loaded = true
			this.$emit('hints', Array.isArray(data.hints) ? data.hints : [])
		},
	},
}
</script>

<style scoped>
.rx-desk { margin-top: 1em; min-width: 0; }
.rd-head { font-size: 0.95em; margin: 0 0 0.4em; }
/* A fixed grid of six (E16): every reaction keeps its place, none is cut or wraps away. */
.rd-list { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 0.3em; }
.rd-item {
	min-width: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 0.15em; padding: 0.3em 0.1em;
	border: 1px solid var(--pulse-border); border-radius: var(--pulse-r-el);
	border-radius: var(--pulse-r-pill); transition: background-color 0.3s ease;
}
.rd-item.is-up { background: var(--pulse-primary-soft); }
.rd-emoji { font-size: 1.25em; line-height: 1; }
.rd-count { font-weight: 800; font-variant-numeric: tabular-nums; text-align: center; max-width: 100%; overflow-wrap: anywhere; }
.rd-off { margin: 0.4em 0 0; font-size: 0.85em; color: var(--pulse-text-2); }
@media (prefers-reduced-motion: reduce) {
	.rd-item { transition: none; }
}
</style>
