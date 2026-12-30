/*!
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'

/**
 * Gets the announcements
 *
 * @param {number} [offset] The last announcement id loaded
 * @param {string} [team] Only get the announcements published to this team
 * @return {object} The axios response
 */
async function getAnnouncements(offset, team) {
	return axios.get(generateOcsUrl('apps/announcementcenter/api/v1/announcements'), {
		params: {
			offset: offset || 0,
			team: team || undefined,
		},
	})
}

/**
 * Get the users that can be mentioned in an announcement
 *
 * @param {string} search Search term to autocomplete a user
 * @return {object} The axios response
 */
async function searchUsers(search) {
	return axios.get(generateOcsUrl('core/autocomplete/get'), {
		params: {
			search,
			itemType: 'announcement',
		},
	})
}

/**
 * Get the groups for posting an announcement
 *
 * @param {string} [search] Search term to autocomplete a group
 * @return {object} The axios response
 */
async function searchGroups(search) {
	return axios.get(generateOcsUrl('apps/announcementcenter/api/v1/groups'), {
		params: {
			search: search || '',
		},
	})
}

/**
 * Get the teams for posting an announcement
 *
 * @param {string} [search] Search term to autocomplete a team
 * @return {object} The axios response
 */
async function searchTeams(search) {
	return axios.get(generateOcsUrl('core/autocomplete/get'), {
		params: {
			search: search || '',
			itemType: 'announcement',
			// IShare::TYPE_CIRCLE
			shareTypes: [7],
		},
	})
}

/**
 * Post an announcement
 *
 * @param {string} subject Short title of the announcement
 * @param {string} message Markdown body of the announcement
 * @param {string[]} groups List of groups that can read the announcement
 * @param {boolean} activities Should activities be generated
 * @param {boolean} notifications Should notifications be generated
 * @param {boolean} emails Should emails be sent
 * @param {boolean} comments Are comments allowed
 * @param {number} scheduleTime Time, when the announcement is scheduled
 * @param {number} deleteTime Time, when the announcement should be deleted
 * @param {boolean} reactions Are reactions allowed
 * @param {string|null} level Highlight the subject as info, success, warning or error
 * @return {object} The axios response
 */
async function postAnnouncement(subject, message, groups, activities, notifications, emails, comments, scheduleTime = null, deleteTime = null, reactions = true, level = null) {
	return axios.post(generateOcsUrl('apps/announcementcenter/api/v1/announcements'), {
		subject,
		message,
		groups,
		activities,
		notifications,
		emails,
		comments,
		scheduleTime,
		deleteTime,
		reactions,
		level,
	})
}

/**
 * Update an announcement
 *
 * @param {number} id The announcement id to update
 * @param {object} data Same fields as for posting an announcement, and "notify" to notify the users again
 * @return {object} The axios response
 */
async function updateAnnouncement(id, data) {
	return axios.put(generateOcsUrl('apps/announcementcenter/api/v1/announcements/{id}', { id }), data)
}

/**
 * Delete an announcement
 *
 * @param {number} id The announcement id to delete
 * @return {object} The axios response
 */
async function deleteAnnouncement(id) {
	return axios.delete(generateOcsUrl('apps/announcementcenter/api/v1/announcements/{id}', { id }))
}

/**
 * Remove notifications for an announcement
 *
 * @param {number} id The announcement id to delete
 * @return {object} The axios response
 */
async function removeNotifications(id) {
	return axios.delete(generateOcsUrl('apps/announcementcenter/api/v1/announcements/{id}/notifications', { id }))
}

/**
 * Mark the notification of the current user for an announcement as read
 *
 * @param {number} id The announcement id
 * @return {object} The axios response
 */
async function markNotificationRead(id) {
	return axios.delete(generateOcsUrl('apps/announcementcenter/api/v1/announcements/{id}/notifications/self', { id }))
}

/**
 * Get the users that gave a reaction to an announcement
 *
 * @param {number} id The announcement id
 * @param {string} reaction The emoji
 * @return {object} The axios response
 */
async function getReactionUsers(id, reaction) {
	return axios.get(generateOcsUrl('apps/announcementcenter/api/v1/announcements/{id}/reactions', { id }), {
		params: { reaction },
	})
}

/**
 * Add a reaction of the current user to an announcement
 *
 * @param {number} id The announcement id
 * @param {string} reaction The emoji
 * @return {object} The axios response with the updated reactions
 */
async function addReaction(id, reaction) {
	return axios.post(generateOcsUrl('apps/announcementcenter/api/v1/announcements/{id}/reactions', { id }), { reaction })
}

/**
 * Remove a reaction of the current user from an announcement
 *
 * @param {number} id The announcement id
 * @param {string} reaction The emoji
 * @return {object} The axios response with the updated reactions
 */
async function deleteReaction(id, reaction) {
	return axios.delete(generateOcsUrl('apps/announcementcenter/api/v1/announcements/{id}/reactions', { id }), {
		params: { reaction },
	})
}

export {
	addReaction,
	deleteAnnouncement,
	deleteReaction,
	getAnnouncements,
	getReactionUsers,
	markNotificationRead,
	postAnnouncement,
	removeNotifications,
	searchGroups,
	searchTeams,
	searchUsers,
	updateAnnouncement,
}
