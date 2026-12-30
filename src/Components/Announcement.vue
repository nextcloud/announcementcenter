<!--
  - SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="announcement">
		<NewForm
			v-if="isEditing"
			:announcement="$store.getters.announcement(id)"
			@done="isEditing = false" />

		<div v-if="!isEditing" class="announcement__header">
			<component
				:is="level ? 'NcNoteCard' : 'div'"
				:type="level"
				:class="{ announcement__header__level: level }">
				<h2
					class="announcement__header__subject"
					:title="subject">
					{{ subject }}
				</h2>
			</component>

			<div class="announcement__header__details">
				<div class="announcement__header__details__info">
					<NcUserBubble
						:user="authorId"
						:displayName="author" />
					<NcDateTime
						ignoreSeconds
						:format="{ timeStyle: 'short', dateStyle: 'long' }"
						:timestamp="time * 1000" />

					<IconNoteEditOutline
						v-if="editTime"
						:size="16"
						:title="t('announcementcenter', 'Edited')" />

					<NcChip
						v-if="isAdmin && isScheduled"
						:text="t('announcementcenter', 'Scheduled')"
						variant="warning"
						noClose
						:title="scheduledLabel" />

					<NcChip
						v-if="isAdmin && isScheduledForDeletion"
						:text="t('announcementcenter', 'Expiring')"
						:variant="deletionChipVariant"
						noClose
						:title="scheduledDeletionLabel" />

					<NcChip
						v-if="isAdmin"
						:text="isVisibleToEveryone ? t('announcementcenter', 'Everyone') : (hasNoAudience ? t('announcementcenter', 'Nobody') : t('announcementcenter', 'Restricted'))"
						noClose
						:variant="hasNoAudience ? 'error' : undefined"
						:title="visibilityLabel">
						<template #icon>
							<IconWeb v-if="isVisibleToEveryone" :size="16" />
							<IconLockOutline v-else :size="16" />
						</template>
					</NcChip>
				</div>

				<NcActions
					v-if="isAdmin || editTime"
					:forceMenu="true"
					:boundariesElement="boundariesElement">
					<NcActionText
						v-if="editTime"
						:name="t('announcementcenter', 'Edited by {editor}', { editor }, undefined, { escape: false })">
						<template #icon>
							<IconNoteEditOutline size="20" />
						</template>
						{{ editDateFormat }}
					</NcActionText>
					<NcActionSeparator v-if="isAdmin && editTime" />
					<NcActionButton
						v-if="isAdmin && notifications"
						:closeAfterClick="true"
						:name="t('announcementcenter', 'Clear notifications')"
						@click="onRemoveNotifications">
						<template #icon>
							<IconBellOffOutline size="20" />
						</template>
					</NcActionButton>
					<NcActionButton
						v-if="isAdmin"
						:closeAfterClick="true"
						:name="t('announcementcenter', 'Edit announcement')"
						@click="isEditing = true">
						<template #icon>
							<IconPencilOutline size="20" />
						</template>
					</NcActionButton>
					<NcActionButton
						v-if="isAdmin"
						:name="t('announcementcenter', 'Delete announcement')"
						class="critical"
						@click="onDeleteAnnouncement">
						<template #icon>
							<IconTrashCanOutline size="20" />
						</template>
					</NcActionButton>
				</NcActions>
			</div>
		</div>

		<div
			v-if="message && !isEditing"
			class="announcement__message"
			@click="onClickFoldedMessage">
			<NcRichText
				:text="richContent.message"
				:arguments="richContent.mentions"
				:autolink="true"
				:useMarkdown="true"
				:class="{'announcement__message--folded': isMessageFolded}" />

			<div
				v-if="isMessageFolded"
				class="announcement__message__overlay" />
		</div>

		<div v-if="!isEditing" class="announcement__footer">
			<NcButton
				v-if="comments !== false"
				variant="tertiary"
				class="announcement__comments"
				:href="commentsUrl ?? undefined"
				@click="onClickCommentCount">
				{{ commentsCount }}
			</NcButton>

			<div v-if="reactions !== false" class="announcement__reactions">
				<span
					v-for="item in reactions"
					:key="item.reaction"
					:title="reactionUsers[item.reaction]"
					@mouseenter="loadReactionUsers(item)"
					@focusin="loadReactionUsers(item)">
					<NcButton
						size="small"
						:pressed="item.self"
						@update:pressed="onToggleReaction(item.reaction, $event)">
						{{ item.reaction }} {{ item.count }}
					</NcButton>
				</span>

				<NcPopover v-model:shown="isReactionPickerOpen">
					<template #trigger>
						<NcButton
							size="small"
							variant="tertiary"
							:aria-label="t('announcementcenter', 'Add reaction')"
							:title="t('announcementcenter', 'Add reaction')">
							<template #icon>
								<IconEmoticonPlusOutline :size="20" />
							</template>
						</NcButton>
					</template>
					<div class="announcement__reactions__picker">
						<NcButton
							v-for="reaction in availableReactions"
							:key="reaction"
							:pressed="ownReactions.includes(reaction)"
							@update:pressed="onToggleReaction(reaction, $event)">
							{{ reaction }}
						</NcButton>
					</div>
				</NcPopover>
			</div>
		</div>
	</div>
