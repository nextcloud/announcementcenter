<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter;

use OCA\AnnouncementCenter\Activity\Setting;
use OCA\AnnouncementCenter\Model\Announcement;
use OCA\AnnouncementCenter\Model\AnnouncementDoesNotExistException;
use OCA\Guests\UserBackend;
use OCP\Activity\IEvent;
use OCP\Activity\IManager as IActivityManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Mail\IEMailTemplate;
use OCP\Mail\IEmailValidator;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use OCP\Notification\IManager as INotificationManager;
use OCP\Notification\INotification;
use OCP\Teams\ITeamManager;
use Psr\Log\LoggerInterface;

class NotificationQueueJob extends QueuedJob {
	/** Number of activities and notifications that are collected before they are sent as one batch */
	public const CHUNK_SIZE = 500;

	protected array $notifiedUsers = [];
	/** @var list<string> */
	protected array $activityUsers = [];
	protected int $deferredNotifications = 0;
	protected bool $enabledForGuestsUsers = false;

	public function __construct(
		ITimeFactory $time,
		private readonly IUserManager $userManager,
		private readonly IGroupManager $groupManager,
		private readonly IActivityManager $activityManager,
		protected INotificationManager $notificationManager,
		private readonly IMailer $mailer,
		private readonly LoggerInterface $logger,
		private readonly Manager $manager,
		private readonly IAppConfig $appConfig,
		private readonly IEmailValidator $emailValidator,
		private readonly IURLGenerator $urlGenerator,
		private readonly IL10N $l10n,
		private readonly Setting $activitySetting,
		private readonly ITeamManager $teamManager,
	) {
		parent::__construct($time);
	}

	/**
	 * @param array $argument
	 */
	#[\Override]
	public function run($argument): void {
		try {
			$announcement = $this->manager->getAnnouncement($argument['id'], true);
		} catch (AnnouncementDoesNotExistException) {
			// Announcement was deleted in the meantime, so no need to announce it anymore
			// So we die silently
			return;
		}

		$guestsWhiteList = $this->appConfig->getValueString('guests', 'whitelist');
		$this->enabledForGuestsUsers = str_contains($guestsWhiteList, 'announcementcenter');

		$this->createPublicity($announcement, $argument);
	}

	/**
	 * @param Announcement $announcement
	 * @param array $publicity
	 */
	protected function createPublicity(Announcement $announcement, array $publicity): void {
		$event = $this->activityManager->generateEvent();
		$event->setApp('announcementcenter')
			->setType('announcementcenter')
			->setAuthor($announcement->getUser())
			->setTimestamp($announcement->getTime())
			->setSubject('announcementsubject', ['author' => $announcement->getUser(), 'announcement' => $announcement->getId()])
			->setMessage('announcementmessage')
			->setObject('announcement', $announcement->getId());

		$dateTime = $this->time->getDateTime();
		$dateTime->setTimestamp($announcement->getTime());

		$notification = $this->notificationManager->createNotification();
		$notification->setApp('announcementcenter')
			->setDateTime($dateTime)
			->setObject('announcement', (string)$announcement->getId())
			->setSubject('announced', [$announcement->getUser()]);

		$template = $this->mailer->createEMailTemplate('announcementcenter::sendMail');
		$template->setSubject($announcement->getParsedSubject());
		$template->addHeader();
		$template->addHeading($announcement->getParsedSubject());
		$this->setMailBody($template, $this->manager->replaceMentions($announcement, $announcement->getPlainMessage()));
		$template->addBodyButton(
			$this->l10n->t('Read announcement'),
			$this->urlGenerator->linkToRouteAbsolute('announcementcenter.page.index', [
				'announcement' => $announcement->getId(),
			])
		);
		$template->addFooter();
		$email = $this->mailer->createMessage();
		$email->useTemplate($template);

		// Members of excluded groups were notified before the groups were added
		$this->notifiedUsers = [];
		foreach ($publicity['excludeGroups'] ?? [] as $gid) {
			foreach ($this->getUsers($gid) as $user) {
				$this->notifiedUsers[$user->getUID()] = true;
			}
		}

		$groups = $publicity['groups'] ?? $this->manager->getGroups($announcement);
		$this->notificationManager->defer();
		if (\in_array('everyone', $groups, true)) {
			$this->createPublicityEveryone($announcement->getUser(), $event, $notification, $email, $publicity);
		} else {
			$this->createPublicityGroups($announcement->getUser(), $event, $notification, $email, $groups, $publicity);
		}
		$this->flushActivities($event);
		$this->notificationManager->flush();
	}

	protected function publishActivity(IEvent $event, string $userId): void {
		$this->activityUsers[] = $userId;
		if (count($this->activityUsers) >= self::CHUNK_SIZE) {
			$this->flushActivities($event);
		}
	}

	protected function flushActivities(IEvent $event): void {
		if ($this->activityUsers !== []) {
			$this->activityManager->bulkPublish($event, $this->activityUsers, $this->activitySetting);
			$this->activityUsers = [];
		}
	}

