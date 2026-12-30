<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter;

use OCA\AnnouncementCenter\AppInfo\Application;
use OCA\AnnouncementCenter\Events\AnnouncementPublished;
use OCA\AnnouncementCenter\Model\Announcement;
use OCA\AnnouncementCenter\Model\AnnouncementDoesNotExistException;
use OCA\AnnouncementCenter\Model\AnnouncementMapper;
use OCA\AnnouncementCenter\Model\Group;
use OCA\AnnouncementCenter\Model\GroupMapper;
use OCA\AnnouncementCenter\Model\NotificationType;
use OCA\AnnouncementCenter\Model\ReactionMapper;
use OCA\Circles\CirclesManager;
use OCA\Circles\Model\Probes\CircleProbe;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Services\IAppConfig;
use OCP\BackgroundJob\IJobList;
use OCP\Comments\ICommentsManager;
use OCP\DB\Exception;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Notification\IManager as INotificationManager;
use OCP\RichObjectStrings\IValidator;
use OCP\Server;
use OCP\Teams\ITeamManager;
use OCP\Teams\Team;

class Manager {
	use TTransactional;

	/** Maximum length of the JSON encoded list of group ids of an announcement */
	public const int MAX_GROUPS_LENGTH = 4000;

	/** Maximum number of characters of the message of an announcement */
	public const int MAX_MESSAGE_LENGTH = 32000;

	/** Maximum number of different mentions in the message of an announcement */
	public const int MAX_MENTIONS = 50;

	/** Matches fenced code blocks and inline code of a markdown message */
	protected const string CODE_PATTERN = '/(^```.*?(?:^```|\z)|^~~~.*?(?:^~~~|\z)|`[^`\n]*`)/sm';

	/** Reactions that can be given to an announcement, database value => emoji */
	public const array REACTIONS = [
		'thumbs_up' => '👍',
		'thumbs_down' => '👎',
		'laugh' => '😄',
		'hooray' => '🎉',
		'confused' => '😕',
		'heart' => '❤️',
		'rocket' => '🚀',
		'eyes' => '👀',
	];

	/** Levels an announcement can be highlighted with, neutral ones have none */
	public const array LEVELS = ['info', 'success', 'warning', 'error'];

	/** Prefix of the ids of teams in the groups of an announcement */
	public const string TEAM_PREFIX = 'team:';

	/** Maximum number of users returned for a reaction */
	public const int MAX_REACTION_USERS = 50;

	protected ICache $unreadCache;

	/** @var array<string, list<string>> Prefixed ids of the teams of a user */
	protected array $teamIds = [];
	/** @var array<string, list<array{id: string, label: string}>> */
	protected array $managedTeams = [];

	public function __construct(
		protected AnnouncementMapper $announcementMapper,
		protected GroupMapper $groupMapper,
		protected ReactionMapper $reactionMapper,
		protected IGroupManager $groupManager,
		protected IUserManager $userManager,
		protected INotificationManager $notificationManager,
		protected ICommentsManager $commentsManager,
		protected IJobList $jobList,
		protected IUserSession $userSession,
		protected NotificationType $notificationType,
		protected IEventDispatcher $eventDispatcher,
		protected IAppConfig $appConfig,
		ICacheFactory $cacheFactory,
		protected IDBConnection $db,
		protected ITeamManager $teamManager,
	) {
		$this->unreadCache = $cacheFactory->createDistributed('announcementcenter-unread');
	}

	/**
	 * @param string $subject
	 * @param string $message
	 * @param string $user
	 * @param int $time Current time
	 * @param string[] $groups
	 * @param bool $comments
	 * @param ?string $level One of {@see self::LEVELS}, null for a neutral announcement
	 * @return Announcement
	 * @throws \InvalidArgumentException when the subject is empty or invalid (code 1 and 2), the list of groups is too long (code 3), the level is unknown (code 4), the groups are not a list of existing group ids (code 5), a time is invalid (code 6 to 8), the message is too long (code 9), or it has too many mentions (code 10)
	 */
	public function announce(string $subject, string $message, string $user, int $time, array $groups, bool $comments, int $notificationOptions, ?int $scheduledTime = null, ?int $deleteTime = null, bool $reactions = true, ?string $level = null): Announcement {
		$announcement = new Announcement();
		$this->validateTimes($announcement, $time, $scheduledTime, $deleteTime);
		$this->setContent($announcement, $subject, $message, $groups, $level);
		$announcement->setUser($user);
		$announcement->setTime($time);
		$announcement->setAllowComments((int)$comments);
		$announcement->setAllowReactions((int)$reactions);
		$announcement->setScheduleTime($scheduledTime);
		$announcement->setDeleteTime($deleteTime);
		$announcement->setNotTypes($notificationOptions);

		return $this->atomic(function () use ($announcement, $scheduledTime): Announcement {
			$this->announcementMapper->insert($announcement);

			if (is_null($scheduledTime) || $scheduledTime === 0) {
				$this->publishAnnouncement($announcement);
			}
			return $announcement;
		}, $this->db);
	}

