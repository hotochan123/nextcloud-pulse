<!--
  - SPDX-FileCopyrightText: 2026 hotochan123
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="dfi-overlay" @click.self="cancel">
		<div ref="dialog"
			class="dfi"
			role="dialog"
			aria-modal="true"
			aria-labelledby="deck-import-title"
			tabindex="-1"
			@keydown="onKey">
			<h2 id="deck-import-title" class="dfi-title">
				{{ room ? t('pulse', 'Add questions from file') : t('pulse', 'Import a deck') }}
			</h2>

			<div class="dfi-body">
				<template v-if="!preview">
					<p class="dfi-help">
						{{ t('pulse', 'Pick a Pulse deck file, a spreadsheet (CSV, XLSX, also Kahoot\'s template), a GIFT text file or a Moodle XML file. You see every question before anything is imported.') }}
					</p>
					<div class="dfi-sources">
						<button ref="device"
							type="button"
							class="pulse-btn is-secondary dfi-device"
							:disabled="busy"
							@click="$refs.input.click()">
							{{ t('pulse', 'From this device') }}
						</button>
						<button type="button" class="pulse-btn is-secondary dfi-files" :disabled="busy" @click="pickFile">
							{{ t('pulse', 'From Files') }}
						</button>
						<input ref="input"
							type="file"
							class="dfi-input"
							tabindex="-1"
							aria-hidden="true"
							@change="onDeviceFile">
					</div>
					<div class="dfi-templates">
						<span class="dfi-templates-label">{{ t('pulse', 'Spreadsheet template:') }}</span>
						<button type="button" class="pulse-btn is-tertiary dfi-template-csv" :disabled="busy" @click="template('csv')">
							{{ t('pulse', 'CSV') }}
						</button>
						<button type="button" class="pulse-btn is-tertiary dfi-template-xlsx" :disabled="busy" @click="template('xlsx')">
							{{ t('pulse', 'Excel (XLSX)') }}
						</button>
					</div>
					<p v-if="busy" class="dfi-status" aria-live="polite">
						{{ t('pulse', 'Reading the file …') }}
					</p>
				</template>

				<template v-else>
					<div class="dfi-head">
						<span class="dfi-name">{{ preview.title || sourceName }}</span>
						<span class="pulse-chip" :class="preview.mode === 'quiz' ? 'is-quiz' : 'is-accent'">
							<PulseIcon :name="preview.mode === 'quiz' ? 'quiz' : 'poll'" size="1em" /> {{ preview.mode === 'quiz' ? t('pulse', 'Quiz') : t('pulse', 'Poll') }}
						</span>
					</div>
					<p v-if="quizOnly" class="pulse-notice is-info dfi-quizonly">
						<PulseIcon name="quiz" size="1.1em" class="pulse-notice-ico" />
						<span>{{ n('pulse', '%n quiz question cannot go into a poll room.', '%n quiz questions cannot go into a poll room.', quizOnly) }}</span>
					</p>
					<p v-if="pickedCount > preview.capacity" class="pulse-notice is-warn dfi-full">
						<PulseIcon name="warning" size="1.1em" class="pulse-notice-ico" />
						<span>{{ n('pulse', 'The room has space for %n more question.', 'The room has space for %n more questions.', preview.capacity) }}</span>
					</p>
					<div v-for="g in groups" :key="'g' + g.key" class="dfi-group">
						<label v-if="g.category !== null" class="dfi-group-head">
							<input type="checkbox"
								class="dfi-check dfi-group-check"
								:checked="g.state === 'on'"
								:indeterminate.prop="g.state === 'mixed'"
								:disabled="g.state === 'none' || busy"
								@change="toggleGroup(g, $event.target.checked)">
							<span class="dfi-group-name">{{ g.category || t('pulse', 'Without category') }}</span>
							<span class="dfi-group-count">{{ t('pulse', '{picked} of {total}', { picked: g.picked, total: g.items.length }) }}</span>
						</label>
						<ol class="dfi-list">
							<li v-for="{ k, q } in g.items" :key="q.i" class="dfi-q" :class="{ 'is-off': !q.valid || !picked[k] }">
								<label class="dfi-q-head">
									<input v-model="picked[k]"
										type="checkbox"
										class="dfi-check"
										:disabled="!q.valid || busy">
									<span class="dfi-q-text">{{ q.question || '—' }}</span>
								</label>
								<span class="dfi-q-meta">
									{{ q.type ? typeLabel(q.type) : t('pulse', 'Not supported') }}<template v-if="q.image"> · {{ t('pulse', 'with image') }}</template>
								</span>
								<span v-if="!q.valid" class="dfi-q-reason">{{ q.reason }}</span>
								<span v-if="q.valid && q.notice" class="dfi-q-notice">{{ q.notice }}</span>
							</li>
						</ol>
					</div>
				</template>
			</div>

			<div class="dfi-foot">
				<p v-if="error" class="pulse-notice is-warn dfi-error" role="alert">
					<PulseIcon name="warning" size="1.1em" class="pulse-notice-ico" />
					<span>{{ error }}</span>
				</p>
				<div class="dfi-actions">
					<button ref="cancel" type="button" class="pulse-btn is-secondary" :disabled="busy" @click="cancel">
						{{ t('pulse', 'Cancel') }}
					</button>
					<template v-if="preview">
						<button type="button" class="pulse-btn is-secondary dfi-again" :disabled="busy" @click="restart">
							{{ t('pulse', 'Pick another file') }}
						</button>
						<button v-if="quizOnly && room"
							type="button"
							class="pulse-btn is-secondary dfi-newquiz"
							:disabled="busy"
							@click="importAsRoom(true)">
							{{ t('pulse', 'Import as new quiz room') }}
						</button>
						<button type="button"
							class="pulse-btn is-primary dfi-go"
							:disabled="busy || !pickedCount"
							@click="room ? importInto() : importAsRoom(false)">
							{{ busy ? '…' : (room
								? n('pulse', 'Add %n question', 'Add %n questions', pickedCount)
								: n('pulse', 'Create room with %n question', 'Create room with %n questions', pickedCount)) }}
						</button>
					</template>
				</div>
			</div>
		</div>
	</div>
