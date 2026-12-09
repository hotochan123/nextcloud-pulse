<!--
  - SPDX-FileCopyrightText: 2026 hotochan123
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="myrooms">
		<template v-if="listed">
			<!-- Head (R2): the count of all my rooms, ⋯ with the rarer ways in, and the one
			     filled button of the page. While the dialog is open its button is the filled one. -->
			<header class="rl-head">
				<h1 class="rl-title">{{ t('pulse', 'My rooms') }}</h1>
				<span v-if="!loadError" class="rl-count">{{ rooms.length }}</span>
				<span class="rl-end">
					<PulseMenu :items="headMenu" :label="t('pulse', 'More actions')" />
					<button type="button" class="pulse-btn rl-new" :class="dialogOpen ? 'is-secondary' : 'is-primary'" @click="$emit('new')">
						<PulseIcon name="plus" size="1.05em" /> {{ t('pulse', 'New room') }}
					</button>
				</span>
			</header>

			<!-- The list could not be loaded: the notice stands where the list would. -->
			<div v-if="loadError" class="pulse-notice is-warn rl-loaderr" role="alert">
				<PulseIcon name="warning" size="20px" class="pulse-notice-ico" />
				<span class="rl-loaderr-txt">
					<strong>{{ t('pulse', 'Your rooms could not be loaded') }}</strong>
					{{ t('pulse', 'Probably the connection is gone. Nothing was lost.') }}
				</span>
				<button ref="reload" type="button" class="pulse-btn is-secondary is-sm rl-reload" @click="$emit('reload')">{{ t('pulse', 'Load again') }}</button>
			</div>

			<template v-else>
				<!-- Search, type filter, order (R2). Lives in this page only. -->
				<div class="rl-tools">
					<label class="rl-search">
						<PulseIcon name="search" size="1.1em" class="rl-search-ico" />
						<input ref="search"
							v-model="query"
							class="rl-search-input"
							type="search"
							autocomplete="off"
							:aria-label="t('pulse', 'Search rooms')"
							:placeholder="t('pulse', 'Search rooms')">
					</label>
					<PulseSegmented v-model="filter" class="rl-filter" :options="filterOptions" :label="t('pulse', 'Type')" />
					<label class="rl-sort">
						<span class="rl-sort-lbl">{{ t('pulse', 'Sort') }}</span>
						<select v-model="sort" class="rl-sort-sel">
							<option value="used">{{ t('pulse', 'Last used') }}</option>
							<option value="name">{{ t('pulse', 'Name') }}</option>
						</select>
					</label>
				</div>

				<p v-if="!shown.length" class="rl-nohit">
					<span class="rl-nohit-txt">{{ noHitText }}</span>
					<button type="button" class="pulse-btn is-tertiary is-sm rl-reset" @click="resetSearch">{{ t('pulse', 'Reset search') }}</button>
				</p>
			</template>

			<div v-if="!loadError && shown.length" class="rr-cols" aria-hidden="true">
				<span>{{ t('pulse', 'Room') }}</span><span>{{ t('pulse', 'Last used') }}</span><span>{{ t('pulse', 'Last round') }}</span><span />
			</div>
			<!-- One row per room (D14): title, type, questions and state; when it was last
			     used; its last round; results and ⋯. Never the room code: the row is read
			     on a laptop that may be on the projector. -->
			<ol v-if="!loadError && shown.length" class="myrooms-list">
				<li v-for="r in shown" :key="r.code" class="pulse-room-row myroom">
					<div class="rr-main">
						<button type="button" class="rr-open myroom-hit" :aria-label="r.title ? t('pulse', 'Open {title}', { title: r.title }) : t('pulse', 'Open untitled room')" @click="$emit('open', r.code)">
							<span class="myroom-title" :class="{ 'is-untitled': !r.title }">{{ r.title || t('pulse', 'Untitled') }}</span>
						</button>
						<span class="myroom-meta">
							<span class="pulse-chip myroom-type" :class="r.mode === 'quiz' ? 'is-quiz' : 'is-accent'"><PulseIcon :name="r.mode === 'quiz' ? 'quiz' : 'poll'" size="1em" /> {{ r.mode === 'quiz' ? t('pulse', 'Quiz') : t('pulse', 'Poll') }}</span>
							<span class="myroom-count">{{ n('pulse', '%n question', '%n questions', r.pollCount) }}</span>
							<span v-if="chipOf(r)" class="pulse-chip myroom-chip myroom-state" :class="chipOf(r).cls"><span v-if="chipOf(r).dot" class="pulse-chip-dot" />{{ chipOf(r).label }}</span>
							<span v-if="r.shareCount" class="pulse-chip myroom-chip myroom-shared"><PulseIcon name="users" size="1em" /> {{ t('pulse', 'Shared') }}</span>
							<button v-if="!r.title" type="button" class="pulse-btn is-tertiary is-sm rr-front myroom-settitle" @click="$emit('rename', r.code)"><PulseIcon name="edit" size="1em" /> {{ t('pulse', 'Set title') }}</button>
						</span>
					</div>
					<div class="rr-used">
						<span class="rr-lbl">{{ t('pulse', 'Last used:') }}</span>
						<b>{{ usedOf(r).day }}</b>
						<span class="rr-sub">{{ usedOf(r).ago }}</span>
					</div>
					<div class="rr-round">
						<template v-if="roundOf(r)">
							<span class="rr-lbl">{{ t('pulse', 'Last round:') }}</span>
							<b class="rr-num">{{ roundOf(r).people }}</b>
							<span class="rr-sub">{{ roundOf(r).day }}</span>
						</template>
						<span v-else class="rr-sub rr-none">{{ t('pulse', 'no round yet') }}</span>
					</div>
					<div class="rr-acts rr-front">
						<button v-if="r.hasResults"
							type="button"
							class="pulse-btn is-tertiary is-icon is-sm rr-results"
							:title="t('pulse', 'Results')"
							:aria-label="t('pulse', 'Results of {title}', { title: r.title || t('pulse', 'Untitled') })"
							@click="$emit('results', r.code)">
							<PulseIcon name="poll" size="1.1em" />
						</button>
						<PulseMenu :items="menuFor(r)" :label="t('pulse', 'Actions for {title}', { title: r.title || t('pulse', 'Untitled') })" small />
					</div>
				</li>
			</ol>
		</template>

		<!-- Decks colleagues shared with me: never their code, never their results. -->
		<template v-if="shared.length">
			<h2 class="myrooms-head myrooms-head--shared">{{ t('pulse', 'Shared with me') }}</h2>
			<ol class="myrooms-list sharedrooms-list">
				<li v-for="r in shared" :key="'s' + r.id" class="pulse-room-row myroom">
					<div class="rr-main">
						<button type="button" class="rr-open myroom-hit" :aria-label="t('pulse', 'Open the deck {title} of {name}', { title: r.title || t('pulse', 'Untitled deck'), name: r.ownerName })" @click="$emit('open-shared', r)">
							<span class="myroom-title" :class="{ 'is-untitled': !r.title }">{{ r.title || t('pulse', 'Untitled deck') }}</span>
						</button>
						<span class="myroom-meta">
							<span class="pulse-chip myroom-type" :class="r.mode === 'quiz' ? 'is-quiz' : 'is-accent'"><PulseIcon :name="r.mode === 'quiz' ? 'quiz' : 'poll'" size="1em" /> {{ r.mode === 'quiz' ? t('pulse', 'Quiz') : t('pulse', 'Poll') }}</span>
							<span class="myroom-count">{{ n('pulse', '%n question', '%n questions', r.pollCount) }}</span>
						</span>
					</div>
					<div class="rr-used">
						<b>{{ t('pulse', 'from {name}', { name: r.ownerName }) }}</b>
					</div>
					<div class="rr-round">
						<span class="rr-sub">{{ r.permission === 'edit' ? t('pulse', 'Also edit') : t('pulse', 'Use and copy') }}</span>
					</div>
					<div class="rr-acts" />
				</li>
			</ol>
		</template>
	</div>
