<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcAppSettingsDialog
		:open="open"
		:name="t('announcementcenter', 'Announcement settings')"
		@update:open="$emit('update:open', $event)">
		<NcAppSettingsSection
			id="permissions"
			:name="t('announcementcenter', 'Permissions')"
			:description="t('announcementcenter', 'These groups will be able to post announcements.')">
			<NcSettingsSelectGroup
				id="announcementcenter_admin_group"
				v-model="adminGroups"
				:label="t('announcementcenter', 'Groups allowed to post')"
				@update:modelValue="updateGroups" />
			<NcFormBox>
				<NcFormBoxSwitch
					:modelValue="restrictToOwnGroups"
					:label="t('announcementcenter', 'Limit posting to own groups')"
					:description="t('announcementcenter', 'Except for administrators, announcements can only be posted to, and managed for, groups the author is a member of.')"
					@update:modelValue="setRestrictToOwnGroups" />
				<NcFormBoxSwitch
					:modelValue="teamOwnersAnnounce"
					:label="t('announcementcenter', 'Allow team owners and admins to announce to their own teams')"
					@update:modelValue="setTeamOwnersAnnounce" />
			</NcFormBox>
		</NcAppSettingsSection>

		<NcAppSettingsSection
			id="defaults"
			:name="t('announcementcenter', 'Defaults for new announcements')">
			<NcFormBox>
				<NcFormBoxSwitch
					:modelValue="defaults.createActivities"
					:disabled="!activityEnabled"
					:label="t('announcementcenter', 'Create activities by default')"
					:description="activityEnabled ? undefined : t('announcementcenter', 'The Activity app is disabled')"
					@update:modelValue="setDefault('createActivities', 'create_activities', $event)" />
				<NcFormBoxSwitch
					:modelValue="defaults.createNotifications"
					:disabled="!notificationsEnabled"
					:label="t('announcementcenter', 'Create notifications by default')"
					:description="notificationsEnabled ? undefined : t('announcementcenter', 'The Notifications app is disabled')"
					@update:modelValue="setDefault('createNotifications', 'create_notifications', $event)" />
				<NcFormBoxSwitch
					:modelValue="defaults.sendEmails"
					:label="t('announcementcenter', 'Send emails by default')"
					@update:modelValue="setDefault('sendEmails', 'send_emails', $event)" />
				<NcFormBoxSwitch
					:modelValue="defaults.allowComments"
					:label="t('announcementcenter', 'Allow comments by default')"
					@update:modelValue="setDefault('allowComments', 'allow_comments', $event)" />
				<NcFormBoxSwitch
					:modelValue="defaults.allowReactions"
					:label="t('announcementcenter', 'Allow reactions by default')"
					@update:modelValue="setDefault('allowReactions', 'allow_reactions', $event)" />
			</NcFormBox>
		</NcAppSettingsSection>
	</NcAppSettingsDialog>
</template>

<script>
import { showError, showSuccess } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import NcAppSettingsDialog from '@nextcloud/vue/components/NcAppSettingsDialog'
import NcAppSettingsSection from '@nextcloud/vue/components/NcAppSettingsSection'
import NcFormBox from '@nextcloud/vue/components/NcFormBox'
import NcFormBoxSwitch from '@nextcloud/vue/components/NcFormBoxSwitch'
import NcSettingsSelectGroup from '@nextcloud/vue/components/NcSettingsSelectGroup'
import defaults from '../defaults.js'

export default {
	name: 'SettingsDialog',

	components: {
		NcAppSettingsDialog,
		NcAppSettingsSection,
		NcFormBox,
		NcFormBoxSwitch,
		NcSettingsSelectGroup,
	},

	props: {
		open: {
			type: Boolean,
			required: true,
		},
	},

	emits: ['update:open', 'update:adminGroups'],

	data() {
		return {
			defaults,
			adminGroups: loadState('announcementcenter', 'adminGroups'),
			restrictToOwnGroups: loadState('announcementcenter', 'restrictToOwnGroups'),
			teamOwnersAnnounce: loadState('announcementcenter', 'teamOwnersAnnounce'),
			activityEnabled: loadState('announcementcenter', 'activityEnabled'),
			notificationsEnabled: loadState('announcementcenter', 'notificationsEnabled'),
		}
	},

	methods: {
		t,

		/**
		 * Save an app config value
		 *
		 * @param {string} configKey the app config key
		 * @param {string} value the value to store
		 * @param {() => void} [onSuccess] called after the value was stored
		 */
		saveConfig(configKey, value, onSuccess) {
			OCP.AppConfig.setValue('announcementcenter', configKey, value, {
				success() {
					onSuccess?.()
					showSuccess(t('announcementcenter', 'Setting changed'))
				},
				error() {
					showError(t('announcementcenter', 'An error occurred while changing the setting'))
				},
			})
		},

		setDefault(key, configKey, enabled) {
			this.saveConfig(configKey, enabled ? 'yes' : 'no', () => {
				this.defaults[key] = enabled
			})
		},

		setRestrictToOwnGroups(enabled) {
			this.saveConfig('restrict_to_own_groups', enabled ? 'yes' : 'no', () => {
				this.restrictToOwnGroups = enabled
			})
		},

		setTeamOwnersAnnounce(enabled) {
			this.saveConfig('team_owners_announce', enabled ? 'yes' : 'no', () => {
				this.teamOwnersAnnounce = enabled
			})
		},

		updateGroups(groups) {
			this.saveConfig('admin_groups', JSON.stringify(groups), () => {
				this.$emit('update:adminGroups', groups)
			})
		},
	},
}
</script>