</template>

<script>
/*
 * Import of a deck file (server: DeckExchangeService). The moderator picks a
 * file of the device or of their Files; the server reads it and answers per
 * question whether it would get in (preview, nothing written). The ticked
 * valid ones are sent again with the file: as a new room (the file's mode,
 * title and settings) or, in the composer, at the end of this room's deck.
 * The server checks every question once more, like a hand-made one.
 *
 * Emits: room(roomView) a new room · added(polls) questions of this room ·
 * conflict(message) the deck is locked · close
 */
import axios from '@nextcloud/axios'
import { importApi, roomApi, sharedApi } from '../util/routes.js'
import { t, n } from '../util/l10n.js'
import { serverMessage, showSuccess } from '../toast.js'
import { FILE_MAX, TEMPLATE_FORMATS, baseName, categoryGroups, fileNameOf, groupState, initialPicks, pickedIndexes, quizOnlyCount, setGroup, sourceBody } from '../util/deck-file.js'
import { typeLabel } from '../util/question-types.js'
import PulseIcon from './ui/PulseIcon.vue'
import { refocus, wrapTab } from '../util/focus.js'

export default {
	name: 'DeckImportDialog',
	emits: ['room', 'added', 'conflict', 'close'],
	components: { PulseIcon },
	props: {
		// the composer's room ({code, mode}, or {sharedId, mode} for a deck shared
		// with me to edit); null = import as a new room
		room: { type: Object, default: null },
	},
	data() {
		return {
			source: null, // {file} | {path}
			preview: null,
			picked: [],
			busy: false,
			error: '',
		}
	},
	computed: {
		pickedCount() {
			return this.preview ? pickedIndexes(this.preview.questions, this.picked).length : 0
		},
		quizOnly() {
			return this.preview && this.room && this.room.mode === 'poll' ? quizOnlyCount(this.preview.questions) : 0
		},
		sourceName() {
			if (!this.source) return ''
			return this.source.file ? this.source.file.name : baseName(this.source.path)
		},
		// The list by Moodle category (a head with a tick per category); one group without a head otherwise.
		groups() {
			if (!this.preview) return []
			const qs = this.preview.questions
			const groups = categoryGroups(qs) || [{ category: null, ks: qs.map((q, k) => k) }]
			return groups.map((g, gi) => ({
				key: gi,
				category: g.category,
				ks: g.ks,
				items: g.ks.map((k) => ({ k, q: qs[k] })),
				state: groupState(qs, this.picked, g.ks),
				picked: g.ks.filter((k) => qs[k].valid && this.picked[k]).length,
			}))
		},
	},
	mounted() {
		this.returnFocus = document.activeElement
		document.addEventListener('keydown', this.onDocKey)
		this.$nextTick(() => (this.$refs.device || this.$refs.dialog).focus())
	},
	beforeUnmount() {
		document.removeEventListener('keydown', this.onDocKey)
		refocus(this.returnFocus)
	},
	methods: {
		t,
		n,
		typeLabel,
		onDeviceFile(e) {
			const file = e.target.files && e.target.files[0]
			e.target.value = ''
			if (!file) return
			if (file.size > FILE_MAX) {
				this.error = t('pulse', 'The file is too large (max. %d MB).').replace('%d', String(FILE_MAX / 1024 / 1024))
				return
			}
			this.read({ file })
		},
		// The spreadsheet template, as a download (a request with the session, like the deck export).
		async template(format) {
			if (!TEMPLATE_FORMATS.includes(format)) return
			this.error = ''
			try {
				const res = format === 'csv'
					? await axios.get(importApi('/template.csv'), { responseType: 'blob' })
					: await axios.get(importApi('/template.xlsx'), { responseType: 'blob' })
				const a = document.createElement('a')
				a.href = URL.createObjectURL(res.data)
				a.download = fileNameOf(res.headers?.['content-disposition']) || 'pulse-questions.' + format
				document.body.appendChild(a)
				a.click()
				a.remove()
				setTimeout(() => URL.revokeObjectURL(a.href), 10000)
			} catch (e) {
				this.error = t('pulse', 'Could not download the template.')
			}
		},
		pickFile() {
			const dialogs = window.OC && window.OC.dialogs
			if (!dialogs || typeof dialogs.filepicker !== 'function') {
				this.error = t('pulse', 'The file picker is not available here.')
				return
			}
			dialogs.filepicker(t('pulse', 'Pick a file to import'), (picked) => {
				const p = Array.isArray(picked) ? picked[0] : picked
				if (typeof p === 'string' && p) this.read({ path: p })
			}, false, [], true, dialogs.FILEPICKER_TYPE_CHOOSE)
		},
		// The requests that send the file have no time limit: a file of up to 64 MB on a slow line takes longer.
		async read(source) {
			this.error = ''
			this.busy = true
			try {
				const extra = !this.room ? {} : this.room.sharedId ? { sharedId: this.room.sharedId } : { code: this.room.code }
				const { data } = await axios.post(importApi('/preview'), sourceBody(source, extra))
				this.source = source
				this.preview = data
				this.picked = initialPicks(data.questions)
				this.$nextTick(() => this.$refs.dialog.focus())
			} catch (e) {
				this.error = serverMessage(e, t('pulse', 'Could not read the file.'))
			} finally {
				this.busy = false
			}
		},
		toggleGroup(group, on) {
			this.picked = setGroup(this.preview.questions, this.picked, group.ks, on)
		},
		restart() {
			this.preview = null
			this.source = null
			this.picked = []
			this.error = ''
			this.$nextTick(() => this.$refs.device && this.$refs.device.focus())
		},
		// asNewQuiz: from a poll room's composer, the whole file as a new room of its own mode
		async importAsRoom(asNewQuiz) {
			if (this.busy) return
			this.error = ''
			this.busy = true
			try {
				const extra = asNewQuiz ? {} : { pick: pickedIndexes(this.preview.questions, this.picked) }
				const { data } = await axios.post(importApi(), sourceBody(this.source, extra))
				this.report(data)
				this.$emit('room', data.room)
			} catch (e) {
				this.error = serverMessage(e, t('pulse', 'Could not import the deck.'))
			} finally {
				this.busy = false
			}
		},
		async importInto() {
			if (this.busy) return
			this.error = ''
			this.busy = true
			try {
				const body = sourceBody(this.source, { pick: pickedIndexes(this.preview.questions, this.picked) })
				const { data } = this.room.sharedId
					? await axios.post(sharedApi(this.room.sharedId, '/import'), body)
					: await axios.post(roomApi(this.room.code, '/import'), body)
				this.report(data)
				this.$emit('added', data.polls)
			} catch (e) {
				const msg = serverMessage(e, t('pulse', 'Could not import the deck.'))
				if (e?.response?.status === 409) {
					this.$emit('conflict', msg)
					return
				}
				this.error = msg
			} finally {
				this.busy = false
			}
		},
		report(data) {
			let msg = n('pulse', '%n question imported.', '%n questions imported.', data.added)
			if (data.skipped && data.skipped.length) msg += ' ' + n('pulse', '%n skipped.', '%n skipped.', data.skipped.length)
			if (data.imagesSkipped) msg += ' ' + n('pulse', '%n image left out.', '%n images left out.', data.imagesSkipped)
			showSuccess(msg, 6000)
		},
		cancel() {
			if (this.busy) return
			this.$emit('close')
		},
		onDocKey(e) {
			if (e.key === 'Escape') {
				e.preventDefault()
				this.cancel()
			}
		},
		// Focus trap: Tab stays inside the dialog.
		onKey(e) {
			if (e.key !== 'Tab') return
			const els = Array.from(this.$refs.dialog.querySelectorAll('button, input:not([type="file"]), [tabindex="0"]'))
				.filter((el) => !el.disabled && el.getAttribute('tabindex') !== '-1' && el.offsetParent !== null)
			wrapTab(e, this.$refs.dialog, els)
		},
	},
}
</script>

