#!/usr/bin/env node
// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Unit test for src/util/knorke.js ("To Knorke board"): which answers go,
// equal answers as one note with ×n, the button's visibility, the board
// list, the frame's place and grid, z keys and ids Knorke accepts, the
// batches of ops and the reading of Knorke's acks, without a browser and
// without Nextcloud.
//
//   node dev/unit/knorke.test.mjs      # exit 0 = all green
import assert from 'node:assert/strict'
import {
	rawAnswers, collectAnswers, noteText, canSend, writableBoards, boardTitle, columns, placeFrame, notePos,
	isValidZ, zKeysAfter, ulid, clientId, buildOps, evalAcks, sentKey,
	MAX_OPS, NOTE, PAD, PAD_TOP, SPACE, TEXT_MAX, TITLE_MAX,
	mindmapBranches, canSendMindmap, leafText, rootText, fitMindmap, nodeKeys, bucketOf, mindmapData, mindmapBytes,
	mindmapBox, buildMindmap, mindmapSentKey, mindmapLeafCount, estimateText,
	MM_MAX_NODES, MM_BYTES_MAX, MM_BUCKET_MAX, leftOutByAi,
} from '../../src/util/knorke.js'

let passed = 0
const failures = []
function test(name, fn) {
	try {
		fn()
		passed++
	} catch (e) {
		failures.push(name)
		console.log('FAIL ' + name + '\n     ' + String(e.message).split('\n').join('\n     '))
	}
}

const text = (answers) => ({ type: 'text', total: 0, answers })
const ans = (sample, count, mod) => (mod ? { norm: sample.toLowerCase(), sample, count, status: 'pending', mod } : { norm: sample.toLowerCase(), sample, count, status: 'pending' })

test('text: equal answers (case, spaces) become one note with the sum', () => {
	const got = collectAnswers(text([ans('Idee', 2), ans('idee ', 1), ans('IDEE', 1), ans('Anderes', 1)]))
	assert.deepEqual(got, [{ text: 'Idee', count: 4 }, { text: 'Anderes', count: 1 }])
	assert.equal(noteText(got[0]), 'Idee\n×4')
	assert.equal(noteText(got[1]), 'Anderes')
})

test('text: the spelling with the biggest own count names the group, ties keep the first', () => {
	assert.deepEqual(collectAnswers(text([ans('idee', 1), ans('Idee', 3)])), [{ text: 'Idee', count: 4 }])
	assert.deepEqual(collectAnswers(text([ans('Idee', 2), ans('IDEE', 2)])), [{ text: 'Idee', count: 4 }])
	assert.deepEqual(collectAnswers(text([ans('a  b', 1), ans('A b', 1)])), [{ text: 'a  b', count: 2 }])
})

test('text: hidden and held-back answers never go, shown and unmarked ones do', () => {
	const got = collectAnswers(text([ans('weg', 5, 'hidden'), ans('wartet', 4, 'held'), ans('ok', 1, 'shown'), ans('frei', 2, 'visible')]))
	assert.deepEqual(got.map((a) => a.text), ['frei', 'ok'])
})

test('text: a hidden spelling does not pull its visible twin out', () => {
	assert.deepEqual(collectAnswers(text([ans('Idee', 3, 'hidden'), ans('idee!', 1)])), [{ text: 'idee!', count: 1 }])
})

test('order: count first, then text', () => {
	const got = collectAnswers(text([ans('b', 1), ans('a', 1), ans('c', 3)]))
	assert.deepEqual(got.map((a) => a.text), ['c', 'a', 'b'])
})

test('empty texts and zero counts drop', () => {
	assert.deepEqual(collectAnswers(text([ans('   ', 3), ans('', 1), ans('x', 0)])), [])
})

test('words with moderation items: hidden and held drop, counts summed by case', () => {
	const r = {
		type: 'words',
		results: [{ word: 'Ignored', count: 99 }],
		moderation: { items: [
			{ key: 'apfel', label: 'Apfel', count: 3, state: 'visible' },
			{ key: 'APFEL', label: 'APFEL', count: 1, state: 'shown' },
			{ key: 'mist', label: 'Mist', count: 2, state: 'hidden' },
			{ key: 'neu', label: 'Neu', count: 1, state: 'held' },
		] },
	}
	assert.deepEqual(collectAnswers(r), [{ text: 'Apfel', count: 4 }])
})

