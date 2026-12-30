<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Tests\Command;

use OCA\AnnouncementCenter\AuditLog\Operation;
use OCA\AnnouncementCenter\Command\RemoveNotifications;
use OCA\AnnouncementCenter\Manager;
use OCA\AnnouncementCenter\Model\AnnouncementDoesNotExistException;
use OCA\AnnouncementCenter\Tests\AuditLog\OperationTest;
use OCA\AnnouncementCenter\Tests\TestCase;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class RemoveNotificationsTest extends TestCase {
	protected Manager&MockObject $manager;
	protected LoggerInterface&MockObject $logger;
	protected IEventDispatcher&MockObject $eventDispatcher;
	/** @var list<CriticalActionPerformedEvent> */
	protected array $auditEvents = [];
	protected InputInterface&MockObject $input;
	protected OutputInterface&MockObject $output;
	protected Command $removeNotificationsCommand;

	protected function setUp(): void {
		parent::setUp();

		$this->manager = $this->createMock(Manager::class);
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

		$this->removeNotificationsCommand = new RemoveNotifications(
			$this->manager,
			$this->logger,
			$this->eventDispatcher,
		);
	}

	public function testRemoveNotificationsSuccessfully(): void {
		$this->input->expects($this->once())
			->method('getArgument')
			->with('id')
			->willReturn(42);
		$this->manager->expects($this->once())
			->method('removeNotifications');
		$this->manager->expects($this->once())
			->method('getAnnouncement');
		$this->output->expects($this->atLeastOnce())
			->method('writeln');
		$this->logger->expects($this->atLeastOnce())
			->method('info');
		$result = self::invokePrivate($this->removeNotificationsCommand, 'execute', [$this->input, $this->output]);
		self::assertEquals(0, $result);
		self::assertCount(1, $this->auditEvents);
		self::assertSame(['announcementId' => 42, 'actor' => 'occ'], $this->auditEvents[0]->getParameters());
		OperationTest::assertOperation(Operation::AnnouncementNotificationsDeleted, $this->auditEvents[0]);
	}

	public function testRemoveNotificationsInvalidId(): void {
		$this->input->expects($this->once())
			->method('getArgument')
			->with('id')
			->willReturn('invalid');
		$result = self::invokePrivate($this->removeNotificationsCommand, 'execute', [$this->input, $this->output]);
		self::assertEquals(true, $result > 0);
	}

	public function testRemoveNotificationsDoesNotExist(): void {
		$this->input->expects($this->once())
			->method('getArgument')
			->with('id')
			->willReturn(42);
		$this->manager->expects($this->once())
			->method('getAnnouncement')
			->willThrowException(new AnnouncementDoesNotExistException('message'));
		$this->output->expects($this->atLeastOnce())
			->method('writeln');
		$result = self::invokePrivate($this->removeNotificationsCommand, 'execute', [$this->input, $this->output]);
		self::assertEquals(true, $result > 0);
	}
}