</template>

<script>
import { getCurrentUser } from '@nextcloud/auth'
import {
	showError,
} from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { getLanguage, n, t } from '@nextcloud/l10n'
import { defineAsyncComponent } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcActionSeparator from '@nextcloud/vue/components/NcActionSeparator'
import NcActionText from '@nextcloud/vue/components/NcActionText'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcChip from '@nextcloud/vue/components/NcChip'
import NcDateTime from '@nextcloud/vue/components/NcDateTime'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcPopover from '@nextcloud/vue/components/NcPopover'
import NcRichText from '@nextcloud/vue/components/NcRichText'
import NcUserBubble from '@nextcloud/vue/components/NcUserBubble'
import IconBellOffOutline from 'vue-material-design-icons/BellOffOutline.vue'
import IconEmoticonPlusOutline from 'vue-material-design-icons/EmoticonPlusOutline.vue'
import IconLockOutline from 'vue-material-design-icons/LockOutline.vue'
import IconNoteEditOutline from 'vue-material-design-icons/NoteEditOutline.vue'
import IconPencilOutline from 'vue-material-design-icons/PencilOutline.vue'
import IconTrashCanOutline from 'vue-material-design-icons/TrashCanOutline.vue'
import IconWeb from 'vue-material-design-icons/Web.vue'
import {
	addReaction,
	deleteAnnouncement,
	deleteReaction,
	getReactionUsers,
	removeNotifications,
} from '../services/announcementsService.js'

// Only loaded for editing, as the form needs the initial state of the app page
const NewForm = defineAsyncComponent(() => import('./NewForm.vue'))

