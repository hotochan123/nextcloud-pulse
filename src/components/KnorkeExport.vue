<!--
  - SPDX-FileCopyrightText: 2026 hotochan123
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div v-if="visible" class="knx">
		<button ref="open"
			type="button"
			class="pulse-btn is-secondary is-sm knx-btn"
			:disabled="sending"
			@click="openDialog">
			<PulseIcon :name="isMap ? 'sparkle' : 'copy'" size="1em" />
			<span class="knx-btn-txt">{{ buttonText }}</span>
		</button>
		<p v-if="done" class="knx-done" role="status">
			<span>{{ isMap ? t('pulse', 'Mind map on board {board}', { board: done.title }) : n('pulse', '%n note on board {board}', '%n notes on board {board}', done.count, { board: done.title }) }}</span>
			<a class="knx-link" :href="done.url" target="_blank" rel="noopener">{{ t('pulse', 'Open board') }}</a>
		</p>

		<div v-if="dialog" class="knx-overlay" @click.self="close">
			<div ref="dialog"
				class="knx-dlg"
				role="dialog"
				aria-modal="true"
				:aria-labelledby="'pulse-knx-title-' + mode + '-' + poll.id"
				tabindex="-1"
				@keydown="onKey">
				<h2 :id="'pulse-knx-title-' + mode + '-' + poll.id" class="knx-title">{{ isMap ? t('pulse', 'Mind map to Knorke') : t('pulse', 'To Knorke board') }}</h2>
				<p v-if="isMap" class="knx-lede">{{ n('pulse', 'The themes go as a mind map with %n answer, without names.', 'The themes go as a mind map with %n answers, without names.', plan.leaves) }}</p>
				<p v-else class="knx-lede">{{ n('pulse', 'The answer goes as a sticky note into a new frame, without names.', 'The answers go as %n sticky notes into a new frame, without names.', notes.length) }}</p>
				<p v-if="isMap && plan.left > 0" class="knx-note">{{ n('pulse', '%n answer left out (mind map limit).', '%n answers left out (mind map limit).', plan.left) }}</p>

				<fieldset class="knx-choice" :disabled="sending">
					<legend class="knx-sr">{{ t('pulse', 'Board') }}</legend>
					<!-- v-show and keys: the radios stay the same elements when the choice
					     changes, so the focus stays on the one just picked (not on the page) -->
					<label key="opt-new" class="knx-opt">
						<input v-model="target" type="radio" :name="'pulse-knx-target-' + mode + '-' + poll.id" value="new">
						<span>{{ t('pulse', 'New board') }}</span>
					</label>
					<input v-show="target === 'new'"
						key="title"
						ref="title"
						v-model="title"
						class="pinput knx-input"
						type="text"
						maxlength="200"
						:aria-label="t('pulse', 'Title of the new board')">
					<label key="opt-existing" class="knx-opt" :class="{ 'is-off': !boards.length }">
						<input v-model="target" type="radio" :name="'pulse-knx-target-' + mode + '-' + poll.id" value="existing" :disabled="!boards.length">
						<span>{{ t('pulse', 'Existing board') }}</span>
					</label>
					<select v-show="target === 'existing' && boards.length"
						key="board"
						v-model="boardId"
						class="pinput pinput--sel knx-input"
						:aria-label="t('pulse', 'Board')">
						<option v-for="b in boards" :key="b.id" :value="b.id">{{ boardLabel(b) }}</option>
					</select>
					<p v-if="loaded && !listError && !boards.length" key="none" class="knx-note">{{ t('pulse', 'No board you can edit yet.') }}</p>
				</fieldset>

				<p v-if="listError" class="pulse-notice is-warn knx-error" role="alert">{{ listError }}</p>
				<p v-if="error" class="pulse-notice is-warn knx-error" role="alert">{{ error }}</p>

				<div class="knx-actions">
					<button type="button" class="pulse-btn is-secondary" :disabled="sending" @click="close">{{ t('pulse', 'Cancel') }}</button>
					<button ref="send" type="button" class="pulse-btn is-primary knx-send" :disabled="!canStart" @click="send">
						{{ sending ? t('pulse', 'Sending…') : isMap ? t('pulse', 'Send mind map') : n('pulse', 'Send %n note', 'Send %n notes', notes.length) }}
					</button>
				</div>
				<p v-if="heldHint" class="knx-note knx-held">{{ heldHint }}</p>
			</div>
		</div>
	</div>
</template>

