#!/usr/bin/env node
// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Unit test for src/components/TextGrading.vue: renders the component (Vue 3,
// server renderer, no browser) for each place that uses it and checks which
// parts a row shows. Grading views (desk summary, self-paced run) show the
// Correct/Wrong choice and no status badge; the read-only results view shows only
// the badge; the live desk of a moderated room adds the eye to hide/show and says
// the filter state in words under the answer.
//
//   node dev/unit/text-grading.test.mjs      # exit 0 = all green
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { createRequire } from 'node:module'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

const APP = join(dirname(fileURLToPath(import.meta.url)), '..', '..')
const require = createRequire(import.meta.url)
// In Node "vue" is the full build: it compiles the template itself.
const { createSSRApp, h } = require('vue')
const { renderToString } = require('vue/server-renderer')
const { parse } = require('@vue/compiler-sfc')

// The component's own script, with its child components as named stubs and t() as in the app.
const { descriptor } = parse(readFileSync(join(APP, 'src/components/TextGrading.vue'), 'utf8'))
const script = descriptor.script.content
	.replace(/^import .*$/gm, '')
	.replace('export default', 'return')
const stub = (name) => ({ name, render: () => h('i', { 'data-stub': name }) })
// eslint-disable-next-line no-new-func
const tr = (a, s, vars) => (vars ? s.replace(/\{(\w+)\}/g, (_, k) => vars[k]) : s)
const options = new Function('PulseIcon', 'ModerationControls', 'PulseSegmented', 't', script)(stub('PulseIcon'), stub('ModerationControls'), stub('PulseSegmented'), tr)
const TextGrading = { ...options, template: descriptor.template.content }

const RESULTS = {
	accepted: ['Jupiter'],
	total: 6,
	answers: [
		{ norm: 'jupiter', sample: 'Jupiter', count: 3, status: 'accepted', mod: 'visible' },
		{ norm: 'saturn', sample: 'Saturn', count: 2, status: 'rejected', mod: 'hidden' },
		{ norm: 'jupiterr', sample: 'jupiterr', count: 1, status: 'open', mod: 'held' },
	],
}

async function html(props) {
	const app = createSSRApp({ render: () => h(TextGrading, { results: RESULTS, ...props }) })
	app.config.globalProperties.t = tr
	app.config.globalProperties.n = (a, one, many, count) => (count === 1 ? one : many).replace('%n', count)
	app.config.warnHandler = (msg) => { throw new Error('Vue warning: ' + msg) }
	return renderToString(app)
}

// One summary per row: the static (tg-) class of each direct child, component stubs by name.
async function rows(props) {
	const out = []
	let row = null
	let depth = 0
	for (const [, close, tag, attrs, self] of (await html(props)).matchAll(/<(\/?)([a-z][\w-]*)([^>]*?)(\/?)>/g)) {
		const isVoid = self === '/' || /^(input|br|img|hr)$/.test(tag)
		if (close) {
			depth--
			if (row && tag === 'li' && depth === row.depth) { out.push(row.children); row = null }
			continue
		}
		if (row && depth === row.depth + 1) {
			const stubName = attrs.match(/data-stub="([^"]+)"/)
			const cls = attrs.match(/class="([^"]+)"/)
			row.children.push(stubName ? stubName[1] : (cls ? (cls[1].split(/\s+/).find((c) => c.startsWith('tg-')) || cls[1].split(/\s+/)[0]) : tag))
		}
		if (tag === 'li' && !row) row = { depth, children: [] }
		if (!isVoid) depth++
	}
	return out
}

let passed = 0
const failures = []
async function test(name, fn) {
	try {
		await fn()
		passed++
	} catch (e) {
		failures.push(name)
		console.log('FAIL ' + name + '\n     ' + String(e.message).split('\n').join('\n     '))
	}
}

const GRADING = ['tg-count', 'tg-text', 'tg-actions']
const READONLY = ['tg-count', 'tg-text', 'tg-status']

