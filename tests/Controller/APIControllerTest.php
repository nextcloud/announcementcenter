<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Tests\Controller;

use OCA\AnnouncementCenter\AuditLog\Operation;
use OCA\AnnouncementCenter\Controller\APIController;
use OCA\AnnouncementCenter\Manager;
use OCA\AnnouncementCenter\Model\Announcement;
use OCA\AnnouncementCenter\Model\AnnouncementDoesNotExistException;
use OCA\AnnouncementCenter\Model\NotificationType;
use OCA\AnnouncementCenter\Tests\TestCase;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IInitialStateService;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockBuilder;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

/**
 * @package OCA\AnnouncementCenter\Tests\Controller
 */
class APIControllerTest extends TestCase {
	protected IRequest&MockObject $request;
	protected IGroupManager&MockObject $groupManager;
	protected IUserManager&MockObject $userManager;
	protected IL10N&MockObject $l;
	protected Manager&MockObject $manager;
	protected IConfig&MockObject $config;
	protected ITimeFactory&MockObject $timeFactory;
	protected IUserSession&MockObject $userSession;
	protected IInitialStateService&MockObject $initialStateService;
	protected LoggerInterface&MockObject $logger;
	protected NotificationType&MockObject $notificationType;
	protected IEventDispatcher&MockObject $eventDispatcher;
	/** @var list<CriticalActionPerformedEvent> */
	protected array $auditEvents = [];
	/** @var list<CriticalActionPerformedEvent> */
	protected array $deniedEvents = [];

