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
use OCA\AnnouncementCenter\Model\Group;
use OCA\AnnouncementCenter\Model\GroupMapper;
use OCA\AnnouncementCenter\Model\NotificationType;
use OCA\AnnouncementCenter\Model\ReactionMapper;
use OCA\AnnouncementCenter\NotificationQueueJob;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Services\IAppConfig;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\IJobList;
use OCP\Comments\IComment;
use OCP\Comments\ICommentsManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Notification\IManager as INotificationManager;
use OCP\Notification\INotification;
use OCP\Teams\ITeamManager;
use OCP\Teams\Team;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

#[\PHPUnit\Framework\Attributes\Group('DB')]
class ManagerTest extends TestCase {
	protected AnnouncementMapper&MockObject $announcementMapper;
	protected GroupMapper&MockObject $groupMapper;
	protected ReactionMapper&MockObject $reactionMapper;
	protected IGroupManager&MockObject $groupManager;
	protected IUserManager&MockObject $userManager;
	protected INotificationManager&MockObject $notificationManager;
	protected ICommentsManager&MockObject $commentsManager;
	protected IComment&MockObject $comment;
	protected IJobList&MockObject $jobList;
	protected IDBConnection&MockObject $db;
	protected IUserSession&MockObject $userSession;
	protected NotificationType&MockObject $notificationType;
	protected IEventDispatcher&MockObject $eventDispatcher;
	protected IAppConfig&MockObject $appConfig;
	protected ICache&MockObject $unreadCache;
	protected ITeamManager&MockObject $teamManager;
	protected Manager&MockObject $manager;
	/** @var array<string, string> */
	protected array $managedTeams = [];

