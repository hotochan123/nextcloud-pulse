/**
 * SPDX-FileCopyrightText: 2026 hotochan123
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/*
 * Pulse -> Knorke: the answers of a free-text or word-cloud question as
 * sticky notes in a new frame on a Knorke board. The moderator's browser
 * talks to Knorke's own HTTP API (protocol 2, docs/PROTOKOLL.md of Knorke)
 * with the moderator's session, so Knorke's own permission checks apply and
 * Pulse stores nothing. This file is the pure part: which answers go, the
 * note texts, where the frame sits, ids, z keys and the batches of ops.
 * No Vue, no axios: runnable under plain `node` (dev/unit/knorke.test.mjs).
 */

/** Knorke's sync protocol this code speaks. */
export const KNORKE_PROTOCOL = 2
/** Most ops per /sync request (Knorke answers 400 above). */
export const MAX_OPS = 200
/** Note text limit of Knorke is 6000 code points; leave room for "\n×n". */
export const TEXT_MAX = 5990
/** Frame and board titles: 200 code points. */
export const TITLE_MAX = 200

export const NOTE = 200
export const GAP = 24
export const PAD = 40
export const PAD_TOP = 72
export const MAX_COLS = 8
/** Space between the existing content and the new frame. */
export const SPACE = 120

/** Roles of Knorke's board list that may write. */
const WRITE_ROLES = ['owner', 'edit']

function cut(s, max) {
	const cps = Array.from(s)
	return cps.length > max ? cps.slice(0, max).join('') : s
}

function norm(s) {
	return s.replace(/\s+/gu, ' ').trim().toLocaleLowerCase()
}

/**
 * States of the filter before the projector that never go to Knorke: hidden
 * by the moderator, held back by the AI, still in the AI check.
 */
const LEFT_OUT = ['hidden', 'held', 'pending']

/**
 * Every answer row of the moderator's tally with its moderation state
 * (undefined without the filter), empty ones left out.
 *
 * @param {object} results moderator results of a question (type text or words)
 * @return {Array<{text: string, count: number, state: (string|undefined)}>}
 */
function answerRows(results) {
	if (!results || typeof results !== 'object') return []
	const out = []
	if (results.type === 'text') {
		for (const a of Array.isArray(results.answers) ? results.answers : []) {
			if (a) out.push({ text: String(a.sample ?? ''), count: Number(a.count) || 0, state: a.mod })
		}
	} else if (results.type === 'words') {
		const items = results.moderation && Array.isArray(results.moderation.items) ? results.moderation.items : null
		if (items) {
			for (const it of items) {
				if (it) out.push({ text: String(it.label ?? ''), count: Number(it.count) || 0, state: it.state })
			}
		} else {
			for (const r of Array.isArray(results.results) ? results.results : []) {
				if (r) out.push({ text: String(r.word ?? ''), count: Number(r.count) || 0, state: undefined })
			}
		}
	}
	return out.filter((a) => a.count > 0 && a.text.trim() !== '')
}

/**
 * The answers that may go to Knorke: hidden, held-back and still checked ones
 * never, empty ones neither. Raw rows of the moderator's tally, before grouping.
 *
 * @param {object} results moderator results of a question (type text or words)
 * @return {Array<{text: string, count: number}>}
 */
export function rawAnswers(results) {
	return answerRows(results)
		.filter((a) => !LEFT_OUT.includes(a.state))
		.map(({ text, count }) => ({ text, count }))
}

/**
 * Answers the AI check keeps from Knorke right now, one per row of the desk:
 * held back (waiting for "Show" or "Hide") and still in the check.
 *
 * The mind map counts the rows of results.moderation.items (its source).
 *
 * @param {object} results moderator results of a question (type text or words)
 * @param {string} [mode] 'notes' (default) or 'mindmap'
 * @return {{held: number, pending: number}}
 */
