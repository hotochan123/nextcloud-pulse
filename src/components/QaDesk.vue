<!--
  - SPDX-FileCopyrightText: 2026 hotochan123
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section class="qa-desk" :aria-label="t('pulse', 'Audience questions')">
		<h3 class="qd-head">{{ t('pulse', 'Audience questions') }}<span v-if="groups.fresh.length" class="pulse-chip is-warning qd-count">{{ groups.fresh.length }}</span></h3>
		<p v-if="aiUnavailable" class="pulse-notice is-warn qd-ai-down" role="status"><PulseIcon name="warning" size="1.1em" class="pulse-notice-ico" /><span>{{ t('pulse', 'AI check not available right now') }}</span></p>
		<p v-if="loaded && !items.length" class="qd-empty">{{ t('pulse', 'No questions yet. Participants send them in the tab “Questions” on their phones.') }}</p>

		<template v-if="groups.fresh.length">
			<h4 class="qd-sub">{{ t('pulse', 'New ({count})', { count: groups.fresh.length }) }}</h4>
			<ul class="qd-list">
				<li v-for="q in groups.fresh" :key="q.id" class="qd-row" :class="{ 'is-held': q.ai === 'held' }" :data-qa="q.id">
					<div class="qd-body">
						<p class="qd-q" dir="auto">{{ q.text }}</p>
						<p class="qd-meta">
							<span dir="auto">{{ q.name || t('pulse', 'Anonymous') }}</span>
							<span v-if="q.ai === 'pending'" class="pulse-chip is-neutral qd-chip"><PulseIcon name="hourglass" size="1em" /> {{ t('pulse', 'AI check …') }}</span>
							<span v-else-if="q.ai === 'held'" class="pulse-chip is-warning qd-chip"><PulseIcon name="flag" size="1em" /> {{ t('pulse', 'Flagged by AI') }}</span>
						</p>
					</div>
					<div class="qd-acts">
						<button class="pulse-btn is-secondary is-sm qd-btn" :disabled="busy" @click="act(q, 'release')">{{ t('pulse', 'Release') }}</button>
						<button class="pulse-btn is-secondary is-sm qd-btn" :disabled="busy" @click="act(q, 'hide')">{{ t('pulse', 'Hide') }}</button>
					</div>
				</li>
			</ul>
		</template>

		<!-- Released: folded away while new questions wait, open otherwise; once the
		     moderator toggles it, their choice stays (the poll does not undo it). -->
		<details v-if="groups.live.length" class="qd-released" :open="releasedOpen" @toggle="onReleasedToggle">
			<summary class="qd-sub qd-summary">{{ t('pulse', 'Released ({count})', { count: groups.live.length }) }}</summary>
			<ul class="qd-list">
				<li v-for="q in groups.live" :key="q.id" class="qd-row" :class="{ 'is-screen': q.state === 'screen' }" :data-qa="q.id">
					<span class="qd-votes" :aria-label="t('pulse', '{count} votes', { count: q.votes })"><span aria-hidden="true">▲</span> {{ q.votes }}</span>
					<div class="qd-body">
						<p class="qd-q" dir="auto">{{ q.text }}</p>
						<p class="qd-meta">
							<span dir="auto">{{ q.name || t('pulse', 'Anonymous') }}</span>
							<span v-if="q.state === 'screen'" class="pulse-chip is-live qd-chip"><PulseIcon name="beamer" size="1em" /> {{ t('pulse', 'On the projector') }}</span>
						</p>
					</div>
					<div class="qd-acts">
						<button v-if="q.state === 'screen'" class="pulse-btn is-secondary is-sm qd-btn" :disabled="busy" @click="act(q, 'unscreen')">{{ t('pulse', 'Off projector') }}</button>
						<button v-else class="pulse-btn is-secondary is-sm qd-btn" :disabled="busy" @click="act(q, 'screen')"><PulseIcon name="beamer" size="1em" /> {{ t('pulse', 'On projector') }}</button>
						<button class="pulse-btn is-secondary is-sm qd-btn" :disabled="busy" @click="act(q, 'answer')"><PulseIcon name="check" size="1em" /> {{ t('pulse', 'Answered') }}</button>
						<button class="pulse-btn is-secondary is-sm qd-btn" :disabled="busy" @click="act(q, 'hide')">{{ t('pulse', 'Hide') }}</button>
					</div>
				</li>
			</ul>
		</details>

		<template v-if="groups.answered.length">
			<h4 class="qd-sub">{{ t('pulse', 'Answered') }}</h4>
			<ul class="qd-list">
				<li v-for="q in groups.answered" :key="q.id" class="qd-row is-answered" :data-qa="q.id">
					<span class="qd-votes"><span aria-hidden="true">▲</span> {{ q.votes }}</span>
					<div class="qd-body">
						<p class="qd-q" dir="auto">{{ q.text }}</p>
						<p class="qd-meta"><span dir="auto">{{ q.name || t('pulse', 'Anonymous') }}</span></p>
					</div>
					<div class="qd-acts">
						<button class="pulse-btn is-secondary is-sm qd-btn" :disabled="busy" @click="act(q, 'reopen')">{{ t('pulse', 'Reopen') }}</button>
					</div>
				</li>
			</ul>
		</template>

		<details v-if="groups.hidden.length" class="qd-hidden">
			<summary class="qd-sub qd-summary">{{ t('pulse', 'Hidden ({count})', { count: groups.hidden.length }) }}</summary>
			<ul class="qd-list">
				<li v-for="q in groups.hidden" :key="q.id" class="qd-row is-hidden" :data-qa="q.id">
					<div class="qd-body">
						<p class="qd-q" dir="auto">{{ q.text }}</p>
						<p class="qd-meta"><span dir="auto">{{ q.name || t('pulse', 'Anonymous') }}</span></p>
					</div>
					<div class="qd-acts">
						<button class="pulse-btn is-secondary is-sm qd-btn" :disabled="busy" @click="act(q, 'show')">{{ t('pulse', 'Show') }}</button>
					</div>
				</li>
			</ul>
		</details>
	</section>