</template>

<script>
/*
 * "My rooms" and "Shared with me" as rows (R1), with the head, search, type
 * filter and order of the list (R2) and its error states. The parent owns the
 * data and every action; search, filter and order live here, in this page only.
 * `listed` = show my rooms (head, tools, list); false on the landing, where
 * only "Shared with me" may follow.
 * Events: open(code), rename(code), results(code), open-shared(row), new,
 * import, reload.
 */
import { t, n } from '../util/l10n.js'
import { getCanonicalLocale } from '@nextcloud/l10n'
import { usedDay, stateChip, roundLine, filterRooms } from '../util/room-list.js'
import PulseIcon from './ui/PulseIcon.vue'
import PulseMenu from './ui/PulseMenu.vue'
import PulseSegmented from './ui/PulseSegmented.vue'

export default {
	name: 'RoomList',
	components: { PulseIcon, PulseMenu, PulseSegmented },
	props: {
		rooms: { type: Array, default: () => [] },
		shared: { type: Array, default: () => [] },
		// The ⋯ entries of a room (share, copy, export, delete).
		menuFor: { type: Function, required: true },
		// Server time in seconds, for a self-paced window's chip.
		nowServer: { type: Number, default: 0 },
		// Show my rooms with their head and tools (false: the landing stands above).
		listed: { type: Boolean, default: true },
		// GET /rooms failed: a notice instead of the list.
		loadError: { type: Boolean, default: false },
		// "New room" is open: its dialog has the filled button.
		dialogOpen: { type: Boolean, default: false },
		// The phones' join page, for "Join a room" in ⋯.
		joinHref: { type: String, default: '' },
	},
	emits: ['open', 'rename', 'results', 'open-shared', 'new', 'import', 'reload'],
	data() {
		return { query: '', filter: 'all', sort: 'used' }
	},
	computed: {
		shown() {
			return filterRooms(this.rooms, { query: this.query, filter: this.filter, sort: this.sort, untitled: t('pulse', 'Untitled'), locale: getCanonicalLocale() })
		},
		filterOptions() {
			return [
				{ value: 'all', label: t('pulse', 'All') },
				{ value: 'poll', label: t('pulse', 'Polls') },
				{ value: 'quiz', label: t('pulse', 'Quiz') },
			]
		},
		noHitText() {
			const q = this.query.trim()
			if (!q) return t('pulse', 'No room of this type.')
			return this.filter === 'all'
				? t('pulse', 'No room matches „{query}“.', { query: q })
				: t('pulse', 'No room matches „{query}“ in this filter.', { query: q })
		},
		headMenu() {
			return [
				{ key: 'import', label: t('pulse', 'Import a deck'), icon: 'upload', act: () => this.$emit('import') },
				{ key: 'join', label: t('pulse', 'Join a room'), icon: 'login', act: () => window.open(this.joinHref, '_blank', 'noopener') },
			]
		},
	},
	methods: {
		t,
		n,
		// "Reset search": search and filter back, the focus into the search field.
		resetSearch() {
			this.query = ''
			this.filter = 'all'
			this.$nextTick(() => { if (this.$refs.search) this.$refs.search.focus() })
		},
		chipOf(r) {
			return stateChip(r, this.nowServer)
		},
		usedOf(r) {
			return usedDay(r.lastUsedAt || r.createdAt, Date.now())
		},
		roundOf(r) {
			return roundLine(r)
		},
	},
}
</script>

