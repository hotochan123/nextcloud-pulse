<!--
  - SPDX-FileCopyrightText: 2026 hotochan123
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="dfx-overlay" @click.self="$emit('close')">
		<div ref="dialog"
			class="dfx"
			role="dialog"
			aria-modal="true"
			aria-labelledby="deck-export-title"
			tabindex="-1"
			@keydown="onKey">
			<h2 id="deck-export-title" class="dfx-title">
				{{ t('pulse', 'Export deck') }}
			</h2>
			<div class="dfx-body">
				<fieldset v-if="quiz" class="dfx-formats">
					<legend class="dfx-legend">
						{{ t('pulse', 'Format') }}
					</legend>
					<label class="dfx-format">
						<input v-model="format" type="radio" value="pulse" class="dfx-radio dfx-format-pulse">
						<span>{{ t('pulse', 'Pulse file') }}</span>
					</label>
					<label class="dfx-format">
						<input v-model="format" type="radio" value="moodle" class="dfx-radio dfx-format-moodle">
						<span>{{ t('pulse', 'Moodle XML') }}</span>
					</label>
				</fieldset>
				<p v-if="format === 'moodle'" class="dfx-help dfx-moodle-help">
					{{ t('pulse', 'Moodle has no time limits, pace or speed points: they are left out. Slides become descriptions.') }}
				</p>
				<p v-else class="dfx-help">
					{{ t('pulse', 'One file with every question, its answers, images and the room’s settings. Results and participants stay here.') }}
				</p>
				<p class="pulse-notice is-warn dfx-warn">
					<PulseIcon name="warning" size="1.1em" class="pulse-notice-ico" />
					<span>{{ t('pulse', 'The file contains the solutions. Share it only with people who may see them.') }}</span>
				</p>
			</div>
			<div class="dfx-foot">
				<div class="dfx-actions">
					<button type="button" class="pulse-btn is-secondary" @click="$emit('close')">
						{{ t('pulse', 'Cancel') }}
					</button>
					<button type="button" class="pulse-btn is-secondary dfx-files" :disabled="saving" @click="saveToFiles">
						{{ saving ? '…' : t('pulse', 'Save in Files') }}
					</button>
					<button ref="download" type="button" class="pulse-btn is-primary dfx-download" :disabled="saving" @click="download">
						{{ t('pulse', 'Download') }}
					</button>
				</div>
			</div>
		</div>
	</div>
</template>

<script>
/*
 * Export of a deck as a .pulse file or, for a quiz, as Moodle XML (server:
 * DeckExchangeService::export):
 * a download or a copy in the account's Files (folder "Pulse"). The owner
 * names the room by its code, a colleague by the share's room id.
 *
 * Emits: close
 */
import axios from '@nextcloud/axios'
import { MOD_TIMEOUT, roomApi, sharedApi } from '../util/routes.js'
import { fileNameOf } from '../util/deck-file.js'
import { t } from '../util/l10n.js'
import { serverMessage, showError, showSuccess } from '../toast.js'
import PulseIcon from './ui/PulseIcon.vue'
import { refocus, wrapTab } from '../util/focus.js'