	protected function notify(INotification $notification, string $userId): void {
		$notification->setUser($userId);
		$this->notificationManager->notify($notification);
		if (++$this->deferredNotifications % self::CHUNK_SIZE === 0) {
			$this->notificationManager->flush();
			$this->notificationManager->defer();
		}
	}

	/**
	 * Lines separated by an empty line are grouped into paragraphs,
	 * lines starting with "* " or "- " are added as list items
	 */
	protected function setMailBody(IEMailTemplate $template, string $message): void {
		$paragraph = [];
		$lines = explode("\n", $message);
		// Trailing empty line so the last paragraph is added as well
		$lines[] = '';

		foreach ($lines as $line) {
			$trimmed = trim($line);
			$isListItem = str_starts_with($trimmed, '* ') || str_starts_with($trimmed, '- ');
			if ($trimmed !== '' && !$isListItem) {
				$paragraph[] = $trimmed;
				continue;
			}

			if ($paragraph !== []) {
				$text = implode("\n", $paragraph);
				$template->addBodyText(nl2br(htmlspecialchars($text)), $text);
				$paragraph = [];
			}
			if ($isListItem) {
				$template->addBodyListItem(trim(substr($trimmed, 1)), '', '', '', false);
			}
		}
	}

	/**
	 * @param string $authorId
	 * @param IEvent $event
	 * @param INotification $notification
	 * @param array $publicity
	 */
	protected function createPublicityEveryone(string $authorId, IEvent $event, INotification $notification, IMessage $email, array $publicity): void {
		$this->userManager->callForSeenUsers(function (IUser $user) use ($authorId, $event, $notification, $email, $publicity): void {
			if (isset($this->notifiedUsers[$user->getUID()]) || !$user->isEnabled() || (!$this->enabledForGuestsUsers && $user->getBackend() instanceof UserBackend)) {
				return;
			}

			if (!empty($publicity['activities'])) {
				$this->publishActivity($event, $user->getUID());
			}

			if (!empty($publicity['notifications']) && $authorId !== $user->getUID()) {
				$this->notify($notification, $user->getUID());
			}

			$emailAddress = $user->getEMailAddress();
			if (!empty($publicity['emails']) && $authorId !== $user->getUID() && $emailAddress) {
				if (!$this->emailValidator->isValid($emailAddress)) {
					$this->logger->warning('User has no valid email address: ' . $user->getUID());
					return;
				}
				$email->setTo([$emailAddress]);
				try {
					$this->mailer->send($email);
				} catch (\Exception $e) {
					$this->logger->error('Failed to send announcement mail to user ' . $user->getUID(), ['exception' => $e]);
				}
			}
		});
	}

	/**
	 * @param string $id Id of a group, or of a team with the {@see Manager::TEAM_PREFIX}
	 * @return IUser[] The local users that are a member, none when the group or team does not exist
	 */
	protected function getUsers(string $id): array {
		$teamId = $this->manager->getTeamId($id);
		if ($teamId === null) {
			return $this->groupManager->get($id)?->getUsers() ?? [];
		}

		/** @psalm-suppress UndefinedInterfaceMethod Teams can only be announced to with Nextcloud 36, {@see Manager::hasTeamSupport()} */
		return $this->manager->hasTeamSupport() ? $this->teamManager->getLocalMembersOfTeam($teamId, null) : [];
	}

	/**
	 * @param string $authorId
	 * @param IEvent $event
	 * @param INotification $notification
	 * @param string[] $groups
	 * @param array $publicity
	 */
	protected function createPublicityGroups(string $authorId, IEvent $event, INotification $notification, IMessage $email, array $groups, array $publicity): void {
		foreach ($groups as $gid) {
			foreach ($this->getUsers($gid) as $user) {
				if (!$this->enabledForGuestsUsers && $user->getBackend() instanceof UserBackend) {
					continue;
				}

				$uid = $user->getUID();
				if (isset($this->notifiedUsers[$uid]) || $user->getLastLogin() === 0 || !$user->isEnabled()) {
					continue;
				}

				if (!empty($publicity['activities'])) {
					$this->publishActivity($event, $uid);
				}

				if (!empty($publicity['notifications']) && $authorId !== $uid) {
					$this->notify($notification, $uid);
				}

				$emailAddress = $user->getEMailAddress();
				if (!empty($publicity['emails']) && $authorId !== $uid && $emailAddress) {
					if (!$this->emailValidator->isValid($emailAddress)) {
						$this->logger->warning('User has no valid email address: ' . $uid);
					} else {
						$email->setTo([$emailAddress]);
						try {
							$this->mailer->send($email);
						} catch (\Exception $e) {
							$this->logger->error('Failed to send announcement mail to user ' . $uid, ['exception' => $e]);
						}
					}
				}

				$this->notifiedUsers[$uid] = true;
			}
		}
	}
}
