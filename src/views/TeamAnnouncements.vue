<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="team-announcements">
		<AnnouncementList
			:team="teamId"
			:availableReactions
			readOnly />
	</div>
</template>

<script>
import AnnouncementList from '../Components/AnnouncementList.vue'

export default {
	name: 'TeamAnnouncements',

	components: {
		AnnouncementList,
	},

	props: {
		teamId: {
			type: String,
			required: true,
		},

		availableReactions: {
			type: Array,
			default: () => [],
		},
	},
}
</script>

<style lang="scss" scoped>
.team-announcements {
	// The first announcement leaves space for the header of the app page
	:deep(.announcement:nth-child(1)) {
		margin-top: 1em;
	}
}
</style>