export default {
	name: 'DeckExportDialog',
	emits: ['close'],
	components: { PulseIcon },
	props: {
		// own room: its code; a deck shared with me: the room id
		code: { type: String, default: '' },
		sharedId: { type: Number, default: 0 },
		// a quiz room may also go out as Moodle XML
		quiz: { type: Boolean, default: false },
	},
	data() {
		return { saving: false, format: 'pulse' }
	},
	computed: {
		// the format as a request parameter; none for Pulse's own file (the route's default)
		params() {
			return this.format === 'moodle' ? { format: 'moodle' } : null
		},
	},
	mounted() {
		this.returnFocus = document.activeElement
		document.addEventListener('keydown', this.onDocKey)
		this.$nextTick(() => this.$refs.download.focus())
	},
	beforeUnmount() {
		document.removeEventListener('keydown', this.onDocKey)
		refocus(this.returnFocus)
	},
	methods: {
		t,
		// Fetched rather than navigated to: a refusal (too large) becomes a message, not a JSON page.
		async download() {
			if (this.saving) return
			this.saving = true
			try {
				// no time limit: a deck with many images can take longer than a click
				const res = this.sharedId
					? await axios.get(sharedApi(this.sharedId, '/deck'), { responseType: 'blob', params: this.params })
					: await axios.get(roomApi(this.code, '/deck'), { responseType: 'blob', params: this.params })
				const a = document.createElement('a')
				a.href = URL.createObjectURL(res.data)
				a.download = fileNameOf(res.headers?.['content-disposition']) || (this.format === 'moodle' ? 'deck.xml' : 'deck.pulse')
				document.body.appendChild(a)
				a.click()
				a.remove()
				setTimeout(() => URL.revokeObjectURL(a.href), 10000)
				this.$emit('close')
			} catch (e) {
				let msg = ''
				const blob = e?.response?.data
				if (blob && typeof blob.text === 'function') {
					try {
						msg = JSON.parse(await blob.text()).message || ''
					} catch (err) {
						msg = ''
					}
				}
				showError(msg || serverMessage(e, t('pulse', 'Could not export the deck.')))
			} finally {
				this.saving = false
			}
		},
		async saveToFiles() {
			if (this.saving) return
			this.saving = true
			try {
				const { data } = this.sharedId
					? await axios.post(sharedApi(this.sharedId, '/deck/files'), this.params, { timeout: MOD_TIMEOUT })
					: await axios.post(roomApi(this.code, '/deck/files'), this.params, { timeout: MOD_TIMEOUT })
				showSuccess(t('pulse', 'Saved in Files: {name}', { name: data.path }))
				this.$emit('close')
			} catch (e) {
				showError(serverMessage(e, t('pulse', 'Could not save the file in your Files.')))
			} finally {
				this.saving = false
			}
		},
		onDocKey(e) {
			if (e.key === 'Escape') {
				e.preventDefault()
				this.$emit('close')
			}
		},
		// Focus trap: Tab stays inside the dialog.
		onKey(e) {
			if (e.key !== 'Tab') return
			const els = Array.from(this.$refs.dialog.querySelectorAll('button, input')).filter((el) => !el.disabled && (el.type !== 'radio' || el.checked))
			wrapTab(e, this.$refs.dialog, els)
		},
	},
}
</script>

<style scoped>
.dfx-overlay {
	position: fixed;
	inset: 0;
	z-index: 10000;
	display: grid;
	place-items: center;
	padding: calc(var(--header-height, 50px) + 12px) 16px 12px;
	background: rgba(0, 0, 0, .5);
}
.dfx {
	width: 100%;
	max-width: 520px;
	max-height: calc(100vh - var(--header-height, 50px) - 24px);
	display: flex;
	flex-direction: column;
	background: var(--pulse-bg);
	color: var(--pulse-text);
	border: 1px solid var(--pulse-border);
	border-radius: var(--pulse-r-card);
	box-shadow: var(--pulse-shadow-pop);
	box-sizing: border-box;
}
.dfx:focus { outline: none; }
.dfx-title { margin: 0; padding: 18px 22px 2px; font-size: var(--t-lead); font-weight: 800; }
.dfx-body { flex: 1 1 auto; min-height: 0; overflow-y: auto; padding: 10px 22px 8px; display: flex; flex-direction: column; gap: 10px; }
.dfx-help { margin: 0; font-size: var(--t-sm); color: var(--pulse-text-2); line-height: 1.45; }
.dfx-warn { margin: 0; }
.dfx-formats { margin: 0; padding: 0; border: 0; display: flex; flex-wrap: wrap; gap: 4px 18px; min-width: 0; }
.dfx-legend { padding: 0; margin-bottom: 4px; font-size: var(--t-sm); font-weight: 700; color: var(--pulse-text-2); }
.dfx-format { display: inline-flex; align-items: center; gap: 8px; min-height: 44px; cursor: pointer; font-weight: 700; }
.dfx-radio { width: 20px; height: 20px; margin: 0 !important; accent-color: var(--pulse-primary); cursor: pointer; }
.dfx-foot { padding: 12px 22px 16px; border-block-start: 1px solid var(--pulse-border); }
.dfx-actions { display: flex; align-items: center; justify-content: flex-end; gap: 10px; flex-wrap: wrap; }
.dfx-actions .pulse-btn { min-height: 44px; }

@media (max-width: 480px) {
	.dfx-title, .dfx-body, .dfx-foot { padding-inline: 16px; }
}
</style>
