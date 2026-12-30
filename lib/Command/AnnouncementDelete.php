<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Command;

use OCA\AnnouncementCenter\AuditLog\Operation;
use OCA\AnnouncementCenter\Manager;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\EventDispatcher\IEventDispatcher;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class AnnouncementDelete extends Command {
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
			->setName('announcementcenter:delete')
			->setDescription('Delete announcement by id')
			->addArgument(
				'id',
				InputArgument::REQUIRED,
				'Id of announcement to delete',
			);
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$id = $input->getArgument('id');
		if (!is_numeric($id)) {
			$output->writeln('Id "' . $id . '" is not an integer');
			return 1;
		}
		$deleteId = (int)$id;

		try {
			$this->manager->delete($deleteId);
		} catch (DoesNotExistException) {
			$output->writeln('Announcement with #' . $deleteId . ' does not exist!');
			return 1;
		}
		$output->writeln('Successfully deleted #' . $deleteId);
		$this->logger->info('Admin deleted announcement #' . $deleteId . ' over CLI');
		$this->eventDispatcher->dispatchTyped(Operation::AnnouncementDeleted->event('Announcement %s was deleted by %s', [
			'announcementId' => $deleteId,
			'actor' => 'occ',
		]));
		return 0;
	}
}
