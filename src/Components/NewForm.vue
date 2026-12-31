<!--
  - SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="announcement__form" :class="{ 'announcement__form--edit': announcement }">
		<input
			v-model="subject"
			class="announcement__form__subject"
			type="text"
			name="subject"
			minlength="1"
			maxlength="512"
			:placeholder="t('announcementcenter', 'New announcement subject')">

		<NcRichContenteditable
			v-model="message"
			multiline
			:autoComplete
			:userData
			:placeholder="t('announcementcenter', 'Write announcement text, Markdown can be used …')" />

		<NcSelectUsers
			v-model="groups"
			class="announcement__form__groups"
			:class="{ 'announcement__form__groups--error': subject && groupRequired && !groups.length }"
			:options="groupOptions"
			multiple
			:required="groupRequired"
			:inputLabel="t('announcementcenter', 'Visibility')"
			:placeholder="groupRequired ? t('announcementcenter', 'Select groups') : t('announcementcenter', 'Everyone')"
			@search="onSearchChanged" />
		<p class="announcement__form__hint">
			{{ groupRequired
				? t('announcementcenter', 'These groups will be able to see the announcement. At least one group has to be selected.')
				: t('announcementcenter', 'These groups will be able to see the announcement. If no group is selected, all users can see it.') }}
		</p>

		<div class="announcement__form__buttons">
			<NcButton v-if="announcement" @click="$emit('done')">
				{{ t('announcementcenter', 'Cancel') }}
			</NcButton>

			<NcButton
				variant="primary"
				:disabled="!subject || (groupRequired && !groups.length)"
				@click="onAnnounce">
				{{ announcement ? t('announcementcenter', 'Save') : t('announcementcenter', 'Announce') }}
			</NcButton>

			<NcActions>
				<NcActionCheckbox v-if="canNotifyAgain" v-model="notify" value="1">
					{{ t('announcementcenter', 'Notify users about the update') }}
				</NcActionCheckbox>
				<NcActionCheckbox v-if="!isPublished && activityEnabled" v-model="createActivities" value="1">
					{{ t('announcementcenter', 'Create activities') }}
				</NcActionCheckbox>
				<NcActionCheckbox v-if="!isPublished && notificationsEnabled" v-model="createNotifications" value="1">
					{{ t('announcementcenter', 'Create notifications') }}
				</NcActionCheckbox>
				<NcActionCheckbox v-if="!isPublished" v-model="sendEmails" value="1">
					{{ t('announcementcenter', 'Send emails') }}
				</NcActionCheckbox>
				<NcActionCheckbox v-model="allowComments" value="1">
					{{ t('announcementcenter', 'Allow comments') }}
				</NcActionCheckbox>
				<NcActionCheckbox v-model="allowReactions" value="1">
					{{ t('announcementcenter', 'Allow reactions') }}
				</NcActionCheckbox>
				<NcActionSeparator />
				<NcActionInput
					v-model="level"
					type="multiselect"
					:options="levelOptions"
					:inputLabel="t('announcementcenter', 'Highlight subject as')"
					:placeholder="t('announcementcenter', 'Not highlighted')">
					<template #icon>
						<IconAlertCircleOutline :size="20" />
					</template>
				</NcActionInput>
				<NcActionSeparator />
				<NcActionInput
					type="datetime-local"
					:label="t('announcementcenter', 'Schedule announcement time')"
					:disabled="isPublished"
					isNativePicker
					:modelValue="scheduleTime"
					:min="new Date()"
					@update:modelValue="setScheduleTime">
					<template #icon>
						<IconClockStart :size="20" />
					</template>
				</NcActionInput>
				<NcActionSeparator />
				<NcActionInput
					type="datetime-local"
					:label="t('announcementcenter', 'Schedule deletion time')"
					isNativePicker
					:modelValue="deleteTime"
					:min="getMinDeleteTime()"
					idNativeDateTimePicker="date-time-picker-delete_id"
					@update:modelValue="setDeleteTime">
					<template #icon>
						<IconClockEnd :size="20" />
					</template>
				</NcActionInput>
			</NcActions>
		</div>
	</div>
</template>