test('words without moderation: the cloud rows', () => {
	assert.deepEqual(collectAnswers({ type: 'words', results: [{ word: 'Rot', count: 2 }, { word: 'rot', count: 1 }, { word: 'Blau', count: 1 }] }),
		[{ text: 'Rot', count: 3 }, { text: 'Blau', count: 1 }])
})

test('other types and nonsense give nothing', () => {
	assert.deepEqual(rawAnswers({ type: 'choice', results: [{ id: 'a', label: 'A', count: 2 }] }), [])
	assert.deepEqual(rawAnswers(null), [])
	assert.deepEqual(rawAnswers({ type: 'text', answers: null }), [])
	assert.deepEqual(rawAnswers({ type: 'words', moderation: { items: [null] } }), [])
})

test('note text: a long answer is cut to the limit, "×n" stays', () => {
	const long = 'ä'.repeat(7000)
	const one = noteText({ text: long, count: 1 })
	assert.equal(Array.from(one).length, TEXT_MAX)
	const two = noteText({ text: '😀'.repeat(7000), count: 2 })
	assert.ok(two.endsWith('\n×2'))
	assert.ok(Array.from(two).length <= 6000)
})

test('note text: hostile markup stays plain text', () => {
	assert.equal(noteText({ text: '<img src=x onerror=alert(1)>', count: 1 }), '<img src=x onerror=alert(1)>')
})

test('canSend: only with Knorke, text/words, revealed and at least one answer', () => {
	const r = text([ans('a', 1)])
	assert.equal(canSend(true, { type: 'text' }, r, true), true)
	assert.equal(canSend(false, { type: 'text' }, r, true), false)
	assert.equal(canSend(true, { type: 'text' }, r, false), false)
	assert.equal(canSend(true, { type: 'choice' }, r, true), false)
	assert.equal(canSend(true, { type: 'text' }, text([ans('a', 1, 'hidden')]), true), false)
	assert.equal(canSend(true, null, r, true), false)
	assert.equal(canSend(true, { type: 'words' }, { type: 'words', results: [{ word: 'x', count: 1 }] }, true), true)
})

test('writableBoards: owner and edit only, in the list order', () => {
	const list = [{ id: 1, role: 'view' }, { id: 2, role: 'edit' }, { id: 3, role: 'owner' }, { id: 4, role: 'vote' }, null, { id: 5 }]
	assert.deepEqual(writableBoards(list).map((b) => b.id), [2, 3])
	assert.deepEqual(writableBoards(undefined), [])
})

test('boardTitle: room – question, without room "Pulse", cut to 200', () => {
	assert.equal(boardTitle('Retro', 'Was lief gut?'), 'Retro – Was lief gut?')
	assert.equal(boardTitle('', 'Was lief gut?'), 'Pulse – Was lief gut?')
	assert.equal(boardTitle('  ', ' Zwei\n Zeilen '), 'Pulse – Zwei Zeilen')
	assert.equal(Array.from(boardTitle('R'.repeat(80), 'Q'.repeat(500))).length, TITLE_MAX)
})

test('grid: columns for 1, 9, 50, 300 notes', () => {
	assert.deepEqual([1, 9, 50, 300].map(columns), [1, 3, 8, 8])
	assert.equal(columns(0), 1)
})

test('placeFrame: an empty board puts the frame at (0, 0)', () => {
	const f = placeFrame([], 1)
	assert.deepEqual([f.x, f.y], [0, 0])
	assert.equal(f.w, PAD * 2 + NOTE)
	assert.equal(f.h, PAD_TOP + PAD + NOTE)
})

test('placeFrame: right of the root items, top-aligned; children and connectors ignored', () => {
	const items = [
		{ id: 'A', t: 'frame', x: 100, y: 50, w: 800, h: 600, parent: null },
		{ id: 'B', t: 'sticky', x: 5000, y: -900, w: 200, h: 200, parent: 'A' },
		{ id: 'C', t: 'sticky', x: -300, y: 20, w: 200, h: 200, parent: null },
		{ id: 'D', t: 'connector', x: 0, y: 0, w: 0, h: 0, parent: null },
	]
	const f = placeFrame(items, 9)
	assert.equal(f.x, 900 + SPACE)
	assert.equal(f.y, 20)
})

