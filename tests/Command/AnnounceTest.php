<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Tests\Command;

use OCA\AnnouncementCenter\AuditLog\Operation;
use OCA\AnnouncementCenter\Command\Announce;
use OCA\AnnouncementCenter\Manager;
use OCA\AnnouncementCenter\Model\NotificationType;
use OCA\AnnouncementCenter\Tests\AuditLog\OperationTest;
use OCA\AnnouncementCenter\Tests\TestCase;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class AnnounceTest extends TestCase {
	protected IUserManager&MockObject $userManager;
	protected ITimeFactory&MockObject $time;
	protected Manager&MockObject $manager;
	protected NotificationType $notificationType;
	protected LoggerInterface&MockObject $logger;
	protected IEventDispatcher&MockObject $eventDispatcher;
	/** @var list<CriticalActionPerformedEvent> */
	protected array $auditEvents = [];
	protected InputInterface&MockObject $input;
	protected OutputInterface&MockObject $output;
	protected Command $announceCommand;
	protected ?string $level = null;

	protected function setUp(): void {
		parent::setUp();

		$this->userManager = $this->createMock(IUserManager::class);
		$this->time = $this->createMock(ITimeFactory::class);
		$this->manager = $this->createMock(Manager::class);
		$this->notificationType = new NotificationType();
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->auditEvents = [];
		$this->eventDispatcher->method('dispatchTyped')
			->willReturnCallback(function (object $event): void {
				$this->auditEvents[] = $event;
			});

		$methods = [
			'getFirstArgument',
			'hasParameterOption',
			'getParameterOption',
			'bind',
			'validate',
			'getArguments',
			'getArgument',
			'setArgument',
			'hasArgument',
			'getOptions',
			'getOption',
			'setOption',
			'hasOption',
			'isInteractive',
			'setInteractive',
		];
		// TODO Revert when dropping Nextcloud 34 and lower
		if (method_exists(InputInterface::class, '__toString')) {
			$methods[] = '__toString';
		}

		$this->input = $this->getMockBuilder(InputInterface::class)
			->onlyMethods($methods)
			->getMock();
		$this->output = $this->createMock(OutputInterface::class);

		$this->announceCommand = new Announce(
			$this->userManager,
			$this->time,
			$this->manager,
			$this->notificationType,
			$this->logger,
			$this->eventDispatcher,
		);
	}

	public static function dataCorrect(): array {
		return [
			// user | subject | message | group | acitivites | notifications | emails | comments | scheduleTime | deleteTime
			['nextcloud', 'TestSubject', 'TestMessage', ['everyone'], false, false, false, false, null, null],  // no notification type
			['nextcloud', 'TestSubject', 'TestMessage', ['everyone'], true, false, false, false, null, null],
			['nextcloud', 'TestSubject', 'TestMessage', ['everyone'], false, true, false, false, null, null],
			['nextcloud', 'TestSubject', 'TestMessage', ['everyone'], false, false, true, false, null, null],
			['nextcloud', 'TestSubject', 'TestMessage', null, false, false, true, false, null, null],
			['nextcloud', 'TestSubject', 'TestMessage', ['everyone'], false, false, true, false, 11, null],
			['nextcloud', 'TestSubject', 'TestMessage', ['everyone'], false, false, true, false, 'tomorrow', null],
			['nextcloud', 'TestSubject', 'TestMessage', ['everyone'], false, false, true, false, 11, 12],
			['nextcloud', 'TestSubject', 'TestMessage', ['everyone'], false, false, true, false, null, 11],
			['nextcloud', 'TestSubject', 'TestMessage', ['group1', 'group2'], false, false, true, false, null, null],
		];
	}

	public static function dataException(): array {
		return [
			// user | subject | message | group | acitivites | notifications | emails | comments | scheduleTime | deleteTime
			['invalid', 'TestSubject', 'TestMessage', ['everyone'], false, false, false, false, null, null],  // invalid user
			['nextcloud', 'TestSubject', 'TestMessage', ['everyone'], true, false, false, false, null, 'at christmas eve'],  // invalid time
		];
	}

	public function setupInput($user, $subject, $message, $group, $activities, $notifications, $emails, $comments, $scheduleTime, $deleteTime) {
		$argumentCallback = (fn (string $property) => match ($property) {
			'user' => $user,
			'message' => $message,
			'subject' => $subject,
			default => throw new \InvalidArgumentException('Unknown property ' . $property),
		});

		$optionCallback = (fn (string $property) => match ($property) {
			'activities' => $activities,
			'notifications' => $notifications,
			'emails' => $emails,
			'comments' => $comments,
			'no-reactions' => false,
			'level' => $this->level,
			'schedule-time' => $scheduleTime,
			'delete-time' => $deleteTime,
			'group' => $group ?? ['everyone'],
			default => throw new \InvalidArgumentException('Unknown property ' . $property),
		});
		$this->input->expects($this->atLeastOnce())
			->method('getArgument')
			->willReturnCallback($argumentCallback);
		$this->input->expects($this->any())
			->method('getOption')
			->willReturnCallback($optionCallback);
	}

	#[DataProvider('dataCorrect')]
	public function testExecuteSuccessfully(string $user, string $subject, string $message, ?array $group, bool $activities, bool $notifications, bool $emails, bool $comments, string|int|null $scheduleTime, string|int|null $deleteTime): void {
		$this->setupInput($user, $subject, $message, $group, $activities, $notifications, $emails, $comments, $scheduleTime, $deleteTime);
		$this->userManager->expects($this->once())
			->method('get')
			->willReturn($user !== 'invalid' ? $this->createUser(true) : null);
		$this->time->expects($this->any())
			->method('getTime')
			->willReturn(10);
		$this->manager->expects($this->once())
			->method('announce');
		$this->output->expects($this->atLeastOnce())
			->method('writeln');
		$result = self::invokePrivate($this->announceCommand, 'execute', [$this->input, $this->output]);
		self::assertEquals(0, $result);
		self::assertCount(1, $this->auditEvents);
		$parameters = $this->auditEvents[0]->getParameters();
		self::assertSame(implode(', ', $group ?? ['everyone']), $parameters['groups']);
		self::assertSame($user, $parameters['author']);
		self::assertSame('occ', $parameters['actor']);
		OperationTest::assertOperation(Operation::AnnouncementCreated, $this->auditEvents[0]);
	}

	#[DataProvider('dataException')]
	public function testExecuteException(string $user, string $subject, string $message, ?array $group, bool $activities, bool $notifications, bool $emails, bool $comments, string|int|null $scheduleTime, string|int|null $deleteTime): void {
		$this->setupInput($user, $subject, $message, $group, $activities, $notifications, $emails, $comments, $scheduleTime, $deleteTime);
		$this->userManager->expects($this->once())
			->method('get')
			->willReturn($user !== 'invalid' ? $this->createUser(true) : null);
		$this->time->expects($this->any())
			->method('getTime')
			->willReturn(10);

		$result = self::invokePrivate($this->announceCommand, 'execute', [$this->input, $this->output]);
		self::assertSame([], $this->auditEvents);
		self::assertequals(true, $result > 0);
	}

	public function testExecuteRejectedByManager(): void {
		$this->setupInput('author', 'subject', 'message', null, false, false, false, false, 5, null);
		$this->userManager->method('get')
			->willReturn($this->createUser(true));
		$this->time->method('getTime')
			->willReturn(10);
		$this->manager->expects($this->once())
			->method('announce')
			->with('subject', 'message', 'message', 'author', 10, ['everyone'], false, self::anything(), 5, null)
			->willThrowException(new \InvalidArgumentException('The publishing time is in the past', 6));
		$this->output->expects($this->once())
			->method('writeln')
			->with('The publishing time is in the past');

		self::assertSame(2, self::invokePrivate($this->announceCommand, 'execute', [$this->input, $this->output]));
		self::assertSame([], $this->auditEvents);
	}

	public function testExecuteLevel(): void {
		$this->level = 'error';
		$this->setupInput('author', 'subject', 'message', null, false, false, false, false, null, null);
		$this->userManager->method('get')
			->willReturn($this->createUser(true));
		$this->manager->expects($this->once())
			->method('announce')
			->with('subject', 'message', 'message', 'author', self::anything(), ['everyone'], false, self::anything(), null, null, true, 'error');

		self::assertSame(0, self::invokePrivate($this->announceCommand, 'execute', [$this->input, $this->output]));
	}

	public function testExecuteInvalidLevel(): void {
		$this->level = 'critical';
		$this->setupInput('author', 'subject', 'message', null, false, false, false, false, null, null);
		$this->userManager->method('get')
			->willReturn($this->createUser(true));
		$this->manager->expects($this->never())
			->method('announce');

		self::assertSame(2, self::invokePrivate($this->announceCommand, 'execute', [$this->input, $this->output]));
	}

	public function testExecuteDisabledUser(): void {
		$this->setupInput('author', 'subject', 'message', null, false, false, false, false, null, null);
		$this->userManager->expects($this->once())
			->method('get')
			->with('author')
			->willReturn($this->createUser(false));
		$this->manager->expects($this->never())
			->method('announce');

		$result = self::invokePrivate($this->announceCommand, 'execute', [$this->input, $this->output]);
		self::assertSame(1, $result);
	}

	protected function createUser(bool $enabled): IUser&MockObject {
		$user = $this->createMock(IUser::class);
		$user->method('isEnabled')
			->willReturn($enabled);
		return $user;
	}
}