<style scoped>
.dfi-overlay {
	position: fixed;
	inset: 0;
	z-index: 10000;
	display: grid;
	place-items: center;
	padding: calc(var(--header-height, 50px) + 12px) 16px 12px;
	background: rgba(0, 0, 0, .5);
}
.dfi {
	width: 100%;
	max-width: 620px;
	max-height: calc(100vh - var(--header-height, 50px) - 24px);
	display: flex;
	flex-direction: column;
	background: var(--pulse-bg);
	color: var(--pulse-text);
	border: 1px solid var(--pulse-border);
	border-radius: var(--pulse-r-card);
	box-shadow: var(--pulse-shadow-pop);
	box-sizing: border-box;
	min-width: 0;
}
.dfi:focus { outline: none; }
.dfi-title { margin: 0; padding: 18px 22px 2px; font-size: var(--t-lead); font-weight: 800; }
.dfi-body { flex: 1 1 auto; min-height: 0; overflow-y: auto; padding: 10px 22px 8px; display: flex; flex-direction: column; gap: 10px; }
.dfi-help { margin: 0; font-size: var(--t-sm); color: var(--pulse-text-2); line-height: 1.45; }
.dfi-status { margin: 0; font-weight: 700; }
.dfi-sources { display: flex; flex-wrap: wrap; gap: 10px; }
.dfi-sources .pulse-btn { min-height: 44px; }
.dfi-templates { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 10px; font-size: var(--t-sm); color: var(--pulse-text-2); }
.dfi-templates .pulse-btn { min-height: 44px; }
.dfi-input { position: absolute; width: 1px; height: 1px; opacity: 0; pointer-events: none; }
.dfi-head { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; }
.dfi-name { font-weight: 800; overflow-wrap: anywhere; min-width: 0; }
.dfi-quizonly, .dfi-full { margin: 0; }