test('every note sits inside its frame', () => {
	for (const n of [1, 2, 9, 50, 300]) {
		const f = placeFrame([], n)
		for (let i = 0; i < n; i++) {
			const p = notePos(i, f.cols)
			assert.ok(p.x >= PAD && p.y >= PAD_TOP, `n=${n} i=${i}`)
			assert.ok(p.x + NOTE <= f.w - PAD + 1e-9 && p.y + NOTE <= f.h - PAD + 1e-9, `n=${n} i=${i} outside`)
		}
	}
})

test('isValidZ: the rule of Knorke\'s ZOrder::isValid', () => {
	assert.ok(isValidZ('i0'))
	assert.ok(isValidZ('i0v'), 'with a fraction')
	assert.ok(isValidZ('a000000001'), 'a negative integer')
	assert.ok(isValidZ('k001'))
	assert.ok(!isValidZ('k00'), 'integer part too short')
	assert.ok(!isValidZ('i0a0'), 'fraction ends on 0')
	assert.ok(!isValidZ('a'))
	assert.ok(!isValidZ('I0'))
	assert.ok(!isValidZ('0000000000000000000'))
})

// Knorke's tests/fixtures/zorder-golden.json (pins ZOrder.php and zorder.js there), copied.
const Z_GOLDEN = {"valid":["i0","hz","j00","i0a","i1","zzzzzzzzzzzzzzzzzzz","i0i","hzi","i2","hzz","j01","j0005","a00000000","a000000001","y00000000000000000","10000000000000000z","0000000000000000001","00000000000000000001","zzzzzzzzzzzzzzzzzzzz","i0aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"],"invalid":["a","zz","0","i10","","i0V","0000000000000000000","i0111111111111111111111111111111111111111111111111111111111111111","i0000000000000000000000000000000000000000000000000000000000000000","I0","i","h","j0","i00","i0a0","-1"," i0","zzzzzzzzzzzzzzzzzz","00000000000000000000","ä0"]}

test('isValidZ: Knorke\'s golden list', () => {
	for (const z of Z_GOLDEN.valid) assert.ok(isValidZ(z), 'valid: ' + z)
	for (const z of Z_GOLDEN.invalid) assert.ok(!isValidZ(z), 'invalid: ' + JSON.stringify(z))
})

test('zKeysAfter: valid, rising, above every z of the board', () => {
	for (const boardZ of [[], ['i0', 'i5zz'], ['k5zz1'], ['j0', 'k0aa'], ['y' + '1'.repeat(16)], ['a0000000000000000000z', 'h0']]) {
		const items = boardZ.map((z) => ({ z }))
		const keys = zKeysAfter(items, 451)
		assert.ok(keys, 'keys for ' + boardZ)
		assert.equal(keys.length, 451)
		for (let i = 0; i < keys.length; i++) {
			assert.ok(isValidZ(keys[i]), keys[i])
			for (const z of boardZ) assert.ok(keys[i] > z, `${keys[i]} > ${z}`)
			if (i) assert.ok(keys[i] > keys[i - 1])
		}
	}
})

test('zKeysAfter: a board already at head z has no room', () => {
	assert.equal(zKeysAfter([{ z: 'z' + '1'.repeat(18) }], 2), null)
})

test('ulid and client id: the shapes Knorke checks', () => {
	for (let i = 0; i < 50; i++) assert.match(ulid(), /^[0-9A-HJKMNP-TV-Z]{26}$/)
	assert.match(ulid(0), /^0000000000[0-9A-HJKMNP-TV-Z]{16}$/)
	for (let i = 0; i < 50; i++) assert.match(clientId(), /^[A-Za-z][A-Za-z0-9]{0,15}$/)
	assert.equal(clientId().length, 16)
})

