/**
 * SPDX-FileCopyrightText: 2026 hotochan123
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/*
 * pulseConfirm — promise-based replacement for window.confirm().
 * Mounts PulseConfirm imperatively on <body> and cleans up afterwards.
 *
 *   if (!await pulseConfirm({ title: 'Delete room?', text: '…', danger: true,
 *                            confirmLabel: 'Delete permanently' })) return
 *
 * With altLabel there is a third outcome: the promise then resolves to 'alt'.
 */
import { createApp } from 'vue'
import PulseConfirm from '../components/ui/PulseConfirm.vue'
import { t, n } from './l10n.js'

/**
 * @param {object} [options] title, text, confirmLabel, cancelLabel, danger, altLabel
 * @return {Promise<boolean|string>} true = confirmed, false = cancelled,
 *   'alt' = third button (only with altLabel)
 */
export function pulseConfirm(options = {}) {
	return new Promise((resolve) => {
		const mount = document.createElement('div')
		document.body.appendChild(mount)

		let settled = false
		const finish = (result) => {
			if (settled) return
			settled = true
			app.unmount()
			mount.remove()
			resolve(result)
		}

		// A separate app: the global t/n of the page's app do not reach it.
		const app = createApp(PulseConfirm, {
			...options,
			onConfirm: () => finish(true),
			onCancel: () => finish(false),
			onAlt: () => finish('alt'),
		})
		app.config.globalProperties.t = t
		app.config.globalProperties.n = n
		app.mount(mount)
	})
}
