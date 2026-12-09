<!--
  - SPDX-FileCopyrightText: 2026 hotochan123
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="pulse-type-pick" @keydown.esc="onEsc">
		<div class="pulse-type-pick-head">
			<h3 class="pulse-type-pick-title">{{ first ? t('pulse', 'No questions yet – what do you start with?') : t('pulse', 'New question: which type?') }}</h3>
			<span class="pulse-type-pick-end">
				<button v-if="showFile" type="button" class="pulse-btn is-secondary is-sm type-pick-file" @click="$emit('file')"><PulseIcon name="upload" size="1em" /> {{ t('pulse', 'From file') }}</button>
				<button v-if="showAi" type="button" class="pulse-btn is-secondary is-sm type-pick-ai" @click="$emit('ai')"><PulseIcon name="sparkle" size="1em" class="type-pick-ai-ico" /> {{ t('pulse', 'Draft with AI') }}</button>
				<button v-if="!first" type="button" class="pulse-btn is-tertiary is-icon is-sm type-pick-close" :title="t('pulse', 'Cancel')" :aria-label="t('pulse', 'Cancel')" @click="$emit('close')"><PulseIcon name="close" size="1.05em" /></button>
			</span>
		</div>
		<ul class="pulse-type-grid">
			<li v-for="o in options" :key="o.value">
				<button type="button" class="pulse-type" :data-type="o.value" @click="$emit('pick', o.value)">
					<b class="pulse-type-name">{{ o.label }}</b>
					<span class="pulse-type-hint">{{ o.hint }}</span>
				</button>
			</li>
		</ul>
	</div>
</template>

<script>
/*
 * TypeGrid (D10): the type choice of a new question, in the place where its
 * composer will open. Each type with its name and one sentence, so nothing
 * has to wrap as the old segmented row did; next to it the other two ways to
 * get questions (from a file, drafted with AI). Escape and × close it, except
 * in an empty deck, where it is the empty state itself.
 */
import PulseIcon from './ui/PulseIcon.vue'

export default {
	name: 'TypeGrid',
	components: { PulseIcon },
	props: {
		options: { type: Array, required: true },
		first: { type: Boolean, default: false },
		showFile: { type: Boolean, default: false },
		showAi: { type: Boolean, default: false },
		// Focus the first type when shown (not for the empty state on load).
		autofocus: { type: Boolean, default: false },
	},
	emits: ['pick', 'close', 'file', 'ai'],
	mounted() {
		if (this.autofocus) this.focusFirst(10)
	},
	methods: {
		// The grid comes through a deferred Teleport: it may reach the page a frame
		// after it is mounted, so try again until the first type holds the focus.
		focusFirst(tries) {
			const b = this.$el && this.$el.querySelector ? this.$el.querySelector('.pulse-type') : null
			if (b && b.isConnected) b.focus()
			if ((!b || document.activeElement !== b) && tries > 0) requestAnimationFrame(() => this.focusFirst(tries - 1))
		},
		onEsc(e) {
			if (this.first) return
			e.stopPropagation()
			this.$emit('close')
		},
	},
}
</script>

<style scoped>
.pulse-type-pick { display: grid; gap: 14px; padding: 16px 18px 18px; border: 1px solid var(--pulse-border); border-radius: var(--pulse-r-card); background: var(--pulse-bg); text-align: start; }
.pulse-type-pick-head { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; }
.pulse-type-pick-title { margin: 0; font-size: var(--t-body, 16px); font-weight: 600; flex: 1 1 14em; min-width: 0; }
.pulse-type-pick-end { display: flex; flex-wrap: wrap; gap: 8px; margin-inline-start: auto; }
.type-pick-ai-ico { color: var(--pulse-ai); }
/* Fit by rule: as many columns as fit names of up to ~16 characters (German
   "Mehrfachauswahl"), so a name never breaks; one column on a phone. */
.pulse-type-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 11.5rem), 1fr)); gap: 8px; margin: 0; padding: 0; list-style: none; }
.pulse-type-grid > li { display: flex; min-width: 0; }
.pulse-type {
	display: grid; align-content: start; gap: 4px; width: 100%; min-height: 84px; margin: 0;
	padding: 12px 14px; text-align: start; cursor: pointer;
	border: 1px solid var(--pulse-border-strong); border-radius: var(--pulse-r-el);
	background: var(--pulse-bg); color: var(--pulse-text); font: inherit;
}
.pulse-type:hover { background: var(--pulse-hover); }
.pulse-type:focus-visible { outline: 2px solid var(--pulse-primary); outline-offset: 2px; }
.pulse-type-name { font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.pulse-type-hint { font-size: var(--t-cap, 13px); line-height: 1.4; color: var(--pulse-text-2); overflow-wrap: anywhere; }
@media (max-width: 759px) {
	.pulse-type { min-height: 64px; }
	.pulse-type-pick { padding: 14px 12px; }
	.pulse-type-pick .pulse-btn.is-sm { min-height: 44px; }
	.pulse-type-pick .pulse-btn.is-icon.is-sm { width: 44px; }
}
</style>