	/**
	 * Update an announcement, keeping its author.
	 *
	 * The notification options and schedule time can only be changed until the
	 * announcement is published, removing the schedule time publishes it.
	 * Once published, members of newly added groups are notified with the
	 * original notification options, everyone else only when $notify is set.
	 *
	 * @param string[] $groups
	 * @param int $time Current time, used as publishing time when the schedule time is removed
	 * @param ?string $level One of {@see self::LEVELS}, null for a neutral announcement
	 * @throws \InvalidArgumentException when the subject is empty or invalid (code 1 and 2), the list of groups is too long (code 3), the level is unknown (code 4), the groups are not a list of existing group ids (code 5), a time is invalid (code 6 to 8), the message is too long (code 9), it has too many mentions (code 10), or no groups are given although all groups of the announcement were deleted (code 11)
	 */
	public function update(Announcement $announcement, string $subject, string $message, array $groups, bool $comments, bool $reactions, int $notificationOptions, int $time, ?int $scheduledTime = null, ?int $deleteTime = null, bool $notify = false, ?string $level = null): Announcement {
		$lostAudience = $groups === [] && $this->hasLostAudience($announcement);
		// The schedule time of a published announcement can not be changed
		$this->validateTimes($announcement, $time, $announcement->getScheduleTime() ? $scheduledTime : null, $deleteTime);
		$this->setContent($announcement, $subject, $message, $groups, $level);
		if ($lostAudience) {
			// An empty list would silently widen the audience to everyone
			throw new \InvalidArgumentException('The groups of the announcement do not exist anymore', 11);
		}
		$announcement->setAllowComments((int)$comments);
		$announcement->setAllowReactions((int)$reactions);
		$announcement->setDeleteTime($deleteTime);

		return $this->atomic(function () use ($announcement, $notificationOptions, $time, $scheduledTime, $notify): Announcement {
			if ($announcement->getScheduleTime()) {
				$announcement->setNotTypes($notificationOptions);
				$announcement->setScheduleTime($scheduledTime);
				if (!$scheduledTime) {
					$announcement->setTime($time);
				}
				$this->markEdited($announcement, $time);
				$this->announcementMapper->update($announcement);

				if (!$scheduledTime) {
					$this->publishAnnouncement($announcement);
				}
				return $announcement;
			}

			$this->markEdited($announcement, $time);
			$this->announcementMapper->update($announcement);

			$previousGroups = $this->getGroups($announcement);
			$this->groupMapper->deleteGroupsForAnnouncement($announcement);
			$addedGroups = array_values(array_diff($this->addGroupLinks($announcement), $previousGroups));

			if ($notify) {
				// Replace the existing notifications instead of duplicating them
				$this->removeNotifications($announcement->getId());
				$this->queueNotifications($announcement);
			} elseif ($addedGroups !== [] && !in_array('everyone', $previousGroups, true)) {
				$this->queueNotifications($announcement, ['groups' => $addedGroups, 'excludeGroups' => $previousGroups]);
			}

			return $announcement;
		}, $this->db);
	}

	/**
	 * Remember the current user as last editor, when the announcement was changed
	 */
	protected function markEdited(Announcement $announcement, int $time): void {
		if ($announcement->getUpdatedFields() !== []) {
			$announcement->setEditTime($time);
			$announcement->setEditUser($this->userSession->getUser()?->getUID() ?? '');
		}
	}

	/**
	 * Times that are not changed are not checked again, so an announcement
	 * can still be edited while the background job is overdue
	 *
	 * @param Announcement $announcement The announcement with its current times
	 * @param int $time Current time
	 * @throws \InvalidArgumentException when the publishing time (code 6) or deletion time (code 7) is in the past, or the deletion time is before the publishing time (code 8)
	 */
	protected function validateTimes(Announcement $announcement, int $time, ?int $scheduledTime, ?int $deleteTime): void {
		if ($scheduledTime && $scheduledTime < $time && $scheduledTime !== $announcement->getScheduleTime()) {
			throw new \InvalidArgumentException('The publishing time is in the past', 6);
		}

		if ($deleteTime && $deleteTime < $time && $deleteTime !== $announcement->getDeleteTime()) {
			throw new \InvalidArgumentException('The deletion time is in the past', 7);
		}

		if ($scheduledTime && $deleteTime && $deleteTime < $scheduledTime) {
			throw new \InvalidArgumentException('The deletion time is before the publishing time', 8);
		}
	}

