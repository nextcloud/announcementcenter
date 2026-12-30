<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Notification;

use OCA\AnnouncementCenter\Manager;
use OCA\AnnouncementCenter\Model\AnnouncementDoesNotExistException;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Notification\AlreadyProcessedException;
use OCP\Notification\IManager as INotificationManager;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

class Notifier implements INotifier {
	public function __construct(
		protected Manager $manager,
		protected IFactory $l10nFactory,
		protected INotificationManager $notificationManager,
		protected IUserManager $userManager,
		protected IURLGenerator $urlGenerator,
	) {
	}

	/**
	 * Identifier of the notifier, only use [a-z0-9_]
	 *
	 * @return string
	 * @since 17.0.0
	 */
	#[\Override]
	public function getID(): string {
		return 'announcementcenter';
	}

	/**
	 * Human readable name describing the notifier
	 *
	 * @return string
	 * @since 17.0.0
	 */
	#[\Override]
	public function getName(): string {
		return $this->l10nFactory->get('announcementcenter')->t('Announcements');
	}

	/**
	 * @param INotification $notification
	 * @param string $languageCode The code of the language that should be used to prepare the notification
	 * @return INotification
	 * @throws UnknownNotificationException When the notification was not prepared by a notifier
	 */
	#[\Override]
	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== 'announcementcenter') {
			// Not my app => throw
			throw new UnknownNotificationException('Unknown app');
		}

		// Read the language from the notification
		$l = $this->l10nFactory->get('announcementcenter', $languageCode);

		$i = $notification->getSubject();
		if ($i !== 'announced') {
			// Unknown subject => Unknown notification => throw
			throw new UnknownNotificationException('Unknown subject');
		}

		try {
			$announcement = $this->manager->getAnnouncement((int)$notification->getObjectId(), $this->notificationManager->isPreparingPushNotification());
		} catch (AnnouncementDoesNotExistException) {
			throw new AlreadyProcessedException();
		}

		$params = $notification->getSubjectParameters();
		// Scheduled announcements of deleted users are published without author
		$author = $params[0] === ''
			? ['type' => 'highlight', 'id' => 'deleted_users', 'name' => $l->t('Deleted user')]
			: ['type' => 'user', 'id' => $params[0], 'name' => $this->userManager->getDisplayName($params[0]) ?? $params[0]];

		$link = $this->urlGenerator->linkToRouteAbsolute('announcementcenter.page.index', [
			'announcement' => $notification->getObjectId(),
		]);

		if ($announcement->getMessage() !== '') {
			$notification->setParsedMessage($this->manager->replaceMentions($announcement, $announcement->getMessage()));
			$richMessage = $this->manager->getRichMessage($announcement);
			if ($richMessage !== null) {
				$notification->setRichMessage($richMessage['message'], $richMessage['parameters']);
			}
		}
		$notification->setRichSubject(
			$l->t('{user} announced {announcement}'),
			[
				'user' => $author,
				'announcement' => [
					'type' => 'announcement',
					'id' => $notification->getObjectId(),
					'name' => $announcement->getParsedSubject(),
					'link' => $link,
				],
			]
		)
			->setLink($link)
			->setIcon($this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath('announcementcenter', 'announcementcenter-dark.svg')));

		$placeholders = $replacements = [];
		foreach ($notification->getRichSubjectParameters() as $placeholder => $parameter) {
			$placeholders[] = '{' . $placeholder . '}';
			$replacements[] = $parameter['name'];
		}

		$notification->setParsedSubject(str_replace(
			$placeholders,
			$replacements,
			$l->t('{user} announced “{announcement}”')
		));

		return $notification;
	}
}