export function leftOutByAi(results, mode = 'notes') {
	let rows
	if (mode === 'mindmap') {
		const items = results && results.moderation && Array.isArray(results.moderation.items) ? results.moderation.items : []
		rows = items
			.filter((it) => it && (Number(it.count) || 0) > 0 && String(it.label ?? '').trim() !== '')
			.map((it) => ({ state: it.state }))
	} else {
		rows = answerRows(results)
	}
	let held = 0
	let pending = 0
	for (const a of rows) {
		if (a.state === 'held') held++
		else if (a.state === 'pending') pending++
	}
	return { held, pending }
}

/**
 * Equal answers (whitespace and case ignored) become one note. The group shows
 * the spelling with the biggest count of its own (on a tie the first one),
 * most frequent group first, then by text.
 *
 * @param {object} results moderator results of a question
 * @return {Array<{text: string, count: number}>}
 */
export function collectAnswers(results) {
	return groupAnswers(rawAnswers(results))
}

/**
 * Equal answers of a list of rows as one, as collectAnswers() describes.
 *
 * @param {Array<{text: string, count: number}>} rows answers
 * @return {Array<{text: string, count: number}>}
 */
export function groupAnswers(rows) {
	const groups = new Map()
	for (const a of rows) {
		const key = norm(a.text)
		const g = groups.get(key)
		if (!g) {
			groups.set(key, { text: a.text.trim(), count: a.count, best: a.count })
		} else {
			g.count += a.count
			if (a.count > g.best) {
				g.best = a.count
				g.text = a.text.trim()
			}
		}
	}
	return [...groups.values()]
		.map(({ text, count }) => ({ text, count }))
		.sort((a, b) => b.count - a.count || a.text.localeCompare(b.text))
}

/** Note text: the answer, from two on with "×n" on its own line. */
export function noteText(a) {
	const text = cut(a.text, TEXT_MAX)
	return a.count >= 2 ? text + '\n×' + a.count : text
}

/** Whether the desk or the overview shows the button for this question. */
export function canSend(enabled, poll, results, revealed) {
	return !!enabled && !!poll && (poll.type === 'text' || poll.type === 'words') && !!revealed
		&& collectAnswers(results).length > 0
}

/** Boards of Knorke's list the moderator may write on, in the list's order. */
export function writableBoards(boards) {
	return (Array.isArray(boards) ? boards : []).filter((b) => b && WRITE_ROLES.includes(b.role))
}

/** Suggested title of a new board: "<room> – <question>", without a room name "Pulse – <question>". */
export function boardTitle(roomTitle, question) {
	const room = String(roomTitle || '').trim() || 'Pulse'
	const q = String(question || '').replace(/\s+/gu, ' ').trim()
	return cut(q ? room + ' – ' + q : room, TITLE_MAX)
}

/** Columns of the grid for n notes. */
export function columns(n) {
	return Math.max(1, Math.min(MAX_COLS, Math.ceil(Math.sqrt(Math.max(1, n)))))
}

/**
 * Where the new frame goes and how big it is: right of the board's root
 * items (children sit inside their frames), top-aligned with them; at (0, 0)
 * on an empty board.
 *
 * @param {Array<object>} items snapshot items of the board
 * @param {number} n number of notes
 * @return {{x: number, y: number, w: number, h: number, cols: number}}
 */
export function placeFrame(items, n) {
	let right = null
	let top = null
	for (const it of Array.isArray(items) ? items : []) {
		if (!it || it.parent !== null && it.parent !== undefined) continue
		const x = Number(it.x)
		const y = Number(it.y)
		const w = Number(it.w)
		const h = Number(it.h)
		if (![x, y, w, h].every(Number.isFinite) || w <= 0 || h <= 0) continue
		right = right === null ? x + w : Math.max(right, x + w)
		top = top === null ? y : Math.min(top, y)
	}
	const cols = columns(n)
	const rows = Math.max(1, Math.ceil(n / cols))
	return {
		x: right === null ? 0 : right + SPACE,
		y: top === null ? 0 : top,
		w: PAD * 2 + cols * NOTE + (cols - 1) * GAP,
		h: PAD_TOP + PAD + rows * NOTE + (rows - 1) * GAP,
		cols,
	}
}