test('buildOps: frame first, notes inside it, batches of at most 200 ops', () => {
	const answers = Array.from({ length: 450 }, (_, i) => ({ text: 'A' + i, count: i % 3 + 1 }))
	const snap = { items: [{ id: 'X', t: 'sticky', x: 0, y: 0, w: 200, h: 200, z: 'i0', parent: null }] }
	const plan = buildOps(snap, 'Was  nun?', answers)
	assert.deepEqual(plan.batches.map((b) => b.length), [200, 200, 51])
	const ops = plan.batches.flat()
	assert.equal(ops[0].t, 'frame')
	assert.equal(ops[0].id, plan.frameId)
	assert.equal(ops[0].p.data.title, 'Was nun?')
	assert.equal(ops[0].p.parent, null)
	assert.equal(ops[0].p.x, 200 + SPACE)
	assert.deepEqual(ops[0].p.style, {})
	const ids = new Set(ops.map((o) => o.id))
	assert.equal(ids.size, ops.length)
	for (const o of ops.slice(1)) {
		assert.equal(o.o, 'put')
		assert.equal(o.t, 'sticky')
		assert.equal(o.p.parent, plan.frameId)
		assert.deepEqual(o.p.style, {}, 'Knorke\'s default colour')
		assert.ok(o.p.x + o.p.w <= ops[0].p.w && o.p.y + o.p.h <= ops[0].p.h)
		assert.ok(isValidZ(o.p.z) && o.p.z > 'i0')
	}
	assert.equal(ops[1].p.data.text, 'A0')
	assert.equal(ops[2].p.data.text, 'A1\n×2')
	assert.ok(MAX_OPS === 200)
})

test('buildOps: no room for z keys gives null', () => {
	assert.equal(buildOps({ items: [{ z: 'z' + '1'.repeat(18) }] }, 'q', [{ text: 'a', count: 1 }]), null)
})

test('evalAcks: ok, busy, limit, denied, broken answers', () => {
	assert.deepEqual(evalAcks({ acks: { seq: 1, rev: 3, res: ['ok', 'ok'] } }, 2), { state: 'ok', ok: 2 })
	assert.deepEqual(evalAcks({ acks: { seq: 1, rev: null, res: ['busy', 'busy'], retryMs: 2500 } }, 2), { state: 'busy', ok: 0, retryMs: 2500 })
	assert.equal(evalAcks({ acks: { res: ['busy'], retryMs: 999999 } }, 1).retryMs, 60000)
	assert.equal(evalAcks({ acks: { res: ['busy'] } }, 1).retryMs, 1000)
	assert.deepEqual(evalAcks({ acks: { res: ['ok', 'limit'] } }, 2), { state: 'limit', ok: 1 })
	assert.deepEqual(evalAcks({ acks: { res: ['denied'] } }, 1), { state: 'denied', ok: 0 })
	assert.deepEqual(evalAcks({ acks: { res: ['ok', 'bad'] } }, 2), { state: 'error', ok: 1 })
	assert.deepEqual(evalAcks({ acks: { res: ['ok'] } }, 2), { state: 'error', ok: 0 })
	assert.deepEqual(evalAcks({ rev: 4, now: 1 }, 1), { state: 'error', ok: 0 })
	assert.deepEqual(evalAcks(null, 1), { state: 'error', ok: 0 })
})

test('sentKey per question', () => {
	assert.equal(sentKey(42), 'pulse.knorke.42')
})

// ── "Mind map to Knorke" ────────────────────────────────────────────────

const NODE_RE = /^n[0-9a-z]{8}$/
const BUCKET_RE = /^b[0-9a-z]$/
const cps = (x) => Array.from(x).length

