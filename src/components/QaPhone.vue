<!--
  - SPDX-FileCopyrightText: 2026 hotochan123
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="qa-phone">
		<form class="qa-ask" @submit.prevent="send">
			<label class="qa-lbl" for="qa-text">{{ t('pulse', 'Ask a question') }}</label>
			<textarea id="qa-text" v-model="text" class="qa-text" rows="3" :maxlength="maxText"
				:placeholder="t('pulse', 'Your question to the speaker')" />
			<div class="qa-row">
				<input v-model="name" class="qa-name" type="text" :maxlength="maxName" autocomplete="off"
					:placeholder="t('pulse', 'Name (optional)')" :aria-label="t('pulse', 'Name (optional)')">
				<span class="qa-count" aria-hidden="true">{{ text.length }} / {{ maxText }}</span>
			</div>
			<p class="qa-hint muted">{{ t('pulse', 'Without a name your question is anonymous.') }}</p>
			<button class="pulse-btn is-primary qa-send" type="submit" :disabled="sending || !text.trim() || left === 0">
				{{ sending ? '…' : t('pulse', 'Send') }}
			</button>
			<p v-if="sent" class="pulse-notice is-info qa-sent" role="status"><PulseIcon name="check" size="1.1em" class="pulse-notice-ico" /><span>{{ t('pulse', 'Sent — your question waits for the moderator.') }}</span></p>
			<p v-if="left === 0" class="muted qa-limit">{{ t('pulse', 'You have sent the maximum number of questions.') }}</p>
		</form>

		<h2 class="qa-h">{{ t('pulse', 'Questions from the audience') }}</h2>
		<p v-if="loaded && !items.length" class="muted qa-empty">{{ t('pulse', 'No questions yet — be the first.') }}</p>
		<ol class="qa-list">
			<li v-for="q in items" :key="q.id" class="qa-item" :class="'is-' + q.state" :data-qa="q.id">
				<div class="qa-body">
					<p class="qa-q">{{ q.text }}</p>
					<p class="qa-meta">
						<span class="qa-who">{{ q.name || t('pulse', 'Anonymous') }}</span>
						<span v-if="q.mine" class="pulse-chip is-accent qa-chip">{{ t('pulse', 'Yours') }}</span>
						<span v-if="q.state === 'screen'" class="pulse-chip is-live qa-chip"><PulseIcon name="beamer" size="1em" /> {{ t('pulse', 'On the projector') }}</span>
						<span v-else-if="q.state === 'answered'" class="pulse-chip is-success qa-chip"><PulseIcon name="check" size="1em" /> {{ t('pulse', 'Answered') }}</span>
						<span v-else-if="q.state === 'new'" class="pulse-chip is-warning qa-chip"><PulseIcon name="hourglass" size="1em" /> {{ t('pulse', 'Waiting for release') }}</span>
						<span v-else-if="q.state === 'hidden'" class="pulse-chip is-neutral qa-chip">{{ t('pulse', 'Not shown to the room') }}</span>
					</p>
				</div>
				<button v-if="!q.mine && (q.state === 'live' || q.state === 'screen')" type="button"
					class="qa-vote" :class="{ 'is-on': q.voted }" :aria-pressed="q.voted ? 'true' : 'false'"
					:aria-label="q.voted ? t('pulse', 'Take back your vote ({count} votes)', { count: q.votes }) : t('pulse', 'Vote for this question ({count} votes)', { count: q.votes })"
					:disabled="voting === q.id" @click="vote(q)">
					<span class="qa-arrow" aria-hidden="true">▲</span>
					<span class="qa-num">{{ q.votes }}</span>
				</button>
				<span v-else class="qa-votes" :aria-label="t('pulse', '{count} votes', { count: q.votes })">
					<span class="qa-arrow" aria-hidden="true">▲</span>
					<span class="qa-num">{{ q.votes }}</span>
				</span>
			</li>
		</ol>
	</div>
</template>

<script>
/*
 * The phone's tab "Questions" (audience Q&A): send a question, upvote the
 * released ones. Polls /s/{code}/questions every 3 s while it is shown and
 * the page is visible; 204 = unchanged.
 */
import axios from '@nextcloud/axios'
import { publicApi } from '../util/routes.js'
import { t } from '../util/l10n.js'
import { showError, serverMessage } from '../toast.js'
import PulseIcon from './ui/PulseIcon.vue'

const EVERY = 3000