/** Position of note i inside the frame (relative to it). */
export function notePos(i, cols) {
	return { x: PAD + (i % cols) * (NOTE + GAP), y: PAD_TOP + Math.floor(i / cols) * (NOTE + GAP) }
}

const Z_DIGITS = '0123456789abcdefghijklmnopqrstuvwxyz'
const Z_HALF = 18

/** Knorke's ZOrder::isValid (fractional-indexing 4.0, base 36). */
export function isValidZ(z) {
	if (typeof z !== 'string' || !/^[0-9a-z]{1,64}$/.test(z) || z === '0000000000000000000') return false
	const i = Z_DIGITS.indexOf(z[0])
	const n = i < Z_HALF ? Z_HALF - i + 1 : i - Z_HALF + 2
	if (z.length < n) return false
	return !z.slice(n).endsWith('0')
}

/**
 * count z keys, strictly rising, each above every z of the board: the head
 * digit after the board's biggest head (at least 'k'), the integer part
 * counting up from 1. Fractional-indexing compares keys as plain strings, and
 * a bigger head is a bigger key whatever follows it.
 *
 * @param {Array<object>} items snapshot items
 * @param {number} count keys needed
 * @return {Array<string>|null} null: no room (the head would pass 'z')
 */
export function zKeysAfter(items, count) {
	let maxHead = -1
	for (const it of Array.isArray(items) ? items : []) {
		const z = it && typeof it.z === 'string' ? it.z : ''
		if (z) maxHead = Math.max(maxHead, Z_DIGITS.indexOf(z[0]))
	}
	const head = Math.max(Z_DIGITS.indexOf('k'), maxHead + 1)
	if (head >= Z_DIGITS.length) return null
	const len = head - Z_HALF + 1 // digits after the head
	const room = Math.pow(36, len) - 1
	if (count > room) return null
	const keys = []
	for (let i = 1; i <= count; i++) {
		keys.push(Z_DIGITS[head] + i.toString(36).padStart(len, '0'))
	}
	return keys
}

const CROCKFORD = '0123456789ABCDEFGHJKMNPQRSTVWXYZ'

function randomBytes(n) {
	const b = new Uint8Array(n)
	globalThis.crypto.getRandomValues(b)
	return b
}

/** A ULID: 10 characters of time, 16 random ones (Crockford base32). */
export function ulid(now = Date.now(), rand = randomBytes) {
	let t = Math.max(0, Math.min(Math.floor(now), 2 ** 48 - 1))
	let time = ''
	for (let i = 0; i < 10; i++) {
		time = CROCKFORD[t % 32] + time
		t = Math.floor(t / 32)
	}
	const r = rand(16)
	let tail = ''
	for (let i = 0; i < 16; i++) tail += CROCKFORD[r[i] % 32]
	return time + tail
}

/** A client id for Knorke's /sync: a letter, then 15 letters or digits. */
export function clientId(rand = randomBytes) {
	const abc = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789'
	const r = rand(15)
	let s = 'p'
	for (let i = 0; i < 15; i++) s += abc[r[i] % abc.length]
	return s
}

/**
 * The ops that put one frame with the notes on the board, in batches of at
 * most MAX_OPS (the frame first, so every note's parent exists).
 *
 * @param {object} snapshot Knorke snapshot ({items})
 * @param {string} question frame title
 * @param {Array<{text: string, count: number}>} answers collectAnswers()
 * @param {object} [opts] {now, rand} for tests
 * @return {{batches: Array<Array<object>>, frameId: string}|null} null: no z keys left
 */