<style scoped>
.myrooms { text-align: left; container-type: inline-size; }
@media (max-width: 1199px) { .myrooms { margin-top: 8px; } }
.myrooms-head { font-size: 15px; text-transform: uppercase; letter-spacing: 0.08em; color: var(--pulse-text-2); margin: 0 0 8px; }
.myrooms-head--shared { margin-top: 32px; }
.myrooms-list { list-style: none; margin: 0; padding: 0; }

/* Head: title, count, ⋯ and "New room" on one line; they wrap below each other
   rather than run past the edge. */
.rl-head { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 12px; margin: 0 0 14px; }
.rl-title { margin: 0; font-size: 28px; line-height: 1.2; font-weight: 700; }
.rl-count { color: var(--pulse-text-2); font-size: 18px; font-variant-numeric: tabular-nums; }
.rl-end { display: flex; align-items: center; gap: 10px; margin-inline-start: auto; }
.rl-new { white-space: nowrap; }

/* Tools: search grows, filter and order beside it; below 760 px the search
   takes its own line. */
.rl-tools { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 14px; margin: 0 0 12px; }
.rl-search { position: relative; flex: 1 1 260px; min-width: 0; display: block; }
.rl-search-ico { position: absolute; inset-inline-start: 12px; top: 50%; transform: translateY(-50%); color: var(--pulse-text-2); pointer-events: none; }
.rl-search-input { width: 100%; min-height: 40px; margin: 0; padding-inline-start: 38px !important; box-sizing: border-box; font-size: 15px; }
.rl-filter { flex: 0 0 auto; max-width: 100%; }
.rl-sort { display: flex; align-items: center; gap: 8px; flex: 0 0 auto; font-size: 14px; color: var(--pulse-text-2); }
.rl-sort-sel { min-height: 40px; margin: 0; max-width: 100%; }

