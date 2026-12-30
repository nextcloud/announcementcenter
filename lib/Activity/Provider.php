<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Activity;

use OCA\AnnouncementCenter\Manager;
use OCA\AnnouncementCenter\Model\Announcement;
use OCA\AnnouncementCenter\Model\AnnouncementDoesNotExistException;
use OCP\Activity\Exceptions\UnknownActivityException;
use OCP\Activity\IEvent;
use OCP\Activity\IManager as IActivityManager;
use OCP\Activity\IProvider;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\L10N\IFactory;

class Provider implements IProvider {
	/** @var string[] */
	protected $displayNames = [];

	public function __construct(
		protected IFactory $languageFactory,
		protected IURLGenerator $url,
		protected IActivityManager $activityManager,
		protected IUserManager $userManager,
		protected Manager $manager,
	) {
	}

	/**
	 * @param string $language
	 * @param IEvent $event
	 * @param IEvent|null $previousEvent
	 * @return IEvent
	 * @throws UnknownActivityException
	 * @since 11.0.0
	 */
	#[\Override]
	public function parse($language, IEvent $event, ?IEvent $previousEvent = null): IEvent {
		if ($event->getApp() !== 'announcementcenter' || (
			$event->getSubject() !== 'announcementsubject' // 3.1 and later
			&& !str_starts_with($event->getSubject(), 'announcementsubject#')) // 3.0 and before
		) {
			throw new UnknownActivityException('Unknown app');
		}

		$l = $this->languageFactory->get('announcementcenter', $language);

		if ($this->activityManager->getRequirePNG()) {
			$event->setIcon($this->url->getAbsoluteURL($this->url->imagePath('announcementcenter', 'announcementcenter-dark.png')));
		} else {
			$event->setIcon($this->url->getAbsoluteURL($this->url->imagePath('announcementcenter', 'announcementcenter-dark.svg')));
		}

		$parameters = $this->getParameters($event);

		try {
			$announcement = $this->manager->getAnnouncement($parameters['announcement']);
			// The author stored in the activity could be a new user with the id of a deleted one
			$parameters['author'] = $announcement->getUser();

			$parsedParameters = $this->getParsedParameters($l, $parameters, $announcement);
			if ($parameters['author'] === $this->activityManager->getCurrentUserId()) {
				$subject = $l->t('You announced “{announcement}”');
				unset($parsedParameters['actor']);
			} else {
				$subject = $l->t('{actor} announced “{announcement}”');
			}
			$event->setParsedMessage($this->manager->replaceMentions($announcement, $announcement->getMessage()));
			$richMessage = $this->manager->getRichMessage($announcement);
			if ($richMessage !== null) {
				$event->setRichMessage($richMessage['message'], $richMessage['parameters']);
			}
		} catch (AnnouncementDoesNotExistException) {
			$parsedParameters = $this->getParsedParameters($l, $parameters);
			if ($parameters['author'] === $this->activityManager->getCurrentUserId()) {
				$subject = $l->t('You posted an announcement');
				unset($parsedParameters['actor']);
			} else {
				$subject = $l->t('{actor} posted an announcement');
			}

			$event->setParsedMessage($l->t('The announcement does not exist anymore'));
		}

		$this->setSubjects($event, $subject, $parsedParameters);

		return $event;
	}

	protected function getParameters(IEvent $event): array {
		$parameters = $event->getSubjectParameters();
		if (isset($parameters['announcement'])) {
			return $parameters;
		}

		// Legacy fallback from before 3.4.0
		return [
			'author' => $parameters[0] ?? '',
			'announcement' => $event->getObjectId(),
		];
	}

	protected function setSubjects(IEvent $event, string $subject, array $parameters) {
		$placeholders = $replacements = [];
		foreach ($parameters as $placeholder => $parameter) {
			$placeholders[] = '{' . $placeholder . '}';
			$replacements[] = $parameter['name'];
		}

		$event->setParsedSubject(str_replace($placeholders, $replacements, $subject))
			->setRichSubject($subject, $parameters);
	}

	protected function getParsedParameters(IL10N $l, array $parameters, ?Announcement $announcement = null): array {
		if ($announcement !== null) {
			return [
				'actor' => $this->generateUserParameter($l, $parameters['author']),
				'announcement' => $this->generateAnnouncementParameter($announcement),
			];
		}

		return [
			'actor' => $this->generateUserParameter($l, $parameters['author']),
		];
	}

	protected function generateAnnouncementParameter(Announcement $announcement): array {
		return [
			'type' => 'announcement',
			'id' => (string)$announcement->getId(),
			'name' => $announcement->getParsedSubject(),
			'link' => $this->url->linkToRouteAbsolute('announcementcenter.page.index', [
				'announcement' => $announcement->getId(),
			]),
		];
	}

	protected function generateUserParameter(IL10N $l, string $uid): array {
		if ($uid === '') {
			return [
				'type' => 'highlight',
				'id' => 'deleted_users',
				'name' => $l->t('Deleted user'),
			];
		}

		$this->displayNames[$uid] ??= $this->userManager->getDisplayName($uid) ?? $uid;

		return [
			'type' => 'user',
			'id' => $uid,
			'name' => $this->displayNames[$uid],
		];
	}
}