export function buildOps(snapshot, question, answers, opts = {}) {
	const items = snapshot && Array.isArray(snapshot.items) ? snapshot.items : []
	const n = answers.length
	const zs = zKeysAfter(items, n + 1)
	if (!zs) return null
	const id = () => ulid(opts.now ?? Date.now(), opts.rand)
	const box = placeFrame(items, n)
	const frameId = id()
	const ops = [{
		o: 'put',
		id: frameId,
		t: 'frame',
		p: { x: box.x, y: box.y, w: box.w, h: box.h, r: 0, z: zs[0], parent: null, data: { title: cut(String(question || '').replace(/\s+/gu, ' ').trim(), TITLE_MAX) }, style: {} },
	}]
	answers.forEach((a, i) => {
		const pos = notePos(i, box.cols)
		ops.push({
			o: 'put',
			id: id(),
			t: 'sticky',
			p: { x: pos.x, y: pos.y, w: NOTE, h: NOTE, r: 0, z: zs[i + 1], parent: frameId, data: { text: noteText(a) }, style: {} },
		})
	})
	const batches = []
	for (let i = 0; i < ops.length; i += MAX_OPS) batches.push(ops.slice(i, i + MAX_OPS))
	return { batches, frameId }
}

/**
 * Reads the acks of one /sync answer.
 *
 * @param {object} data the answer
 * @param {number} sent ops in the batch
 * @return {{state: 'ok'|'busy'|'limit'|'denied'|'error', ok: number, retryMs?: number}}
 */
export function evalAcks(data, sent) {
	const acks = data && data.acks
	const res = acks && Array.isArray(acks.res) ? acks.res : null
	if (!res || res.length !== sent) return { state: 'error', ok: 0 }
	const ok = res.filter((r) => r === 'ok').length
	if (res.includes('busy')) {
		const ms = Number(acks.retryMs)
		return { state: 'busy', ok: 0, retryMs: Number.isFinite(ms) && ms > 0 ? Math.min(ms, 60000) : 1000 }
	}
	if (ok === sent) return { state: 'ok', ok }
	if (res.includes('limit')) return { state: 'limit', ok }
	if (res.includes('denied')) return { state: 'denied', ok }
	return { state: 'error', ok }
}

/** Notes (not the frame) among the first `ops` ops that arrived. */
export function notesArrived(okOps) {
	return Math.max(0, okOps - 1)
}

/** localStorage key of the "sent" line of a question. */
export function sentKey(pollId) {
	return 'pulse.knorke.' + pollId
}

/*
 * "Mind map to Knorke": the themes of "Group with AI" as one Knorke mind map
 * (factory job 195 of Knorke, lib/Service/Mindmaps.php): the question in the
 * centre, a branch per theme, its answers as leaves, the answers in no theme
 * under one last branch. One put, one item.
 */

/** Knorke's limits of a mind map: nodes, code points of a text, keys of one pot. */
export const MM_MAX_NODES = 500
export const MM_TEXT_MAX = 1000
export const MM_BUCKET_MAX = 100
/** Stored size of data + style Knorke takes (65536), less a margin for its own JSON encoding. */
export const MM_BYTES_MAX = 65536 - 4096
/** A leaf's answer text, leaving room for " ×n". */
export const MM_LEAF_MAX = 990

// C0 controls but tab and line break: Knorke cleans them out of a text
// eslint-disable-next-line no-control-regex
const CONTROL_RE = /[\x00-\x08\x0B-\x1F\x7F]/g

function mmText(s, max) {
	return cut(String(s ?? '').replace(CONTROL_RE, '').trim(), max)
}

/**
 * Branches and leaves of the mind map from the moderator's results: the
 * ready themes of results.moderation.groups (keys of their visible answers),
 * the answers of results.moderation.items without hidden, held-back and still
 * checked ones,
 * equal answers of a branch as one leaf, the rest under "other".
 *
 * @param {object} results moderator results of a question (text or words)
 * @param {string} otherLabel title of the branch of answers in no theme
 * @return {Array<{text: string, leaves: Array<{text: string, count: number}>}>}
 */
