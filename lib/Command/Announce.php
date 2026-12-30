<?php

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Command;

use OCA\AnnouncementCenter\AuditLog\Operation;
use OCA\AnnouncementCenter\Manager;
use OCA\AnnouncementCenter\Model\NotificationType;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Announce extends Command {
	public function __construct(
		protected IUserManager $userManager,
		protected ITimeFactory $time,
		protected Manager $manager,
		protected NotificationType $notificationType,
		protected LoggerInterface $logger,
		protected IEventDispatcher $eventDispatcher,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this
			->setName('announcementcenter:announce')
			->setDescription('Create an announcement')
			->addArgument(
				'user',
				InputArgument::REQUIRED,
				'User who creates the announcement',
			)
			->addArgument(
				'subject',
				InputArgument::REQUIRED,
				'Subject of the announcement',
			)
			->addArgument(
				'message',
				InputArgument::REQUIRED,
				'Message of the announcement (supports markdown)',
			)
			->addOption(
				'activities',
				null,
				InputOption::VALUE_NONE,
				'Generate activities',
			)
			->addOption(
				'notifications',
				null,
				InputOption::VALUE_NONE,
				'Generate notifications',
			)
			->addOption(
				'emails',
				null,
				InputOption::VALUE_NONE,
				'Notify users via email',
			)
			->addOption(
				'comments',
				null,
				InputOption::VALUE_NONE,
				'Allow comments',
			)
			->addOption(
				'no-reactions',
				null,
				InputOption::VALUE_NONE,
				'Do not allow reactions',
			)
			->addOption(
				'level',
				'l',
				InputOption::VALUE_REQUIRED,
				'Highlight the subject of the announcement: ' . implode(', ', Manager::LEVELS) . ' (default none)',
			)
			->addOption(
				'schedule-time',
				's',
				InputOption::VALUE_OPTIONAL,
				'Publishing time of the announcement as unix timestamp, date or relative time, e.g. "2030-12-31 18:30", "2030-12-31 18:30 Europe/Berlin", "tomorrow 08:00" or "+2 hours" (server timezone unless specified, quotes are required when the value contains spaces)',
				null,
			)
			->addOption(
				'delete-time',
				'd',
				InputOption::VALUE_OPTIONAL,
				'Deletion time of the announcement, same formats as --schedule-time, e.g. "2031-01-31 18:30" or "+7 days"',
				null,
			)
			->addOption(
				'group',
				'g',
				InputOption::VALUE_OPTIONAL | InputOption::VALUE_IS_ARRAY,
				'Group to set send announcement to (default "everyone", multiple allowed)',
				['everyone'],
			);
	}

	private function plainifyMessage(string $message) {
		# TODO use Parsedown or Markdownify here
		return $message;
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		// required
		$user = $input->getArgument('user');
		$userObject = $this->userManager->get($user);
		if ($userObject === null) {
			$output->writeln("User <$user> in unknown.");
			return 1;
		}
		if (!$userObject->isEnabled()) {
			$output->writeln("User <$user> is disabled.");
			return 1;
		}
		$subject = $input->getArgument('subject');
		$message = $input->getArgument('message');

		// options
		$groups = $input->getOption('group');

		// notification types
		$activities = $input->getOption('activities');
		$notifications = $input->getOption('notifications');
		$emails = $input->getOption('emails');
		$comments = $input->getOption('comments');

		// times
		try {
			$scheduleTime = $this->parseTimestamp($input->getOption('schedule-time'));
			$deleteTime = $this->parseTimestamp($input->getOption('delete-time'));
		} catch (\InvalidArgumentException $e) {
			$output->writeln($e->getMessage());
			return 2;
		}

		// validation
		if ($scheduleTime && $deleteTime && $deleteTime < $scheduleTime) {
			$output->writeln('Publishing time is after deletion time');
			return 2;
		}

		$level = $input->getOption('level');
		if ($level !== null && !in_array($level, Manager::LEVELS, true)) {
			$output->writeln("Level '$level' is not one of: " . implode(', ', Manager::LEVELS));
			return 2;
		}

		$plainMessage = $this->plainifyMessage($message);
		$notificationOptions = $this->notificationType->setNotificationTypes($activities, $notifications, $emails);

		$result = $this->manager->announce($subject, $message, $plainMessage, $user, $this->time->getTime(), $groups, $comments, $notificationOptions, $scheduleTime, $deleteTime, !$input->getOption('no-reactions'), $level);
		$output->writeln('Created announcement #' . $result->getId() . ': ' . $result->getSubject());

		if ($scheduleTime) {
			$output->writeln("Scheduled announcement for '" . date('D M j G:i:s T Y', $scheduleTime) . "'");
		}

		if ($deleteTime) {
			$output->writeln("Scheduled deletion for '" . date('D M j G:i:s T Y', $deleteTime) . "'");
		}

		$this->logger->info('Admin ' . $user . ' posted a new announcement: "' . $result->getSubject() . '" over CLI');
		$this->eventDispatcher->dispatchTyped(Operation::AnnouncementCreated->event('Announcement %s was created for groups %s with author %s by %s', [
			'announcementId' => $result->getId(),
			'groups' => implode(', ', $groups),
			'author' => $user,
			'actor' => 'occ',
		]));
		return 0;
	}

	/**
	 * Parses an arbitrary $argument into a timestamp
	 * @param null|int|string $argument argument provided by CLI for a time
	 *                                  Examples 1:
	 *                                  '1711440621' a plain unix timestamp
	 *                                  Examples 2 see strtotime (https://www.php.net/manual/de/function.strtotime.php):
	 *                                  'now', 10 September 200', '+1 day', 'tomorrow'
	 * @return int|null a timestamp, returns null if $argument is null
	 * @throws \InvalidArgumentException If the time could not be interpreted or the time is in the past
	 */
	private function parseTimestamp(null|int|string $argument): ?int {
		if (is_null($argument)) {
			return null;
		} elseif (is_numeric($argument)) {
			$timestamp = intval($argument);
		} elseif (($convTime = strtotime($argument)) !== false) {
			$timestamp = $convTime;
		} else {
			throw new \InvalidArgumentException("Could not interprete time '" . $argument . "'");
		}

		if ($timestamp < $this->time->getTime()) {
			throw new \InvalidArgumentException("Time '" . $argument . "' is not allowed, because it's in the past");
		}
		return $timestamp;
	}
}
