<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div>
		<transition-group name="fade-collapse" tag="div">
			<Announcement
				v-for="announcement in announcements"
				:key="announcement.id"
				:class="{ 'announcement--active': announcement.id === activeId }"
				:isAdmin="isAdmin && announcement.groups !== null"
				:authorId="announcement.author_id"
				:editTime="announcement.edit_time"
				:scheduleTime="announcement.schedule_time"
				:deleteTime="announcement.delete_time"
				:availableReactions
				:commentsUrl="readOnly ? getUrl(announcement.id) : undefined"
				v-bind="announcement"
				@click="$emit('click', $event)" />
		</transition-group>

		<div
			v-if="hasMore && announcements.length"
			:ref="observeLoadMore"
			class="load-more">
			<NcButton
				:disabled="loading"
				variant="secondary"
				@click="loadAnnouncements">
				{{ t('announcementcenter', 'Load more') }}
			</NcButton>
		</div>

		<NcEmptyContent
			v-if="!announcements.length && !loading"
			:name="t('announcementcenter', 'No announcements')"
			:description="t('announcementcenter', 'There are currently no announcements …')">
			<template #icon>
				<span class="icon-announcementcenter-dark" />
			</template>
		</NcEmptyContent>
	</div>
</template>

<script>
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import Announcement from './Announcement.vue'
import { getAnnouncements } from '../services/announcementsService.js'

// Page size of the announcements API
const PAGE_SIZE = 7

export default {
	name: 'AnnouncementList',

	components: {
		Announcement,
		NcButton,
		NcEmptyContent,
	},

	props: {
		/**
		 * Only list the announcements published to this team
		 */
		team: {
			type: String,
			default: '',
		},

		isAdmin: {
			type: Boolean,
			default: false,
		},

		/**
		 * The announcement that is highlighted
		 */
		activeId: {
			type: Number,
			default: 0,
		},

		/**
		 * The announcements can not be managed and link to the app for their comments
		 */
		readOnly: {
			type: Boolean,
			default: false,
		},

		/**
		 * Emojis that can be reacted with, by default the ones of the app page
		 */
		availableReactions: {
			type: Array,
			default: undefined,
		},
	},

	emits: ['click'],

	data() {
		return {
			hasMore: true,
			loading: false,
		}
	},

	computed: {
		announcements() {
			const announcements = this.$store.getters.announcements
			return announcements.sort((a1, a2) => {
				return a2.time - a1.time || a2.id - a1.id
			})
		},
	},

	created() {
		this.observer = new IntersectionObserver(([entry]) => {
			if (entry.isIntersecting) {
				this.loadAnnouncements()
			}
		}, { rootMargin: '300px' })

		// Settles once the first page is loaded
		this.initialLoad = this.loadAnnouncements()
	},

	beforeUnmount() {
		this.observer?.disconnect()
	},

	methods: {
		t,

		getUrl(id) {
			return generateUrl('/apps/announcementcenter/?announcement={id}', { id })
		},

		/**
		 * (Re-)observe the "Load more" button, so it also triggers while it stays visible after a render
		 *
		 * @param {HTMLElement|null} el the button wrapper
		 */
		observeLoadMore(el) {
			this.observer.disconnect()
			if (el) {
				this.observer.observe(el)
			}
		},

		async loadAnnouncements() {
			if (!this.hasMore || this.loading) {
				return
			}

			this.loading = true
			try {
				const response = await getAnnouncements(this.announcements.at(-1)?.id, this.team)
				const announcements = response.data?.ocs?.data || []
				this.hasMore = announcements.length === PAGE_SIZE

				announcements.forEach((announcement) => {
					this.$store.dispatch('addAnnouncement', announcement)
				})
			} finally {
				this.loading = false
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.load-more {
	display: flex;
	justify-content: center;
	margin-bottom: 3em;
}

:deep(.empty-content__icon span) {
	width: 64px;
	height: 64px;
	background-size: 64px;
}

.fade-collapse-enter-active,
.fade-collapse-leave-active {
	transition: opacity var(--animation-quick), max-height var(--animation-quick);
}

.fade-collapse-enter,
.fade-collapse-leave-to {
	opacity: 0;
	max-height: 0;
}
</style>