export function mindmapBranches(results, otherLabel) {
	const mod = results && results.moderation
	const groups = mod && mod.groups
	if (!groups || groups.state !== 'ready' || !Array.isArray(groups.themes)) return []
	const items = (Array.isArray(mod.items) ? mod.items : [])
		.filter((it) => it && !LEFT_OUT.includes(it.state))
		.map((it) => ({ key: String(it.key ?? ''), text: String(it.label ?? ''), count: Number(it.count) || 0 }))
		.filter((it) => it.count > 0 && mmText(it.text, MM_LEAF_MAX) !== '')
	const byKey = new Map(items.map((it) => [it.key, it]))
	const used = new Set()
	const out = []
	for (const th of groups.themes) {
		if (!th || !Array.isArray(th.keys)) continue
		const rows = []
		for (const k of th.keys) {
			const it = byKey.get(String(k))
			if (it && !used.has(it.key)) {
				used.add(it.key)
				rows.push(it)
			}
		}
		const title = mmText(String(th.title ?? '').replace(/\s+/gu, ' '), MM_TEXT_MAX)
		if (rows.length && title !== '') out.push({ text: title, leaves: groupAnswers(rows) })
	}
	const rest = items.filter((it) => !used.has(it.key))
	if (out.length && rest.length) out.push({ text: mmText(otherLabel, MM_TEXT_MAX) || 'Other', leaves: groupAnswers(rest) })
	return out
}

/** Leaves of all branches. */
export function mindmapLeafCount(branches) {
	return branches.reduce((n, b) => n + b.leaves.length, 0)
}

/** Whether the desk shows "Mind map to Knorke" for these results. */
export function canSendMindmap(enabled, results) {
	return !!enabled && mindmapLeafCount(mindmapBranches(results, 'Other')) > 0
}

/** Text of a leaf: the answer, from two on with " ×n". */
export function leafText(a) {
	const text = mmText(a.text, MM_LEAF_MAX)
	return a.count >= 2 ? text + ' ×' + a.count : text
}

/** Text of the centre: the question on one line, "Pulse" without one. */
export function rootText(question) {
	return mmText(String(question ?? '').replace(/\s+/gu, ' '), MM_TEXT_MAX) || 'Pulse'
}

/**
 * Leaves cut to the limits: the rarest leaves leave first (smallest count,
 * on a tie the last one in the order) until the nodes and the bytes fit; a
 * branch left without leaves goes too.
 *
 * @param {Array<object>} branches mindmapBranches()
 * @param {function(Array<object>): number} sizeOf stored bytes of these branches
 * @return {{branches: Array<object>, left: number}} left: leaves left out
 */
export function fitMindmap(branches, sizeOf) {
	const flat = []
	branches.forEach((b, bi) => b.leaves.forEach((l, li) => flat.push({ bi, li, count: l.count })))
	// keep order: most frequent first, on a tie the earlier one (branch, then place)
	flat.sort((a, b) => b.count - a.count || a.bi - b.bi || a.li - b.li)
	const pick = (n) => {
		const keep = new Set(flat.slice(0, n).map((f) => f.bi + ':' + f.li))
		return branches
			.map((b, bi) => ({ text: b.text, leaves: b.leaves.filter((_, li) => keep.has(bi + ':' + li)) }))
			.filter((b) => b.leaves.length > 0)
	}
	const nodes = (bs) => 1 + bs.length + mindmapLeafCount(bs)
	let n = flat.length
	while (n > 0 && nodes(pick(n)) > MM_MAX_NODES) n--
	if (n > 0 && sizeOf(pick(n)) > MM_BYTES_MAX) {
		// the largest n that fits, by halving
		let lo = 0
		let hi = n
		while (lo < hi) {
			const mid = Math.ceil((lo + hi) / 2)
			if (sizeOf(pick(mid)) <= MM_BYTES_MAX) lo = mid
			else hi = mid - 1
		}
		n = lo
	}
	return { branches: pick(n), left: flat.length - n }
}

