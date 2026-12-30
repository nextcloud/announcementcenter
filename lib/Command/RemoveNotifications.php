<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Command;

use OCA\AnnouncementCenter\AuditLog\Operation;
use OCA\AnnouncementCenter\Manager;
use OCA\AnnouncementCenter\Model\AnnouncementDoesNotExistException;
use OCP\EventDispatcher\IEventDispatcher;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class RemoveNotifications extends Command {
	public function __construct(
		protected Manager $manager,
		protected LoggerInterface $logger,
		protected IEventDispatcher $eventDispatcher,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this
			->setName('announcementcenter:remove-notifications')  # others use minus sign as well
			->setDescription('Remove notifications of announcement by id')
			->addArgument(
				'id',
				InputArgument::REQUIRED,
				'Id of announcement to remove notifications from',
			);
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$id = $input->getArgument('id');
		if (!is_numeric($id)) {
			$output->writeln('Id "' . $id . '" is not an integer');
			return 1;
		}
		$removeNotId = (int)$id;

		try {
			$this->manager->getAnnouncement($removeNotId, true);
			$this->manager->removeNotifications($removeNotId);
		} catch (AnnouncementDoesNotExistException) {
			$output->writeln('Announcement with #' . $removeNotId . ' does not exist!');
			return 1;
		}
		$output->writeln('Successfully removed notifications from accouncement #' . $removeNotId);
		$this->logger->info('Admin removed notifications from announcement #' . $removeNotId . ' over CLI');
		$this->eventDispatcher->dispatchTyped(Operation::AnnouncementNotificationsDeleted->event('Notifications of announcement %s were removed by %s', [
			'announcementId' => $removeNotId,
			'actor' => 'occ',
		]));
		return 0;
	}
}
