<!--
  - SPDX-FileCopyrightText: 2026 hotochan123
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="shd-overlay" @click.self="$emit('close')">
		<div ref="dialog"
			class="shd"
			role="dialog"
			aria-modal="true"
			aria-labelledby="pulse-share-title"
			tabindex="-1"
			@keydown="onKey">
			<h2 id="pulse-share-title" class="shd-title">
				<PulseIcon name="users" size="1em" /> {{ t('pulse', 'Share with colleagues') }}
			</h2>
			<p class="shd-lede">{{ t('pulse', 'Colleagues can run their own rounds of this deck. Everybody only sees the results of the rounds they ran themselves.') }}</p>

			<div class="shd-search">
				<label class="shd-lbl" for="pulse-share-search">{{ t('pulse', 'Add a person or group') }}</label>
				<input id="pulse-share-search"
					ref="search"
					v-model="term"
					class="pinput"
					type="search"
					autocomplete="off"
					role="combobox"
					aria-autocomplete="list"
					:aria-expanded="hits.length ? 'true' : 'false'"
					aria-controls="pulse-share-hits"
					:aria-activedescendant="active >= 0 ? 'pulse-share-hit-' + active : null"
					:placeholder="t('pulse', 'Name of a colleague or group …')"
					@input="onInput"
					@keydown.down.prevent="move(1)"
					@keydown.up.prevent="move(-1)"
					@keydown.enter.prevent="pickActive">
				<ul v-if="hits.length" id="pulse-share-hits" class="shd-hits" role="listbox">
					<li v-for="(h, i) in hits"
						:id="'pulse-share-hit-' + i"
						:key="h.type + ':' + h.with"
						role="option"
						class="shd-hit"
						:class="{ 'is-active': i === active }"
						:aria-selected="i === active ? 'true' : 'false'"
						@mousedown.prevent
						@click="add(h)">
						<PulseIcon :name="h.type === 'group' ? 'users' : 'user'" size="1.05em" />
						<span class="shd-name">{{ h.displayName }}</span>
						<span v-if="h.type === 'group'" class="shd-kind">{{ t('pulse', 'Group') }}</span>
					</li>
				</ul>
				<p v-else-if="searched && term.trim()" class="shd-none">{{ t('pulse', 'Nobody found.') }}</p>
			</div>

			<p v-if="error" class="pulse-notice is-warn shd-error" role="alert">{{ error }}</p>

			<ul v-if="shares.length" class="shd-list" :aria-label="t('pulse', 'Shared with')">
				<li v-for="s in shares" :key="s.id" class="shd-row">
					<PulseIcon :name="s.type === 'group' ? 'users' : 'user'" size="1.05em" class="shd-ico" />
					<span class="shd-name">{{ s.displayName }}<span v-if="s.type === 'group'" class="shd-kind"> · {{ t('pulse', 'Group') }}</span></span>
					<select class="pinput pinput--sel shd-perm"
						:value="s.permission"
						:aria-label="t('pulse', 'Right of {name}', { name: s.displayName })"
						:disabled="busy"
						@change="setPermission(s, $event.target.value)">
						<option value="use">{{ t('pulse', 'Use and copy') }}</option>
						<option value="edit">{{ t('pulse', 'Also edit') }}</option>
					</select>
					<button type="button"
						class="pulse-btn is-secondary is-icon shd-remove"
						:title="t('pulse', 'Stop sharing with {name}', { name: s.displayName })"
						:aria-label="t('pulse', 'Stop sharing with {name}', { name: s.displayName })"
						:disabled="busy"
						@click="remove(s)">
						<PulseIcon name="trash" size="1em" />
					</button>
				</li>
			</ul>
			<p v-else-if="loaded" class="shd-none">{{ t('pulse', 'Not shared with anybody yet.') }}</p>

			<div class="shd-actions">
				<button ref="done" type="button" class="pulse-btn is-primary" @click="$emit('close')">{{ t('pulse', 'Done') }}</button>
			</div>
		</div>
	</div>
</template>

<script>
/**
 * Share a room with colleagues: search Nextcloud users and groups
 * (GET /api/1.0/sharees), add one with the right "Use and copy", change the
 * right per share, stop sharing. Every change goes to the server at once;
 * `close` when done (Done, Esc, a click beside it).
 */
import axios from '@nextcloud/axios'
import PulseIcon from './ui/PulseIcon.vue'
import { MOD_TIMEOUT, roomApi, shareesApi } from '../util/routes.js'
import { serverMessage } from '../toast.js'
import { t } from '../util/l10n.js'
import { refocus, wrapTab } from '../util/focus.js'