const KEY_ABC = '0123456789abcdefghijklmnopqrstuvwxyz'

/** The pot of a node key: "b" plus its second character. */
export function bucketOf(key) {
	return 'b' + key[1]
}

/**
 * count distinct node keys ("n" + 8 of [0-9a-z]), at most MM_BUCKET_MAX in a pot.
 *
 * @param {number} count keys
 * @param {function(number): Uint8Array} [rand] random bytes
 * @return {Array<string>}
 */
export function nodeKeys(count, rand = randomBytes) {
	const keys = []
	const taken = new Set()
	const pots = new Map()
	const free = (k) => !taken.has(k) && (pots.get(bucketOf(k)) ?? 0) < MM_BUCKET_MAX
	let fallback = 0
	for (let i = 0; i < count; i++) {
		let k = null
		for (let attempt = 0; attempt < 32 && k === null; attempt++) {
			const r = rand(8)
			let c = 'n'
			for (let j = 0; j < 8; j++) c += KEY_ABC[r[j] % 36]
			if (free(c)) k = c
		}
		// a random source that repeats itself: every pot in turn, counting up in it
		while (k === null) {
			const c = 'n' + KEY_ABC[fallback % 36] + Math.floor(fallback / 36).toString(36).padStart(7, '0')
			fallback++
			if (free(c)) k = c
		}
		taken.add(k)
		pots.set(bucketOf(k), (pots.get(bucketOf(k)) ?? 0) + 1)
		keys.push(k)
	}
	return keys
}

/** Sibling order keys: valid z keys, strictly rising. */
function orderKeys(count) {
	return zKeysAfter([], count) || []
}

/**
 * data of the mind map: nodes and texts in pots, the centre without p, the
 * branches alternating right and left (d: 'l' on every second one, as
 * Knorke's own outline import), no colour (Knorke colours by place).
 *
 * @param {string} root centre text
 * @param {Array<object>} branches fitted branches
 * @param {function(number): Uint8Array} [rand] random bytes
 * @return {{nodes: object, texts: object}}
 */
export function mindmapData(root, branches, rand = randomBytes) {
	const keys = nodeKeys(1 + branches.length + mindmapLeafCount(branches), rand)
	const nodes = {}
	const texts = {}
	let next = 0
	const add = (node, text) => {
		const k = keys[next++]
		const b = bucketOf(k)
		;(nodes[b] = nodes[b] || {})[k] = node
		;(texts[b] = texts[b] || {})[k] = text
		return k
	}
	const rootKey = add({ o: orderKeys(1)[0] }, root)
	const bo = orderKeys(branches.length)
	branches.forEach((br, i) => {
		const node = { o: bo[i], p: rootKey }
		if (i % 2 === 1) node.d = 'l'
		const bk = add(node, br.text)
		const lo = orderKeys(br.leaves.length)
		br.leaves.forEach((l, j) => add({ o: lo[j], p: bk }, leafText(l)))
	})
	return { nodes, texts }
}

/** Stored size as Knorke counts it: UTF-8 JSON of data plus style. */
export function mindmapBytes(data, style = {}) {
	const enc = new TextEncoder()
	return enc.encode(JSON.stringify(data)).length + enc.encode(JSON.stringify(style)).length
}

// Knorke's mind map layout "both" (model/mindmap.js): font sizes, wrap widths,
// line height, padding, least widths and gaps, for an estimate of the box.
const MM_FONT = 16
const MM_ROOT_FONT = 20
const MM_WRAP = 240
const MM_ROOT_WRAP = 280
const MM_LINE = 1.2
const MM_GAP_X = 40
const MM_GAP_Y = 10
const MM_MAIN_GAP_Y = 20
const MM_MARGIN = 16

