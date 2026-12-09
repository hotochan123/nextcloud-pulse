<!--
  - SPDX-FileCopyrightText: 2026 hotochan123
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="rsd-overlay" @click.self="$emit('close')">
		<div ref="dialog"
			class="rsd"
			role="dialog"
			aria-modal="true"
			aria-labelledby="pulse-rsd-title"
			tabindex="-1"
			@keydown="onKey">
			<div class="rsd-head">
				<h2 id="pulse-rsd-title" class="rsd-title">{{ t('pulse', 'How the session runs') }}</h2>
				<button type="button" class="pulse-btn is-tertiary is-icon is-sm rsd-x" :aria-label="t('pulse', 'Close')" :title="t('pulse', 'Close')" @click="$emit('close')"><PulseIcon name="close" size="1em" /></button>
			</div>
			<section v-for="s in sections" :key="s.key" class="rsd-sec" :aria-labelledby="'pulse-rsd-' + s.key">
				<h3 :id="'pulse-rsd-' + s.key" class="rsd-sec-title">{{ s.title }}</h3>
				<div v-for="it in s.items" :key="it.key" class="rsd-item" :data-setting="it.key">
					<template v-if="it.kind === 'segment'">
						<PulseSegmented :model-value="it.value"
							:options="it.options"
							:label="it.label"
							:disabled="!!it.hint"
							:aria-describedby="(it.hint || it.sentence) ? 'pulse-rsd-d-' + it.key : undefined"
							@update:model-value="$emit('change', it.key)" />
						<p v-if="it.hint || it.sentence" :id="'pulse-rsd-d-' + it.key" class="rsd-sentence" :class="{ 'is-hint': it.hint }">{{ it.hint || it.sentence }}</p>
					</template>
					<button v-else
						type="button"
						class="pulse-switch"
						role="switch"
						:aria-checked="it.checked ? 'true' : 'false'"
						:aria-labelledby="'pulse-rsd-l-' + it.key"
						:aria-describedby="'pulse-rsd-d-' + it.key"
						:disabled="!!it.hint"
						@click="$emit('change', it.key)">
						<span class="pulse-switch-track" aria-hidden="true" />
						<span class="pulse-switch-text">
							<span :id="'pulse-rsd-l-' + it.key" class="pulse-switch-label">{{ it.label }}</span>
							<small :id="'pulse-rsd-d-' + it.key" class="pulse-switch-sentence" :class="{ 'is-hint': it.hint }">{{ it.hint || it.sentence }}</small>
						</span>
					</button>
				</div>
			</section>
			<div class="rsd-foot">
				<button ref="done" type="button" class="pulse-btn is-primary" @click="$emit('close')">{{ t('pulse', 'All set') }}</button>
			</div>
		</div>
	</div>
</template>

<script>
/**
 * The deck's room settings as one dialog (instead of check marks in the deck
 * menu): flow, joining, projector and AI. It only shows the state it gets
 * (`sections` from util/room-settings.js) and emits `change` with the key of
 * the setting the user flipped; the desk runs the request (with its
 * confirmations) and passes the new state back in. `close` on Escape, ×,
 * "All set" or a click beside it; the focus then goes back to the opener.
 *
 * Below the confirmation dialogs (PulseConfirm, the AI notice), which a
 * switch may open on top of it.
 */
import PulseIcon from './ui/PulseIcon.vue'
import PulseSegmented from './ui/PulseSegmented.vue'
import { refocus, wrapTab } from '../util/focus.js'

export default {
	name: 'RoomSettingsDialog',
	components: { PulseIcon, PulseSegmented },
	props: {
		sections: { type: Array, required: true },
	},
	emits: ['close', 'change'],
	mounted() {
		this.opener = document.activeElement
		this.$nextTick(() => {
			const first = this.$refs.dialog.querySelector('[role="radio"][tabindex="0"]:not(:disabled), .pulse-switch:not(:disabled)')
			;(first || this.$refs.done).focus()
		})
	},
	beforeUnmount() {
		refocus(this.opener)
	},
	methods: {
		// Back to the setting after its request (a confirmation took the focus
		// to the body). Leaves it alone while another dialog holds it.
		focusSetting(key) {
			const at = document.activeElement
			if (at && at !== document.body && this.$refs.dialog.contains(at)) return
			if (at && at !== document.body && at.closest && at.closest('[role="dialog"], [role="alertdialog"]')) return
			const box = this.$refs.dialog.querySelector('[data-setting="' + key + '"]')
			const el = box && (box.querySelector('[role="radio"][aria-checked="true"]:not(:disabled), .pulse-switch:not(:disabled)'))
			;(el || this.$refs.done).focus()
		},
		onKey(e) {
			if (e.key === 'Escape') {
				e.preventDefault()
				e.stopPropagation()
				this.$emit('close')
				return
			}
			if (e.key !== 'Tab') return
			const els = Array.from(this.$refs.dialog.querySelectorAll('button:not(:disabled)'))
				.filter((el) => el.getAttribute('tabindex') !== '-1')
			wrapTab(e, this.$refs.dialog, els)
		},
	},
}
</script>

