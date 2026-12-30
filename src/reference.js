/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { getRequestToken } from '@nextcloud/auth'
import { generateFilePath } from '@nextcloud/router'
import { registerWidget } from '@nextcloud/vue/functions/registerReference'

__webpack_nonce__ = btoa(getRequestToken())

// eslint-disable-next-line
__webpack_public_path__ = generateFilePath('announcementcenter', '', 'js/')

const apps = new WeakMap()

registerWidget('announcementcenter_team', async (el, { richObject }) => {
	const { createApp } = await import('vue')
	const { createStore } = await import('vuex')
	const { default: announcementsStore } = await import('./store/announcementsStore.js')
	const { default: TeamAnnouncements } = await import('./views/TeamAnnouncements.vue')

	const app = createApp(TeamAnnouncements, {
		teamId: richObject.id,
		availableReactions: richObject.reactions,
	})
	// Each widget lists the announcements of its own team
	app.use(createStore({ modules: { announcementsStore } }))
	app.mount(el)
	apps.set(el, app)
}, (el) => {
	apps.get(el)?.unmount()
	apps.delete(el)
}, { fullWidth: true })