/* Error states sit where the list would be. */
.rl-loaderr { align-items: center; flex-wrap: wrap; }
.rl-loaderr-txt { flex: 1 1 240px; min-width: 0; color: var(--pulse-text); overflow-wrap: anywhere; }
.rl-nohit { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; margin: 0; padding: 18px 8px; color: var(--pulse-text-2); border-top: 1px solid var(--pulse-border); }
.rl-nohit-txt { min-width: 0; overflow-wrap: anywhere; }

/* Narrow list (a phone, or the right column of a small laptop): title and ⋯
   on top, "Last used" and "Last round" as short labelled lines below. */
.rr-cols { display: none; }
.pulse-room-row {
	position: relative;
	display: grid;
	grid-template-columns: minmax(0, 1fr) auto;
	gap: 4px 10px;
	align-items: center;
	padding: 12px 8px;
	border-bottom: 1px solid var(--pulse-border);
}
.pulse-room-row:hover { background: var(--pulse-hover); }
.rr-main { grid-column: 1; min-width: 0; }
.rr-acts { grid-column: 2; grid-row: 1; align-self: start; display: flex; gap: 4px; justify-content: flex-end; }
.rr-used, .rr-round { grid-column: 1 / -1; display: flex; flex-wrap: wrap; gap: 0 6px; font-size: 14px; min-width: 0; }
.rr-used b, .rr-round b { font-weight: 400; }
.rr-lbl, .rr-sub { color: var(--pulse-text-2); }
.rr-num { font-variant-numeric: tabular-nums; }

/* The title button stretches over the whole row: a click anywhere opens the
   room; the buttons on top of it (results, ⋯, "Set title") stay their own. */
.rr-open {
	all: unset;
	display: block;
	min-width: 0;
	cursor: pointer;
}
.rr-open::after { content: ""; position: absolute; inset: 0; }
.rr-open:focus-visible { outline: none; }
.pulse-room-row:has(.rr-open:focus-visible) { outline: 2px solid var(--pulse-primary); outline-offset: -2px; border-radius: var(--pulse-r-el); }
.rr-front { position: relative; z-index: 1; }
.myroom-title { display: block; font-size: 18px; font-weight: 700; line-height: 1.25; overflow-wrap: anywhere; }
.myroom-title.is-untitled { font-weight: 400; font-style: italic; color: var(--pulse-text-2); }
.myroom-meta { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 8px; margin-top: 4px; font-size: 13px; color: var(--pulse-text-2); }
.myroom-type, .myroom-chip { font-size: 12px; }
.myroom-chip { font-variant-numeric: tabular-nums; }
.myroom-settitle { white-space: nowrap; }

/* Wide list: columns with a header row. */
@container (min-width: 720px) {
	.rr-cols, .pulse-room-row { grid-template-columns: minmax(0, 1fr) 170px 150px 88px; gap: 16px; }
	.rr-cols {
		display: grid;
		padding: 6px 14px;
		font-size: 12px; letter-spacing: 0.06em; text-transform: uppercase; font-weight: 600;
		color: var(--pulse-text-2);
		border-bottom: 1px solid var(--pulse-border-strong);
	}
	.pulse-room-row { padding: 12px 14px; }
	.rr-used, .rr-round { grid-column: auto; grid-row: 1; display: block; }
	.rr-used { grid-column: 2; }
	.rr-round { grid-column: 3; }
	.rr-acts { grid-column: 4; align-self: center; }
	.rr-used b, .rr-round b { display: block; font-weight: 600; color: var(--pulse-text); }
	.rr-sub { display: block; }
	.rr-lbl { display: none; }
}

/* Fingers: 44 px for everything tappable below 760 px. */
@media (max-width: 759px) {
	.myroom-settitle,
	.rr-acts :deep(.pulse-btn.is-sm) { min-height: 44px; }
	.rr-acts :deep(.pulse-btn.is-icon.is-sm) { width: 44px; }
	.myroom-title { font-size: 16px; }
	.rl-title { font-size: 24px; }
	.rl-search { flex-basis: 100%; }
	.rl-search-input, .rl-sort-sel, .rl-reload, .rl-reset { min-height: 44px; }
	.rl-new { min-height: 44px; }
	.rl-filter :deep(.pseg-item) { min-height: 44px; }
	.rl-end :deep(.pulse-menu > .pulse-btn) { min-height: 44px; min-width: 44px; }
}
</style>
