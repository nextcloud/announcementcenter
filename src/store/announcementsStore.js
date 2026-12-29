/*!
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Initial state of the announcements store
 */
function state() {
	return {
		announcements: {},
	}
}

const getters = {
	announcements: (state) => Object.values(state.announcements),
	announcement: (state) => (id) => state.announcements[id],
}

const mutations = {
	/**
	 * Adds an announcement to the store
	 *
	 * @param {object} state current store state
	 * @param {object} announcement the announcement
	 */
	addAnnouncement(state, announcement) {
		state.announcements[announcement.id] = announcement
	},

	/**
	 * Deletes an announcement from the store
	 *
	 * @param {object} state current store state
	 * @param {number} id the id of the announcement to delete
	 */
	deleteAnnouncement(state, id) {
		delete state.announcements[id]
	},

	/**
	 * Remove the notifications of an announcement
	 *
	 * @param {object} state current store state
	 * @param {number} id the id of the announcement to remove the notifications of
	 */
	removeNotifications(state, id) {
		if (!state.announcements[id]) {
			return
		}

		state.announcements[id].notifications = false
	},

	/**
	 * Replace the reactions of an announcement
	 *
	 * @param {object} state current store state
	 * @param {object} payload the mutation payload
	 * @param {number} payload.id the id of the announcement
	 * @param {Array} payload.reactions the new reactions
	 */
	setReactions(state, { id, reactions }) {
		if (state.announcements[id]) {
			state.announcements[id].reactions = reactions
		}
	},
}

const actions = {
	/**
	 * Add an announcement to the store
	 *
	 * @param {object} context default store context
	 * @param {object} announcement the announcement
	 */
	addAnnouncement(context, announcement) {
		context.commit('addAnnouncement', announcement)
	},

	/**
	 * Delete an announcement
	 *
	 * @param {object} context default store context
	 * @param {number} id the id of the announcement to delete
	 */
	deleteAnnouncement(context, id) {
		context.commit('deleteAnnouncement', id)
	},

	/**
	 * Remove the notifications of an announcement
	 *
	 * @param {object} context default store context
	 * @param {number} id the id of the announcement to remove the notifications of
	 */
	removeNotifications(context, id) {
		context.commit('removeNotifications', id)
	},

	/**
	 * Replace the reactions of an announcement
	 *
	 * @param {object} context default store context
	 * @param {object} payload the id of the announcement and its new reactions
	 */
	setReactions(context, payload) {
		context.commit('setReactions', payload)
	},
}

export default { state, mutations, getters, actions }
