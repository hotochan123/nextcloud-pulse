/**
 * SPDX-FileCopyrightText: 2026 hotochan123
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { createApp } from 'vue'
import { loadState } from '@nextcloud/initial-state'
import { t, n } from './util/l10n.js'
// Design-system foundation (on the phone + projector too): tokens + primitives, global.
import './styles/pulse-tokens.css'
import './styles/pulse-ds.css'
import Participant from './Participant.vue'
import Screen from './Screen.vue'

// The same bundle for two public pages: /s/{code} = participant (voting),
// /screen/{code} = projector/audience view (display only). The controller sets the flag.
const isScreen = loadState('pulse', 'screen', false)

const app = createApp(isScreen ? Screen : Participant)
// Translations global: t/n are available in template and script (app ID
// "pulse"). On the public page the language comes from the browser
// (Accept-Language), not from an account.
app.config.globalProperties.t = t
app.config.globalProperties.n = n
app.mount('#pulse-public-app')