	/**
	 * @param string[] $groups
	 * @throws \InvalidArgumentException when the subject is empty or invalid (code 1 and 2), the list of groups is too long (code 3), the level is unknown (code 4), the groups are not a list of existing group ids (code 5), the message is too long (code 9), or it has too many mentions (code 10)
	 */
	protected function setContent(Announcement $announcement, string $subject, string $message, array $groups, ?string $level): void {
		$subject = trim($subject);
		if (isset($subject[512])) {
			throw new \InvalidArgumentException('Invalid subject', 1);
		}

		if ($subject === '') {
			throw new \InvalidArgumentException('Invalid subject', 2);
		}

		if (!array_is_list($groups) || array_filter($groups, is_string(...)) !== $groups) {
			throw new \InvalidArgumentException('Invalid groups', 5);
		}
		$groups = array_values(array_unique($groups));

		if (strlen(json_encode($groups, JSON_THROW_ON_ERROR)) > self::MAX_GROUPS_LENGTH) {
			throw new \InvalidArgumentException('Too many groups', 3);
		}

		if ($level !== null && !in_array($level, self::LEVELS, true)) {
			throw new \InvalidArgumentException('Invalid level', 4);
		}

		foreach ($groups as $group) {
			if ($group !== 'everyone' && !$this->groupExists($group)) {
				throw new \InvalidArgumentException('Unknown group ' . $group, 5);
			}
		}

		$message = trim($message);
		if (mb_strlen($message) > self::MAX_MESSAGE_LENGTH) {
			throw new \InvalidArgumentException('The message is too long', 9);
		}

		if (count($this->parseMentions($message)) > self::MAX_MENTIONS) {
			throw new \InvalidArgumentException('Too many mentions', 10);
		}

		$announcement->setSubject($subject);
		$announcement->setMessage($message);
		$announcement->setPlainMessage($this->plainifyMessage($message));
		$announcement->setGroupsEncode($groups);
		$announcement->setLevel($level);
	}

	/**
	 * Publish the announcement and remove its schedule time
	 *
	 * @return bool False when the announcement was not published, because none of its groups exists anymore
	 */
	public function publishAnnouncement(Announcement $announcement): bool {
		$published = $this->atomic(function () use ($announcement): bool {
			if ($this->addGroupLinks($announcement) === []) {
				return false;
			}
			if ($announcement->getScheduleTime()) {
				$this->announcementMapper->resetScheduleTimeById($announcement->getId());
			}
			$this->queueNotifications($announcement);
			return true;
		}, $this->db);

		if ($published) {
			$this->eventDispatcher->dispatchTyped(new AnnouncementPublished($announcement));
		}
		return $published;
	}

	/**
	 * Make the announcement visible to its existing groups, or to everyone
	 * when it has no groups or only "everyone"
	 *
	 * @return string[] The linked group ids, empty when none of the groups exists anymore
	 */
	protected function addGroupLinks(Announcement $announcement): array {
		$groups = $this->getExistingGroups($announcement);
		foreach ($groups as $group) {
			$this->addGroupLink($announcement, $group);
		}
		return $groups;
	}

	/**
	 * @return string[] The existing groups the announcement is meant for, "everyone" when
	 *                  it has no groups, empty when none of its groups exists anymore
	 */
	protected function getExistingGroups(Announcement $announcement): array {
		$requested = $announcement->getGroupsDecode();
		$groups = array_values(array_filter($requested, $this->groupExists(...)));
		if ($groups === [] && array_diff($requested, ['everyone']) === []) {
			$groups = ['everyone'];
		}
		return $groups;
	}

	/**
	 * @param string $id Id of a group, or of a team with the {@see self::TEAM_PREFIX}
	 */
	protected function groupExists(string $id): bool {
		$teamId = $this->getTeamId($id);
		return $teamId !== null
			? $this->hasTeamSupport() && $this->teamManager->getTeam($teamId) !== null
			: (bool)$this->groupManager->groupExists($id);
	}

	/**
	 * Whether announcements can be made to teams
	 */
	public function hasTeamSupport(): bool {
		return $this->teamManager->hasTeamSupport();
	}