/** Port of Knorke's Mindmaps::check (lib/Service/Mindmaps.php) for the shapes Pulse writes. */
function checkMindmap(data) {
	if (!data || typeof data !== 'object' || Array.isArray(data)) return 'data'
	for (const k of Object.keys(data)) if (k !== 'nodes' && k !== 'texts') return 'key ' + k
	const nodes = {}
	for (const [b, pot] of Object.entries(data.nodes || {})) {
		if (!BUCKET_RE.test(b) || !pot || typeof pot !== 'object' || !Object.keys(pot).length || Object.keys(pot).length > 100) return 'pot ' + b
		for (const [k, n] of Object.entries(pot)) {
			if (!NODE_RE.test(k) || bucketOf(k) !== b) return 'node key ' + k
			for (const f of Object.keys(n)) if (!['o', 'p', 'c', 's', 'f', 'd', 'm'].includes(f)) return 'field ' + f
			if (!isValidZ(n.o)) return 'o ' + n.o
			if ('p' in n && (!NODE_RE.test(n.p) || n.p === k)) return 'p'
			if ('d' in n && n.d !== 'l') return 'd'
			nodes[k] = n
		}
	}
	const keys = Object.keys(nodes)
	if (keys.length < 1 || keys.length > 500) return 'count ' + keys.length
	if (keys.filter((k) => !('p' in nodes[k])).length !== 1) return 'roots'
	for (const k of keys) {
		let c = k
		for (let i = 0; 'p' in nodes[c]; i++) {
			if (!(nodes[c].p in nodes) || i > keys.length) return 'chain'
			c = nodes[c].p
		}
	}
	for (const [b, pot] of Object.entries(data.texts || {})) {
		if (!BUCKET_RE.test(b) || !Object.keys(pot).length) return 'text pot'
		for (const [k, t] of Object.entries(pot)) {
			if (bucketOf(k) !== b || !(k in nodes)) return 'text key'
			// eslint-disable-next-line no-control-regex
			if (typeof t !== 'string' || t === '' || cps(t) > 1000 || /[\x00-\x08\x0B-\x1F]/.test(t)) return 'text'
		}
	}
	return null
}

/** Nodes of a data object: key -> {node, text}. */
function nodesOfData(data) {
	const out = new Map()
	for (const [b, pot] of Object.entries(data.nodes)) for (const [k, n] of Object.entries(pot)) out.set(k, { ...n, text: data.texts[b][k] })
	return out
}
function treeOf(data) {
	const all = nodesOfData(data)
	const root = [...all].find(([, n]) => !('p' in n))
	const kids = (key) => [...all].filter(([, n]) => n.p === key).sort((a, b) => (a[1].o < b[1].o ? -1 : 1))
	return { root: root[1].text, branches: kids(root[0]).map(([k, n]) => ({ text: n.text, d: n.d, leaves: kids(k).map(([, l]) => l.text) })) }
}

const item = (key, label, count, state = 'visible') => ({ key, label, count, state })
const grouped = (items, themes, state = 'ready') => ({ type: 'text', moderation: { items, groups: { state, shown: false, themes, ungrouped: 0 } } })
const seq = () => {
	let i = 0
	return (n) => Uint8Array.from({ length: n }, () => (i++ * 7 + 3) % 256)
}

test('mind map: themes become branches, hidden and held answers stay out, the rest goes under Other', () => {
	const r = grouped([
		item('tea', 'Tea', 2), item('coffee', 'Coffee', 1), item('secret', 'Secret', 5, 'hidden'), item('wait', 'Wait', 1, 'held'),
		item('water', 'Water', 1), item('juice', 'Juice', 3), item('late', 'Late', 1),
	], [{ title: 'Hot', count: 3, example: 'Tea', keys: ['tea', 'coffee', 'secret'] }, { title: 'Cold', count: 4, example: 'Juice', keys: ['juice', 'water', 'wait'] }])
	const b = mindmapBranches(r, 'Other')
	assert.deepEqual(b, [
		{ text: 'Hot', leaves: [{ text: 'Tea', count: 2 }, { text: 'Coffee', count: 1 }] },
		{ text: 'Cold', leaves: [{ text: 'Juice', count: 3 }, { text: 'Water', count: 1 }] },
		{ text: 'Other', leaves: [{ text: 'Late', count: 1 }] },
	])
	assert.ok(!JSON.stringify(b).includes('Secret') && !JSON.stringify(b).includes('Wait'))
})

test('mind map: equal answers of a branch become one leaf with ×n; empty branch and empty Other go', () => {
	const r = grouped([item('idee', 'Idee', 1), item('idee2', 'idee ', 1), item('x', 'Gone', 1, 'hidden')],
		[{ title: 'Ideas', keys: ['idee', 'idee2'] }, { title: 'Hidden only', keys: ['x'] }])
	const b = mindmapBranches(r, 'Other')
	assert.deepEqual(b, [{ text: 'Ideas', leaves: [{ text: 'Idee', count: 2 }] }])
	assert.equal(leafText(b[0].leaves[0]), 'Idee ×2')
	assert.equal(leafText({ text: 'Solo', count: 1 }), 'Solo')
})

