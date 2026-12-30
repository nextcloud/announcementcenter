<!--
  - SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcContent appName="announcementcenter">
		<NcAppContent>
			<div class="app-wrapper">
				<div class="app-wrapper__main">
					<NewForm v-if="isAdmin" />

					<AnnouncementList
						ref="list"
						:team
						:isAdmin
						:activeId
						@click="onClickAnnouncement" />
				</div>

				<div v-if="canChangeSettings" class="app-wrapper__settings">
					<NcButton variant="tertiary" @click="settingsOpen = true">
						<template #icon>
							<IconCogOutline :size="20" />
						</template>
						{{ t('announcementcenter', 'App settings') }}
					</NcButton>
				</div>
			</div>

			<SettingsDialog
				v-if="canChangeSettings"
				v-model:open="settingsOpen"
				@update:adminGroups="onAdminGroupsChanged" />
		</NcAppContent>
		<NcAppSidebar
			:open="activeId !== 0 && activateAnnouncementHasComments"
			:name="activeAnnouncementTitle + ' - ' + t('announcementcenter', 'Comments')"
			noToggle
			@close="onClickAnnouncement(0)">
			<div
				ref="sidebar"
				class="comments" />
		</NcAppSidebar>
	</NcContent>
</template>

<script>
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcAppSidebar from '@nextcloud/vue/components/NcAppSidebar'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcContent from '@nextcloud/vue/components/NcContent'
import IconCogOutline from 'vue-material-design-icons/CogOutline.vue'
import AnnouncementList from './Components/AnnouncementList.vue'
import NewForm from './Components/NewForm.vue'
import SettingsDialog from './Components/SettingsDialog.vue'
import { markNotificationRead } from './services/announcementsService.js'

export default {
	name: 'App',

	components: {
		AnnouncementList,
		IconCogOutline,
		NcAppContent,
		NcAppSidebar,
		NcButton,
		NcContent,
		NewForm,
		SettingsDialog,
	},

	data() {
		return {
			isAdmin: loadState('announcementcenter', 'isAdmin'),
			canChangeSettings: loadState('announcementcenter', 'adminGroups', null) !== null,
			settingsOpen: false,
			commentsView: null,
			activeId: 0,
			team: loadState('announcementcenter', 'team', ''),
		}
	},

	computed: {
		activeAnnouncement() {
			return this.$store.getters.announcement(this.activeId)
		},

		activeAnnouncementTitle() {
			if (this.activeId === 0) {
				return ''
			}
			return this.activeAnnouncement?.subject
		},

		activateAnnouncementHasComments() {
			return this.activeAnnouncement?.comments === 0 || this.activeAnnouncement?.comments > 0
		},
	},

	async mounted() {
		const list = this.$refs.list
		await list.initialLoad

		const activeId = loadState('announcementcenter', 'activeId', 0)
		if (activeId !== 0) {
			markNotificationRead(activeId).catch((e) => console.error(e))
			// ponytail: pages through the list until the linked announcement is found, fetch it by id if lists get huge
			while (!this.$store.getters.announcement(activeId) && list.hasMore) {
				await list.loadAnnouncements()
			}

			await this.onClickAnnouncement(activeId)
			await this.$nextTick()
			this.$el.querySelector('.announcement--active')?.scrollIntoView()
		}
	},

	methods: {
		t,

		/**
		 * Re-evaluate whether the current user is still allowed to post
		 *
		 * @param {string[]} adminGroups the groups that are allowed to post
		 */
		onAdminGroupsChanged(adminGroups) {
			const userGroups = loadState('announcementcenter', 'userGroups')
			this.isAdmin = adminGroups.some((group) => userGroups.includes(group))
		},

		/**
		 * Load the comments of the announcements
		 *
		 * @param {number} id the announcement
		 */
		async onClickAnnouncement(id) {
			if (id === this.activeId) {
				return
			}

			this.activeId = id

			if (!this.activateAnnouncementHasComments) {
				return
			}

			if (id === 0) {
				if (this.commentsView) {
					this.commentsView.$unmount()
				}
				// Destroy the comments view as the sidebar is destroyed
				this.commentsView = null
				return
			}

			if (!this.commentsView) {
				// Create a new comments view when there is none
				this.commentsView = new OCA.Comments.View(
					'announcement',
					{
						propsData: {
							resourceId: id,
						},
					},
				)
				this.commentsView.$mount(this.$refs.sidebar)
			}

			await this.commentsView.update(id)
		},
	},
}
</script>

<style lang="scss" scoped>
// Fills the scrollable content area, so the settings button sticks to its bottom start corner
.app-wrapper {
	display: flex;
	flex-direction: column;
	min-height: 100%;

	&__main {
		flex: 1;
	}

	&__settings {
		position: sticky;
		bottom: calc(2 * var(--default-grid-baseline));
		align-self: flex-start;
		margin: calc(2 * var(--default-grid-baseline));
		border-radius: var(--border-radius-element);
		// Keeps the button readable while announcements scroll underneath
		background-color: var(--color-main-background);
	}
}

:deep(.comments) {
	overflow: hidden auto;
	height: 100%;
}

</style>