	/**
	 * @return ?string The id of the team, null when the id belongs to a group
	 */
	public function getTeamId(string $id): ?string {
		return str_starts_with($id, self::TEAM_PREFIX) ? substr($id, strlen(self::TEAM_PREFIX)) : null;
	}

	/**
	 * @return string[] Ids of the groups and teams the user is a member of, teams with the {@see self::TEAM_PREFIX}
	 */
	protected function getMemberships(IUser $user): array {
		// A group with the prefix in its id must not give access to the announcements of a team
		$groupIds = array_filter($this->groupManager->getUserGroupIds($user), fn (string $gid): bool => $this->getTeamId($gid) === null);
		return [...$groupIds, ...$this->getTeamIds($user->getUID())];
	}

	public function isTeamMember(string $teamId, string $userId): bool {
		return in_array(self::TEAM_PREFIX . $teamId, $this->getTeamIds($userId), true);
	}

	/**
	 * The latest announcements published to the team, without checking
	 * whether the current user is a member of it
	 *
	 * @return list<Announcement>
	 */
	public function getTeamAnnouncements(string $teamId, int $limit): array {
		return $this->announcementMapper->getAnnouncements([self::TEAM_PREFIX . $teamId], 0, $limit);
	}

	/**
	 * @return list<string> Ids of the teams the announcement is published to
	 */
	public function getTeamsOfAnnouncement(int $id): array {
		try {
			$groups = $this->getGroups($this->getAnnouncement($id, true));
		} catch (AnnouncementDoesNotExistException) {
			return [];
		}
		return array_values(array_filter(array_map($this->getTeamId(...), $groups), is_string(...)));
	}

	/**
	 * @return list<string> Ids of the teams the user is a member of, with the {@see self::TEAM_PREFIX}
	 */
	protected function getTeamIds(string $userId): array {
		return $this->teamIds[$userId] ??= array_map(
			static fn (Team $team): string => self::TEAM_PREFIX . $team->getId(),
			$this->teamManager->getTeamsForUser($userId),
		);
	}

	/**
	 * @param string $id Id of a group, or of a team with the {@see self::TEAM_PREFIX}
	 * @return ?string Null when the group or team does not exist, empty for
	 *                 a team the Teams app does not show to the current user
	 */
	public function getGroupDisplayName(string $id): ?string {
		$teamId = $this->getTeamId($id);
		if ($teamId === null) {
			return $this->groupManager->get($id)?->getDisplayName();
		}

		$user = $this->userSession->getUser();
		$team = $user instanceof IUser ? $this->teamManager->getTeam($teamId, $user->getUID()) : null;
		return $team?->getDisplayName() ?? ($this->groupExists($id) ? '' : null);
	}

	/**
	 * Whether all groups of the announcement were deleted, so nobody can see it
	 */
	public function hasLostAudience(Announcement $announcement): bool {
		return $announcement->getScheduleTime()
			? $this->getExistingGroups($announcement) === []
			: $this->getGroups($announcement) === [];
	}

	/**
	 * @param array{groups?: string[], excludeGroups?: string[]} $audience Only notify the members of groups that are not a member of excludeGroups
	 */
	protected function queueNotifications(Announcement $announcement, array $audience = []): void {
		$notificationOptions = $announcement->getNotTypes();
		if ($notificationOptions) {
			$this->jobList->add(NotificationQueueJob::class, [
				'id' => $announcement->getId(),
				'activities' => $this->notificationType->getActivities($notificationOptions),
				'notifications' => $this->notificationType->getNotifications($notificationOptions),
				'emails' => $this->notificationType->getEmail($notificationOptions),
				...$audience,
			]);
		}
	}

	protected function addGroupLink(Announcement $announcement, string $gid): void {
		$group = new Group();
		$group->setId($announcement->getId());
		$group->setGroup($gid);

		try {
			$this->groupMapper->insert($group);
		} catch (Exception $e) {
			if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				// If the group already exists, we ignore the error
				throw $e;
			}
		}
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function delete(int $id): void {
		$announcement = $this->announcementMapper->getById($id);

		$this->atomic(function () use ($announcement, $id): void {
			// Delete notifications
			$notification = $this->notificationManager->createNotification();
			$notification->setApp('announcementcenter')
				->setObject('announcement', (string)$id);
			$this->notificationManager->markProcessed($notification);

			// Delete comments
			$this->commentsManager->deleteCommentsAtObject('announcement', (string)$id);
			$this->reactionMapper->deleteForAnnouncement($id);

			$this->announcementMapper->delete($announcement);
			$this->groupMapper->deleteGroupsForAnnouncement($announcement);
		}, $this->db);
		$this->unreadCache->clear();
	}