<style scoped>
.rsd-overlay {
	position: fixed;
	inset: 0;
	/* under PulseConfirm (10000) and the AI notice (10001) */
	z-index: 9990;
	display: grid;
	place-items: center;
	padding: calc(var(--header-height, 50px) + 12px) 16px 12px;
	background: rgba(0, 0, 0, .5);
}
.rsd {
	width: 100%;
	max-width: 620px;
	max-height: calc(100vh - var(--header-height, 50px) - 24px);
	max-height: calc(100dvh - var(--header-height, 50px) - 24px);
	overflow-y: auto;
	display: flex;
	flex-direction: column;
	gap: 14px;
	padding: 18px 22px 16px;
	background: var(--pulse-bg);
	color: var(--pulse-text);
	border: 1px solid var(--pulse-border);
	border-radius: var(--pulse-r-card);
	box-shadow: var(--pulse-shadow-pop);
	box-sizing: border-box;
}
.rsd:focus { outline: none; }
.rsd-head { display: flex; align-items: center; gap: 10px; }
.rsd-title { margin: 0; flex: 1 1 auto; min-width: 0; font-size: var(--t-lead); font-weight: 700; overflow-wrap: anywhere; }
.rsd-x { flex: 0 0 auto; }
.rsd-sec { display: flex; flex-direction: column; gap: 10px; padding-top: 12px; border-top: 1px solid var(--pulse-border); }
.rsd-sec-title { margin: 0; font-size: var(--t-cap); letter-spacing: .08em; text-transform: uppercase; color: var(--pulse-text-2); font-weight: 600; }
.rsd-item { display: flex; flex-direction: column; gap: 4px; min-width: 0; }
.rsd-item :deep(.pseg) { max-width: 100%; box-sizing: border-box; align-self: flex-start; }
.rsd-sentence { margin: 0; font-size: var(--t-cap); color: var(--pulse-text-2); }
.rsd-foot { display: flex; justify-content: flex-end; gap: 8px; }
.rsd-foot .pulse-btn { min-height: 44px; }

/* Switch (D9): track + label + sentence; the state shows as the knob's side and
   the filled track, never as colour alone. */
.pulse-switch {
	display: flex;
	align-items: center;
	gap: 12px;
	min-height: 44px;
	width: 100%;
	margin: 0;
	padding: 4px 6px;
	background: transparent;
	border: 0;
	border-radius: 8px;
	color: inherit;
	font: inherit;
	text-align: start;
	cursor: pointer;
}
.pulse-switch:hover:not(:disabled) { background: var(--pulse-hover); }
.pulse-switch:focus:not(:hover), .pulse-switch:active:not(:hover) { background: transparent; }
.pulse-switch:disabled { cursor: not-allowed; }
.pulse-switch:disabled .pulse-switch-track { opacity: .5; }
.pulse-switch:focus-visible { outline: 2px solid var(--pulse-primary); outline-offset: 2px; border-radius: 6px; }
.pulse-switch-track {
	position: relative;
	flex: 0 0 auto;
	width: 40px;
	height: 24px;
	border-radius: 12px;
	box-sizing: border-box;
	background: var(--pulse-fill);
	border: 2px solid var(--pulse-text-2);
}
.pulse-switch-track::after {
	content: "";
	position: absolute;
	inset-inline-start: 2px;
	top: 2px;
	width: 16px;
	height: 16px;
	border-radius: 50%;
	background: var(--pulse-text-2);
}
.pulse-switch[aria-checked="true"] .pulse-switch-track { background: var(--pulse-primary); border-color: var(--pulse-primary); }
.pulse-switch[aria-checked="true"] .pulse-switch-track::after { inset-inline-start: 18px; background: var(--pulse-bg); }
@media (prefers-reduced-motion: no-preference) {
	.pulse-switch-track, .pulse-switch-track::after { transition: background-color .15s, inset-inline-start .15s; }
}
.pulse-switch-text { display: flex; flex-direction: column; gap: 2px; min-width: 0; }
.pulse-switch-label { font-size: var(--t-sm); font-weight: 600; overflow-wrap: anywhere; }
.pulse-switch-sentence { font-size: var(--t-cap); color: var(--pulse-text-2); overflow-wrap: anywhere; }
.is-hint { color: var(--pulse-text); font-style: italic; }

@media (max-width: 759px) {
	.rsd-overlay { padding: calc(var(--header-height, 50px) + 8px) 8px 8px; }
	.rsd { padding: 16px 14px 14px; }
	.rsd-item :deep(.pseg-item) { min-height: 44px; }
}
</style>