test('mind map: an answer in two themes counts once (first theme)', () => {
	const b = mindmapBranches(grouped([item('a', 'A', 1)], [{ title: 'One', keys: ['a'] }, { title: 'Two', keys: ['a'] }]), 'Other')
	assert.deepEqual(b.map((x) => x.text), ['One'])
})

test('mind map: the button needs Knorke, ready themes and a leaf', () => {
	const ok = grouped([item('a', 'A', 1)], [{ title: 'T', keys: ['a'] }])
	assert.equal(canSendMindmap(true, ok), true)
	assert.equal(canSendMindmap(false, ok), false)
	for (const st of ['idle', 'running', 'failed']) assert.equal(canSendMindmap(true, grouped([item('a', 'A', 1)], [{ title: 'T', keys: ['a'] }], st)), false, st)
	assert.equal(canSendMindmap(true, grouped([item('a', 'A', 1, 'hidden')], [{ title: 'T', keys: ['a'] }])), false)
	assert.equal(canSendMindmap(true, grouped([item('a', 'A', 1)], [])), false)
	assert.equal(canSendMindmap(true, null), false)
	assert.equal(canSendMindmap(true, { type: 'text', answers: [] }), false)
})

test('mind map: root text is the question, "Pulse" without one, cut to 1000', () => {
	assert.equal(rootText('  What\n do  you think? '), 'What do you think?')
	assert.equal(rootText('   '), 'Pulse')
	assert.equal(rootText(''), 'Pulse')
	assert.equal(cps(rootText('😀'.repeat(1200))), 1000)
})

test('mind map: data passes Knorke\'s check, the tree is question → themes → leaves, sides alternate', () => {
	const r = grouped([item('tea', 'Tea', 2), item('coffee', 'Coffee', 1), item('w', 'Water', 1)], [{ title: 'Hot', keys: ['tea', 'coffee'] }])
	const m = buildMindmap({ items: [] }, 'Drinks?', mindmapBranches(r, 'Other'), { now: 0 })
	assert.equal(m.op.o, 'put')
	assert.equal(m.op.t, 'mindmap')
	assert.equal(m.op.p.parent, null)
	assert.deepEqual([m.op.p.x, m.op.p.y], [0, 0])
	assert.equal(checkMindmap(m.op.p.data), null)
	assert.deepEqual(treeOf(m.op.p.data), { root: 'Drinks?', branches: [{ text: 'Hot', d: undefined, leaves: ['Tea ×2', 'Coffee'] }, { text: 'Other', d: 'l', leaves: ['Water'] }] })
	assert.equal(m.leaves, 3)
	assert.equal(m.left, 0)
	assert.ok(m.op.p.w > 0 && m.op.p.h > 0)
	assert.match(m.op.id, /^[0-9A-HJKMNP-TV-Z]{26}$/)
})

test('mind map: z above the board, placed right of the content', () => {
	const items = [{ id: 'a', parent: null, x: 100, y: -50, w: 300, h: 200, z: 'y00000001' }, { id: 'b', parent: 'a', x: 5000, y: 5000, w: 10, h: 10, z: 'k01' }]
	const m = buildMindmap({ items }, 'Q', [{ text: 'T', leaves: [{ text: 'A', count: 1 }] }])
	assert.ok(isValidZ(m.op.p.z))
	assert.ok(m.op.p.z > 'y00000001')
	assert.deepEqual([m.op.p.x, m.op.p.y], [400 + SPACE, -50])
	assert.equal(buildMindmap({ items: [{ parent: null, x: 0, y: 0, w: 1, h: 1, z: 'z' + '0'.repeat(10) + '1' }] }, 'Q', [{ text: 'T', leaves: [{ text: 'A', count: 1 }] }]), null)
})