export default {
	name: 'Announcement',
	components: {
		IconBellOffOutline,
		IconEmoticonPlusOutline,
		IconLockOutline,
		IconNoteEditOutline,
		IconPencilOutline,
		IconTrashCanOutline,
		IconWeb,
		NewForm,
		NcActions,
		NcActionButton,
		NcActionSeparator,
		NcActionText,
		NcButton,
		NcChip,
		NcDateTime,
		NcNoteCard,
		NcPopover,
		NcRichText,
		NcUserBubble,
	},

	props: {
		isAdmin: {
			type: Boolean,
			required: true,
		},

		id: {
			type: Number,
			required: true,
		},

		authorId: {
			type: String,
			required: true,
		},

		author: {
			type: String,
			required: true,
		},

		time: {
			type: Number,
			required: true,
		},

		/**
		 * Time of the last edit, null when the announcement was never edited
		 */
		editTime: {
			type: Number,
			default: null,
		},

		/**
		 * Display name of the last editor
		 */
		editor: {
			type: String,
			default: null,
		},

		subject: {
			type: String,
			required: true,
		},

		/**
		 * Highlights the subject as info, success, warning or error
		 */
		level: {
			type: String,
			default: null,
		},

		message: {
			type: String,
			required: true,
		},

		mentions: {
			type: Array,
			default: () => [],
		},

		groups: {
			type: Array,
			default: null,
		},

		comments: {
			type: [Boolean, Number],
			required: true,
		},

		reactions: {
			type: [Boolean, Array],
			default: false,
		},

		notifications: {
			type: Boolean,
			default: false,
		},

		scheduleTime: {
			type: Number,
			default: null,
		},

		deleteTime: {
			type: Number,
			default: null,
		},

		/**
		 * Emojis that can be reacted with
		 */
		availableReactions: {
			type: Array,
			default: () => loadState('announcementcenter', 'availableReactions', []),
		},

		/**
		 * Link to the comments, when they can not be shown next to the announcement
		 */
		commentsUrl: {
			type: String,
			default: null,
		},
	},

	emits: ['click'],

	data() {
		return {
			isMessageFolded: true,
			isEditing: false,
			isReactionPickerOpen: false,
			// Names of the users per reaction, loaded on hover
			reactionUsers: {},
		}
	},

	computed: {
		richContent() {
			const mentions = {}
			// Odd parts are fenced code blocks and inline code, where mentions stay as text
			const parts = this.message.split(/(^```.*?(?:^```|(?![\s\S]))|^~~~.*?(?:^~~~|(?![\s\S]))|`[^`\n]*`)/ms)

			// The API sorts the mentions longest first, so "@al" never replaces a part of "@alice"
			this.mentions.forEach(({ id, label }, index) => {
				const key = `mention-${index}`
				for (let i = 0; i < parts.length; i += 2) {
					parts[i] = parts[i].replaceAll(`@"${id}"`, `{${key}}`).replaceAll(`@${id}`, `{${key}}`)
				}
				mentions[key] = {
					component: NcUserBubble,
					props: {
						user: id,
						displayName: label,
						primary: getCurrentUser()?.uid === id,
					},
				}
			})

			return { mentions, message: parts.join('') }
		},

		ownReactions() {
			return this.reactions.filter(({ self }) => self).map(({ reaction }) => reaction)
		},

		boundariesElement() {
			return document.querySelector(this.$el)
		},

		scheduleDateFormat() {
			return (new Date(this.scheduleTime * 1000)).toLocaleString(getLanguage(), { dateStyle: 'long', timeStyle: 'short' })
		},

		editDateFormat() {
			return (new Date(this.editTime * 1000)).toLocaleString(getLanguage(), { dateStyle: 'long', timeStyle: 'short' })
		},

		deleteDateFormat() {
			return (new Date(this.deleteTime * 1000)).toLocaleString(getLanguage(), { dateStyle: 'long', timeStyle: 'short' })
		},

		isVisibleToEveryone() {
			return this.groups.some(({ id }) => id === 'everyone')
		},

		hasNoAudience() {
			return this.groups.length === 0
		},

		visibilityLabel() {
			if (this.isVisibleToEveryone) {
				return t('announcementcenter', 'visible to everyone')
			}

			if (this.hasNoAudience) {
				return t('announcementcenter', 'not visible to anyone, the groups do not exist anymore')
			}

			// The strings are spelled out per case, so they can be extracted for translation
			const options = [undefined, { escape: false, sanitize: false }]
			const teams = this.groups.filter(({ id }) => id.startsWith('team:')).length
			const firstIsTeam = this.groups[0].id.startsWith('team:')
			if (this.groups.length === 1) {
				return firstIsTeam
					? t('announcementcenter', 'visible to team {name}', this.groups[0], ...options)
					: t('announcementcenter', 'visible to group {name}', this.groups[0], ...options)
			}
			if (this.groups.length === 2) {
				const names = { name1: this.groups[0].name, name2: this.groups[1].name }
				if (teams === 2) {
					return t('announcementcenter', 'visible to teams {name1} and {name2}', names, ...options)
				}
				return teams === 1
					? t('announcementcenter', 'visible to {name1} and {name2}', names, ...options)
					: t('announcementcenter', 'visible to groups {name1} and {name2}', names, ...options)
			}
			const more = this.groups.length - 1
			return firstIsTeam
				? n('announcementcenter', 'visible to team {name} and %n more', 'visible to team {name} and %n more', more, this.groups[0], ...options)
				: n('announcementcenter', 'visible to group {name} and %n more', 'visible to group {name} and %n more', more, this.groups[0], ...options)
		},

		isScheduled() {
			return this.scheduleTime && this.scheduleTime !== null
		},

		isScheduledForDeletion() {
			return this.deleteTime && this.deleteTime !== null
		},

		deletionChipVariant() {
			// Avoid showing two warning (yellow) chips while the announcement
			// itself is not published yet.
			return this.isScheduled ? 'tertiary' : 'warning'
		},

		scheduledLabel() {
			return t('announcementcenter', 'scheduled at {time}', { time: this.scheduleDateFormat })
		},

		scheduledDeletionLabel() {
			return t('announcementcenter', 'scheduled for deletion at {time}', { time: this.deleteDateFormat })
		},

		commentsCount() {
			return n('announcementcenter', '%n comment', '%n comments', this.comments)
		},
	},

	mounted() {
		if (this.message.length <= 200) {
			this.isMessageFolded = false
		}
	},

	methods: {
		t,
		n,

		onClickCommentCount() {
			if (!this.commentsUrl) {
				this.$emit('click', this.id)
			}
		},

		onClickFoldedMessage() {
			this.isMessageFolded = false
			if (this.comments !== false && !this.commentsUrl) {
				this.$emit('click', this.id)
			}
		},

		async onToggleReaction(reaction, add) {
			this.isReactionPickerOpen = false
			try {
				const response = await (add ? addReaction : deleteReaction)(this.id, reaction)
				this.$store.dispatch('setReactions', { id: this.id, reactions: response.data.ocs.data })
				delete this.reactionUsers[reaction]
			} catch (e) {
				console.error(e)
				showError(t('announcementcenter', 'An error occurred while reacting to the announcement'))
			}
		},

		async loadReactionUsers({ reaction, count }) {
			if (reaction in this.reactionUsers) {
				return
			}
			this.reactionUsers[reaction] = ''

			try {
				const response = await getReactionUsers(this.id, reaction)
				const users = response.data.ocs.data
				const names = users.map(({ label }) => label).join(', ')
				this.reactionUsers[reaction] = count > users.length
					? n('announcementcenter', '{names} and %n more', '{names} and %n more', count - users.length, { names }, { escape: false, sanitize: false })
					: names
			} catch (e) {
				console.error(e)
				delete this.reactionUsers[reaction]
			}
		},

		async onRemoveNotifications() {
			try {
				await removeNotifications(this.id)
				this.$store.dispatch('removeNotifications', this.id)
			} catch (e) {
				console.error(e)
				showError(t('announcementcenter', 'An error occurred while removing the notifications of the announcement'))
			}
		},

		async onDeleteAnnouncement() {
			try {
				await deleteAnnouncement(this.id)
				this.$store.dispatch('deleteAnnouncement', this.id)
			} catch (e) {
				console.error(e)
				showError(t('announcementcenter', 'An error occurred while deleting the announcement'))
			}
		},
	},
}
</script>

<style lang="scss" scoped>
	.announcement {
		max-width: 690px;
		padding: 0 10px;
		margin: 0 auto 3em;
		font-size: 15px;

		&:nth-child(1) {
			margin-top: 70px;
		}

		&--active {
			padding-block: 10px;
			border-radius: var(--border-radius-container, var(--border-radius-large));
			background-color: var(--color-background-hover);
			scroll-margin-top: 70px;

			.announcement__header__subject {
				margin-top: 0;
			}
		}

		&__header {
			&__level {
				margin-block: 0 12px;

				.announcement__header__subject {
					margin: 0;
				}
			}

			&__details {
				display: flex;

				&__info {
					display: flex;
					align-items: center;
					flex: 1 1 auto;
					flex-wrap: wrap;
					gap: 4px;
					color: var(--color-text-maxcontrast);
				}

				.action-item {
					display: flex;
					flex: 0 0 44px;
					position: relative;
				}
			}
		}

		&__message {
			position: relative;
			margin-top: 20px;

			&--folded {
				overflow: hidden;
				text-overflow: ellipsis;
				display: -webkit-box;
				-webkit-line-clamp: 7;
				-webkit-box-orient: vertical;
				cursor: pointer;
			}

			&__overlay {
				position: absolute;
				bottom: 0;
				height: 3.2em;
				width: 100%;
				cursor: pointer;
				background: linear-gradient(
					rgba(255, 255, 255, 0),
					var(--color-main-background)
				);
			}

			:deep(img) {
				max-width: 100%;
			}
		}

		&__footer {
			display: flex;
			flex-wrap: wrap;
			align-items: center;
			gap: 4px;
			margin-top: 12px;
		}

		&__reactions {
			display: contents;

			&__picker {
				display: flex;
				gap: 4px;
				padding: 4px;
			}
		}

		&__comments {
			margin-inline-start: -16px;
		}
	}

	.critical > :deep(.action-button) {
		color: var(--color-text-error);
	}
</style>