	protected function setUp(): void {
		parent::setUp();

		$this->request = $this->createMock(IRequest::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->l = $this->createMock(IL10N::class);
		$this->manager = $this->createMock(Manager::class);
		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->notificationType = $this->createMock(NotificationType::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->auditEvents = $this->deniedEvents = [];
		$this->eventDispatcher
			->method('dispatchTyped')
			->willReturnCallback(function (object $event): void {
				if ($event instanceof CriticalActionPerformedEvent) {
					if ($event->getLogMessage() === 'Request to %s was denied') {
						$this->deniedEvents[] = $event;
					} else {
						$this->auditEvents[] = $event;
					}
				}
			});

		$this->l
			->method('t')
			->willReturnCallback(fn ($string, $args) => vsprintf($string, $args));
	}

	/**
	 * @param array $methods
	 * @return APIController&MockObject
	 */
	protected function getController(array $methods = []): APIController {
		if (empty($methods)) {
			return new APIController(
				'announcementcenter',
				$this->request,
				$this->groupManager,
				$this->userManager,
				$this->l,
				$this->manager,
				$this->timeFactory,
				$this->userSession,
				$this->notificationType,
				$this->logger,
				$this->eventDispatcher,
			);
		}

		/** @var APIController|MockBuilder $mock */
		$mock = $this->getMockBuilder(APIController::class);
		return $mock->setConstructorArgs([
			'announcementcenter',
			$this->request,
			$this->groupManager,
			$this->userManager,
			$this->l,
			$this->manager,
			$this->timeFactory,
			$this->userSession,
			$this->notificationType,
			$this->logger,
			$this->eventDispatcher,
		])
			->onlyMethods($methods)
			->getMock();
	}

	protected function assertOperation(Operation $operation, CriticalActionPerformedEvent $event): void {
		if (method_exists($event, 'getOperation')) {
			self::assertSame($operation->value, $event->getOperation());
		}
	}

	protected function getUserMock(string $uid, string $displayName): IUser {
		/** @var IUser&MockObject $user */
		$user = $this->createMock(IUser::class);
		$user
			->method('getUID')
			->willReturn($uid);
		$user
			->method('getDisplayName')
			->willReturn($displayName);
		return $user;
	}

	public static function dataDelete(): array {
		return [
			[42, true, Http::STATUS_OK],
			[1337, false, Http::STATUS_FORBIDDEN],
		];
	}

	#[DataProvider('dataDelete')]
	public function testDelete(int $id, bool $isAdmin, int $statusCode): void {
		$this->manager->expects(self::once())
			->method('checkIsAdmin')
			->willReturn($isAdmin);

		if ($isAdmin) {
			$this->manager->expects(self::once())
				->method('getAnnouncement')
				->with($id);
			$this->manager->method('canManage')
				->willReturn(true);
			$this->manager->expects(self::once())
				->method('delete')
				->with($id);
			$this->logger->expects($this->once())
				->method('info');
		} else {
			$this->manager->expects(self::never())
				->method('delete');
		}

		$controller = $this->getController();
		$response = $controller->delete($id);

		self::assertEquals($statusCode, $response->getStatus());
		if ($isAdmin) {
			self::assertCount(1, $this->auditEvents);
			self::assertSame('Announcement %s was deleted', $this->auditEvents[0]->getLogMessage());
			self::assertSame(['announcementId' => $id], $this->auditEvents[0]->getParameters());
			$this->assertOperation(Operation::AnnouncementDeleted, $this->auditEvents[0]);
		} else {
			self::assertSame([], $this->auditEvents);
		}
	}

	public function testRemoveNotifications(): void {
		$this->manager->expects(self::once())
			->method('checkIsAdmin')
			->willReturn(true);
		$this->manager->method('canManage')
			->willReturn(true);
		$this->manager->expects(self::once())
			->method('removeNotifications')
			->with(42);

		$response = $this->getController()->removeNotifications(42);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertCount(1, $this->auditEvents);
		self::assertSame('Notifications of announcement %s were removed', $this->auditEvents[0]->getLogMessage());
		self::assertSame(['announcementId' => 42], $this->auditEvents[0]->getParameters());
		$this->assertOperation(Operation::AnnouncementNotificationsDeleted, $this->auditEvents[0]);
	}

	public function testMarkNotificationRead(): void {
		$this->manager->expects(self::once())
			->method('markNotificationRead')
			->with(42);

		$response = $this->getController()->markNotificationRead(42);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame([], $this->auditEvents);
	}

	public function testRemoveNotificationsNoAdmin(): void {
		$this->manager->expects(self::once())
			->method('checkIsAdmin')
			->willReturn(false);
		$this->manager->expects(self::never())
			->method('removeNotifications');

		$response = $this->getController()->removeNotifications(42);

		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		self::assertSame([], $this->auditEvents);
	}

	public function testDeleteAndRemoveNotificationsNotManageable(): void {
		$this->manager->method('checkIsAdmin')
			->willReturn(true);
		$this->manager->method('canManage')
			->willReturn(false);
		$this->manager->expects(self::never())
			->method('delete');
		$this->manager->expects(self::never())
			->method('removeNotifications');

		self::assertSame(Http::STATUS_FORBIDDEN, $this->getController()->delete(42)->getStatus());
		self::assertSame(Http::STATUS_FORBIDDEN, $this->getController()->removeNotifications(42)->getStatus());
		self::assertSame([], $this->auditEvents);
	}

	public static function dataGetManageDetails(): array {
		return [
			[true],
			[false],
		];
	}

	#[DataProvider('dataGetManageDetails')]
	public function testGetManageDetails(bool $canManage): void {
		$announcement = new Announcement();
		$announcement->setId(7);
		$announcement->setUser('author');
		$announcement->setSubject('subject');
		$announcement->setMessage('message');
		$announcement->setLevel('info');
		$this->manager->method('getAnnouncements')
			->willReturn([$announcement]);
		$this->manager->method('canManage')
			->with($announcement)
			->willReturn($canManage);
		$this->manager->method('getGroups')
			->willReturn(['everyone', 'gid1', 'deleted', 'team:t1', 'team:t2']);
		$this->manager->method('getGroupDisplayName')
			->willReturnMap([['gid1', 'Group One'], ['deleted', null], ['team:t1', 'Team One'], ['team:t2', '']]);

		$data = $this->getController()->get()->getData()[0];

		self::assertSame($canManage ? [
			['id' => 'everyone', 'name' => 'everyone'],
			['id' => 'gid1', 'name' => 'Group One'],
			['id' => 'team:t1', 'name' => 'Team One'],
			['id' => 'team:t2', 'name' => 'Team you are not a member of'],
		] : null, $data['groups']);
		self::assertSame($canManage, array_key_exists('notifications', $data));
		self::assertSame($canManage, array_key_exists('schedule_time', $data));
		self::assertSame('info', $data['level']);
	}

	public function testGetOfTeam(): void {
		$this->manager->expects(self::once())
			->method('getAnnouncements')
			->with(5, 7, 't1')
			->willReturn([]);

		self::assertSame([], $this->getController()->get(5, 't1')->getData());
	}

	public static function dataGetAuthor(): array {
		return [
			'user' => ['author', 'Author A.', 'Author A.'],
			'unknown user' => ['author', null, 'author'],
			'deleted user' => ['', null, 'Deleted user'],
		];
	}

	#[DataProvider('dataGetAuthor')]
	public function testGetAuthor(string $author, ?string $displayName, string $expected): void {
		$announcement = new Announcement();
		$announcement->setId(7);
		$announcement->setUser($author);
		$announcement->setSubject('subject');
		$this->manager->method('getAnnouncements')
			->willReturn([$announcement]);
		$this->userManager->expects($author === '' ? self::never() : self::once())
			->method('getDisplayName')
			->with($author)
			->willReturn($displayName);

		$data = $this->getController()->get()->getData()[0];

		self::assertSame($author, $data['author_id']);
		self::assertSame($expected, $data['author']);
		self::assertNull($data['edit_time']);
		self::assertNull($data['editor_id']);
		self::assertNull($data['editor']);
	}

	public function testRemoveNotificationsInvisibleAnnouncement(): void {
		$this->manager->method('checkIsAdmin')
			->willReturn(true);
		$this->manager->method('getAnnouncement')
			->with(42)
			->willThrowException(new AnnouncementDoesNotExistException());
		$this->manager->expects(self::never())
			->method('removeNotifications');

		$response = $this->getController()->removeNotifications(42);

		self::assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		self::assertSame([], $this->auditEvents);
	}

	public static function dataReact(): array {
		return [
			'added' => [null, Http::STATUS_OK, [['reaction' => '👍', 'count' => 1, 'self' => true]]],
			'invisible announcement' => [new AnnouncementDoesNotExistException(), Http::STATUS_NOT_FOUND, []],
			'unsupported reaction' => [new \InvalidArgumentException('', 1), Http::STATUS_BAD_REQUEST, []],
			'reactions not allowed' => [new \InvalidArgumentException('', 2), Http::STATUS_FORBIDDEN, []],
		];
	}

	#[DataProvider('dataReact')]
	public function testAddReaction(?\Exception $exception, int $statusCode, array $expectedData): void {
		$announcement = new Announcement();
		$react = $this->manager->expects(self::once())
			->method('react')
			->with(42, '👍', true);
		if ($exception) {
			$react->willThrowException($exception);
		} else {
			$react->willReturn($announcement);
		}
		$this->manager->method('getReactions')
			->with($announcement)
			->willReturn($expectedData);

		$response = $this->getController()->addReaction(42, '👍');

		self::assertSame($statusCode, $response->getStatus());
		self::assertSame($expectedData, $response->getData());
	}

	public function testDeleteReaction(): void {
		$announcement = new Announcement();
		$this->manager->expects(self::once())
			->method('react')
			->with(42, '👍', false)
			->willReturn($announcement);
		$this->manager->method('getReactions')
			->with($announcement)
			->willReturn([]);

		$response = $this->getController()->deleteReaction(42, '👍');

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame([], $response->getData());
	}

	public static function dataGetReactionUsers(): array {
		return [
			[null, Http::STATUS_OK, [['id' => 'alice', 'label' => 'Alice A.']]],
			[new AnnouncementDoesNotExistException(), Http::STATUS_NOT_FOUND, []],
			[new \InvalidArgumentException('', 1), Http::STATUS_BAD_REQUEST, []],
			[new \InvalidArgumentException('', 2), Http::STATUS_FORBIDDEN, []],
		];
	}

	#[DataProvider('dataGetReactionUsers')]
	public function testGetReactionUsers(?\Exception $exception, int $statusCode, array $expectedData): void {
		$getUsers = $this->manager->expects(self::once())
			->method('getReactionUsers')
			->with(42, '👍');
		if ($exception) {
			$getUsers->willThrowException($exception);
		} else {
			$getUsers->willReturn($expectedData);
		}

		$response = $this->getController()->getReactionUsers(42, '👍');

		self::assertSame($statusCode, $response->getStatus());
		self::assertSame($expectedData, $response->getData());
	}

	public function testAddLogsAuditEvent(): void {
		$this->manager->method('canAnnounceTo')
			->willReturn(true);
		$this->manager
			->method('checkIsAdmin')
			->willReturn(true);
		$this->userSession
			->method('getUser')
			->willReturn($this->getUserMock('author', 'author'));
		$announcement = new Announcement();
		$announcement->setId(7);
		$announcement->setUser('author');
		$announcement->setSubject('subject');
		$announcement->setMessage('message');
		$this->manager->expects(self::once())
			->method('announce')
			->willReturn($announcement);
		$this->logger->expects(self::once())
			->method('info')
			->with('Announcer author posted announcement #7');

		$this->getController()->add('subject', 'message', ['gid1', 'gid2'], true, true, true, false);

		self::assertCount(1, $this->auditEvents);
		self::assertSame('Announcement %s was created for groups %s', $this->auditEvents[0]->getLogMessage());
		self::assertSame(['announcementId' => 7, 'groups' => 'gid1, gid2'], $this->auditEvents[0]->getParameters());
		$this->assertOperation(Operation::AnnouncementCreated, $this->auditEvents[0]);
	}

	public static function dataUpdate(): array {
		return [
			'updated' => [true, true, true, true, null, Http::STATUS_OK],
			'no poster' => [false, true, true, true, null, Http::STATUS_FORBIDDEN],
			'invisible announcement' => [true, false, true, true, null, Http::STATUS_NOT_FOUND],
			'not manageable' => [true, true, false, true, null, Http::STATUS_FORBIDDEN],
			'foreign group' => [true, true, true, false, null, Http::STATUS_FORBIDDEN],
			'invalid subject' => [true, true, true, true, new \InvalidArgumentException('', 2), Http::STATUS_BAD_REQUEST],
		];
	}

	#[DataProvider('dataUpdate')]
	public function testUpdate(bool $isAdmin, bool $visible, bool $canManage, bool $canAnnounceTo, ?\Exception $exception, int $statusCode): void {
		$announcement = new Announcement();
		$announcement->setId(7);
		$announcement->setUser('author');
		$announcement->setSubject('subject');
		$announcement->setMessage('message');

		$this->manager->method('checkIsAdmin')
			->willReturn($isAdmin);
		if ($visible) {
			$this->manager->method('getAnnouncement')
				->with(7)
				->willReturn($announcement);
		} else {
			$this->manager->method('getAnnouncement')
				->willThrowException(new AnnouncementDoesNotExistException());
		}
		$this->manager->method('canManage')
			->willReturn($canManage);
		$this->manager->method('getGroups')
			->willReturn(['team:t2']);
		$this->manager->method('canAnnounceTo')
			->with(['gid1', 'gid2'], ['team:t2'])
			->willReturn($canAnnounceTo);
		$this->notificationType->method('setNotificationTypes')
			->with(true, false, true)
			->willReturn(5);
		$this->timeFactory->method('getTime')
			->willReturn(2000);

		$isCalled = $isAdmin && $visible && $canManage && $canAnnounceTo;
		$update = $this->manager->expects($isCalled ? self::once() : self::never())
			->method('update')
			->with($announcement, 'new subject', 'new message', ['gid1', 'gid2'], true, false, 5, 2000, 3000, 4000, true, 'warning');
		if ($exception) {
			$update->willThrowException($exception);
		} else {
			$update->willReturnCallback(static function (Announcement $announcement): Announcement {
				$announcement->setSubject('new subject');
				$announcement->setLevel('warning');
				$announcement->setEditTime(2000);
				$announcement->setEditUser('editor');
				return $announcement;
			});
			$this->userManager->method('getDisplayName')
				->willReturnMap([['author', 'Author A.'], ['editor', 'Editor E.']]);
		}

		$response = $this->getController()->update(7, 'new subject', 'new message', ['gid1', 'gid2'], true, false, true, true, 3000, 4000, false, true, 'warning');

		self::assertSame($statusCode, $response->getStatus());
		if ($statusCode !== Http::STATUS_OK) {
			self::assertSame([], $this->auditEvents);
			return;
		}
		self::assertSame(7, $response->getData()['id']);
		self::assertCount(1, $this->auditEvents);
		self::assertSame(2000, $response->getData()['edit_time']);
		self::assertSame('editor', $response->getData()['editor_id']);
		self::assertSame('Editor E.', $response->getData()['editor']);
		self::assertSame(['announcementId' => 7, 'groups' => 'gid1, gid2', 'changed' => 'subject, level', 'notify' => 'yes'], $this->auditEvents[0]->getParameters());
		$this->assertOperation(Operation::AnnouncementUpdated, $this->auditEvents[0]);
	}

	public static function dataAddThrows(): array {
		return [
			['', 2, ['error' => 'The subject is too long or empty']],
			[str_repeat('a', 513), 1, ['error' => 'The subject is too long or empty']],
			['subject', 3, ['error' => 'Too many groups selected']],
			['subject', 4, ['error' => 'The level is invalid']],
			['subject', 5, ['error' => 'A selected group does not exist']],
			['subject', 6, ['error' => 'The publishing time is in the past']],
			['subject', 7, ['error' => 'The deletion time is in the past']],
			['subject', 8, ['error' => 'The deletion time is before the publishing time']],
			['subject', 9, ['error' => 'The message is too long']],
			['subject', 10, ['error' => 'Too many people are mentioned']],
		];
	}

	#[DataProvider('dataAddThrows')]
	public function testAddThrows(string $subject, int $code, array $expectedData): void {
		$this->manager->method('canAnnounceTo')
			->willReturn(true);
		$this->manager->expects(self::once())
			->method('checkIsAdmin')
			->willReturn(true);
		$this->userSession->expects(self::once())
			->method('getUser')
			->willReturn($this->getUserMock('author', 'author'));

		$this->manager->expects(self::once())
			->method('announce')
			->with($subject, '', 'author', self::anything())
			->willThrowException(new \InvalidArgumentException('', $code));

		$controller = $this->getController();

		$response = $controller->add($subject, '', [], true, true, true, true);

		self::assertInstanceOf(DataResponse::class, $response);
		self::assertSame($expectedData, $response->getData());
		self::assertSame([], $this->auditEvents);
	}

	public static function dataDeniedRequestsAreLogged(): array {
		$content = ['subject', '', ['gid1'], true, true, true, true];
		return [
			'add, no poster' => [false, false, false, 'add', $content, 'post an announcement'],
			'add, foreign group' => [true, true, false, 'add', $content, 'post an announcement to groups they are not a member of'],
			'update, no poster' => [false, false, false, 'update', [7, ...$content], 'update announcement 7'],
			'update, not manageable' => [true, false, true, 'update', [7, ...$content], 'update announcement 7'],
			'update, foreign group' => [true, true, false, 'update', [7, ...$content], 'move announcement 7 to groups they are not a member of'],
			'delete, no poster' => [false, false, false, 'delete', [7], 'delete announcement 7'],
			'delete, not manageable' => [true, false, true, 'delete', [7], 'delete announcement 7'],
			'remove notifications, no poster' => [false, false, false, 'removeNotifications', [7], 'remove the notifications of announcement 7'],
			'remove notifications, not manageable' => [true, false, true, 'removeNotifications', [7], 'remove the notifications of announcement 7'],
			'search groups, no poster' => [false, false, false, 'searchGroups', [''], 'search groups'],
		];
	}

	#[DataProvider('dataDeniedRequestsAreLogged')]
	public function testDeniedRequestsAreLogged(bool $isAdmin, bool $canManage, bool $canAnnounceTo, string $method, array $arguments, string $expectedAction): void {
		$this->manager->method('checkIsAdmin')
			->willReturn($isAdmin);
		$this->manager->method('canManage')
			->willReturn($canManage);
		$this->manager->method('canAnnounceTo')
			->willReturn($canAnnounceTo);
		$this->userSession->method('getUser')
			->willReturn($this->getUserMock('alice', 'Alice'));
		$this->logger->expects(self::once())
			->method('info')
			->with('User {user} was denied to {action}', ['user' => 'alice', 'action' => $expectedAction]);

		$response = $this->getController()->$method(...$arguments);

		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		self::assertSame([], $this->auditEvents);
		self::assertCount(1, $this->deniedEvents);
		self::assertSame(['action' => $expectedAction], $this->deniedEvents[0]->getParameters());
		$this->assertOperation(Operation::RequestDenied, $this->deniedEvents[0]);
	}

	public function testAddNoAdmin(): void {
		$this->manager->expects(self::once())
			->method('checkIsAdmin')
			->willReturn(false);

		$this->manager->expects(self::never())
			->method('announce');

		$controller = $this->getController();

		$response = $controller->add('subject', '', [], true, true, true, true);

		self::assertInstanceOf(DataResponse::class, $response);
		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	public function testAddForeignGroup(): void {
		$this->manager->method('checkIsAdmin')
			->willReturn(true);
		$this->manager->expects(self::once())
			->method('canAnnounceTo')
			->with(['gid1'])
			->willReturn(false);
		$this->manager->expects(self::never())
			->method('announce');

		$response = $this->getController()->add('subject', '', ['gid1'], true, true, true, true);

		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		self::assertSame(['error' => 'You can only announce to groups you are a member of'], $response->getData());
		self::assertSame([], $this->auditEvents);
	}

	public static function dataAdd(): array {
		return [
			['subject1', 'message1', 'message1', ['gid1'], true, true, true, false],
			['subject2', 'message2', 'message2', ['gid2'], true, false, true, false],
			['subject3', 'message3', 'message3', ['gid3'], false, true, true, false],
			['subject4', 'message4', 'message4', ['gid4'], false, false, true, false],
			['subject4', 'message4', 'message5', ['gid4'], false, false, true, 0],
		];
	}

	protected function getGroupMock(string $gid): IGroup {
		/** @var IGroup&MockObject $group */
		$group = $this->createMock(IGroup::class);

		$group
			->method('getGID')
			->willReturn($gid);
		$group
			->method('getDisplayName')
			->willReturn($gid . '-displayname');

		return $group;
	}

	public static function dataSearchGroup(): array {
		return [
			[true, 'gid', [], [], Http::STATUS_OK],
			[true, 'gid', ['gid1', 'gid2'], [['id' => 'gid1', 'label' => 'gid1-displayname'], ['id' => 'gid2', 'label' => 'gid2-displayname']], Http::STATUS_OK],
			[false, '', null, ['message' => 'Logged in user must be an announcer'], Http::STATUS_FORBIDDEN],
		];
	}

	#[DataProvider('dataSearchGroup')]
	public function testSearchGroup(bool $isAdmin, string $pattern, ?array $gids, array $expected, int $code): void {
		$groupSearch = null;
		if ($gids !== null) {
			$groupSearch = [];
			foreach ($gids as $gid) {
				$groupSearch[] = $this->getGroupMock($gid);
			}
		}

		$this->manager->expects(self::once())
			->method('checkIsAdmin')
			->willReturn($isAdmin);

		if ($groupSearch !== null) {
			$this->groupManager->expects(self::once())
				->method('search')
				->willReturn($groupSearch);
		} else {
			$this->groupManager->expects(self::never())
				->method('search');
		}

		$controller = $this->getController();
		$response = $controller->searchGroups($pattern);
		self::assertSame($code, $response->getStatus());
		self::assertSame($expected, $response->getData());
	}

	public function testSearchGroupRestrictedToOwnGroups(): void {
		$this->manager->method('checkIsAdmin')
			->willReturn(true);
		$this->manager->method('isRestrictedToOwnGroups')
			->willReturn(true);
		$user = $this->getUserMock('author', 'author');
		$this->userSession->method('getUser')
			->willReturn($user);
		$this->groupManager->expects(self::never())
			->method('search');
		$this->groupManager->method('getUserGroups')
			->with($user)
			->willReturn(['gid1' => $this->getGroupMock('gid1'), 'other' => $this->getGroupMock('other')]);

		$response = $this->getController()->searchGroups('GID');

		self::assertSame([['id' => 'gid1', 'label' => 'gid1-displayname']], $response->getData());
	}
}