test('mind map: hostile and huge texts are kept as text and stay in Knorke\'s limits', () => {
	const r = grouped([
		item('x', '<img src=x onerror=alert(1)>', 1), item('e', '😀 emoji', 1), item('l', 'L'.repeat(1500), 2), item('c', '\u0001\u0002', 1),
	], [{ title: 'T\u0007itle', keys: ['x', 'e', 'l', 'c'] }])
	const m = buildMindmap({ items: [] }, 'Q', mindmapBranches(r, 'Other'))
	assert.equal(checkMindmap(m.op.p.data), null)
	const t = treeOf(m.op.p.data)
	assert.equal(t.branches[0].text, 'Title')
	assert.ok(t.branches[0].leaves.includes('<img src=x onerror=alert(1)>'))
	assert.ok(t.branches[0].leaves.some((l) => l.endsWith(' ×2') && cps(l) <= 1000))
	assert.equal(t.branches[0].leaves.length, 3, 'a text of control characters only goes')
})

test('mind map: 600 answers → at most 500 nodes, rarest left out and counted', () => {
	const items = Array.from({ length: 600 }, (_, i) => item('k' + i, 'Answer ' + i, 600 - i))
	const r = grouped(items, [{ title: 'A', keys: items.slice(0, 300).map((x) => x.key) }, { title: 'B', keys: items.slice(300).map((x) => x.key) }])
	const m = buildMindmap({ items: [] }, 'Q', mindmapBranches(r, 'Other'), { rand: seq() })
	assert.equal(checkMindmap(m.op.p.data), null)
	const n = nodesOfData(m.op.p.data).size
	assert.ok(n <= MM_MAX_NODES, String(n))
	assert.equal(m.leaves + m.left, 600)
	assert.equal(n, 1 + 2 + m.leaves)
	const t = treeOf(m.op.p.data)
	assert.ok(!t.branches[1].leaves.some((l) => l.startsWith('Answer 599')), 'the rarest leaf goes first')
	assert.equal(t.branches[0].leaves[0], 'Answer 0 ×600')
	for (const pot of Object.values(m.op.p.data.nodes)) assert.ok(Object.keys(pot).length <= MM_BUCKET_MAX)
})

test('mind map: 400 long answers → bytes within the limit, the count left out is the real one', () => {
	const items = Array.from({ length: 400 }, (_, i) => item('k' + i, String(i).padStart(3, '0') + ' ' + 'ä'.repeat(896), 1))
	const r = grouped(items, [{ title: 'Long', keys: items.map((x) => x.key) }])
	const m = buildMindmap({ items: [] }, 'Q', mindmapBranches(r, 'Other'))
	assert.equal(checkMindmap(m.op.p.data), null)
	assert.ok(mindmapBytes(m.op.p.data, m.op.p.style) <= MM_BYTES_MAX)
	assert.ok(m.left > 0)
	assert.equal(treeOf(m.op.p.data).branches[0].leaves.length, 400 - m.left)
	// one more leaf would not fit
	const more = fitMindmap(mindmapBranches(r, 'Other'), (bs) => mindmapBytes(mindmapData('Q', bs)))
	assert.equal(more.left, m.left)
})

test('mind map: node keys are distinct, in pots of at most 100, also with a repeating random source', () => {
	const keys = nodeKeys(500, () => new Uint8Array(8))
	assert.equal(new Set(keys).size, 500)
	const pots = new Map()
	for (const k of keys) {
		assert.match(k, NODE_RE)
		pots.set(bucketOf(k), (pots.get(bucketOf(k)) || 0) + 1)
	}
	for (const c of pots.values()) assert.ok(c <= MM_BUCKET_MAX)
	assert.equal(new Set(nodeKeys(300)).size, 300)
})

test('mind map: the box grows with long titles and many leaves', () => {
	const small = mindmapBox('Q', [{ text: 'T', leaves: [{ text: 'A', count: 1 }] }])
	const wide = mindmapBox('Q', [{ text: 'A very long theme title of sixty characters for the test', leaves: [{ text: 'A', count: 1 }] }])
	const tall = mindmapBox('Q', [{ text: 'T', leaves: Array.from({ length: 40 }, (_, i) => ({ text: 'Leaf ' + i, count: 1 })) }])
	assert.ok(wide.w > small.w)
	assert.ok(tall.h > small.h)
	assert.ok(tall.h >= 40 * estimateText('Leaf', 240, 16, false).h)
	assert.equal(mindmapLeafCount([{ leaves: [1, 2] }, { leaves: [3] }]), 3)
})