<script>
import { mdiAccountGroupOutline, mdiAccountMultipleOutline, mdiEarth } from '@mdi/js'
import { showError } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import debounce from 'debounce'
import NcActionCheckbox from '@nextcloud/vue/components/NcActionCheckbox'
import NcActionInput from '@nextcloud/vue/components/NcActionInput'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcActionSeparator from '@nextcloud/vue/components/NcActionSeparator'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcRichContenteditable from '@nextcloud/vue/components/NcRichContenteditable'
import NcSelectUsers from '@nextcloud/vue/components/NcSelectUsers'
import IconAlertCircleOutline from 'vue-material-design-icons/AlertCircleOutline.vue'
import IconClockEnd from 'vue-material-design-icons/ClockEnd.vue'
import IconClockStart from 'vue-material-design-icons/ClockStart.vue'
import defaults from '../defaults.js'
import {
	postAnnouncement,
	searchGroups,
	searchTeams,
	searchUsers,
	updateAnnouncement,
} from '../services/announcementsService.js'

export default {
	name: 'NewForm',

	components: {
		IconAlertCircleOutline,
		IconClockEnd,
		IconClockStart,
		NcActions,
		NcActionCheckbox,
		NcActionInput,
		NcActionSeparator,
		NcButton,
		NcRichContenteditable,
		NcSelectUsers,
	},

	props: {
		/**
		 * The announcement to edit, a new one is posted without it
		 */
		announcement: {
			type: Object,
			default: null,
		},
	},

	emits: ['done'],

	data() {
		const announcement = this.announcement
		const levelOptions = [
			{ id: 'info', label: t('announcementcenter', 'Info') },
			{ id: 'success', label: t('announcementcenter', 'Success') },
			{ id: 'warning', label: t('announcementcenter', 'Warning') },
			{ id: 'error', label: t('announcementcenter', 'Error') },
		]
		return {
			subject: announcement?.subject ?? '',
			levelOptions,
			level: levelOptions.find(({ id }) => id === announcement?.level) ?? null,
			message: announcement?.message ?? '',
			userData: Object.fromEntries((announcement?.mentions ?? []).map(({ id, label }) => [id, {
				id,
				label,
				icon: 'icon-user',
				source: 'users',
			}])),

			activityEnabled: loadState('announcementcenter', 'activityEnabled'),
			notificationsEnabled: loadState('announcementcenter', 'notificationsEnabled'),
			// An announcement that lost all its groups must not silently become visible to everyone
			groupRequired: loadState('announcementcenter', 'groupRequired') || announcement?.groups.length === 0,
			everyoneSelectable: !loadState('announcementcenter', 'groupRequired') && announcement?.groups.length === 0,
			defaults,
			...defaults,
			...(announcement
				? {
						createActivities: announcement.notification_types.activities,
						createNotifications: announcement.notification_types.notifications,
						sendEmails: announcement.notification_types.emails,
						allowComments: announcement.comments !== false,
						allowReactions: announcement.reactions !== false,
					}
				: {}),

			groups: announcement
				? (announcement.groups ?? [])
						.filter(({ id }) => id !== 'everyone')
						.map(({ id, name }) => this.toOption(id, name))
				: this.getDefaultGroups(),

			groupOptions: [],
			teamsEnabled: loadState('announcementcenter', 'teamsEnabled', false),
			// Only set for team owners and admins that are not an announcer
			managedTeams: loadState('announcementcenter', 'managedTeams', null),
			scheduleTime: announcement?.schedule_time ? new Date(announcement.schedule_time * 1000) : null,
			deleteTime: announcement?.delete_time ? new Date(announcement.delete_time * 1000) : null,
			notify: false,
		}
	},

	computed: {
		isPublished() {
			return this.announcement !== null && !this.announcement.schedule_time
		},

		canNotifyAgain() {
			return this.isPublished && Object.values(this.announcement.notification_types).includes(true)
		},
	},

	watch: {
		defaults: {
			deep: true,
			handler() {
				if (!this.announcement) {
					this.applyDefaults()
				}
			},
		},
	},

	mounted() {
		this.searchGroups('')
	},

	methods: {
		t,

		applyDefaults() {
			Object.assign(this, this.defaults)
		},

		/**
		 * The team whose announcements are listed, when the user can see it
		 */
		getDefaultGroups() {
			const label = loadState('announcementcenter', 'teamName', '')
			return label ? [this.toOption('team:' + loadState('announcementcenter', 'team', ''), label)] : []
		},

		/**
		 * Icon and type tell apart a group and a team with the same name
		 *
		 * @param {string} id Group id, prefixed with "team:" for teams
		 * @param {string} displayName Name of the group or team
		 */
		toOption(id, displayName) {
			const [iconSvg, subname] = id === 'everyone'
				? [mdiEarth, '']
				: id.startsWith('team:')
					? [mdiAccountGroupOutline, t('announcementcenter', 'Team')]
					: [mdiAccountMultipleOutline, t('announcementcenter', 'Group')]
			return {
				id,
				displayName,
				subname,
				iconSvg: `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="${iconSvg}" /></svg>`,
				isNoUser: true,
			}
		},

		resetForm() {
			this.subject = ''
			this.level = null
			this.message = ''
			this.applyDefaults()
			this.groups = this.getDefaultGroups()
			this.scheduleTime = null
			this.deleteTime = null
		},

		onSearchChanged: debounce(function(search) {
			this.searchGroups(search)
		}, 300),

		setScheduleTime(value) {
			this.scheduleTime = new Date(value)
			if (this.deleteTime && this.scheduleTime > this.deleteTime) {
				this.deleteTime = this.scheduleTime
			}
		},

		setDeleteTime(value) {
			this.deleteTime = new Date(value)
			if (this.scheduleTime && this.scheduleTime > this.deleteTime) {
				this.deleteTime = this.scheduleTime
			}
		},

		getMinDeleteTime() {
			if (this.scheduleTime) {
				return this.scheduleTime
			}
			return new Date()
		},

		async searchGroups(search) {
			if (this.managedTeams) {
				this.groupOptions = this.managedTeams
					.filter(({ label }) => label.toLowerCase().includes(search.toLowerCase()))
					.map(({ id, label }) => this.toOption(id, label))
				return
			}
			const [groups, teams] = await Promise.all([
				searchGroups(search),
				// Announcing to groups keeps working when the team search fails
				this.teamsEnabled ? searchTeams(search).catch(() => null) : null,
			])
			this.groupOptions = [
				...(this.everyoneSelectable ? [this.toOption('everyone', t('announcementcenter', 'Everyone'))] : []),
				...groups.data.ocs.data.map(({ id, label }) => this.toOption(id, label)),
				...(teams?.data.ocs.data ?? []).map(({ id, label }) => this.toOption('team:' + id, label)),
			]
		},

		async autoComplete(search, callback) {
			const response = await searchUsers(search)
			response.data.ocs.data.forEach((user) => {
				this.userData[user.id] = user
			})
			callback(Object.values(this.userData))
		},

		async onAnnounce() {
			let groups = this.groups.map((group) => {
				return group.id
			})
			if (groups.includes('everyone')) {
				groups = ['everyone']
			}

			// time in seconds
			const scheduleTime = new Date(this.scheduleTime).getTime() / 1000
			const deleteTime = new Date(this.deleteTime).getTime() / 1000

			try {
				const response = this.announcement
					? await updateAnnouncement(this.announcement.id, {
							subject: this.subject,
							message: this.message,
							groups,
							activities: this.createActivities,
							notifications: this.createNotifications,
							emails: this.sendEmails,
							comments: this.allowComments,
							scheduleTime,
							deleteTime,
							reactions: this.allowReactions,
							notify: this.notify,
							level: this.level?.id ?? null,
						})
					: await postAnnouncement(
							this.subject,
							this.message,
							groups,
							this.createActivities,
							this.createNotifications,
							this.sendEmails,
							this.allowComments,
							scheduleTime,
							deleteTime,
							this.allowReactions,
							this.level?.id ?? null,
						)
				this.$store.dispatch('addAnnouncement', response.data.ocs.data)

				if (this.announcement) {
					this.$emit('done')
				} else {
					this.resetForm()
				}
			} catch (e) {
				console.error(e)
				showError(e.response?.data?.ocs?.data?.error
					?? (this.announcement
						? t('announcementcenter', 'An error occurred while saving the announcement')
						: t('announcementcenter', 'An error occurred while posting the announcement')))
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.announcement__form {
	max-width: 690px;
	padding: 0 10px;
	margin: 70px auto 35px;
	font-size: 15px;

	&--edit {
		padding: 0;
		margin: 0;
	}

	&__subject {
		width: 100%;
		font-weight: bold;
	}

	&__buttons {
		display: flex;
		justify-content: right;
		margin-top: calc(2 * var(--default-grid-baseline));

		:deep(.button-vue) {
			margin-inline-end: 10px;
		}
	}

	&__groups {
		width: 100%;
		margin-top: calc(2 * var(--default-grid-baseline));

		&--error :deep(.vs__dropdown-toggle) {
			--vs-border-color: var(--color-border-error, var(--color-error));
		}
	}

	&__hint {
		color: var(--color-text-maxcontrast);
	}
}
</style>
