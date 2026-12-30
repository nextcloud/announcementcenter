<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Controller;

use InvalidArgumentException;
use OCA\AnnouncementCenter\AuditLog\Operation;
use OCA\AnnouncementCenter\Manager;
use OCA\AnnouncementCenter\Model\Announcement;
use OCA\AnnouncementCenter\Model\AnnouncementDoesNotExistException;
use OCA\AnnouncementCenter\Model\NotificationType;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

class APIController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		protected IGroupManager $groupManager,
		protected IUserManager $userManager,
		protected IL10N $l,
		protected Manager $manager,
		protected ITimeFactory $timeFactory,
		protected IUserSession $userSession,
		protected NotificationType $notificationType,
		protected LoggerInterface $logger,
		protected IEventDispatcher $eventDispatcher,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * @param ?string $team Only return the announcements published to this team
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/announcements')]
	public function get(int $offset = 0, ?string $team = null): DataResponse {
		$announcements = $this->manager->getAnnouncements($offset, team: $team);
		$data = array_map($this->renderAnnouncement(...), $announcements);
		return new DataResponse($data);
	}

	/**
	 * @param list<string> $groups
	 * @param ?string $level One of {@see Manager::LEVELS}, null for a neutral announcement
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 3600)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/announcements')]
	public function add(string $subject, string $message, array $groups, bool $activities, bool $notifications, bool $emails, bool $comments, ?int $scheduleTime = null, ?int $deleteTime = null, bool $reactions = true, ?string $level = null): DataResponse {
		if (!$this->manager->checkIsAdmin()) {
			return $this->denied('post an announcement', ['message' => 'Logged in user must be an announcer']);
		}
		if (!$this->manager->canAnnounceTo($groups)) {
			return $this->denied('post an announcement to groups they are not a member of', ['error' => $this->l->t('You can only announce to groups you are a member of')]);
		}
		$user = $this->userSession->getUser();
		$userId = $user instanceof IUser ? $user->getUID() : '';
		$notificationOptions = $this->notificationType->setNotificationTypes($activities, $notifications, $emails);

		try {
			$announcement = $this->manager->announce($subject, $message, $userId, $this->timeFactory->getTime(), $groups, $comments, $notificationOptions, $scheduleTime, $deleteTime, $reactions, $level);
		} catch (InvalidArgumentException $e) {
			return new DataResponse(
				['error' => $this->getErrorMessage($e)],
				Http::STATUS_BAD_REQUEST
			);
		}

		$this->logger->info('Announcer ' . $userId . ' posted announcement #' . $announcement->getId());
		$this->eventDispatcher->dispatchTyped(Operation::AnnouncementCreated->event('Announcement %s was created for groups %s', [
			'announcementId' => $announcement->getId(),
			'groups' => implode(', ', $groups),
		]));

		return new DataResponse($this->renderAnnouncement($announcement));
	}

	/**
	 * @param list<string> $groups
	 * @param bool $notify Notify the users again, with the notification types the announcement was published with
	 * @param ?string $level One of {@see Manager::LEVELS}, null for a neutral announcement
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 3600)]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/announcements/{id}')]
	public function update(int $id, string $subject, string $message, array $groups, bool $activities, bool $notifications, bool $emails, bool $comments, ?int $scheduleTime = null, ?int $deleteTime = null, bool $reactions = true, bool $notify = false, ?string $level = null): DataResponse {
		if (!$this->manager->checkIsAdmin()) {
			return $this->denied('update announcement ' . $id, ['message' => 'Logged in user must be an announcer']);
		}

		try {
			$announcement = $this->manager->getAnnouncement($id);
		} catch (AnnouncementDoesNotExistException) {
			return new DataResponse([], Http::STATUS_NOT_FOUND);
		}
		if (!$this->manager->canManage($announcement)) {
			return $this->denied('update announcement ' . $id);
		}
		$currentGroups = $announcement->getScheduleTime() ? $announcement->getGroupsDecode() : $this->manager->getGroups($announcement);
		if (!$this->manager->canAnnounceTo($groups, $currentGroups)) {
			return $this->denied('move announcement ' . $id . ' to groups they are not a member of', ['error' => $this->l->t('You can only announce to groups you are a member of')]);
		}
		$notificationOptions = $this->notificationType->setNotificationTypes($activities, $notifications, $emails);

		$before = $this->getAuditedFields($announcement);
		try {
			$announcement = $this->manager->update($announcement, $subject, $message, $groups, $comments, $reactions, $notificationOptions, $this->timeFactory->getTime(), $scheduleTime, $deleteTime, $notify, $level);
		} catch (InvalidArgumentException $e) {
			return new DataResponse(
				['error' => $this->getErrorMessage($e)],
				Http::STATUS_BAD_REQUEST
			);
		}

		$this->logger->info('Announcer ' . $this->userSession->getUser()?->getUID() . ' updated announcement #' . $id);
		$this->eventDispatcher->dispatchTyped(Operation::AnnouncementUpdated->event('Announcement %s was updated for groups %s, changed: %s, users notified again: %s', [
			'announcementId' => $id,
			'groups' => implode(', ', $groups),
			'changed' => implode(', ', array_keys(array_diff_assoc($this->getAuditedFields($announcement), $before))),
			'notify' => $notify ? 'yes' : 'no',
		]));

		return new DataResponse($this->renderAnnouncement($announcement));
	}

	/**
	 * @return array<string, string> The fields of an announcement that the audit log names when an edit changes them
	 */
	protected function getAuditedFields(Announcement $announcement): array {
		return array_map(strval(...), [
			'subject' => $announcement->getSubject(),
			'message' => $announcement->getMessage(),
			'level' => $announcement->getLevel(),
			'groups' => $announcement->getGroups(),
			'comments' => $announcement->getAllowComments(),
			'reactions' => $announcement->getAllowReactions(),
			'scheduleTime' => $announcement->getScheduleTime(),
			'deleteTime' => $announcement->getDeleteTime(),
			'notificationTypes' => $announcement->getNotTypes(),
		]);
	}

	/**
	 * Logs the denied request and responds with "403 Forbidden"
	 *
	 * @param string $action What the user tried to do
	 */
	protected function denied(string $action, array $data = []): DataResponse {
		$this->logger->info('User {user} was denied to {action}', [
			'user' => $this->userSession->getUser()?->getUID(),
			'action' => $action,
		]);
		$this->eventDispatcher->dispatchTyped(Operation::RequestDenied->event('Request to %s was denied', [
			'action' => $action,
		]));
		return new DataResponse($data, Http::STATUS_FORBIDDEN);
	}

	protected function getErrorMessage(InvalidArgumentException $e): string {
		return match ($e->getCode()) {
			3 => $this->l->t('Too many groups selected'),
			4 => $this->l->t('The level is invalid'),
			5 => $this->l->t('A selected group does not exist'),
			6 => $this->l->t('The publishing time is in the past'),
			7 => $this->l->t('The deletion time is in the past'),
			8 => $this->l->t('The deletion time is before the publishing time'),
			9 => $this->l->t('The message is too long'),
			10 => $this->l->t('Too many people are mentioned'),
			11 => $this->l->t('The groups of this announcement do not exist anymore, select who should see it'),
			default => $this->l->t('The subject is too long or empty'),
		};
	}

	protected function getDisplayName(string $userId): string {
		return $userId === ''
			? $this->l->t('Deleted user')
			: $this->userManager->getDisplayName($userId) ?? $userId;
	}

	protected function renderAnnouncement(Announcement $announcement): array {
		$result = [
			'id' => $announcement->getId(),
			'author_id' => $announcement->getUser(),
			'author' => $this->getDisplayName($announcement->getUser()),
			'time' => $announcement->getTime(),
			'subject' => $announcement->getParsedSubject(),
			'level' => $announcement->getLevel(),
			'edit_time' => $announcement->getEditTime(),
			'editor_id' => $announcement->getEditTime() ? $announcement->getEditUser() : null,
			'editor' => $announcement->getEditTime() ? $this->getDisplayName($announcement->getEditUser()) : null,
			'message' => $announcement->getMessage(),
			'mentions' => $this->manager->getMentions($announcement),
			'groups' => null,
			'comments' => $announcement->getAllowComments() ? $this->manager->getNumberOfComments($announcement) : false,
			'reactions' => $announcement->getAllowReactions() ? $this->manager->getReactions($announcement) : false,
		];

		if ($this->manager->canManage($announcement)) {
			$result['schedule_time'] = $announcement->getScheduleTime();
			$result['delete_time'] = $announcement->getDeleteTime();
			$notificationOptions = (int)$announcement->getNotTypes();
			$result['notification_types'] = [
				'activities' => $this->notificationType->getActivities($notificationOptions),
				'notifications' => $this->notificationType->getNotifications($notificationOptions),
				'emails' => $this->notificationType->getEmail($notificationOptions),
			];

			if ($announcement->getScheduleTime()) {
				$groupIds = $announcement->getGroupsDecode() ?: ['everyone'];
			} else {
				$groupIds = $this->manager->getGroups($announcement);
			}
			$groups = [];
			foreach ($groupIds as $groupId) {
				if ($groupId === 'everyone') {
					$groups[] = [
						'id' => 'everyone',
						'name' => 'everyone',
					];
					continue;
				}
				$name = $this->manager->getGroupDisplayName($groupId);
				if ($name !== null) {
					$groups[] = [
						'id' => $groupId,
						'name' => $name === '' ? $this->l->t('Team you are not a member of') : $name,
					];
				}
			}
			$result['groups'] = $groups;
			$result['notifications'] = $this->manager->hasNotifications($announcement);
		}

		return $result;
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/announcements/{id}')]
	public function delete(int $id): DataResponse {
		if (!$this->manager->checkIsAdmin()) {
			return $this->denied('delete announcement ' . $id, ['message' => 'Logged in user must be an announcer']);
		}

		try {
			$announcement = $this->manager->getAnnouncement($id);
			if (!$this->manager->canManage($announcement)) {
				return $this->denied('delete announcement ' . $id);
			}

			$this->manager->delete($id);

			$user = $this->userSession->getUser();
			$userId = $user instanceof IUser ? $user->getUID() : '';

			$this->logger->info('Announcer ' . $userId . ' deleted announcement #' . $id);
			$this->eventDispatcher->dispatchTyped(Operation::AnnouncementDeleted->event('Announcement %s was deleted', [
				'announcementId' => $id,
			]));
		} catch (AnnouncementDoesNotExistException) {
		}

		return new DataResponse();
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/announcements/{id}/notifications')]
	public function removeNotifications(int $id): DataResponse {
		if (!$this->manager->checkIsAdmin()) {
			return $this->denied('remove the notifications of announcement ' . $id, ['message' => 'Logged in user must be an announcer']);
		}

		try {
			$announcement = $this->manager->getAnnouncement($id);
		} catch (AnnouncementDoesNotExistException) {
			return new DataResponse([], Http::STATUS_NOT_FOUND);
		}
		if (!$this->manager->canManage($announcement)) {
			return $this->denied('remove the notifications of announcement ' . $id);
		}

		$this->manager->removeNotifications($id);
		$this->eventDispatcher->dispatchTyped(Operation::AnnouncementNotificationsDeleted->event('Notifications of announcement %s were removed', [
			'announcementId' => $id,
		]));

		return new DataResponse();
	}

	/**
	 * Mark the notification of the current user for the announcement as read
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/announcements/{id}/notifications/self')]
	public function markNotificationRead(int $id): DataResponse {
		$this->manager->markNotificationRead($id);
		return new DataResponse();
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/announcements/{id}/reactions')]
	public function getReactionUsers(int $id, string $reaction): DataResponse {
		try {
			return new DataResponse($this->manager->getReactionUsers($id, $reaction));
		} catch (AnnouncementDoesNotExistException) {
			return new DataResponse([], Http::STATUS_NOT_FOUND);
		} catch (InvalidArgumentException $e) {
			return new DataResponse([], $e->getCode() === 2 ? Http::STATUS_FORBIDDEN : Http::STATUS_BAD_REQUEST);
		}
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 100, period: 3600)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/announcements/{id}/reactions')]
	public function addReaction(int $id, string $reaction): DataResponse {
		return $this->react($id, $reaction, true);
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 100, period: 3600)]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/announcements/{id}/reactions')]
	public function deleteReaction(int $id, string $reaction): DataResponse {
		return $this->react($id, $reaction, false);
	}

	/**
	 * Responds with the updated reactions of the announcement
	 */
	protected function react(int $id, string $reaction, bool $add): DataResponse {
		try {
			$announcement = $this->manager->react($id, $reaction, $add);
		} catch (AnnouncementDoesNotExistException) {
			return new DataResponse([], Http::STATUS_NOT_FOUND);
		} catch (InvalidArgumentException $e) {
			return new DataResponse([], $e->getCode() === 2 ? Http::STATUS_FORBIDDEN : Http::STATUS_BAD_REQUEST);
		}

		return new DataResponse($this->manager->getReactions($announcement));
	}

	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/groups')]
	public function searchGroups(string $search): DataResponse {
		if (!$this->manager->checkIsAdmin()) {
			return $this->denied('search groups', ['message' => 'Logged in user must be an announcer']);
		}

		if ($this->manager->isRestrictedToOwnGroups()) {
			$groups = array_filter(
				$this->groupManager->getUserGroups($this->userSession->getUser()),
				static fn (IGroup $group): bool => $search === '' || stripos($group->getDisplayName(), $search) !== false,
			);
		} else {
			$groups = $this->groupManager->search($search, 25);
		}
		$results = [];
		foreach ($groups as $group) {
			$results[] = [
				'id' => $group->getGID(),
				'label' => $group->getDisplayName(),
			];
		}

		return new DataResponse($results);
	}
}