/** Knorke's estimateNodeSize: greedy word wrap with glyphs of 0.55 (bold 0.6) × the size. */
export function estimateText(text, maxW, size, bold) {
	const glyph = size * (bold ? 0.6 : 0.55)
	const per = Math.max(1, Math.floor(Math.max(1, maxW) / glyph))
	let lines = 0
	let widest = 0
	for (const para of String(text).split('\n')) {
		let cur = 0
		lines++
		for (const word of para.split(' ')) {
			let len = Array.from(word).length
			if (cur > 0 && cur + 1 + len > per) {
				widest = Math.max(widest, cur)
				lines++
				cur = 0
			} else if (cur > 0) {
				cur++
			}
			while (len > per) {
				widest = per
				lines++
				len -= per
			}
			cur += len
		}
		widest = Math.max(widest, cur)
	}
	return { w: Math.min(maxW, widest * glyph), h: lines * size * MM_LINE }
}

function nodeBox(text, root) {
	const t = root ? estimateText(text, MM_ROOT_WRAP, MM_ROOT_FONT, true) : estimateText(text, MM_WRAP, MM_FONT, false)
	const [px, py] = root ? [16, 12] : [6, 4]
	return { w: Math.max(root ? 120 : 40, t.w + 2 * px), h: t.h + 2 * py }
}

/**
 * Estimated box of the mind map in layout "both" (Knorke measures exactly
 * and corrects the box on the first edit; the drawing does not depend on it).
 *
 * @param {string} root centre text
 * @param {Array<object>} branches fitted branches
 * @return {{w: number, h: number}}
 */
export function mindmapBox(root, branches) {
	const r = nodeBox(root, true)
	const side = [{ w: 0, h: 0, n: 0 }, { w: 0, h: 0, n: 0 }]
	branches.forEach((br, i) => {
		const s = side[i % 2]
		const b = nodeBox(br.text, false)
		let leavesH = 0
		let leafW = 0
		br.leaves.forEach((l, j) => {
			const lb = nodeBox(leafText(l), false)
			leavesH += lb.h + (j > 0 ? MM_GAP_Y : 0)
			leafW = Math.max(leafW, lb.w)
		})
		s.w = Math.max(s.w, b.w + MM_GAP_X + leafW)
		s.h += Math.max(b.h, leavesH) + (s.n > 0 ? MM_MAIN_GAP_Y : 0)
		s.n++
	})
	const half = Math.max(side[0].w, side[1].w)
	return {
		w: Math.ceil(r.w + 2 * (half > 0 ? MM_GAP_X + half : 0) + 2 * MM_MARGIN),
		h: Math.ceil(Math.max(r.h, side[0].h, side[1].h) + 2 * MM_MARGIN),
	}
}

/**
 * The put of the mind map, right of the board's root items (as a new frame
 * of "To Knorke board" would go), above every z of the board.
 *
 * @param {object} snapshot Knorke snapshot ({items})
 * @param {string} question the question (centre)
 * @param {Array<object>} branches mindmapBranches()
 * @param {object} [opts] {now, rand} for tests
 * @return {{op: object, id: string, leaves: number, left: number}|null} null: no z key left
 */
export function buildMindmap(snapshot, question, branches, opts = {}) {
	const items = snapshot && Array.isArray(snapshot.items) ? snapshot.items : []
	const zs = zKeysAfter(items, 1)
	if (!zs) return null
	const root = rootText(question)
	const fit = fitMindmap(branches, (bs) => mindmapBytes(mindmapData(root, bs, opts.rand)))
	const data = mindmapData(root, fit.branches, opts.rand)
	const box = mindmapBox(root, fit.branches)
	const at = placeFrame(items, 1)
	const id = ulid(opts.now ?? Date.now(), opts.rand)
	return {
		op: { o: 'put', id, t: 'mindmap', p: { x: at.x, y: at.y, w: box.w, h: box.h, r: 0, z: zs[0], parent: null, data, style: {} } },
		id,
		leaves: mindmapLeafCount(fit.branches),
		left: fit.left,
	}
}

/** localStorage key of the "sent" line of a question's mind map. */
export function mindmapSentKey(pollId) {
	return 'pulse.knorke.mm.' + pollId
}