.dfi-list { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 8px; }
.dfi-q { border: 1px solid var(--pulse-border); border-radius: var(--pulse-r-el); padding: 8px 12px; min-width: 0; }
.dfi-q.is-off { opacity: .6; }
.dfi-q-head { display: flex; align-items: flex-start; gap: 10px; cursor: pointer; min-height: 44px; }
.dfi-check { flex: 0 0 auto; width: 22px; height: 22px; margin: 2px 0 0 !important; accent-color: var(--pulse-primary); cursor: pointer; }
.dfi-check:disabled { cursor: not-allowed; }
.dfi-q-text { font-weight: 700; overflow-wrap: anywhere; min-width: 0; white-space: pre-line; }
.dfi-q-meta, .dfi-q-reason { display: block; margin: 0 0 2px 32px; font-size: var(--t-sm); color: var(--pulse-text-2); overflow-wrap: anywhere; }
.dfi-q-reason { color: var(--pulse-warn-text, var(--color-warning-text, #7a4d00)); font-weight: 700; }
.dfi-q-notice { display: block; margin: 0 0 2px 32px; font-size: var(--t-sm); color: var(--pulse-text-2); font-style: italic; overflow-wrap: anywhere; }
.dfi-group { display: flex; flex-direction: column; gap: 8px; min-width: 0; }
.dfi-group + .dfi-group { margin-top: 6px; }
.dfi-group-head { display: flex; align-items: center; flex-wrap: wrap; gap: 4px 10px; min-height: 44px; cursor: pointer; padding: 0 2px; min-width: 0; }
.dfi-group-name { font-weight: 800; overflow-wrap: anywhere; min-width: 0; flex: 1 1 12em; }
.dfi-group-count { font-size: var(--t-sm); color: var(--pulse-text-2); white-space: nowrap; }

.dfi-foot { padding: 12px 22px 16px; border-block-start: 1px solid var(--pulse-border); display: flex; flex-direction: column; gap: 10px; }
.dfi-error { margin: 0; }
.dfi-actions { display: flex; align-items: center; justify-content: flex-end; gap: 10px; flex-wrap: wrap; }
.dfi-actions .pulse-btn { min-height: 44px; }

@media (max-width: 480px) {
	.dfi-title, .dfi-body, .dfi-foot { padding-inline: 16px; }
	.dfi-q-meta, .dfi-q-reason, .dfi-q-notice { margin-left: 0; }
	.dfi-actions .pulse-btn { flex: 1 1 auto; }
}
</style>