export default {
	name: 'QaPhone',
	components: { PulseIcon },
	props: {
		code: { type: String, required: true },
		// The tab is shown: poll. Hidden, the component stays (the draft too) but rests.
		active: { type: Boolean, default: true },
	},
	data() {
		return {
			items: [],
			left: 10,
			version: '',
			loaded: false,
			text: '',
			name: '',
			sending: false,
			sent: false,
			voting: 0,
			timer: null,
			maxText: 280,
			maxName: 32,
		}
	},
	watch: {
		active(on) {
			clearTimeout(this.timer)
			if (on) this.fetch()
		},
	},
	mounted() {
		document.addEventListener('visibilitychange', this.onVisibility)
		if (this.active) this.fetch()
	},
	beforeUnmount() {
		document.removeEventListener('visibilitychange', this.onVisibility)
		clearTimeout(this.timer)
	},
	methods: {
		t,
		schedule() {
			clearTimeout(this.timer)
			if (document.hidden || !this.active) return
			this.timer = setTimeout(this.fetch, EVERY)
		},
		onVisibility() {
			if (!document.hidden && this.active) this.fetch()
		},
		async fetch() {
			try {
				const res = await axios.get(publicApi(this.code, '/questions'), { params: this.version ? { v: this.version } : {} })
				if (res.status === 200 && res.data) this.apply(res.data)
			} catch (e) {
				// a lost connection: the next round tries again
			}
			this.schedule()
		},
		apply(data) {
			this.items = Array.isArray(data.items) ? data.items : []
			this.left = typeof data.mineLeft === 'number' ? data.mineLeft : this.left
			this.version = data.version || ''
			this.loaded = true
		},
		async send() {
			if (this.sending || !this.text.trim()) return
			this.sending = true
			this.sent = false
			try {
				const { data } = await axios.post(publicApi(this.code, '/questions'), { text: this.text, name: this.name })
				this.apply(data)
				this.text = ''
				this.sent = true
			} catch (e) {
				showError(serverMessage(e, t('pulse', 'Could not send the question.')))
			} finally {
				this.sending = false
			}
		},
		async vote(q) {
			this.voting = q.id
			try {
				const { data } = await axios.post(publicApi(this.code, '/questions/' + q.id + '/vote'), { up: !q.voted })
				this.apply(data)
			} catch (e) {
				showError(serverMessage(e, t('pulse', 'Could not save the vote.')))
				this.version = ''
				this.fetch()
			} finally {
				this.voting = 0
			}
		},
	},
}
</script>

<style scoped>
.qa-phone { display: flex; flex-direction: column; gap: 12px; padding-bottom: max(16px, env(safe-area-inset-bottom, 0px)); min-width: 0; }
.qa-ask { display: flex; flex-direction: column; gap: 8px; }
.qa-lbl { font-weight: 700; }
.qa-text, .qa-name {
	width: 100%; box-sizing: border-box;
	border: 2px solid var(--pulse-border-strong); border-radius: var(--pulse-r-card);
	background: var(--pulse-bg); color: var(--pulse-text);
	font: inherit; padding: 10px 12px; min-height: 44px;
}
.qa-text { resize: vertical; }
.qa-row { display: flex; gap: 8px; align-items: center; }
.qa-name { flex: 1 1 auto; min-width: 0; }
.qa-count { flex: 0 0 auto; font-size: var(--t-cap); color: var(--pulse-text-2); font-variant-numeric: tabular-nums; }
.qa-hint { margin: 0; font-size: var(--t-sm); }
.qa-send { min-height: 44px; align-self: stretch; }
.qa-sent, .qa-limit { margin: 0; }
.qa-h { font-size: var(--t-h3, 1.1em); margin: 8px 0 0; }
.qa-empty { margin: 0; }
.qa-list { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 8px; }
.qa-item {
	display: flex; align-items: flex-start; gap: 10px;
	padding: 10px 12px; border-radius: var(--pulse-r-card);
	border: 1px solid var(--pulse-border); background: var(--pulse-bg);
	min-width: 0;
}
.qa-item.is-screen { border-color: var(--pulse-primary); box-shadow: 0 0 0 1px var(--pulse-primary); }
.qa-item.is-answered, .qa-item.is-hidden { opacity: .7; }
.qa-body { flex: 1 1 auto; min-width: 0; }
.qa-q { margin: 0 0 6px; overflow-wrap: anywhere; white-space: pre-wrap; }
.qa-meta { margin: 0; display: flex; flex-wrap: wrap; gap: 6px; align-items: center; font-size: var(--t-sm); color: var(--pulse-text-2); }
.qa-who { overflow-wrap: anywhere; }
.qa-chip { font-size: var(--t-cap); }
.qa-vote, .qa-votes {
	flex: 0 0 auto; display: flex; flex-direction: column; align-items: center; justify-content: center;
	min-width: 48px; min-height: 48px; border-radius: var(--pulse-r-el);
	font-variant-numeric: tabular-nums; font-weight: 700;
}
.qa-vote { border: 2px solid var(--pulse-border-strong); background: var(--pulse-bg); color: var(--pulse-text); cursor: pointer; font: inherit; font-weight: 700; }
.qa-vote.is-on { background: var(--pulse-primary); border-color: var(--pulse-primary); color: var(--pulse-on-primary); }
.qa-vote:focus-visible { outline: 2px solid var(--pulse-primary); outline-offset: 2px; }
.qa-votes { color: var(--pulse-text-2); }
.qa-arrow { font-size: .8em; line-height: 1; }
</style>
