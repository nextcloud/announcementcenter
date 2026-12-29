<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Tests;

use OCA\AnnouncementCenter\Manager;
use OCA\AnnouncementCenter\Model\Announcement;
use OCA\AnnouncementCenter\Model\AnnouncementDoesNotExistException;
use OCA\AnnouncementCenter\Model\AnnouncementMapper;
use OCA\AnnouncementCenter\Model\GroupMapper;
use OCA\AnnouncementCenter\Model\NotificationType;
use OCA\AnnouncementCenter\NotificationQueueJob;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Services\IAppConfig;
use OCP\BackgroundJob\IJobList;
use OCP\Comments\IComment;
use OCP\Comments\ICommentsManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Notification\IManager as INotificationManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

#[\PHPUnit\Framework\Attributes\Group('DB')]
class ManagerTest extends TestCase {
	protected AnnouncementMapper&MockObject $announcementMapper;
	protected GroupMapper&MockObject $groupMapper;
	protected IGroupManager&MockObject $groupManager;
	protected INotificationManager&MockObject $notificationManager;
	protected ICommentsManager&MockObject $commentsManager;
	protected IJobList&MockObject $jobList;
	protected IUserSession&MockObject $userSession;
	protected NotificationType&MockObject $notificationType;
	protected IEventDispatcher&MockObject $eventDispatcher;
	protected IAppConfig&MockObject $appConfig;
	protected ICache&MockObject $unreadCache;
	protected Manager $manager;