<script>
/**
 * "To Knorke board": the answers of a revealed free-text or word-cloud
 * question as sticky notes in a new frame on a Knorke board; with mode
 * "mindmap" ("Mind map to Knorke") the themes of "Group with AI" as one
 * Knorke mind map, through the same dialog. The browser
 * talks to Knorke's own API with the moderator's session (util/knorke.js has
 * the pure part); Pulse's server only says whether Knorke is enabled for the
 * account. Nothing of the participants but the answer texts goes out.
 */
import axios from '@nextcloud/axios'
import PulseIcon from './ui/PulseIcon.vue'
import { MOD_TIMEOUT, knorkeApi, knorkeBoard } from '../util/routes.js'
import { t, n } from '../util/l10n.js'
import {
	KNORKE_PROTOCOL, boardTitle, buildMindmap, buildOps, canSend, canSendMindmap, clientId, collectAnswers, evalAcks,
	fitMindmap, leftOutByAi, mindmapBranches, mindmapBytes, mindmapData, mindmapLeafCount, mindmapSentKey, notesArrived, rootText, sentKey, writableBoards,
} from '../util/knorke.js'
import { refocus, wrapTab } from '../util/focus.js'

const BUSY_TRIES = 3

function storeKey(mode, pollId) {
	return mode === 'mindmap' ? mindmapSentKey(pollId) : sentKey(pollId)
}

function readSent(key) {
	try {
		const v = JSON.parse(window.localStorage.getItem(key) || 'null')
		return v && typeof v.at === 'number' && typeof v.title === 'string' ? v : null
	} catch (e) {
		return null
	}
}

const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms))

