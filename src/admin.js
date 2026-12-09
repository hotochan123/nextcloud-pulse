/**
 * SPDX-FileCopyrightText: 2026 hotochan123
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { createApp } from 'vue'
import { loadState } from '@nextcloud/initial-state'
import { t, n } from './util/l10n.js'
import AdminSettings from './components/AdminSettings.vue'

// Admin section "Pulse" in the administration settings (lib/Settings/Admin.php).
const initial = loadState('pulse', 'admin', { enabled: true, dailyLimit: 30, dailyMax: 1000 })

const app = createApp(AdminSettings, { initial })
app.config.globalProperties.t = t
app.config.globalProperties.n = n
app.mount('#pulse-admin')