	/**
	 * @param int $id
	 * @param bool $ignorePermissions Permissions are ignored e.g. in background jobs to generate activities etc.
	 * @return Announcement
	 * @throws AnnouncementDoesNotExistException
	 */
	public function getAnnouncement(int $id, bool $ignorePermissions = false): Announcement {
		try {
			$announcement = $this->announcementMapper->getById($id);
		} catch (DoesNotExistException) {
			throw new AnnouncementDoesNotExistException();
		}

		if ($ignorePermissions) {
			return $announcement;
		}

		$userGroups = $this->getUserGroups();
		$author = $this->getOwnGroupsAuthor();
		if ($this->seesAllAnnouncements($userGroups) || ($author !== null && $announcement->getUser() === $author)) {
			return $announcement;
		}

		$groups = $this->groupMapper->getGroupsForAnnouncement($announcement);
		$memberOfGroups = array_intersect($groups, $userGroups);

		if (empty($memberOfGroups)) {
			throw new AnnouncementDoesNotExistException();
		}

		return $announcement;
	}

	protected function getUserGroups(): array {
		$user = $this->userSession->getUser();
		if ($user instanceof IUser) {
			$userGroups = $this->getMemberships($user);
			$userGroups[] = 'everyone';
		} else {
			$userGroups = ['everyone'];
		}

		return $userGroups;
	}

	/**
	 * @param Announcement $announcement
	 * @return string[]
	 */
	public function getGroups(Announcement $announcement): array {
		return $this->groupMapper->getGroupsForAnnouncement($announcement);
	}

	/**
	 * @param int $offsetId
	 * @param int $limit
	 * @param ?string $team Only return the announcements published to this team, none when the user is not a member of it
	 * @return list<Announcement>
	 */
	public function getAnnouncements(int $offsetId = 0, int $limit = 7, ?string $team = null): array {
		if ($team !== null) {
			$userId = $this->userSession->getUser()?->getUID();
			return $userId !== null && $this->isTeamMember($team, $userId)
				? $this->announcementMapper->getAnnouncements([self::TEAM_PREFIX . $team], $offsetId, $limit)
				: [];
		}

		$userGroups = $this->getUserGroups();
		if ($this->seesAllAnnouncements($userGroups)) {
			$userGroups = [];
		}

		$announcements = $this->announcementMapper->getAnnouncements($userGroups, $offsetId, $limit, $this->getOwnGroupsAuthor());

		return $announcements;
	}

	public function markNotificationRead(int $id): void {
		$user = $this->userSession->getUser();

		if ($user instanceof IUser) {
			$notification = $this->notificationManager->createNotification();
			$notification->setApp('announcementcenter')
				->setUser($user->getUID())
				->setObject('announcement', (string)$id);
			$this->notificationManager->markProcessed($notification);
			$this->unreadCache->remove($user->getUID());
		}
	}

	/**
	 * Number of announcements the user still has a notification for
	 *
	 * Cached for 5 minutes, so new announcements and notifications dismissed
	 * outside of this app can take that long to be reflected.
	 */
	public function getUnreadCount(string $userId): int {
		$count = $this->unreadCache->get($userId);
		if ($count === null) {
			$notification = $this->notificationManager->createNotification();
			$notification->setApp('announcementcenter')
				->setUser($userId);
			$count = $this->notificationManager->getCount($notification);
			$this->unreadCache->set($userId, $count, 300);
		}
		return (int)$count;
	}

	/**
	 * @return list<array{id: string, label: string}> Existing users mentioned in the message, longest id first
	 */
	public function getMentions(Announcement $announcement): array {
		$mentions = [];
		foreach ($this->parseMentions($announcement->getMessage()) as $mention) {
			if ($mention['type'] !== 'user') {
				continue;
			}
			$displayName = $this->userManager->getDisplayName($mention['id']);
			if ($displayName !== null) {
				$mentions[] = ['id' => $mention['id'], 'label' => $displayName];
			}
		}
		return $mentions;
	}