await test('desk summary (Moderator.vue, no moderatable): buttons, no badge', async () => {
	assert.deepEqual(await rows({}), [GRADING, GRADING, GRADING])
})

await test('self-paced grading (PaceRun.vue, keyless + busy): buttons, no badge', async () => {
	assert.deepEqual(await rows({ keyless: true, busy: true }), [GRADING, GRADING, GRADING])
})

await test('read-only results view (ResultsView.vue): badge, no buttons', async () => {
	assert.deepEqual(await rows({ readonly: true }), [READONLY, READONLY, READONLY])
})

await test('live desk of a moderated room: the choice and the eye in the actions, no badge', async () => {
	assert.deepEqual(await rows({ moderatable: true }), [GRADING, GRADING, GRADING])
	const out = await html({ moderatable: true })
	assert.equal(out.match(/data-stub="ModerationControls"/g).length, 3)
	assert.equal(out.match(/data-stub="PulseSegmented"/g).length, 3)
})

await test('the filter state in words under the answer (held covered, hidden), none when visible', async () => {
	const out = await html({ moderatable: true })
	const notes = [...out.matchAll(/<small class="(?=[^"]*\btg-note\b)[^"]*\bis-(\w+)[^"]*"[^>]*>([^<]*)</g)].map((m) => m[1] + ':' + m[2])
	assert.deepEqual(notes, ['held:Content hidden in case your screen is mirrored', 'hidden:Hidden'])
	assert.ok(!(await html({})).includes('tg-note'), 'no note without moderation')
})

await test('read-only rows have no choice', async () => {
	assert.ok(!(await html({ readonly: true })).includes('PulseSegmented'))
})

await test('a row without a moderation state gets no controls on the live desk', async () => {
	const [li] = await rows({ moderatable: true, results: { ...RESULTS, answers: [{ ...RESULTS.answers[0], mod: undefined }] } })
	assert.ok(!li.includes('ModerationControls'))
	assert.ok(!li.includes('tg-status'))
})

await test('held back by the AI (F13): first in the list, its text nowhere in the HTML until View', async () => {
	const out = await html({ moderatable: true })
	assert.ok(!out.includes('jupiterr'), 'the held-back text is not in the HTML, attributes included')
	assert.ok(out.includes('Held back by the AI'))
	const first = out.indexOf('<li')
	assert.ok(out.indexOf('Held back by the AI') > first && out.indexOf('Held back by the AI') < out.indexOf('Saturn'), 'the held row comes first')
	assert.match(out, /class="pulse-btn is-tertiary is-sm tg-peek"[^>]*>[\s\S]*?View/)
	// without moderation (summary of a live room) nothing is covered
	assert.ok((await html({})).includes('jupiterr'))
})

await test('the AI suggestion stands at open rows only, as "Suggestion: correct/wrong"', async () => {
	const results = { ...RESULTS, answers: [
		{ norm: 'a', sample: 'Berlin', count: 2, status: 'pending', ai: true },
		{ norm: 'b', sample: 'Paris', count: 1, status: 'pending', ai: false },
		{ norm: 'c', sample: 'Rom', count: 1, status: 'rejected', ai: true },
	] }
	const out = await html({ aiSuggest: true, results })
	const labels = [...out.matchAll(/<button[^>]*class="[^"]*\btg-ai\b[^"]*"[^>]*>[\s\S]*?<\/button>/g)].map((m) => m[0].replace(/<[^>]+>/g, '').trim())
	assert.deepEqual(labels, ['Suggestion: correct', 'Suggestion: wrong'])
})

await test('the help is a closed details, the desk head counts open answers', async () => {
	const out = await html({ desk: true })
	assert.match(out, /<details class="tg-help">/)
	assert.ok(!/<details class="tg-help" open/.test(out))
	assert.match(out, /class="tg-meta">3 different · 1 open</)
	assert.ok(!(await html({ readonly: true })).includes('tg-help'), 'no help in the read-only view')
})

console.log(`\n==== TextGrading.vue: ${passed} ok / ${failures.length} failed ====`)
process.exit(failures.length ? 1 : 0)
