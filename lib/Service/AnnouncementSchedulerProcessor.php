<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Service;

use OCA\AnnouncementCenter\AuditLog\Operation;
use OCA\AnnouncementCenter\Manager;
use OCA\AnnouncementCenter\Model\AnnouncementMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\IEventDispatcher;
use Psr\Log\LoggerInterface;

class AnnouncementSchedulerProcessor {
	/**
	 * Create cron that is fetching the b2share communities api
	 * with dependency injection
	 */
	public function __construct(
		private readonly AnnouncementMapper $mapper,
		private readonly Manager $manager,
		private readonly ITimeFactory $timeFactory,
		private readonly LoggerInterface $logger,
		private readonly IEventDispatcher $eventDispatcher,
	) {
	}

	public function doCron($argument) {
		$this->logger->debug('Started announcement scheduler');
		//first schedule then delete because e-mails might be send
		$this->scheduleAnnouncements($argument);
		$this->deleteAnnouncements($argument);
		$this->logger->debug('Finished announcement scheduler');
	}

	private function scheduleAnnouncements($argument) {
		$scheduledAnnouncements = $this->mapper->getAnnouncementsScheduled();
		foreach ($scheduledAnnouncements as $ann) {
			if ($ann->getScheduleTime() > $this->timeFactory->getTime()) {
				break;
			} //They are sorted and scheduled in the future
			try {
				if (!$this->manager->publishAnnouncement($ann)) {
					$this->logger->error('Not publishing scheduled announcement #' . $ann->getId() . ': none of its groups exists anymore');
					continue;
				}
				$this->mapper->resetScheduleTimeById($ann->getId());
				$this->logger->info('Posted scheduled announcement: "' . $ann->getSubject() . '"');
				$this->eventDispatcher->dispatchTyped(Operation::AnnouncementPublished->event('Scheduled announcement %s was published for groups %s by %s', [
					'announcementId' => $ann->getId(),
					'groups' => implode(', ', $this->manager->getGroups($ann)),
					'actor' => 'cron',
				]));
			} catch (\Throwable $e) {
				$this->logger->error('Failed to publish scheduled announcement #' . $ann->getId(), ['exception' => $e]);
			}
		}
	}

	private function deleteAnnouncements($argument) {
		$deleteAnnouncements = $this->mapper->getAnnouncementsScheduledDelete();
		foreach ($deleteAnnouncements as $ann) {
			// don't delete unannounced announcements
			if ($ann->getScheduleTime() && $ann->getScheduleTime() > 0 && $ann->getScheduleTime() > $this->timeFactory->getTime()) {
				continue;
			}
			if ($ann->getDeleteTime() > $this->timeFactory->getTime()) {
				break;
			} //They are sorted and scheduled to be deleted in the future
			$this->logger->info('Deleting expired announcement: "' . $ann->getSubject() . '"');
			try {
				$this->manager->delete($ann->getId());
				$this->eventDispatcher->dispatchTyped(Operation::AnnouncementDeleted->event('Expired announcement %s was deleted by %s', [
					'announcementId' => $ann->getId(),
					'actor' => 'cron',
				]));
			} catch (\Throwable $e) {
				$this->logger->error('Failed to delete expired announcement #' . $ann->getId(), ['exception' => $e]);
			}
		}
	}
}