	protected function setUp(): void {
		parent::setUp();

		$this->announcementMapper = $this->createMock(AnnouncementMapper::class);
		$this->groupMapper = $this->createMock(GroupMapper::class);
		$this->reactionMapper = $this->createMock(ReactionMapper::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->notificationManager = $this->createMock(INotificationManager::class);
		$this->commentsManager = $this->createMock(ICommentsManager::class);
		$this->comment = $this->createMock(IComment::class);
		$this->comment->method('getMentions')
			->willReturn([]);
		$this->commentsManager->method('create')
			->with('users', 'announcementcenter', 'announcement', '0')
			->willReturnCallback(fn (): IComment => $this->comment);
		$this->jobList = $this->createMock(IJobList::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->notificationType = $this->createMock(NotificationType::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->appConfig = $this->createMock(IAppConfig::class);

		$this->unreadCache = $this->createMock(ICache::class);
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($this->unreadCache);
		$this->db = $this->createMock(IDBConnection::class);
		$this->teamManager = $this->createMock(ITeamManager::class);
		$this->teamManager->method('hasTeamSupport')->willReturn(true);
		$team = new Team('t1', 'Team One', null);
		// Team t2 exists, but is not shown to the user
		$this->teamManager->method('getTeam')
			->willReturnCallback(static fn (string $id, ?string $userId = null): ?Team => match (true) {
				$id === 't1' => $team,
				$id === 't2' && $userId === null => new Team('t2', 'Team Two', null),
				default => null,
			});
		$this->teamManager->method('getTeamsForUser')
			->willReturnCallback(static fn (string $userId): array => $userId === 'uid' ? [$team] : []);

		// The teams the user manages are only looked up for users that are not an announcer
		$this->manager = $this->getMockBuilder(Manager::class)
			->setConstructorArgs([
				$this->announcementMapper,
				$this->groupMapper,
				$this->reactionMapper,
				$this->groupManager,
				$this->userManager,
				$this->notificationManager,
				$this->commentsManager,
				$this->jobList,
				$this->userSession,
				$this->notificationType,
				$this->eventDispatcher,
				$this->appConfig,
				$cacheFactory,
				$this->db,
				$this->teamManager,
			])
			->onlyMethods(['loadManagedTeams'])
			->getMock();
		$this->manager->method('loadManagedTeams')
			->willReturnCallback(fn (): array => $this->managedTeams);

		$query = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$query->delete('announcements')->executeStatement();
		$query->delete('announcements_map')->executeStatement();
	}

	protected function mockMentions(Announcement $announcement): void {
		$comment = $this->createMock(IComment::class);
		$comment->method('setMessage')
			->with($announcement->getMessage(), 0)
			->willReturnSelf();
		$comment->method('getMentions')->willReturn([
			['type' => 'user', 'id' => 'user with space'],
			['type' => 'group', 'id' => 'staff'],
			['type' => 'user', 'id' => 'deleted'],
			['type' => 'user', 'id' => 'alice'],
		]);
		$this->comment = $comment;
		$this->userManager->method('getDisplayName')->willReturnMap([
			['user with space', 'Spacey'],
			['deleted', null],
			['alice', 'Alice A.'],
		]);
	}

	public function testGetMentions(): void {
		$announcement = new Announcement();
		$announcement->setId(7);
		$announcement->setUser('author');
		$announcement->setMessage(str_repeat('a', 2000) . ' @alice');
		$this->mockMentions($announcement);

		self::assertSame([
			['id' => 'user with space', 'label' => 'Spacey'],
			['id' => 'alice', 'label' => 'Alice A.'],
		], $this->manager->getMentions($announcement));
	}

	public static function dataReplaceMentions(): array {
		return [
			'bare and quoted' => ['Hi @alice and @"user with space"!', 'Hi @Alice A. and @Spacey!'],
			'unknown user stays' => ['Hi @deleted and @bob', 'Hi @deleted and @bob'],
			'longer id is not a mention of alice' => ['@alice2 @alice.example', '@alice2 @alice.example'],
			'email address stays' => ['mail bob@alice now', 'mail bob@alice now'],
			'inline code stays' => ['`@alice` @alice', '`@alice` @Alice A.'],
			'fenced code stays' => ["@alice\n```\n@alice\n```\n~~~\n@alice\n~~~\n@alice", "@Alice A.\n```\n@alice\n```\n~~~\n@alice\n~~~\n@Alice A."],
			'unclosed fence stays' => ["@alice\n```\n@alice", "@Alice A.\n```\n@alice"],
		];
	}

	#[DataProvider('dataReplaceMentions')]
	public function testReplaceMentions(string $message, string $expected): void {
		$announcement = new Announcement();
		$announcement->setId(7);
		$announcement->setUser('author');
		$announcement->setMessage($message);
		$this->mockMentions($announcement);

		self::assertSame($expected, $this->manager->replaceMentions($announcement, $message));
	}

	public static function dataGetRichMessage(): array {
		$alice = ['type' => 'user', 'id' => 'alice', 'name' => 'Alice A.'];
		$spacey = ['type' => 'user', 'id' => 'user with space', 'name' => 'Spacey'];
		return [
			'mentions become parameters' => [
				'Hi @alice, @"user with space" and @alice',
				['message' => 'Hi {mention-user1}, {mention-user2} and {mention-user1}', 'parameters' => ['mention-user1' => $alice, 'mention-user2' => $spacey]],
			],
			'code stays' => [
				'`@alice` @alice',
				['message' => '`@alice` {mention-user1}', 'parameters' => ['mention-user1' => $alice]],
			],
			'no mention of an existing user' => ['Hi @deleted and @bob', null],
			'other placeholder' => ['Hi @alice, use {name} here', null],
			'other placeholder in code' => ['Hi @alice, use `{mention-user1}` here', null],
			'braces that are no placeholder' => [
				'@alice { a } {1} {"a":1}',
				['message' => '{mention-user1} { a } {1} {"a":1}', 'parameters' => ['mention-user1' => $alice]],
			],
		];
	}

	#[DataProvider('dataGetRichMessage')]
	public function testGetRichMessage(string $message, ?array $expected): void {
		$announcement = new Announcement();
		$announcement->setId(7);
		$announcement->setUser('author');
		$announcement->setMessage($message);
		$this->mockMentions($announcement);

		self::assertSame($expected, $this->manager->getRichMessage($announcement));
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

		$this->manager->announce('foo', 'bar', 'admin', 0, [], false, 0);
	}

	protected function getAnnouncementToUpdate(?int $scheduleTime): Announcement {
		$announcement = new Announcement();
		$announcement->setId(7);
		$announcement->setUser('author');
		$announcement->setTime(1000);
		$announcement->setNotTypes(7);
		$announcement->setScheduleTime($scheduleTime);
		$this->groupManager->method('groupExists')
			->willReturn(true);
		return $announcement;
	}

	public static function dataUpdatePublished(): array {
		$job = ['id' => 7, 'activities' => false, 'notifications' => false, 'emails' => false];
		return [
			'content only' => [['gid1'], ['gid1'], false, null],
			'group removed' => [['gid1', 'gid2'], ['gid1'], false, null],
			'group added' => [['gid1'], ['gid1', 'gid2'], false, [...$job, 'groups' => ['gid2'], 'excludeGroups' => ['gid1']]],
			'changed to everyone' => [['gid1'], [], false, [...$job, 'groups' => ['everyone'], 'excludeGroups' => ['gid1']]],
			'everyone was notified before' => [['everyone'], ['gid1'], false, null],
			'notify again' => [['gid1'], ['gid1', 'gid2'], true, $job],
		];
	}

	#[DataProvider('dataUpdatePublished')]
	public function testUpdatePublished(array $previousGroups, array $groups, bool $notify, ?array $expectedJob): void {
		$announcement = $this->getAnnouncementToUpdate(null);
		$this->userSession->method('getUser')
			->willReturn($this->getUserMock('editor'));
		$this->groupMapper->method('getGroupsForAnnouncement')
			->willReturn($previousGroups);
		$this->groupMapper->expects(self::once())
			->method('deleteGroupsForAnnouncement');
		$this->groupMapper->expects(self::exactly(max(1, count($groups))))
			->method('insert');
		$this->announcementMapper->expects(self::once())
			->method('update')
			->with($announcement);
		$this->notificationManager->expects($notify ? self::once() : self::never())
			->method('markProcessed');
		$this->eventDispatcher->expects(self::never())
			->method('dispatchTyped');

		$jobs = [];
		$this->jobList->method('add')
			->willReturnCallback(static function (string $class, array $arguments) use (&$jobs): void {
				$jobs[] = $arguments;
			});

		// Published announcements keep their notification options, schedule and publishing time
		$this->manager->update($announcement, ' new subject ', 'new message', $groups, true, false, 0, 2000, 3000, 4000, $notify);

		self::assertSame($expectedJob === null ? [] : [$expectedJob], $jobs);
		self::assertSame('new subject', $announcement->getSubject());
		self::assertSame('new message', $announcement->getMessage());
		self::assertSame('new message', $announcement->getPlainMessage());
		self::assertSame($groups, $announcement->getGroupsDecode());
		self::assertSame(1, $announcement->getAllowComments());
		self::assertSame(0, $announcement->getAllowReactions());
		self::assertSame(4000, $announcement->getDeleteTime());
		self::assertSame(7, $announcement->getNotTypes());
		self::assertNull($announcement->getScheduleTime());
		self::assertSame(1000, $announcement->getTime());
		self::assertSame('author', $announcement->getUser());
		self::assertSame(2000, $announcement->getEditTime());
		self::assertSame('editor', $announcement->getEditUser());
	}

	public function testUpdateWithoutChangeIsNoEdit(): void {
		$announcement = $this->getAnnouncementToUpdate(null);
		$announcement->setSubject('subject');
		$announcement->setMessage('message');
		$announcement->setPlainMessage('message');
		$announcement->setGroupsEncode(['gid1']);
		$announcement->setAllowComments(1);
		$announcement->setAllowReactions(1);
		$announcement->resetUpdatedFields();
		$this->groupMapper->method('getGroupsForAnnouncement')
			->willReturn(['gid1']);

		$this->manager->update($announcement, 'subject', 'message', ['gid1'], true, true, 0, 2000, null, null, true);

		self::assertNull($announcement->getEditTime());
		self::assertSame('', $announcement->getEditUser());
	}

	public function testUpdateScheduled(): void {
		$announcement = $this->getAnnouncementToUpdate(1500);
		$this->groupMapper->expects(self::never())
			->method('insert');
		$this->jobList->expects(self::never())
			->method('add');
		$this->eventDispatcher->expects(self::never())
			->method('dispatchTyped');
		$this->announcementMapper->expects(self::once())
			->method('update')
			->with($announcement);

		$this->manager->update($announcement, 'subject', '', ['gid1'], true, true, 2, 2000, 3000, null, true);

		self::assertSame(3000, $announcement->getScheduleTime());
		self::assertSame(2, $announcement->getNotTypes());
		self::assertSame(1000, $announcement->getTime());
	}

	public function testUpdateScheduledPublishesWithoutScheduleTime(): void {
		$announcement = $this->getAnnouncementToUpdate(1500);
		$this->groupMapper->expects(self::once())
			->method('insert');
		$this->jobList->expects(self::once())
			->method('add')
			->with(NotificationQueueJob::class, ['id' => 7, 'activities' => false, 'notifications' => false, 'emails' => false]);
		$this->eventDispatcher->expects(self::once())
			->method('dispatchTyped');

		$this->manager->update($announcement, 'subject', '', ['gid1'], true, true, 2, 2000);

		self::assertNull($announcement->getScheduleTime());
		self::assertSame(2000, $announcement->getTime());
	}

	public function testUpdateInvalidSubject(): void {
		$this->announcementMapper->expects(self::never())
			->method('update');

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionCode(2);
		$this->manager->update($this->getAnnouncementToUpdate(null), ' ', '', [], true, true, 0, 2000);
	}

	public function testAnnounceLinksDuplicateGroupsOnce(): void {
		$this->groupManager->method('groupExists')
			->willReturn(true);
		$this->groupMapper->expects(self::once())
			->method('insert');

		$announcement = $this->manager->announce('subject', '', 'author', 1000, ['gid1', 'gid1'], false, 0);

		self::assertSame(['gid1'], $announcement->getGroupsDecode());
	}

	public static function dataUpdateAfterAllGroupsWereDeleted(): array {
		return [
			'published, no groups given' => [null, [], 11],
			'scheduled, no groups given' => [1500, [], 11],
			'published, everyone chosen' => [null, ['everyone'], null],
			'scheduled, everyone chosen' => [1500, ['everyone'], null],
		];
	}

	#[DataProvider('dataUpdateAfterAllGroupsWereDeleted')]
	public function testUpdateAfterAllGroupsWereDeleted(?int $scheduleTime, array $groups, ?int $expectedCode): void {
		$announcement = new Announcement();
		$announcement->setId(7);
		$announcement->setScheduleTime($scheduleTime);
		$announcement->setGroupsEncode(['deleted']);
		$this->groupManager->method('groupExists')
			->willReturn(false);
		$this->groupMapper->method('getGroupsForAnnouncement')
			->willReturn([]);

		if ($expectedCode !== null) {
			$this->announcementMapper->expects(self::never())
				->method('update');
			$this->groupMapper->expects(self::never())
				->method('insert');
			$this->jobList->expects(self::never())
				->method('add');
			$this->expectException(\InvalidArgumentException::class);
			$this->expectExceptionCode($expectedCode);
		} else {
			$this->announcementMapper->expects(self::once())
				->method('update');
		}

		$this->manager->update($announcement, 'subject', '', $groups, true, true, 7, 1000, $scheduleTime);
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
		$this->manager->announce('', '', '', 0, [], false, 7);
	}

	public function testAnnounceSubjectTooLong(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Invalid subject');
		$this->expectExceptionCode(1);
		$this->manager->announce(str_repeat('a', 513), '', '', 0, [], false, 7);
	}

	public function testAnnounceManyGroups(): void {
		$groups = array_map(static fn (int $i): string => $i . '_' . str_repeat('g', 60), range(1, 50));

		$this->groupManager->method('groupExists')
			->willReturn(true);
		$this->announcementMapper->expects(self::once())
			->method('insert');

		$announcement = $this->manager->announce('foo', 'bar', 'admin', 0, $groups, false, 0, 2000000000);

		self::assertSame($groups, $announcement->getGroupsDecode());
	}

	public function testAnnounceTooManyGroups(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Too many groups');
		$this->expectExceptionCode(3);
		$this->manager->announce('foo', '', '', 0, array_map(static fn (int $i): string => $i . '_' . str_repeat('g', 60), range(1, 100)), false, 7);
	}

	public function testAnnounceUnknownGroup(): void {
		$this->groupManager->method('groupExists')
			->willReturnMap([['gid1', true], ['typo', false]]);
		$this->announcementMapper->expects(self::never())
			->method('insert');

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionCode(5);
		$this->manager->announce('foo', '', '', 0, ['gid1', 'typo'], false, 7);
	}

	public function testGetGroupDisplayName(): void {
		$group = $this->createMock(IGroup::class);
		$group->method('getDisplayName')->willReturn('Group One');
		$this->groupManager->method('get')
			->willReturnMap([['gid1', $group], ['gone', null]]);

		self::assertSame('Group One', $this->manager->getGroupDisplayName('gid1'));
		self::assertNull($this->manager->getGroupDisplayName('gone'));
		$this->setUserGroups([]);
		self::assertSame('Team One', $this->manager->getGroupDisplayName('team:t1'));
		self::assertSame('', $this->manager->getGroupDisplayName('team:t2'));
		self::assertNull($this->manager->getGroupDisplayName('team:gone'));
	}

	public static function dataGetAnnouncementsOfTeam(): array {
		return [
			'member' => ['t1', true],
			'not a member' => ['t2', false],
		];
	}

	#[DataProvider('dataGetAnnouncementsOfTeam')]
	public function testGetAnnouncementsOfTeam(string $team, bool $isMember): void {
		$this->setUserGroups(['admin']);
		$announcement = new Announcement();
		$this->announcementMapper->expects($isMember ? self::once() : self::never())
			->method('getAnnouncements')
			->with(['team:' . $team], 5, 7)
			->willReturn([$announcement]);

		self::assertSame($isMember ? [$announcement] : [], $this->manager->getAnnouncements(5, team: $team));
	}

	public function testGetAnnouncementsOfTeamWithoutUser(): void {
		$this->setUserGroups(null);
		$this->announcementMapper->expects(self::never())
			->method('getAnnouncements');

		self::assertSame([], $this->manager->getAnnouncements(team: 't1'));
	}

	public function testGetTeamsOfAnnouncement(): void {
		$announcement = new Announcement();
		$this->announcementMapper->method('getById')
			->willReturnCallback(static fn (int $id): Announcement => $id === 7 ? $announcement : throw new DoesNotExistException(''));
		$this->groupMapper->method('getGroupsForAnnouncement')
			->with($announcement)
			->willReturn(['gid1', 'team:t1', 'team:t2']);

		self::assertSame(['t1', 't2'], $this->manager->getTeamsOfAnnouncement(7));
		self::assertSame([], $this->manager->getTeamsOfAnnouncement(8));
	}

	public function testAnnounceUnknownTeam(): void {
		$this->announcementMapper->expects(self::never())
			->method('insert');

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionCode(5);
		$this->manager->announce('foo', '', '', 0, ['team:t1', 'team:gone'], false, 7);
	}

	public static function dataAnnounceInvalidGroups(): array {
		return [
			'integer' => [[1]],
			'nested' => [[['gid1']]],
			'not a list' => [['a' => 'gid1']],
		];
	}

	#[DataProvider('dataAnnounceInvalidGroups')]
	public function testAnnounceInvalidGroups(array $groups): void {
		$this->groupManager->method('groupExists')
			->willReturn(true);
		$this->announcementMapper->expects(self::never())
			->method('insert');

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionCode(5);
		$this->manager->announce('foo', '', '', 0, $groups, false, 7);
	}

	public function testUpdateUnknownGroup(): void {
		$announcement = new Announcement();
		$this->announcementMapper->expects(self::never())
			->method('update');
		$this->groupMapper->expects(self::never())
			->method('deleteGroupsForAnnouncement');

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionCode(5);
		$this->manager->update($announcement, 'foo', '', ['typo'], true, true, 0, 2000);
	}

	public static function dataPublishAnnouncement(): array {
		return [
			'no groups' => [[], [], ['everyone']],
			'everyone' => [['everyone'], [], ['everyone']],
			'existing groups' => [['gid1', 'gid2'], ['gid1', 'gid2'], ['gid1', 'gid2']],
			'one group deleted' => [['gid1', 'gid2'], ['gid2'], ['gid2']],
			'all groups deleted' => [['gid1', 'gid2'], [], []],
			'everyone and a deleted group' => [['everyone', 'gid1'], [], []],
			'team and group' => [['team:t1', 'gid1'], ['gid1'], ['team:t1', 'gid1']],
			'deleted team' => [['team:gone'], [], []],
			'stored invalid entries only' => [[1, ['gid1']], ['gid1'], []],
			'stored invalid entry and a group' => [[1, 'gid1'], ['gid1'], ['gid1']],
		];
	}

	#[DataProvider('dataPublishAnnouncement')]
	public function testPublishAnnouncement(array $groups, array $existingGroups, array $expectedLinks): void {
		$announcement = new Announcement();
		$announcement->setId(7);
		$announcement->setNotTypes(7);
		$announcement->setGroupsEncode($groups);
		$this->groupManager->method('groupExists')
			->willReturnCallback(static fn (string $gid): bool => in_array($gid, $existingGroups, true));

		$links = [];
		$this->groupMapper->method('insert')
			->willReturnCallback(static function (Group $group) use (&$links): Group {
				$links[] = $group->getGroup();
				return $group;
			});
		$published = $expectedLinks !== [];
		$this->jobList->expects($published ? self::once() : self::never())
			->method('add');
		$this->eventDispatcher->expects($published ? self::once() : self::never())
			->method('dispatchTyped');
		$this->announcementMapper->expects(self::never())
			->method('resetScheduleTimeById');

		self::assertSame($published, $this->manager->publishAnnouncement($announcement));
		self::assertSame($expectedLinks, $links);
	}

	public function testPublishScheduledAnnouncementRemovesScheduleTime(): void {
		$announcement = new Announcement();
		$announcement->setId(7);
		$announcement->setScheduleTime(1000);
		$announcement->setGroupsEncode(['everyone']);
		$this->announcementMapper->expects(self::once())
			->method('resetScheduleTimeById')
			->with(7);
		$this->db->expects(self::once())
			->method('commit');

		self::assertTrue($this->manager->publishAnnouncement($announcement));
	}

	public function testPublishIsRolledBackOnFailure(): void {
		$announcement = new Announcement();
		$announcement->setId(7);
		$announcement->setScheduleTime(1000);
		$announcement->setGroupsEncode(['everyone']);
		$this->announcementMapper->method('resetScheduleTimeById')
			->willThrowException(new \RuntimeException('failed'));
		$this->db->expects(self::once())
			->method('rollBack');
		$this->db->expects(self::never())
			->method('commit');
		$this->eventDispatcher->expects(self::never())
			->method('dispatchTyped');

		$this->expectException(\RuntimeException::class);
		$this->manager->publishAnnouncement($announcement);
	}

	public function testAnnounceIsRolledBackOnFailure(): void {
		$this->groupMapper->method('insert')
			->willThrowException(new \RuntimeException('failed'));
		$this->db->expects(self::atLeastOnce())
			->method('rollBack');
		$this->db->expects(self::never())
			->method('commit');

		$this->expectException(\RuntimeException::class);
		$this->manager->announce('subject', 'message', 'author', 1000, ['everyone'], false, 0);
	}

	public function testDeleteUnknownAnnouncementRemovesNothing(): void {
		$this->announcementMapper->method('getById')
			->willThrowException(new DoesNotExistException(''));
		$this->notificationManager->expects(self::never())
			->method('markProcessed');
		$this->commentsManager->expects(self::never())
			->method('deleteCommentsAtObject');
		$this->reactionMapper->expects(self::never())
			->method('deleteForAnnouncement');

		$this->expectException(DoesNotExistException::class);
		$this->manager->delete(23);
	}

	public static function dataAnnounceInvalidTimes(): array {
		return [
			'publishing in the past' => [999, null, 6],
			'negative publishing time' => [-1, null, 6],
			'deletion in the past' => [null, 999, 7],
			'negative deletion time' => [null, -1, 7],
			'deletion before publishing' => [3000, 2000, 8],
		];
	}

	#[DataProvider('dataAnnounceInvalidTimes')]
	public function testAnnounceInvalidTimes(?int $scheduleTime, ?int $deleteTime, int $code): void {
		$this->announcementMapper->expects(self::never())
			->method('insert');

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionCode($code);
		$this->manager->announce('foo', '', '', 1000, [], false, 7, $scheduleTime, $deleteTime);
	}

	public static function dataAnnounceValidTimes(): array {
		return [
			'none' => [null, null],
			'zero means none' => [0, 0],
			'now' => [1000, 1000],
			'future' => [2000, 3000],
		];
	}

	#[DataProvider('dataAnnounceValidTimes')]
	public function testAnnounceValidTimes(?int $scheduleTime, ?int $deleteTime): void {
		$this->announcementMapper->expects(self::once())
			->method('insert');

		$this->manager->announce('foo', '', '', 1000, [], false, 7, $scheduleTime, $deleteTime);
	}

	public static function dataUpdateTimes(): array {
		return [
			'overdue times are kept' => [1500, 1800, 1500, 1800, null],
			'publishing moved to the past' => [1500, null, 1400, null, 6],
			'deletion moved to the past' => [1500, null, 1500, 1900, 7],
			'deletion before publishing' => [1500, null, 4000, 3000, 8],
			'published, schedule time is ignored' => [null, null, 1, 3000, null],
			'published, deletion in the past' => [null, null, null, 1900, 7],
		];
	}

	#[DataProvider('dataUpdateTimes')]
	public function testUpdateTimes(?int $currentScheduleTime, ?int $currentDeleteTime, ?int $scheduleTime, ?int $deleteTime, ?int $code): void {
		$announcement = $this->getAnnouncementToUpdate($currentScheduleTime);
		$announcement->setDeleteTime($currentDeleteTime);
		$this->groupMapper->method('getGroupsForAnnouncement')
			->willReturn(['gid1']);
		$this->announcementMapper->expects($code === null ? self::once() : self::never())
			->method('update');

		if ($code !== null) {
			$this->expectException(\InvalidArgumentException::class);
			$this->expectExceptionCode($code);
		}
		$this->manager->update($announcement, 'subject', '', ['gid1'], true, true, 0, 2000, $scheduleTime, $deleteTime);
	}

	public static function dataAnnounceMessageLength(): array {
		$max = str_repeat('ä', Manager::MAX_MESSAGE_LENGTH);
		return [
			'maximum length' => [' ' . $max . ' ', false],
			'message too long' => [$max . 'a', true],
		];
	}

	#[DataProvider('dataAnnounceMessageLength')]
	public function testAnnounceMessageLength(string $message, bool $tooLong): void {
		$this->announcementMapper->expects($tooLong ? self::never() : self::once())
			->method('insert');

		if ($tooLong) {
			$this->expectException(\InvalidArgumentException::class);
			$this->expectExceptionCode(9);
		}
		$this->manager->announce('foo', $message, 'admin', 0, [], false, 0);
	}

	public static function dataAnnounceMentions(): array {
		return [
			'maximum' => [Manager::MAX_MENTIONS, false],
			'too many' => [Manager::MAX_MENTIONS + 1, true],
		];
	}

	#[DataProvider('dataAnnounceMentions')]
	public function testAnnounceMentions(int $numMentions, bool $tooMany): void {
		$comment = $this->createMock(IComment::class);
		$comment->method('getMentions')
			->willReturn(array_fill(0, $numMentions, ['type' => 'user', 'id' => 'alice']));
		$this->comment = $comment;
		$this->announcementMapper->expects($tooMany ? self::never() : self::once())
			->method('insert');

		if ($tooMany) {
			$this->expectException(\InvalidArgumentException::class);
			$this->expectExceptionCode(10);
		}
		$this->manager->announce('foo', 'bar', 'admin', 0, [], false, 0);
	}

	public static function dataAnnouncePlainMessage(): array {
		return [
			'plain text' => ["Hello\n\nWorld", "Hello\n\nWorld"],
			'emphasis' => ['**bold** __bold__ *italic* _italic_ ***both*** ~~gone~~', 'bold bold italic italic both gone'],
			'headings and rulers' => ["# Title\n\n---\n\n## Sub title\ntext", "Title\n\nSub title\ntext"],
			'lists and quotes stay' => ["* one\n- two\n1. three\n> quote", "* one\n- two\n1. three\n> quote"],
			'link stays, image becomes its text' => ['[site](https://example.com/a_b_c) ![logo](https://example.com/logo.png)', '[site](https://example.com/a_b_c) logo'],
			'code keeps its content' => ["`**inline**` and\n```php\n**fenced** _code_\n```\ndone", "**inline** and\n**fenced** _code_\ndone"],
			'markers inside words stay' => ['snake_case_name 2*3*4 @user_name_x', 'snake_case_name 2*3*4 @user_name_x'],
			'unmatched markers stay' => ['5 * 3 and **open', '5 * 3 and **open'],
		];
	}

	#[DataProvider('dataAnnouncePlainMessage')]
	public function testAnnouncePlainMessage(string $message, string $expected): void {
		$announcement = $this->manager->announce('foo', $message, 'admin', 0, [], false, 0);

		self::assertSame($message, $announcement->getMessage());
		self::assertSame($expected, $announcement->getPlainMessage());
	}

	public function testAnnounceLevel(): void {
		$announcement = $this->manager->announce('foo', '', 'admin', 0, [], false, 0, 2000000000, null, true, 'warning');

		self::assertSame('warning', $announcement->getLevel());
	}

	public function testAnnounceInvalidLevel(): void {
		$this->announcementMapper->expects(self::never())
			->method('insert');

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Invalid level');
		$this->expectExceptionCode(4);
		$this->manager->announce('foo', '', 'admin', 0, [], false, 0, null, null, true, 'critical');
	}

	public function testUpdateResetsLevel(): void {
		$announcement = $this->getAnnouncementToUpdate(3000);
		$announcement->setLevel('error');

		$this->manager->update($announcement, 'foo', '', [], false, false, 0, 2000, 3000);

		self::assertNull($announcement->getLevel());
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
		$this->reactionMapper->expects(self::once())
			->method('deleteForAnnouncement')
			->with(23);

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
		$this->db->expects(self::once())
			->method('commit');

		$this->manager->delete(23);
	}

	protected function mockReactableAnnouncement(bool $allowReactions, array $groups = ['everyone']): Announcement {
		$announcement = new Announcement();
		$announcement->setId(23);
		$announcement->setAllowReactions((int)$allowReactions);
		$this->announcementMapper->method('getById')
			->with(23)
			->willReturn($announcement);
		$this->appConfig->method('getAppValueArray')
			->willReturn(['admin']);
		$this->groupMapper->method('getGroupsForAnnouncement')
			->willReturn($groups);
		return $announcement;
	}

	public static function dataReact(): array {
		return [
			'add' => ['❤️', true, 'add'],
			'remove' => ['👎', false, 'remove'],
		];
	}

	#[DataProvider('dataReact')]
	public function testReact(string $reaction, bool $add, string $method): void {
		$announcement = $this->mockReactableAnnouncement(true);
		$this->setUserGroups([]);

		$this->reactionMapper->expects(self::once())
			->method($method)
			->with(23, 'uid', array_search($reaction, Manager::REACTIONS, true));

		self::assertSame($announcement, $this->manager->react(23, $reaction, $add));
	}

	public static function dataReactThrows(): array {
		return [
			'unsupported emoji' => [true, [], '🦄', 1],
			'database value instead of emoji' => [true, [], 'heart', 1],
			'reactions disabled' => [false, [], '👍', 2],
			'not logged in' => [true, null, '👍', 2],
		];
	}

	#[DataProvider('dataReactThrows')]
	public function testReactThrows(bool $allowReactions, ?array $userGroups, string $reaction, int $code): void {
		$this->mockReactableAnnouncement($allowReactions);
		$this->setUserGroups($userGroups);

		$this->reactionMapper->expects(self::never())->method('add');
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionCode($code);

		$this->manager->react(23, $reaction, true);
	}

	public function testReactInvisibleAnnouncement(): void {
		$this->mockReactableAnnouncement(true, ['staff']);
		$this->setUserGroups([]);

		$this->reactionMapper->expects(self::never())->method('add');
		$this->expectException(AnnouncementDoesNotExistException::class);

		$this->manager->react(23, '👍', true);
	}

	public function testGetReactions(): void {
		$announcement = new Announcement();
		$announcement->setId(23);
		$this->setUserGroups([]);

		$this->reactionMapper->method('getSummary')
			->with(23, 'uid')
			->willReturn([
				'rocket' => ['count' => 1, 'self' => true],
				'removed-reaction' => ['count' => 5, 'self' => false],
				'thumbs_up' => ['count' => 3, 'self' => false],
			]);

		self::assertSame([
			['reaction' => '👍', 'count' => 3, 'self' => false],
			['reaction' => '🚀', 'count' => 1, 'self' => true],
		], $this->manager->getReactions($announcement));
	}

	public function testGetReactionUsers(): void {
		$this->mockReactableAnnouncement(true);
		$this->setUserGroups([]);

		$this->reactionMapper->method('getUserIds')
			->with(23, 'hooray', Manager::MAX_REACTION_USERS)
			->willReturn(['alice', 'deleted']);
		$this->userManager->method('getDisplayName')->willReturnMap([
			['alice', 'Alice A.'],
			['deleted', null],
		]);

		self::assertSame([
			['id' => 'alice', 'label' => 'Alice A.'],
			['id' => 'deleted', 'label' => 'deleted'],
		], $this->manager->getReactionUsers(23, '🎉'));
	}

	public function testGetReactionUsersWhenReactionsAreDisabled(): void {
		$this->mockReactableAnnouncement(false);
		$this->setUserGroups([]);
		$this->reactionMapper->expects(self::never())
			->method('getUserIds');

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionCode(2);
		$this->manager->getReactionUsers(23, '🎉');
	}

	public static function dataCanAnnounceTo(): array {
		return [
			'not restricted' => [false, false, ['gid1'], [], true],
			'not restricted, foreign group and own team' => [false, false, [], ['gid2', 'team:t1'], true],
			'not restricted, foreign team' => [false, false, [], ['team:t2'], false],
			'not restricted, kept foreign team' => [false, false, [], ['team:t2'], true, ['team:t2']],
			'admin' => [true, true, ['gid1'], [], true],
			'admin, foreign team' => [false, true, [], ['team:t2'], true],
			'own groups' => [true, false, ['gid1', 'gid2'], ['gid1', 'gid2'], true],
			'foreign group' => [true, false, ['gid1'], ['gid1', 'gid2'], false],
			'own team' => [true, false, [], ['team:t1'], true],
			'foreign team' => [true, false, ['gid1'], ['gid1', 'team:t2'], false],
			'everyone' => [true, false, ['gid1'], [], false],
		];
	}

	#[DataProvider('dataCanAnnounceTo')]
	public function testCanAnnounceTo(bool $restrict, bool $isAdmin, array $userGroups, array $groups, bool $expected, array $currentGroups = []): void {
		$this->appConfig->method('getAppValueBool')
			->with('restrict_to_own_groups')
			->willReturn($restrict);
		$this->appConfig->method('getAppValueArray')
			->willReturn(['admin']);
		$this->setUserGroups($userGroups);
		$this->groupManager->method('isInGroup')
			->willReturn(true);
		$this->groupManager->method('isAdmin')
			->with('uid')
			->willReturn($isAdmin);

		self::assertSame($expected, $this->manager->canAnnounceTo($groups, $currentGroups));
	}

	public static function dataTeamOwner(): array {
		return [
			'owned team' => [true, ['t1' => 'Team One'], ['team:t1'], true],
			'team the user is only a member of' => [true, [], ['team:t1'], false],
			'also a group' => [true, ['t1' => 'Team One'], ['team:t1', 'gid1'], false],
			'everyone' => [true, ['t1' => 'Team One'], [], false],
			'team owners are not allowed to announce' => [false, ['t1' => 'Team One'], ['team:t1'], false],
			'server admin that is not an announcer' => [true, ['t1' => 'Team One'], ['team:t2'], false, true],
		];
	}

	/**
	 * A user that is not an announcer, as server admin they are also not restricted by `restrict_to_own_groups`
	 */
	protected function setTeamOwner(bool $enabled, array $managedTeams, bool $isServerAdmin = false): void {
		$this->managedTeams = $managedTeams;
		$this->appConfig->method('getAppValueBool')
			->willReturnMap([
				['team_owners_announce', true, $enabled],
				['restrict_to_own_groups', false, false],
			]);
		$this->appConfig->method('getAppValueArray')
			->willReturn(['admin']);
		$this->setUserGroups(['gid1']);
		$this->groupManager->method('isInGroup')
			->willReturn(false);
		$this->groupManager->method('isAdmin')
			->willReturn($isServerAdmin);
	}

	#[DataProvider('dataTeamOwner')]
	public function testCanAnnounceToAsTeamOwner(bool $enabled, array $managedTeams, array $groups, bool $expected, bool $isServerAdmin = false): void {
		$this->setTeamOwner($enabled, $managedTeams, $isServerAdmin);

		self::assertSame($enabled && $managedTeams !== [], $this->manager->canAnnounce());
		self::assertSame($expected, $this->manager->canAnnounceTo($groups));
	}

	#[DataProvider('dataTeamOwner')]
	public function testCanManageAsTeamOwner(bool $enabled, array $managedTeams, array $groups, bool $expected, bool $isServerAdmin = false): void {
		$announcement = $this->mockReactableAnnouncement(true, $groups === [] ? ['everyone'] : $groups);
		$announcement->setUser('other');
		$this->setTeamOwner($enabled, $managedTeams, $isServerAdmin);

		self::assertSame($expected, $this->manager->canManage($announcement));
	}

	public function testCanManageOwnAnnouncementAsTeamOwner(): void {
		$announcement = $this->mockReactableAnnouncement(true, ['team:t2']);
		$announcement->setUser('uid');
		$this->setTeamOwner(true, ['t1' => 'Team One']);

		self::assertTrue($this->manager->canManage($announcement));
	}

	public static function dataGetAnnouncementRestrictedToOwnGroups(): array {
		return [
			'own group' => ['other', ['gid1'], true],
			'foreign group' => ['other', ['gid2'], false],
			'own team' => ['other', ['team:t1'], true],
			'foreign team' => ['other', ['team:t2'], false],
			'group with the id of a team' => ['other', ['team:gid3'], false],
			'own announcement' => ['uid', [], true],
		];
	}

	#[DataProvider('dataGetAnnouncementRestrictedToOwnGroups')]
	public function testGetAnnouncementRestrictedToOwnGroups(string $author, array $groups, bool $visible): void {
		$announcement = $this->mockReactableAnnouncement(true, $groups);
		$announcement->setUser($author);
		$this->appConfig->method('getAppValueBool')
			->willReturn(true);
		$this->setUserGroups(['admin', 'gid1', 'team:gid3']);
		$this->groupManager->method('isInGroup')
			->willReturn(true);

		if (!$visible) {
			$this->expectException(AnnouncementDoesNotExistException::class);
		}
		self::assertSame($announcement, $this->manager->getAnnouncement(23));
	}

	public static function dataCanManage(): array {
		return [
			'not restricted' => [false, 'other', ['everyone'], true],
			'own group' => [true, 'other', ['gid1'], true],
			'everyone' => [true, 'other', ['everyone'], false],
			'also a foreign group' => [true, 'other', ['gid1', 'gid2'], false],
			'own announcement' => [true, 'uid', ['everyone'], true],
		];
	}

	#[DataProvider('dataCanManage')]
	public function testCanManage(bool $restrict, string $author, array $groups, bool $expected): void {
		$announcement = $this->mockReactableAnnouncement(true, $groups);
		$announcement->setUser($author);
		$this->appConfig->method('getAppValueBool')
			->willReturn($restrict);
		$this->setUserGroups(['admin', 'gid1']);
		$this->groupManager->method('isInGroup')
			->willReturn(true);

		self::assertSame($expected, $this->manager->canManage($announcement));
	}

	public function testCanManageNoPoster(): void {
		$this->appConfig->method('getAppValueArray')
			->willReturn(['admin']);
		$this->setUserGroups(['gid1']);
		$this->groupManager->method('isInGroup')
			->willReturn(false);

		self::assertFalse($this->manager->canManage(new Announcement()));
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

	/**
	 * @param list<array> $jobs The arguments of the queued notification jobs
	 */
	protected function queueJobs(array $jobs): void {
		$this->jobList->method('getJobsIterator')
			->with(NotificationQueueJob::class, null, 0)
			->willReturn(array_map(function (array $arguments): IJob {
				$job = $this->createMock(IJob::class);
				$job->method('getArgument')
					->willReturn($arguments);
				return $job;
			}, $jobs));
	}

	public static function dataHasNotifications(): array {
		return [
			'job' => [23, [['id' => 23, 'activities' => false, 'notifications' => true, 'emails' => false]], 0],
			'job for added groups' => [42, [['id' => 42, 'activities' => true, 'notifications' => true, 'emails' => true, 'groups' => ['gid1'], 'excludeGroups' => ['gid2']]], 0],
			'job without notifications' => [72, [['id' => 72, 'activities' => true, 'notifications' => false, 'emails' => true]], 0],
			'job of another announcement' => [72, [['id' => 73, 'activities' => true, 'notifications' => true, 'emails' => true]], 0],
			'notifications' => [128, [], 55],
		];
	}

	#[DataProvider('dataHasNotifications')]
	public function testHasNotifications(int $id, array $jobs, int $numNotifications): void {
		$this->queueJobs($jobs);
		$hasNotificationJob = ($jobs[0]['id'] ?? null) === $id && $jobs[0]['notifications'];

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
		self::assertSame($hasNotificationJob || $numNotifications > 0, $this->manager->hasNotifications($announcement));
	}

	public static function dataRemoveNotifications(): array {
		$other = ['id' => 99, 'activities' => true, 'notifications' => true, 'emails' => true];
		return [
			'only notifications' => [[['id' => 23, 'activities' => false, 'notifications' => true, 'emails' => false], $other], 0, []],
			'job for added groups with emails' => [
				[$other, ['id' => 23, 'activities' => false, 'notifications' => true, 'emails' => true, 'groups' => ['gid1'], 'excludeGroups' => ['gid2']]],
				1,
				[['id' => 23, 'activities' => false, 'notifications' => false, 'emails' => true, 'groups' => ['gid1'], 'excludeGroups' => ['gid2']]],
			],
			'no notifications' => [[['id' => 23, 'activities' => true, 'notifications' => false, 'emails' => true]], null, []],
		];
	}

	#[DataProvider('dataRemoveNotifications')]
	public function testRemoveNotifications(array $jobs, ?int $removed, array $added): void {
		$id = 23;
		$this->queueJobs($jobs);
		$this->jobList->expects($removed === null ? self::never() : self::once())
			->method('remove')
			->with(NotificationQueueJob::class, $jobs[$removed ?? 0]);
		$this->jobList->expects(self::exactly(count($added)))
			->method('add')
			->with(NotificationQueueJob::class, $added[0] ?? null);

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