export default {
	name: 'ShareDialog',
	emits: ['close'],
	components: { PulseIcon },
	props: {
		code: { type: String, required: true },
	},
	data() {
		return { term: '', hits: [], active: -1, searched: false, shares: [], loaded: false, busy: false, error: '' }
	},
	mounted() {
		this.opener = document.activeElement
		this.timer = null
		this.seq = 0
		this.$nextTick(() => (this.$refs.search || this.$refs.dialog).focus())
		this.load()
	},
	beforeUnmount() {
		clearTimeout(this.timer)
		refocus(this.opener)
	},
	methods: {
		async load() {
			try {
				const { data } = await axios.get(roomApi(this.code, '/shares'), { timeout: MOD_TIMEOUT })
				this.shares = data
			} catch (e) {
				this.error = serverMessage(e, t('pulse', 'Could not load the shares.'))
			} finally {
				this.loaded = true
			}
		},
		onInput() {
			clearTimeout(this.timer)
			this.searched = false
			if (!this.term.trim()) {
				this.hits = []
				this.active = -1
				return
			}
			this.timer = setTimeout(this.search, 300)
		},
		async search() {
			const seq = ++this.seq
			const term = this.term.trim()
			try {
				const { data } = await axios.get(shareesApi(), { params: { search: term }, timeout: MOD_TIMEOUT })
				if (seq !== this.seq) return
				const taken = new Set(this.shares.map((s) => s.type + ':' + s.with))
				this.hits = data.filter((h) => !taken.has(h.type + ':' + h.with))
				this.active = this.hits.length ? 0 : -1
				this.searched = true
			} catch (e) {
				if (seq === this.seq) this.error = serverMessage(e, t('pulse', 'The search failed.'))
			}
		},
		move(dir) {
			if (!this.hits.length) return
			this.active = (this.active + dir + this.hits.length) % this.hits.length
		},
		pickActive() {
			if (this.active >= 0 && this.hits[this.active]) this.add(this.hits[this.active])
		},
		async add(hit) {
			if (this.busy) return
			this.busy = true
			this.error = ''
			try {
				const { data } = await axios.post(roomApi(this.code, '/shares'), { type: hit.type, with: hit.with, permission: 'use' })
				const i = this.shares.findIndex((s) => s.id === data.id)
				if (i >= 0) this.shares[i] = data
				else this.shares.push(data)
				this.term = ''
				this.hits = []
				this.active = -1
				this.searched = false
				this.$nextTick(() => this.$refs.search && this.$refs.search.focus())
			} catch (e) {
				this.error = serverMessage(e, t('pulse', 'Could not share.'))
			} finally {
				this.busy = false
			}
		},
		async setPermission(share, permission) {
			this.busy = true
			this.error = ''
			try {
				const { data } = await axios.put(roomApi(this.code, '/shares/' + share.id), { permission })
				const i = this.shares.findIndex((s) => s.id === share.id)
				if (i >= 0) this.shares[i] = data
			} catch (e) {
				this.error = serverMessage(e, t('pulse', 'Could not change the right.'))
				this.load()
			} finally {
				this.busy = false
			}
		},
		async remove(share) {
			this.busy = true
			this.error = ''
			try {
				await axios.delete(roomApi(this.code, '/shares/' + share.id))
				this.shares = this.shares.filter((s) => s.id !== share.id)
				this.$nextTick(() => this.$refs.search && this.$refs.search.focus())
			} catch (e) {
				this.error = serverMessage(e, t('pulse', 'Could not stop sharing.'))
				this.load()
			} finally {
				this.busy = false
			}
		},
		onKey(e) {
			if (e.key === 'Escape') {
				e.preventDefault()
				if (this.hits.length) {
					this.hits = []
					this.active = -1
					return
				}
				this.$emit('close')
				return
			}
			if (e.key !== 'Tab') return
			const els = Array.from(this.$refs.dialog.querySelectorAll('button, input, select')).filter((el) => !el.disabled)
			wrapTab(e, this.$refs.dialog, els)
		},
	},
}
</script>

<style scoped>
.shd-overlay {
	position: fixed;
	inset: 0;
	z-index: 10001;
	display: grid;
	place-items: center;
	padding: calc(var(--header-height, 50px) + 12px) 16px 12px;
	background: rgba(0, 0, 0, .5);
}
.shd {
	width: 100%;
	max-width: 560px;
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
.shd:focus { outline: none; }
.shd-title { margin: 0; font-size: var(--t-lead); font-weight: 800; display: flex; align-items: center; gap: 8px; }
.shd-lede { margin: 0; line-height: 1.45; color: var(--pulse-text-2); }
.shd-search { position: relative; display: flex; flex-direction: column; gap: 6px; }
.shd-lbl { font-weight: 700; }
.shd-search .pinput { min-height: 44px; width: 100%; box-sizing: border-box; }
.shd-hits { list-style: none; margin: 0; padding: 4px 0; border: 1px solid var(--pulse-border); border-radius: var(--pulse-r-card); background: var(--pulse-bg); }
.shd-hit { display: flex; align-items: center; gap: 8px; min-height: 44px; padding: 0 12px; cursor: pointer; }
.shd-hit.is-active, .shd-hit:hover { background: var(--pulse-surface-2, rgba(127, 127, 127, .15)); }
.shd-name { flex: 1 1 auto; min-width: 0; overflow-wrap: anywhere; }
.shd-kind { color: var(--pulse-text-2); font-size: .9em; }
.shd-none { margin: 0; color: var(--pulse-text-2); }
.shd-error { margin: 0; }
.shd-list { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 6px; }
.shd-row { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; min-height: 44px; }
.shd-ico { flex: none; }
.shd-perm { min-height: 44px; flex: none; }
.shd-remove { min-width: 44px; min-height: 44px; flex: none; }
.shd-actions { display: flex; justify-content: flex-end; gap: 10px; flex-wrap: wrap; }
.shd-actions .pulse-btn { min-height: 44px; }
</style>
