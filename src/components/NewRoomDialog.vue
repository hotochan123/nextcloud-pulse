<!--
  - SPDX-FileCopyrightText: 2026 hotochan123
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="nrd-overlay" @click.self="$emit('close')">
		<form ref="dialog"
			class="nrd"
			role="dialog"
			aria-modal="true"
			aria-labelledby="pulse-nrd-title"
			novalidate
			@keydown="onKey"
			@submit.prevent="submit">
			<div class="nrd-head">
				<h2 id="pulse-nrd-title" class="nrd-title">{{ t('pulse', 'New room') }}</h2>
				<button type="button" class="pulse-btn is-tertiary is-icon is-sm nrd-x" :aria-label="t('pulse', 'Close')" :title="t('pulse', 'Close')" @click="$emit('close')"><PulseIcon name="close" size="1em" /></button>
			</div>

			<div class="nrd-field">
				<label for="pulse-nrd-t" class="nrd-label">{{ t('pulse', 'Title') }}</label>
				<input id="pulse-nrd-t"
					ref="title"
					v-model="title"
					class="nrd-input"
					type="text"
					maxlength="80"
					autocomplete="off"
					:placeholder="t('pulse', 'e.g. Parents\' evening 7b')"
					:aria-invalid="titleError ? 'true' : 'false'"
					:aria-describedby="titleError ? 'pulse-nrd-e' : undefined"
					@input="titleError = false">
				<p v-if="titleError" id="pulse-nrd-e" class="nrd-err"><PulseIcon name="warning" size="1em" /> {{ t('pulse', 'Give the room a title – that is how you find it again later.') }}</p>
			</div>

			<div class="nrd-field">
				<span id="pulse-nrd-m" class="nrd-label">{{ t('pulse', 'Type') }}</span>
				<div class="nrd-kinds" role="radiogroup" aria-labelledby="pulse-nrd-m" @keydown="onKindKey">
					<button v-for="k in kinds"
						:key="k.value"
						ref="kinds"
						type="button"
						class="nrd-kind"
						role="radio"
						:aria-checked="mode === k.value ? 'true' : 'false'"
						:tabindex="mode === k.value ? 0 : -1"
						:data-mode="k.value"
						@click="mode = k.value">
						<b><PulseIcon :name="k.value" size="1.05em" /> {{ k.label }}</b>
						<span>{{ k.sentence }}</span>
					</button>
				</div>
			</div>

			<p v-if="error" class="nrd-fail" role="alert"><PulseIcon name="warning" size="1em" /> {{ error }}</p>

			<div class="nrd-foot">
				<button type="button" class="pulse-btn is-tertiary nrd-import" @click="$emit('import')"><PulseIcon name="upload" size="1em" /> {{ t('pulse', 'Import from file …') }}</button>
				<span class="nrd-end">
					<button type="button" class="pulse-btn is-secondary" @click="$emit('close')">{{ t('pulse', 'Cancel') }}</button>
					<button type="submit" class="pulse-btn is-primary nrd-create" :disabled="busy">{{ t('pulse', 'Create room') }}</button>
				</span>
			</div>
		</form>
	</div>
</template>

<script>
/**
 * "New room" (R3): title (required), type and the way to a deck file, instead
 * of the start button that made an untitled room at once. It only collects
 * the input: `create` with {title, mode} (the desk sends the request and
 * passes `busy` and a server `error` back in; the dialog stays open with the
 * input on an error), `import` for "Import from file …", `close` on Escape,
 * ×, "Cancel" or a click beside it; the focus then goes back to the opener.
 */
import { t } from '../util/l10n.js'
import PulseIcon from './ui/PulseIcon.vue'
import { refocus } from '../util/focus.js'