export default {
	name: 'KnorkeExport',
	components: { PulseIcon },
	props: {
		// Knorke is enabled for this account (initial state of the page)
		enabled: { type: Boolean, default: false },
		// {id, question, type}
		poll: { type: Object, required: true },
		// the moderator's results of the question
		results: { type: Object, default: null },
		roomTitle: { type: String, default: '' },
		revealed: { type: Boolean, default: false },
		// notes: the answers as sticky notes; mindmap: the AI themes as a mind map
		mode: { type: String, default: 'notes' },
	},
	data() {
		return {
			dialog: false, target: 'new', title: '', boardId: null, boards: [], loaded: false,
			listError: '', error: '', sending: false, done: null, sent: readSent(storeKey(this.mode, this.poll.id)),
		}
	},
	computed: {
		isMap() {
			return this.mode === 'mindmap'
		},
		notes() {
			return this.isMap ? [] : collectAnswers(this.results)
		},
		branches() {
			return this.isMap ? mindmapBranches(this.results, t('pulse', 'Other')) : []
		},
		// what the mind map holds after the limits (leaves, left out)
		plan() {
			if (!this.isMap) return { leaves: 0, left: 0 }
			const root = rootText(this.poll.question)
			const fit = fitMindmap(this.branches, (bs) => mindmapBytes(mindmapData(root, bs)))
			return { leaves: mindmapLeafCount(fit.branches), left: fit.left }
		},
		// answers the AI check keeps out of this send: said under the send button, numbers only
		heldHint() {
			const { held, pending } = leftOutByAi(this.results, this.mode)
			if (held > 0 && pending > 0) {
				return n('pulse', '%n answer held back by the AI, {pending} still in check, not sent.', '%n answers held back by the AI, {pending} still in check, not sent.', held, { pending })
					+ ' ' + t('pulse', 'Show or hide them on the desk.')
			}
			if (held > 0) {
				return n('pulse', '%n answer held back by the AI, not sent.', '%n answers held back by the AI, not sent.', held)
					+ ' ' + t('pulse', 'Show or hide them on the desk.')
			}
			if (pending > 0) return n('pulse', '%n answer still in the AI check, not sent.', '%n answers still in the AI check, not sent.', pending)
			return ''
		},
		visible() {
			return this.isMap
				? canSendMindmap(this.enabled, this.results)
				: canSend(this.enabled, this.poll, this.results, this.revealed)
		},
		buttonText() {
			if (this.isMap) {
				return this.sent
					? t('pulse', 'Mind map sent at {time} to board {board}', { time: this.sentTime, board: this.sent.title })
					: t('pulse', 'Mind map to Knorke')
			}
			return this.sent ? t('pulse', 'Sent at {time} to board {board}', { time: this.sentTime, board: this.sent.title }) : t('pulse', 'To Knorke board')
		},
		sentTime() {
			return this.sent ? new Date(this.sent.at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : ''
		},
		canStart() {
			if (this.sending || (this.isMap ? !this.branches.length : !this.notes.length)) return false
			return this.target === 'new' ? this.title.trim() !== '' : this.boardId !== null
		},
	},
	watch: {
		'poll.id'(id) {
			this.sent = readSent(storeKey(this.mode, id))
			this.done = null
			this.dialog = false
		},
	},
	methods: {
		boardLabel(b) {
			return b.role === 'owner' || !b.owner || !b.owner.name ? b.title : b.title + ' – ' + b.owner.name
		},
		async openDialog() {
			this.opener = document.activeElement
			this.dialog = true
			this.target = 'new'
			this.title = boardTitle(this.roomTitle, this.poll.question)
			this.error = ''
			this.listError = ''
			this.loaded = false
			this.$nextTick(() => (this.$refs.title || this.$refs.dialog).focus())
			try {
				const { data } = await axios.get(knorkeApi('/api/v1/boards'), { timeout: MOD_TIMEOUT })
				this.boards = writableBoards(data && data.boards)
				if (this.sent && this.boards.some((b) => b.id === this.sent.boardId)) this.boardId = this.sent.boardId
				else this.boardId = this.boards.length ? this.boards[0].id : null
			} catch (e) {
				this.boards = []
				this.boardId = null
				this.listError = t('pulse', 'Knorke is not reachable right now.')
			} finally {
				this.loaded = true
			}
		},
		close() {
			if (this.sending) return
			this.dialog = false
			const el = this.opener || this.$refs.open
			this.$nextTick(() => refocus(el))
		},
		async send() {
			if (!this.canStart) return
			this.sending = true
			this.error = ''
			const answers = this.notes.slice()
			const branches = this.branches.slice()
			let arrived = 0
			try {
				let board
				if (this.target === 'new') {
					try {
						const { data } = await axios.post(knorkeApi('/api/v1/boards'), { title: this.title.trim() }, { timeout: MOD_TIMEOUT })
						board = data.board
					} catch (e) {
						const status = e && e.response && e.response.status
						throw new Error(status === 429 ? t('pulse', 'Too many new boards right now, try again later.') : t('pulse', 'Knorke is not reachable right now.'))
					}
				} else {
					board = this.boards.find((b) => b.id === this.boardId)
				}
				if (!board || !board.id) throw new Error(t('pulse', 'Knorke is not reachable right now.'))
				let snap
				try {
					const { data } = await axios.get(knorkeApi('/api/v1/boards/' + board.id + '/snapshot'), { timeout: MOD_TIMEOUT })
					snap = data
				} catch (e) {
					const status = e && e.response && e.response.status
					throw new Error(status === 403 || status === 404 ? t('pulse', 'You cannot edit this board.') : t('pulse', 'Knorke is not reachable right now.'))
				}
				if (!snap || snap.proto !== KNORKE_PROTOCOL) throw new Error(t('pulse', 'This Knorke version is not supported.'))
				const role = snap.me && snap.me.role
				if (role !== 'owner' && role !== 'edit') throw new Error(t('pulse', 'You cannot edit this board.'))
				let plan
				if (this.isMap) {
					const map = buildMindmap(snap, this.poll.question, branches)
					if (!map) throw new Error(t('pulse', 'This board has no room for new items.'))
					plan = { batches: [[map.op]], leaves: map.leaves }
				} else {
					plan = buildOps(snap, this.poll.question, answers)
					if (!plan) throw new Error(t('pulse', 'This board has no room for new items.'))
				}
				const failed = this.isMap ? t('pulse', 'Knorke did not take the mind map.') : t('pulse', 'Knorke did not take all notes.')
				const client = clientId()
				let okOps = 0
				for (let i = 0; i < plan.batches.length; i++) {
					const ops = plan.batches[i]
					const body = { proto: KNORKE_PROTOCOL, client, since: Number(snap.rev) || 0, ep: String(snap.epoch || '0'), seq: i + 1, ops, pres: 0 }
					let res = null
					for (let tries = 0; ; tries++) {
						let data
						try {
							({ data } = await axios.post(knorkeApi('/api/v1/boards/' + board.id + '/sync'), body, { timeout: MOD_TIMEOUT }))
						} catch (e) {
							const status = e && e.response && e.response.status
							throw new Error(status === 403 || status === 404 ? t('pulse', 'You cannot edit this board.') : failed)
						}
						res = evalAcks(data, ops.length)
						if (res.state !== 'busy' || tries >= BUSY_TRIES) break
						await wait(res.retryMs)
					}
					okOps += res.ok
					// notes: the frame is not a note; the mind map is one item, never counted as notes
					arrived = this.isMap ? 0 : notesArrived(okOps)
					if (res.state !== 'ok') {
						if (res.state === 'limit') throw new Error(t('pulse', 'The board is full (5000 items).'))
						if (res.state === 'denied') throw new Error(t('pulse', 'You cannot edit this board.'))
						throw new Error(failed)
					}
				}
				const title = String(board.title || this.title)
				this.sent = { at: Date.now(), boardId: board.id, title }
				try {
					window.localStorage.setItem(storeKey(this.mode, this.poll.id), JSON.stringify(this.sent))
				} catch (e) {
					// private mode or full storage: the line stays until the page reloads
				}
				this.done = { count: arrived, title, url: knorkeBoard(board.id) }
				this.sending = false
				this.close()
			} catch (e) {
				const msg = e && e.message ? e.message : t('pulse', 'Knorke did not take all notes.')
				this.error = arrived > 0
					? msg + ' ' + n('pulse', '%n note arrived.', '%n notes arrived.', arrived)
					: msg
			} finally {
				this.sending = false
				// The disabled buttons lost the focus to the page while sending: bring it
				// back into a dialog that stays open (an error), so Escape and Tab work.
				if (this.dialog) {
					this.$nextTick(() => {
						const el = this.$refs.send && !this.$refs.send.disabled ? this.$refs.send : this.$refs.dialog
						if (el) el.focus()
					})
				}
			}
		},
		onKey(e) {
			if (e.key === 'Escape') {
				e.preventDefault()
				this.close()
				return
			}
			if (e.key !== 'Tab') return
			// As the browser tabs: visible, enabled, and of the radio group only the picked one
			const els = Array.from(this.$refs.dialog.querySelectorAll('button, input, select')).filter((el) => !el.disabled && el.offsetParent !== null && (el.type !== 'radio' || el.checked))
			wrapTab(e, this.$refs.dialog, els)
		},
	},
}
</script>

<style scoped>
.knx { margin-top: 10px; display: flex; flex-direction: column; align-items: flex-start; gap: 6px; }
.knx-btn { min-height: 44px; max-width: 100%; }
.knx-btn-txt { overflow-wrap: anywhere; text-align: left; }
.knx-done { margin: 0; display: flex; flex-wrap: wrap; gap: 4px 10px; align-items: center; color: var(--pulse-text-2); overflow-wrap: anywhere; }
.knx-link { font-weight: 700; color: var(--pulse-primary, inherit); text-decoration: underline; min-height: 44px; display: inline-flex; align-items: center; }
.knx-overlay {
	position: fixed;
	inset: 0;
	z-index: 10001;
	display: grid;
	place-items: center;
	padding: calc(var(--header-height, 50px) + 12px) 16px 12px;
	background: rgba(0, 0, 0, .5);
}
.knx-dlg {
	width: 100%;
	max-width: 520px;
	max-height: calc(100vh - var(--header-height, 50px) - 24px);
	overflow-y: auto;
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding: 18px 22px 16px;
	background: var(--pulse-bg);
	color: var(--pulse-text);
	border: 1px solid var(--pulse-border);
	border-radius: var(--pulse-r-card);
	box-shadow: var(--pulse-shadow-pop);
	box-sizing: border-box;
}
.knx-dlg:focus { outline: none; }
.knx-title { margin: 0; font-size: var(--t-lead); font-weight: 800; }
.knx-lede { margin: 0; line-height: 1.45; color: var(--pulse-text-2); }
.knx-choice { border: 0; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 8px; min-width: 0; }
.knx-sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
.knx-opt { display: flex; align-items: center; gap: 10px; min-height: 44px; font-weight: 700; cursor: pointer; }
.knx-opt input { width: 20px; height: 20px; margin: 0; flex: none; }
.knx-opt.is-off { opacity: .55; cursor: default; }
.knx-input { min-height: 44px; width: 100%; max-width: 100%; box-sizing: border-box; }
.knx-note { margin: 0; color: var(--pulse-text-2); }
.knx-error { margin: 0; }
.knx-actions { display: flex; justify-content: flex-end; gap: 10px; flex-wrap: wrap; }
.knx-actions .pulse-btn { min-height: 44px; }
</style>