	protected function setUp(): void {
		parent::setUp();

		$this->announcementMapper = $this->createMock(AnnouncementMapper::class);
		$this->groupMapper = $this->createMock(GroupMapper::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->notificationManager = $this->createMock(INotificationManager::class);
		$this->commentsManager = $this->createMock(ICommentsManager::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->notificationType = $this->createMock(NotificationType::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->appConfig = $this->createMock(IAppConfig::class);

		$this->unreadCache = $this->createMock(ICache::class);
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($this->unreadCache);

		$this->manager = new Manager(
			$this->announcementMapper,
			$this->groupMapper,
			$this->groupManager,
			$this->notificationManager,
			$this->commentsManager,
			$this->jobList,
			$this->userSession,
			$this->notificationType,
			$this->eventDispatcher,
			$this->appConfig,
			$cacheFactory,
		);

		$query = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$query->delete('announcements')->executeStatement();
		$query->delete('announcements_map')->executeStatement();
	}

	public function testGetMentionedUserIds(): void {
		$announcement = new Announcement();
		$announcement->setId(7);
		$announcement->setUser('author');
		$announcement->setMessage(str_repeat('a', 2000) . ' @alice @"group/staff"');

		$comment = $this->createMock(IComment::class);
		$comment->expects(self::once())
			->method('setMessage')
			->with($announcement->getMessage(), 0)
			->willReturnSelf();
		$comment->method('getMentions')->willReturn([
			['type' => 'group', 'id' => 'staff'],
			['type' => 'user', 'id' => 'alice'],
		]);
		$this->commentsManager->expects(self::once())
			->method('create')
			->with('users', 'author', 'announcement', '7')
			->willReturn($comment);

		self::assertSame(['alice'], $this->manager->getMentionedUserIds($announcement));
	}

	public function testGetUnreadCountCachesNotificationCount(): void {
		$notification = $this->createMock(INotification::class);
		$notification->expects(self::once())->method('setApp')->with('announcementcenter')->willReturnSelf();
		$notification->expects(self::once())->method('setUser')->with('alice')->willReturnSelf();
		$this->notificationManager->method('createNotification')->willReturn($notification);
		$this->notificationManager->expects(self::once())->method('getCount')->with($notification)->willReturn(3);

		$this->unreadCache->method('get')->with('alice')->willReturn(null);
		$this->unreadCache->expects(self::once())->method('set')->with('alice', 3, 300);

		self::assertSame(3, $this->manager->getUnreadCount('alice'));
	}

	public function testGetUnreadCountUsesCache(): void {
		$this->unreadCache->method('get')->with('alice')->willReturn(0);
		$this->notificationManager->expects(self::never())->method('getCount');

		self::assertSame(0, $this->manager->getUnreadCount('alice'));
	}

	public function testMarkNotificationReadInvalidatesUnreadCount(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$this->userSession->method('getUser')->willReturn($user);

		$notification = $this->createMock(INotification::class);
		$notification->method('setApp')->willReturnSelf();
		$notification->method('setUser')->willReturnSelf();
		$this->notificationManager->method('createNotification')->willReturn($notification);

		$this->unreadCache->expects(self::once())->method('remove')->with('alice');

		$this->manager->markNotificationRead(42);
	}

	public function testAnnounceGood(): void {
		$this->groupManager->expects(self::never())
			->method('groupExists');

		$this->eventDispatcher->expects(self::once())
			->method('dispatchTyped');

		$this->manager->announce('foo', 'bar', 'baz', 'admin', 0, [], false, 0);
	}

	public function testGetAnnouncementNotExist(): void {
		$this->announcementMapper->expects(self::once())
			->method('getById')
			->with(42)
			->willThrowException(new DoesNotExistException('Entity does not exist'));
		$this->expectException(AnnouncementDoesNotExistException::class);
		$this->expectExceptionMessage('Announcement does not exist');
		$this->manager->getAnnouncement(42);
	}

	public function testAnnounceNoSubject(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Invalid subject');
		$this->expectExceptionCode(2);
		$this->manager->announce('', '', '', '', 0, [], false, 7);
	}

	public function testAnnounceSubjectTooLong(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Invalid subject');
		$this->expectExceptionCode(1);
		$this->manager->announce(str_repeat('a', 513), '', '', '', 0, [], false, 7);
	}

	public function testAnnounceManyGroups(): void {
		$groups = array_map(static fn (int $i): string => $i . '_' . str_repeat('g', 60), range(1, 50));

		$this->announcementMapper->expects(self::once())
			->method('insert');

		$announcement = $this->manager->announce('foo', 'bar', 'baz', 'admin', 0, $groups, false, 0, 2000000000);

		self::assertSame($groups, $announcement->getGroupsDecode());
	}

	public function testAnnounceTooManyGroups(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Too many groups');
		$this->expectExceptionCode(3);
		$this->manager->announce('foo', '', '', '', 0, array_fill(0, 100, str_repeat('g', 64)), false, 7);
	}

	public function testDelete(): void {
		$notification = $this->createMock(INotification::class);
		$notification->expects(self::once())
			->method('setApp')
			->with('announcementcenter')
			->willReturnSelf();
		$notification->expects(self::once())
			->method('setObject')
			->with('announcement', 23)
			->willReturnSelf();

		$this->notificationManager->expects(self::once())
			->method('createNotification')
			->willReturn($notification);
		$this->notificationManager->expects(self::once())
			->method('markProcessed')
			->with($notification);

		$this->commentsManager->expects(self::once())
			->method('deleteCommentsAtObject')
			->with('announcement', $this->identicalTo('23'));

		$announcement = $this->createMock(Announcement::class);
		$this->announcementMapper->expects(self::once())
			->method('getById')
			->with(23)
			->willReturn($announcement);
		$this->announcementMapper->expects(self::once())
			->method('delete')
			->with($announcement);
		$this->groupMapper->expects(self::once())
			->method('deleteGroupsForAnnouncement')
			->with($announcement);

		$this->manager->delete(23);
	}

	protected function getUserMock($uid) {
		$user = $this->createMock(IUser::class);
		$user
			->method('getUID')
			->willReturn($uid);
		return $user;
	}

	protected function setUserGroups($groups) {
		if ($groups === null) {
			$this->userSession
				->method('getUser')
				->willReturn(null);
		} else {
			$user = $this->getUserMock('uid');
			$this->userSession
				->method('getUser')
				->willReturn($user);
			$this->groupManager
				->method('getUserGroupIds')
				->with($user)
				->willReturn($groups);
		}
	}

	public static function dataAnnouncementGroups(): array {
		return [
			[['everyone']],
			[['gid1', 'gid2']],
		];
	}

	#[DataProvider('dataAnnouncementGroups')]
	public function testAnnouncementGroups(array $groups) {
		/** @var Announcement $announcement */
		$announcement = Announcement::fromParams([]);

		$this->groupMapper->expects(self::once())
			->method('getGroupsForAnnouncement')
			->willReturn($groups);

		self::assertSame($groups, $this->manager->getGroups($announcement));
	}

	public static function dataHasNotifications(): array {
		return [
			[23, false, true, false, 0],
			[42, true, true, true, 0],
			[72, false, false, false, 0],
			[128, false, false, false, 55],
		];
	}

	#[DataProvider('dataHasNotifications')]
	public function testHasNotifications(int $id, bool $hasActivityJob, bool $hasNotificationJob, bool $hasEmailJob, int $numNotifications): void {
		$this->jobList
			->method('has')
			->willReturnMap([
				[NotificationQueueJob::class, ['id' => $id, 'activities' => true, 'notifications' => true, 'emails' => true], $hasActivityJob && $hasNotificationJob && $hasEmailJob],
				[NotificationQueueJob::class, ['id' => $id, 'activities' => false, 'notifications' => true, 'emails' => true], !$hasActivityJob && $hasNotificationJob && $hasEmailJob],
				[NotificationQueueJob::class, ['id' => $id, 'activities' => true, 'notifications' => true, 'emails' => false], $hasActivityJob && $hasNotificationJob && !$hasEmailJob],
				[NotificationQueueJob::class, ['id' => $id, 'activities' => false, 'notifications' => true, 'emails' => false], !$hasActivityJob && $hasNotificationJob && !$hasEmailJob],
			]);

		if (!$hasNotificationJob) {
			$notification = $this->createMock(INotification::class);
			$notification->expects(self::once())
				->method('setApp')
				->with('announcementcenter')
				->willReturnSelf();
			$notification->expects(self::once())
				->method('setObject')
				->with('announcement', $id)
				->willReturnSelf();

			$this->notificationManager->expects(self::once())
				->method('createNotification')
				->willReturn($notification);
			$this->notificationManager->expects(self::once())
				->method('getCount')
				->with($notification)
				->willReturn($numNotifications);
		} else {
			$this->notificationManager->expects(self::never())
				->method('createNotification');
			$this->notificationManager->expects(self::never())
				->method('getCount');
		}

		/** @var Announcement $announcement */
		$announcement = Announcement::fromParams([
			'id' => $id,
		]);
		$this->manager->hasNotifications($announcement);
	}

	public static function dataRemoveNotifications(): array {
		return [
			[23, false, false],
			[42, true, true],
		];
	}

	#[DataProvider('dataRemoveNotifications')]
	public function testRemoveNotifications(int $id, bool $hasActivity, bool $hasEmail): void {
		$this->jobList
			->method('has')
			->willReturnMap([
				[NotificationQueueJob::class, ['id' => $id, 'activities' => false, 'notifications' => true, 'emails' => false], !$hasActivity],
				[NotificationQueueJob::class, ['id' => $id, 'activities' => true, 'notifications' => true, 'emails' => true], $hasActivity],
			]);

		if ($hasActivity) {
			$this->jobList->expects(self::once())
				->method('remove')
				->with(NotificationQueueJob::class, [
					'id' => $id,
					'activities' => $hasActivity,
					'notifications' => true,
					'emails' => $hasEmail,
				]);
			$this->jobList->expects(self::once())
				->method('add')
				->with(NotificationQueueJob::class, [
					'id' => $id,
					'activities' => $hasActivity,
					'notifications' => false,
					'emails' => $hasEmail,
				]);
		} else {
			$this->jobList->expects(self::once())
				->method('remove')
				->with(NotificationQueueJob::class, [
					'id' => $id,
					'activities' => $hasActivity,
					'notifications' => true,
					'emails' => $hasEmail,
				]);
		}

		$notification = $this->createMock(INotification::class);
		$notification->expects(self::once())
			->method('setApp')
			->with('announcementcenter')
			->willReturnSelf();
		$notification->expects(self::once())
			->method('setObject')
			->with('announcement', $id)
			->willReturnSelf();

		$this->notificationManager->expects(self::once())
			->method('createNotification')
			->willReturn($notification);
		$this->notificationManager->expects(self::once())
			->method('markProcessed')
			->with($notification);

		$this->manager->removeNotifications($id);
	}

	public static function dataCheckIsAdmin(): array {
		return [
			[
				['admin'],
				[
					['uid', 'admin', true],
				],
				true,
			],
			[
				['admin'],
				[
					['uid', 'admin', false],
				],
				false,
			],
			[
				['admin', 'gid1'],
				[
					['uid', 'admin', false],
					['uid', 'gid1', false],
				],
				false,
			],
			[
				['admin', 'gid1'],
				[
					['uid', 'admin', false],
					['uid', 'gid1', true],
				],
				true,
			],
			[
				['admin', 'gid1'],
				[
					['uid', 'admin', true],
				],
				true,
			],
		];
	}

	#[DataProvider('dataCheckIsAdmin')]
	public function testCheckIsAdmin(array $adminGroups, array $inGroupMap, bool $expected) {
		$this->appConfig
			->method('getAppValueArray')
			->with('admin_groups', ['admin'])
			->willReturn($adminGroups);

		$user = $this->getUserMock('uid');
		$this->userSession
			->method('getUser')
			->willReturn($user);

		$this->groupManager->expects(self::exactly(sizeof($inGroupMap)))
			->method('isInGroup')
			->willReturnMap($inGroupMap);

		self::assertEquals($expected, $this->manager->checkIsAdmin());
	}

	public function testCheckIsAdminNoUser(): void {
		$this->userSession
			->method('getUser')
			->willReturn(null);

		$this->groupManager->expects(self::never())
			->method('isInGroup');

		self::assertEquals(false, $this->manager->checkIsAdmin());
	}

	protected function assertDeleteMetaData($id): void {
		$notification = $this->createMock(INotification::class);
		$notification->expects($this->at(0))
			->method('setApp')
			->with('announcementcenter')
			->willReturnSelf();
		$notification->expects($this->at(1))
			->method('setObject')
			->with('announcement', $id)
			->willReturnSelf();

		$this->notificationManager->expects($this->at(0))
			->method('createNotification')
			->willReturn($notification);
		$this->notificationManager->expects($this->at(1))
			->method('markProcessed')
			->with($notification);

		$this->commentsManager->expects($this->at(0))
			->method('deleteCommentsAtObject')
			->with('announcement', $id);
	}

	protected function assertHasNotification(int $calls = 1, int $offset = 0): void {
		$this->jobList->expects($this->at($offset + 0))
			->method('has')
			->willReturn(false);
		$this->jobList->expects($this->at($offset + 1))
			->method('has')
			->willReturn(false);

		$notification = $this->createMock(INotification::class);
		$notification->expects($this->at(0))
			->method('setApp')
			->with('announcementcenter')
			->willReturnSelf();
		$notification->expects($this->at(1))
			->method('setObject')
			->with('announcement', self::anything())
			->willReturnSelf();

		$this->notificationManager->expects($this->at($offset + 0))
			->method('createNotification')
			->willReturn($notification);
		$this->notificationManager->expects($this->at($offset + 1))
			->method('getCount')
			->with($notification)
			->willReturn(0);

		if ($calls > 1) {
			self::assertHasNotification($calls - 1, $offset + 2);
		}
	}
}