	/**
	 * Plain text version of the markdown message, used for emails.
	 *
	 * Removes the common markers for headings, emphasis, images and code.
	 * Lists, quotes and links stay as they are. It does not cover the full
	 * markdown syntax, markers it does not know are kept as text.
	 */
	protected function plainifyMessage(string $message): string {
		// Odd parts are fenced code blocks and inline code, which only lose their fences
		$parts = preg_split(self::CODE_PATTERN, $message, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$message];
		foreach ($parts as $i => $part) {
			if ($i % 2 === 1) {
				$parts[$i] = preg_match('/^(?:```|~~~)/', $part)
					? preg_replace('/\A(?:```|~~~).*\n?|\n?^(?:```|~~~)\z/m', '', $part)
					: trim($part, '`');
				continue;
			}

			$parts[$i] = preg_replace([
				// Images are replaced by their description
				'/!\[([^\]]*)\]\([^)]*\)/',
				// Headings
				'/^#{1,6}[ \t]+/m',
				// Horizontal rulers
				'/^[ \t]*(?:[-*_][ \t]*){3,}$\n*/m',
				// Bold, italic and strikethrough, but no markers inside of words
				'/(?<!\w)(\*\*|__)(?=\S)(.+?)(?<=\S)\1(?!\w)/s',
				'/(?<![\w*])\*(?=[^\s*])([^*\n]+?)(?<=\S)\*(?![\w*])/',
				'/(?<![\w_])_(?=[^\s_])([^_\n]+?)(?<=\S)_(?![\w_])/',
				'/~~(?=\S)(.+?)(?<=\S)~~/s',
			], ['$1', '', '', '$2', '$1', '$1', '$1'], $part) ?? $part;
		}
		return trim(implode('', $parts));
	}

	/**
	 * @return list<array{type: string, id: string}> The different mentions of the message, of users and others
	 */
	protected function parseMentions(string $message): array {
		// The comment is only used to parse the message, so its actor and object do not matter
		$comment = $this->commentsManager->create('users', Application::APP_ID, 'announcement', '0');
		$comment->setMessage($message, 0);
		return $comment->getMentions();
	}

	/**
	 * Replace the user ids of the announcement's mentions with display names,
	 * for clients that can not render mentions themselves
	 *
	 * @param string $message The message or plain message of the announcement
	 */
	public function replaceMentions(Announcement $announcement, string $message): string {
		return $this->replaceMentionsOutsideCode($announcement, $message, static fn (string $id, string $label): string => '@' . $label);
	}

	/**
	 * Null when the message has no mentions, or contains other placeholders
	 * which would make the rich message invalid
	 *
	 * @return array{message: string, parameters: array<string, array{type: string, id: string, name: string}>}|null
	 */
	public function getRichMessage(Announcement $announcement): ?array {
		$message = $announcement->getMessage();
		if (preg_match('/\{' . IValidator::PLACEHOLDER_REGEX . '\}/', $message)) {
			return null;
		}

		$parameters = [];
		$keys = [];
		$message = $this->replaceMentionsOutsideCode($announcement, $message, static function (string $id, string $label) use (&$parameters, &$keys): string {
			$keys[$id] ??= 'mention-user' . (count($keys) + 1);
			$parameters[$keys[$id]] = ['type' => 'user', 'id' => $id, 'name' => $label];
			return '{' . $keys[$id] . '}';
		});

		return $parameters === [] ? null : ['message' => $message, 'parameters' => $parameters];
	}

	/**
	 * @param callable(string $id, string $label): string $replace
	 */
	protected function replaceMentionsOutsideCode(Announcement $announcement, string $message, callable $replace): string {
		$labels = array_column($this->getMentions($announcement), 'label', 'id');
		if ($labels === []) {
			return $message;
		}

		// Odd parts are fenced code blocks and inline code, where mentions stay as text
		$parts = preg_split(self::CODE_PATTERN, $message, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$message];
		foreach ($parts as $i => $part) {
			if ($i % 2 === 0) {
				$parts[$i] = (string)preg_replace_callback('/\B@("[^"]+"|[a-z0-9_\-@.\']+)/i', static function (array $match) use ($labels, $replace): string {
					$id = trim($match[1], '"');
					return isset($labels[$id]) ? $replace($id, $labels[$id]) : $match[0];
				}, $part);
			}
		}
		return implode('', $parts);
	}

	public function getNumberOfComments(Announcement $announcement): int {
		return $this->commentsManager->getNumberOfCommentsForObject('announcement', (string)$announcement->getId());
	}