export default {
	name: 'NewRoomDialog',
	components: { PulseIcon },
	props: {
		busy: { type: Boolean, default: false },
		error: { type: String, default: '' },
	},
	emits: ['create', 'import', 'close'],
	data() {
		return { title: '', mode: 'poll', titleError: false }
	},
	computed: {
		kinds() {
			return [
				{ value: 'poll', label: t('pulse', 'Poll'), sentence: t('pulse', 'Anonymous, results') },
				{ value: 'quiz', label: t('pulse', 'Quiz'), sentence: t('pulse', 'Names, points, leaderboard') },
			]
		},
	},
	mounted() {
		this.opener = document.activeElement
		this.$nextTick(() => this.$refs.title.focus())
	},
	beforeUnmount() {
		refocus(this.opener)
	},
	methods: {
		t,
		submit() {
			if (this.busy) return
			const title = this.title.trim()
			if (!title) {
				this.titleError = true
				this.$nextTick(() => this.$refs.title.focus())
				return
			}
			this.$emit('create', { title, mode: this.mode })
		},
		onKindKey(e) {
			const step = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[e.key]
			if (!step) return
			e.preventDefault()
			const at = this.kinds.findIndex((k) => k.value === this.mode)
			const next = this.kinds[(at + step + this.kinds.length) % this.kinds.length]
			this.mode = next.value
			this.$nextTick(() => {
				const el = this.$refs.dialog.querySelector('.nrd-kind[data-mode="' + next.value + '"]')
				if (el) el.focus()
			})
		},
		onKey(e) {
			if (e.key === 'Escape') {
				e.preventDefault()
				e.stopPropagation()
				this.$emit('close')
				return
			}
			if (e.key !== 'Tab') return
			const els = Array.from(this.$refs.dialog.querySelectorAll('button:not(:disabled), input'))
				.filter((el) => el.getAttribute('tabindex') !== '-1')
			if (!els.length) return
			const first = els[0]
			const last = els[els.length - 1]
			if (e.shiftKey && document.activeElement === first) {
				e.preventDefault()
				last.focus()
			} else if (!e.shiftKey && document.activeElement === last) {
				e.preventDefault()
				first.focus()
			}
		},
	},
}
</script>

<style scoped>
.nrd-overlay {
	position: fixed;
	inset: 0;
	/* under PulseConfirm (10000) and the AI notice (10001) */
	z-index: 9990;
	display: grid;
	place-items: center;
	padding: calc(var(--header-height, 50px) + 12px) 16px 12px;
	background: rgba(0, 0, 0, .5);
}
.nrd {
	width: 100%;
	max-width: 520px;
	max-height: calc(100vh - var(--header-height, 50px) - 24px);
	max-height: calc(100dvh - var(--header-height, 50px) - 24px);
	overflow-y: auto;
	display: flex;
	flex-direction: column;
	gap: 16px;
	padding: 18px 22px 16px;
	margin: 0;
	background: var(--pulse-bg);
	color: var(--pulse-text);
	border: 1px solid var(--pulse-border);
	border-radius: var(--pulse-r-card);
	box-shadow: var(--pulse-shadow-pop);
	box-sizing: border-box;
}
.nrd-head { display: flex; align-items: center; gap: 10px; }
.nrd-title { margin: 0; flex: 1 1 auto; min-width: 0; font-size: var(--t-lead); font-weight: 700; }
.nrd-field { display: flex; flex-direction: column; gap: 6px; min-width: 0; }
.nrd-label { font-weight: 600; font-size: 14px; }
.nrd-input {
	width: 100%;
	min-height: 44px;
	margin: 0;
	box-sizing: border-box;
	font-size: 16px;
}
.nrd-input[aria-invalid="true"] { border-color: var(--pulse-error); }
.nrd-err, .nrd-fail {
	display: flex;
	align-items: flex-start;
	gap: 6px;
	margin: 0;
	color: var(--pulse-error);
	font-size: 14px;
	overflow-wrap: anywhere;
}
.nrd-err :deep(svg), .nrd-fail :deep(svg) { margin-top: 0.15em; }
.nrd-kinds { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
.nrd-kind {
	all: unset;
	box-sizing: border-box;
	display: flex;
	flex-direction: column;
	gap: 4px;
	min-height: 44px;
	padding: 12px 14px;
	border: 1px solid var(--pulse-border-strong);
	border-radius: var(--pulse-r-el);
	cursor: pointer;
	min-width: 0;
	overflow-wrap: anywhere;
}
.nrd-kind b { display: flex; align-items: center; gap: 6px; font-weight: 700; }
.nrd-kind span { color: var(--pulse-text-2); font-size: 14px; }
.nrd-kind:hover { background: var(--pulse-hover); }
.nrd-kind[aria-checked="true"] { border: 2px solid var(--pulse-primary); padding: 11px 13px; }
.nrd-kind:focus-visible { outline: 2px solid var(--pulse-primary); outline-offset: 2px; }
.nrd-foot { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; }
.nrd-end { display: flex; gap: 10px; margin-inline-start: auto; flex-wrap: wrap; }

@media (max-width: 759px) {
	.nrd { padding: 14px 14px 12px; }
	.nrd-kinds { grid-template-columns: 1fr; }
	.nrd-foot .pulse-btn { min-height: 44px; }
	.nrd .nrd-x { width: 44px; min-width: 44px; min-height: 44px; }
	.nrd-end { width: 100%; }
	.nrd-end .pulse-btn { flex: 1 1 auto; }
}
</style>
