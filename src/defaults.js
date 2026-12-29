/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { loadState } from '@nextcloud/initial-state'
import { reactive } from 'vue'

/**
 * Default posting options, shared between the new announcement form and the settings dialog
 */
export default reactive({
	createActivities: loadState('announcementcenter', 'createActivities'),
	createNotifications: loadState('announcementcenter', 'createNotifications'),
	sendEmails: loadState('announcementcenter', 'sendEmails'),
	allowComments: loadState('announcementcenter', 'allowComments'),
	allowReactions: loadState('announcementcenter', 'allowReactions'),
})
