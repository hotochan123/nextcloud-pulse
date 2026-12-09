// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

/*
 * Focus handling shared by the dialogs: the focus trap (Tab stays inside) and the return of the focus to where it
 * was when the dialog opened. Each dialog keeps its own list of focusable elements, because those differ on purpose.
 */

/**
 * Focus an element again if it is still in the page and focusable (the trigger may be gone by now).
 * @param {?Element} el the element that had the focus before
 */
export function refocus(el) {
	if (el && el.isConnected && typeof el.focus === 'function') el.focus()
}

/**
 * Focus trap: Tab past the last element goes to the first, Shift+Tab before the first (or from the dialog box
 * itself) goes to the last.
 * @param {KeyboardEvent} e the Tab key event
 * @param {Element} dialog the dialog box (focusable itself, tabindex -1)
 * @param {HTMLElement[]} els the focusable elements, in order
 */
export function wrapTab(e, dialog, els) {
	if (!els.length) return
	const first = els[0]
	const last = els[els.length - 1]
	if (e.shiftKey && (document.activeElement === first || document.activeElement === dialog)) {
		e.preventDefault()
		last.focus()
	} else if (!e.shiftKey && document.activeElement === last) {
		e.preventDefault()
		first.focus()
	}
}