</template>

<script>
/*
 * Desk: the audience questions of a moderated room (never projected; the
 * panel around it is not in the document in fullscreen). Polls
 * /api/1.0/rooms/{code}/questions every 3 s while visible, 204 = unchanged.
 */
import axios from '@nextcloud/axios'
import { roomApi, MOD_TIMEOUT } from '../util/routes.js'
import { t } from '../util/l10n.js'
import { qaGroups } from '../util/qa.js'
import { showError, serverMessage } from '../toast.js'
import PulseIcon from './ui/PulseIcon.vue'

const EVERY = 3000

export default {
	name: 'QaDesk',
	components: { PulseIcon },
	props: {
		code: { type: String, required: true },
	},
	// count: the number of new questions, for the desk task bar (after each poll and action)
	emits: ['count'],
	data() {
		return { items: [], aiUnavailable: false, version: '', loaded: false, busy: false, timer: null, gone: false, releasedChoice: null }
	},
	computed: {
		groups() {
			return qaGroups(this.items)
		},
		releasedOpen() {
			return this.releasedChoice !== null ? this.releasedChoice : !this.groups.fresh.length
		},
	},
	mounted() {
		document.addEventListener('visibilitychange', this.onVisibility)
		this.fetch()
	},
	beforeUnmount() {
		this.gone = true
		// gone from the desk (fullscreen, another phase): nothing of it waits any more
		this.$emit('count', 0)
		document.removeEventListener('visibilitychange', this.onVisibility)
		clearTimeout(this.timer)
	},
	methods: {
		t,
		// A toggle that only follows releasedOpen is not a choice of the moderator.
		onReleasedToggle(ev) {
			const open = !!(ev && ev.target && ev.target.open)
			if (open !== this.releasedOpen) this.releasedChoice = open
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
				const res = await axios.get(roomApi(this.code, '/questions'), { params: this.version ? { v: this.version } : {}, timeout: MOD_TIMEOUT })
				if (res.status === 200 && res.data) this.apply(res.data)
			} catch (e) {
				// the next round tries again
			}
			this.schedule()
		},
		apply(data) {
			this.items = Array.isArray(data.items) ? data.items : []
			this.aiUnavailable = !!data.aiUnavailable
			this.version = data.version || ''
			this.loaded = true
			this.$emit('count', this.groups.fresh.length)
		},
		async act(q, action) {
			this.busy = true
			try {
				const { data } = await axios.post(roomApi(this.code, '/questions/' + q.id), { action }, { timeout: MOD_TIMEOUT })
				this.apply(data)
			} catch (e) {
				showError(serverMessage(e, t('pulse', 'Could not change the question.')))
				this.version = ''
			} finally {
				this.busy = false
			}
		},
	},
}
</script>

<style scoped>
.qa-desk { margin-top: 1em; min-width: 0; }
.qd-head { font-size: 0.95em; margin: 0 0 0.4em; display: flex; align-items: center; gap: 0.5em; }
.qd-count { font-size: 0.8em; }
.qd-sub { font-size: 0.85em; margin: 0.8em 0 0.3em; color: var(--pulse-text-2); }
.qd-summary { cursor: pointer; min-height: 44px; display: flex; align-items: center; }
.qd-empty { color: var(--pulse-text-2); font-size: 0.85em; margin: 0; }
.qd-ai-down { margin: 0 0 0.5em; }
.qd-list { list-style: none; margin: 0; padding: 0; }
.qd-row { display: flex; flex-wrap: wrap; align-items: flex-start; gap: 0.5em 0.75em; padding: 0.5em 0.25em; border-bottom: 1px solid var(--pulse-border); min-width: 0; }
.qd-row.is-held { background: var(--pulse-warning-soft); }
.qd-row.is-screen { background: var(--pulse-primary-soft); }
.qd-row.is-answered .qd-q, .qd-row.is-hidden .qd-q { opacity: 0.7; }
.qd-votes { flex: 0 0 auto; min-width: 4ch; font-weight: 800; font-variant-numeric: tabular-nums; padding-top: 0.1em; }
/* the text keeps a readable width; the buttons move below it in a narrow panel */
.qd-body { flex: 1 1 12em; min-width: 8em; }
.qd-q { margin: 0 0 0.25em; font-weight: 600; overflow-wrap: anywhere; white-space: pre-wrap; }
.qd-meta { margin: 0; display: flex; flex-wrap: wrap; gap: 0.4em; align-items: center; font-size: 0.8em; color: var(--pulse-text-2); }
.qd-meta > span { overflow-wrap: anywhere; min-width: 0; }
.qd-chip { font-size: 0.95em; }
.qd-acts { flex: 0 1 auto; display: flex; flex-wrap: wrap; gap: 0.4em; margin-left: auto; }
.qd-btn { min-height: 44px; }
</style>