test('mind map: two mind maps on one board do not overlap', () => {
	const b = [{ text: 'Theme with a title', leaves: Array.from({ length: 12 }, (_, i) => ({ text: 'Answer number ' + i, count: 1 })) }]
	const first = buildMindmap({ items: [] }, 'Question', b).op.p
	const second = buildMindmap({ items: [{ parent: null, ...first }] }, 'Question', b).op.p
	assert.ok(second.x >= first.x + first.w)
})

test('mindmapSentKey is apart from the notes', () => {
	assert.equal(mindmapSentKey(42), 'pulse.knorke.mm.42')
	assert.notEqual(mindmapSentKey(42), sentKey(42))
})

test('AI check: held and pending text answers stay out and are counted', () => {
	const r = text([ans('frei', 2, 'visible'), ans('wartet', 4, 'held'), ans('prüft', 1, 'pending'), ans('weg', 3, 'hidden'), ans('ohne', 1)])
	assert.deepEqual(collectAnswers(r), [{ text: 'frei', count: 2 }, { text: 'ohne', count: 1 }])
	assert.deepEqual(leftOutByAi(r), { held: 1, pending: 1 })
	// empty rows count for nothing, like the desk lists none
	assert.deepEqual(leftOutByAi(text([ans('  ', 2, 'held'), ans('x', 0, 'pending')])), { held: 0, pending: 0 })
})

test('AI check: words with moderation items in all four states', () => {
	const r = {
		type: 'words',
		results: [{ word: 'Ignored', count: 9 }],
		moderation: { items: [
			{ key: 'tee', label: 'Tee', count: 2, state: 'visible' },
			{ key: 'bad', label: 'Bad', count: 1, state: 'held' },
			{ key: 'bad2', label: 'Bad2', count: 1, state: 'held' },
			{ key: 'slow', label: 'Slow', count: 1, state: 'pending' },
			{ key: 'mist', label: 'Mist', count: 1, state: 'hidden' },
		] },
	}
	assert.deepEqual(collectAnswers(r), [{ text: 'Tee', count: 2 }])
	assert.deepEqual(leftOutByAi(r), { held: 2, pending: 1 })
	assert.equal(canSend(true, { type: 'words' }, r, true), true)
	const none = { type: 'words', results: [{ word: 'Rot', count: 2 }] }
	assert.deepEqual(collectAnswers(none), [{ text: 'Rot', count: 2 }])
	assert.deepEqual(leftOutByAi(none), { held: 0, pending: 0 })
	assert.deepEqual(leftOutByAi(null), { held: 0, pending: 0 })
	// only held-back answers: no button
	const allHeld = { type: 'words', moderation: { items: [{ key: 'b', label: 'B', count: 1, state: 'held' }, { key: 's', label: 'S', count: 1, state: 'pending' }] } }
	assert.equal(canSend(true, { type: 'words' }, allHeld, true), false)
})

test('AI check: the mind map leaves out held and pending answers, also from "Other"', () => {
	const r = grouped([
		item('a', 'Apfel', 2), item('h', 'Hold', 1, 'held'), item('p', 'Prüf', 1, 'pending'), item('late', 'Late', 1, 'pending'),
	], [{ title: 'Theme A', keys: ['a', 'h', 'p'] }])
	const b = mindmapBranches(r, 'Other')
	assert.deepEqual(b, [{ text: 'Theme A', leaves: [{ text: 'Apfel', count: 2 }] }])
	assert.deepEqual(leftOutByAi(r, 'mindmap'), { held: 1, pending: 2 })
	assert.equal(canSendMindmap(true, r), true)
	const all = grouped([item('h', 'Hold', 1, 'held'), item('p', 'Prüf', 1, 'pending')], [{ title: 'T', keys: ['h', 'p'] }])
	assert.equal(canSendMindmap(true, all), false)
})

console.log(`==== knorke: ${passed} ok / ${failures.length} failed ====`)
process.exit(failures.length ? 1 : 0)