	/**
	 * Add or remove a reaction of the current user
	 *
	 * @param string $reaction One of the emojis of {@see self::REACTIONS}
	 * @throws AnnouncementDoesNotExistException when the user can not see the announcement
	 * @throws \InvalidArgumentException when the reaction is not supported (code 1), or the user can not react to the announcement (code 2)
	 */
	public function react(int $id, string $reaction, bool $add): Announcement {
		$announcement = $this->getAnnouncement($id);
		$user = $this->userSession->getUser();
		if (!$user instanceof IUser || !$announcement->getAllowReactions()) {
			throw new \InvalidArgumentException('Reactions not allowed', 2);
		}
		$key = $this->getReactionKey($reaction);
		$userId = $user->getUID();

		if ($add) {
			$this->reactionMapper->add($id, $userId, $key);
		} else {
			$this->reactionMapper->remove($id, $userId, $key);
		}
		return $announcement;
	}

	/**
	 * @return list<array{reaction: string, count: int, self: bool}> Reactions given at least once
	 */
	public function getReactions(Announcement $announcement): array {
		$summary = $this->reactionMapper->getSummary($announcement->getId(), $this->userSession->getUser()?->getUID() ?? '');

		$reactions = [];
		foreach (self::REACTIONS as $key => $emoji) {
			if (isset($summary[$key])) {
				$reactions[] = ['reaction' => $emoji, ...$summary[$key]];
			}
		}
		return $reactions;
	}

	/**
	 * @param string $reaction One of the emojis of {@see self::REACTIONS}
	 * @return list<array{id: string, label: string}> The first {@see self::MAX_REACTION_USERS} users that gave the reaction
	 * @throws AnnouncementDoesNotExistException when the user can not see the announcement
	 * @throws \InvalidArgumentException when the reaction is not supported (code 1) or reactions are disabled (code 2)
	 */
	public function getReactionUsers(int $id, string $reaction): array {
		if (!$this->getAnnouncement($id)->getAllowReactions()) {
			throw new \InvalidArgumentException('Reactions not allowed', 2);
		}
		$userIds = $this->reactionMapper->getUserIds($id, $this->getReactionKey($reaction), self::MAX_REACTION_USERS);

		return array_map(fn (string $userId): array => [
			'id' => $userId,
			'label' => $this->userManager->getDisplayName($userId) ?? $userId,
		], $userIds);
	}

	/**
	 * @throws \InvalidArgumentException when the reaction is not supported (code 1)
	 */
	protected function getReactionKey(string $reaction): string {
		$key = array_search($reaction, self::REACTIONS, true);
		if ($key === false) {
			throw new \InvalidArgumentException('Invalid reaction', 1);
		}
		return $key;
	}

	/**
	 * @return list<array> The arguments of the queued notification jobs of the announcement
	 */
	protected function getNotificationJobs(int $id): array {
		$jobs = [];
		foreach ($this->jobList->getJobsIterator(NotificationQueueJob::class, null, 0) as $job) {
			$arguments = $job->getArgument();
			if (($arguments['id'] ?? null) === $id) {
				$jobs[] = $arguments;
			}
		}
		return $jobs;
	}

	public function hasNotifications(Announcement $announcement): bool {
		foreach ($this->getNotificationJobs($announcement->getId()) as $arguments) {
			if (!empty($arguments['notifications'])) {
				return true;
			}
		}

		$notification = $this->notificationManager->createNotification();
		$notification->setApp('announcementcenter')
			->setObject('announcement', (string)$announcement->getId());
		return $this->notificationManager->getCount($notification) > 0;
	}

	public function removeNotifications(int $id): void {
		foreach ($this->getNotificationJobs($id) as $arguments) {
			if (empty($arguments['notifications'])) {
				continue;
			}

			$this->jobList->remove(NotificationQueueJob::class, $arguments);
			if (!empty($arguments['activities']) || !empty($arguments['emails'])) {
				$arguments['notifications'] = false;
				$this->jobList->add(NotificationQueueJob::class, $arguments);
			}
		}

		$notification = $this->notificationManager->createNotification();
		$notification->setApp('announcementcenter')
			->setObject('announcement', (string)$id);
		$this->notificationManager->markProcessed($notification);
		$this->unreadCache->clear();
	}

	/**
	 * Check if the user is an announcer, a member of one of the admin_groups
	 */
	public function checkIsAdmin(): bool {
		$user = $this->userSession->getUser();

		if ($user instanceof IUser) {
			$groups = $this->getAdminGroups();
			foreach ($groups as $group) {
				if ($this->groupManager->isInGroup($user->getUID(), $group)) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether the user can post announcements: announcers, and
	 * the owners and admins of teams that are allowed to announce to their teams
	 */
	public function canAnnounce(): bool {
		return $this->checkIsAdmin() || $this->getManagedTeams() !== [];
	}

	/**
	 * @return list<array{id: string, label: string}> The teams the current user is owner or admin of, their ids with
	 *                                                the {@see self::TEAM_PREFIX}, none when team
	 *                                                owners and admins are not allowed to announce to their teams
	 */
	public function getManagedTeams(): array {
		$user = $this->userSession->getUser();
		if (!$user instanceof IUser || !$this->hasTeamSupport() || !$this->appConfig->getAppValueBool('team_owners_announce', true)) {
			return [];
		}
		if (!isset($this->managedTeams[$user->getUID()])) {
			$teams = $this->loadManagedTeams($user->getUID());
			$this->managedTeams[$user->getUID()] = array_map(
				static fn (string $id, string $name): array => ['id' => self::TEAM_PREFIX . $id, 'label' => $name],
				array_map(strval(...), array_keys($teams)),
				array_values($teams),
			);
		}
		return $this->managedTeams[$user->getUID()];
	}

	/**
	 * @return array<string, string> Names of the teams the user is owner or admin of, by the id of the team
	 */
	protected function loadManagedTeams(string $userId): array {
		$circlesManager = Server::get(CirclesManager::class);
		$circlesManager->startSession($circlesManager->getLocalFederatedUser($userId));
		$teams = [];
		foreach ($circlesManager->probeCircles((new CircleProbe())->mustBeAdmin()) as $circle) {
			$teams[$circle->getSingleId()] = $circle->getDisplayName();
		}
		return $teams;
	}

	/**
	 * Whether the user can only announce to, and manage the announcements of,
	 * groups they are a member of. Never the case for administrators that are
	 * an announcer, always the case for team owners and admins that are not an announcer.
	 */
	public function isRestrictedToOwnGroups(): bool {
		if (!$this->checkIsAdmin()) {
			return true;
		}
		$user = $this->userSession->getUser();
		return $this->appConfig->getAppValueBool('restrict_to_own_groups')
			&& !($user instanceof IUser && $this->groupManager->isAdmin($user->getUID()));
	}

	/**
	 * Teams are only known to their members, so apart from administrators
	 * everyone can only announce to their own teams. Team owners and admins
	 * that are not an announcer can only announce to the teams they manage.
	 *
	 * @param string[] $groups
	 * @param array $currentGroups Groups of the announcement that is edited, its teams can be kept
	 */
	public function canAnnounceTo(array $groups, array $currentGroups = []): bool {
		$user = $this->userSession->getUser();
		$memberships = match (true) {
			!$user instanceof IUser => [],
			$this->checkIsAdmin() => $this->getMemberships($user),
			default => array_column($this->getManagedTeams(), 'id'),
		};
		if (!$this->isRestrictedToOwnGroups()) {
			if ($user instanceof IUser && $this->groupManager->isAdmin($user->getUID())) {
				return true;
			}
			$teams = array_filter($groups, fn (mixed $group): bool => is_string($group) && $this->getTeamId($group) !== null);
			return array_diff($teams, $memberships, array_filter($currentGroups, is_string(...))) === [];
		}

		return $groups !== []
			&& $user instanceof IUser
			&& array_filter($groups, is_string(...)) === $groups
			&& array_diff($groups, $memberships) === [];
	}

	/**
	 * Whether the user can edit and delete the announcement and its notifications.
	 * Posters restricted to their own groups can only manage their own
	 * announcements and the ones only visible to groups they are a member of.
	 */
	public function canManage(Announcement $announcement): bool {
		if (!$this->canAnnounce()) {
			return false;
		}

		return !$this->isRestrictedToOwnGroups()
			|| $announcement->getUser() === $this->userSession->getUser()?->getUID()
			|| $this->canAnnounceTo($this->getGroups($announcement));
	}

	/**
	 * @param string[] $userGroups
	 */
	protected function seesAllAnnouncements(array $userGroups): bool {
		return !$this->isRestrictedToOwnGroups()
			&& !empty(array_intersect($this->getAdminGroups(), $userGroups));
	}

	/**
	 * User id of a poster that is restricted to their own groups, so they keep
	 * access to their own announcements that are not published to a group yet
	 */
	protected function getOwnGroupsAuthor(): ?string {
		return $this->isRestrictedToOwnGroups() && $this->canAnnounce()
			? $this->userSession->getUser()?->getUID()
			: null;
	}

	/**
	 * @return string[]
	 */
	protected function getAdminGroups(): array {
		return $this->appConfig->getAppValueArray('admin_groups', ['admin']);
	}
}
