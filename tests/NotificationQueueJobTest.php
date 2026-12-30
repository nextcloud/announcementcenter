<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2015-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Tests;

use OCA\AnnouncementCenter\Activity\Setting;
use OCA\AnnouncementCenter\Manager;
use OCA\AnnouncementCenter\Model\Announcement;
use OCA\AnnouncementCenter\Model\AnnouncementDoesNotExistException;
use OCA\AnnouncementCenter\NotificationQueueJob;
use OCP\Activity\IEvent;
use OCP\Activity\IManager as IActivityManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Mail\IEMailTemplate;
use OCP\Mail\IEmailValidator;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use OCP\Notification\IManager as INotificationManager;
use OCP\Notification\INotification;
use OCP\Teams\ITeamManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

#[\PHPUnit\Framework\Attributes\Group('DB')]
class NotificationQueueJobTest extends TestCase {
	protected ITimeFactory&MockObject $time;
	protected IUserManager&MockObject $userManager;
	protected IGroupManager&MockObject $groupManager;
	protected IActivityManager&MockObject $activityManager;
	protected INotificationManager&MockObject $notificationManager;
	protected IMailer&MockObject $mailer;
	protected LoggerInterface&MockObject $logger;
	protected Manager&MockObject $manager;
	protected IAppConfig&MockObject $appConfig;
	protected IEmailValidator&MockObject $emailValidator;
	protected IURLGenerator&MockObject $urlGenerator;
	protected IL10N&MockObject $l10n;
	protected Setting&MockObject $setting;
	protected ITeamManager&MockObject $teamManager;

	protected function setUp(): void {
		parent::setUp();

		$this->time = $this->createMock(ITimeFactory::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->activityManager = $this->createMock(IActivityManager::class);
		$this->notificationManager = $this->createMock(INotificationManager::class);
		$this->mailer = $this->createMock(IMailer::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->manager = $this->createMock(Manager::class);
		$this->manager->method('replaceMentions')->willReturnArgument(1);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->emailValidator = $this->createMock(IEmailValidator::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->method('t')->willReturnArgument(0);
		$this->setting = $this->createMock(Setting::class);
		$this->teamManager = $this->createMock(ITeamManager::class);
	}

	protected function getJob(array $methods = []) {
		if (empty($methods)) {
			return new NotificationQueueJob(
				$this->time,
				$this->userManager,
				$this->groupManager,
				$this->activityManager,
				$this->notificationManager,
				$this->mailer,
				$this->logger,
				$this->manager,
				$this->appConfig,
				$this->emailValidator,
				$this->urlGenerator,
				$this->l10n,
				$this->setting,
				$this->teamManager,
			);
		}

		return $this->getMockBuilder(NotificationQueueJob::class)
			->setConstructorArgs([
				$this->time,
				$this->userManager,
				$this->groupManager,
				$this->activityManager,
				$this->notificationManager,
				$this->mailer,
				$this->logger,
				$this->manager,
				$this->appConfig,
				$this->emailValidator,
				$this->urlGenerator,
				$this->l10n,
				$this->setting,
				$this->teamManager,
			])
			->onlyMethods($methods)
			->getMock();
	}

	public function testRunThrows(): void {
		$job = $this->getJob(['createPublicity']);

		$this->manager->expects(self::once())
			->method('getAnnouncement')
			->with(23, true)
			->willThrowException(new AnnouncementDoesNotExistException());

		$job->expects(self::never())
			->method('createPublicity');

		self::invokePrivate($job, 'run', [[
			'id' => 23,
			'activities' => true,
			'notifications' => true,
		]]);
	}

	public static function dataRun(): array {
		return [
			[23, true, false],
			[42, false, true],
			[72, true, true],
		];
	}

	#[DataProvider('dataRun')]
	public function testRun(int $id, bool $activities, bool $notifications): void {
		$job = $this->getJob(['createPublicity']);

		$this->appConfig->method('getValueString')
			->with('guests', 'whitelist', '')
			->willReturn('');

		$announcement = $this->createMock(Announcement::class);

		$this->manager->expects(self::once())
			->method('getAnnouncement')
			->with($id, true)
			->willReturn($announcement);

		$job->expects(self::once())
			->method('createPublicity')
			->with($announcement, [
				'id' => $id,
				'activities' => $activities,
				'notifications' => $notifications,
			]);

		self::invokePrivate($job, 'run', [[
			'id' => $id,
			'activities' => $activities,
			'notifications' => $notifications,
		]]);
	}

	/**
	 * @return IUser&MockObject
	 */
	protected function getUserMock(string $uid, string $displayName, bool $loggedIn = true) {
		$user = $this->createMock(IUser::class);
		$user
			->method('getUID')
			->willReturn($uid);
		$user
			->method('getDisplayName')
			->willReturn($displayName);
		$user
			->method('getLastLogin')
			->willReturn($loggedIn ? 1234 : 0);
		$user
			->method('getEMailAddress')
			->willReturn($uid . '@example.org');
		$user
			->method('isEnabled')
			->willReturn(!str_starts_with($uid, 'disabled-'));
		return $user;
	}

	/**
	 * @param IUser[] $users
	 * @return MockObject
	 */
	protected function getGroupMock(array $users) {
		$group = $this->createMock(IGroup::class);
		$group
			->method('getUsers')
			->willReturn($users);
		return $group;
	}

	public static function dataCreatePublicity(): array {
		return [
			[['everyone'], true, [
				'activities' => true,
				'notifications' => false,
				'emails' => true,
			]],
			[['gid1', 'gid2'], false, [
				'activities' => false,
				'notifications' => true,
				'emails' => false,
			]],
		];
	}

	#[DataProvider('dataCreatePublicity')]
	public function testCreatePublicity(array $groups, bool $everyone, array $publicity): void {
		$event = $this->createMock(IEvent::class);
		$event->expects(self::once())
			->method('setApp')
			->with('announcementcenter')
			->willReturnSelf();
		$event->expects(self::once())
			->method('setType')
			->with('announcementcenter')
			->willReturnSelf();
		$event->expects(self::once())
			->method('setAuthor')
			->with('author')
			->willReturnSelf();
		$event->expects(self::once())
			->method('setTimestamp')
			->with(1337)
			->willReturnSelf();
		$event->expects(self::once())
			->method('setSubject')
			->with('announcementsubject', ['author' => 'author', 'announcement' => 10])
			->willReturnSelf();
		$event->expects(self::once())
			->method('setMessage')
			->with('announcementmessage', [])
			->willReturnSelf();
		$event->expects(self::once())
			->method('setObject')
			->with('announcement', 10)
			->willReturnSelf();

		$notification = $this->createMock(INotification::class);
		$notification->expects(self::once())
			->method('setApp')
			->with('announcementcenter')
			->willReturnSelf();
		$dateTime = new \DateTime();
		$dateTime->setTimestamp(1337);
		$notification->expects(self::once())
			->method('setDateTime')
			->with($dateTime)
			->willReturnSelf();
		$notification->expects(self::once())
			->method('setSubject')
			->with('announced', ['author'])
			->willReturnSelf();
		$notification->expects(self::once())
			->method('setObject')
			->with('announcement', 10)
			->willReturnSelf();

		$template = $this->createMock(IEMailTemplate::class);
		$template->expects(self::once())
			->method('setSubject')
			->with('first line second line')
			->willReturnSelf();
		$template->expects(self::once())
			->method('addHeader')
			->willReturnSelf();
		$template->expects(self::once())
			->method('addHeading')
			->with('first line second line')
			->willReturnSelf();
		$template->expects(self::once())
			->method('addBodyText')
			->with('message', 'message');
		$this->urlGenerator->method('linkToRouteAbsolute')
			->with('announcementcenter.page.index', ['announcement' => 10])
			->willReturn('https://cloud.example/announcement/10');
		$template->expects(self::once())
			->method('addBodyButton')
			->with('Read announcement', 'https://cloud.example/announcement/10');
		$template->expects(self::once())
			->method('addFooter')
			->willReturnSelf();

		$email = $this->createMock(IMessage::class);
		$email->expects(self::once())
			->method('useTemplate')
			->with($template)
			->willReturnSelf();

		$job = $this->getJob([
			'createPublicityEveryone',
			'createPublicityGroups',
		]);

		if ($everyone) {
			$job->expects(self::once())
				->method('createPublicityEveryone')
				->with('author', $event, $notification, $email, $publicity);
		} else {
			$job->expects(self::once())
				->method('createPublicityGroups')
				->with('author', $event, $notification, $email, $groups, $publicity);
		}

		$this->activityManager->expects(self::once())
			->method('generateEvent')
			->willReturn($event);
		$this->notificationManager->expects(self::once())
			->method('createNotification')
			->willReturn($notification);
		$this->mailer->expects(self::once())
			->method('createEMailTemplate')
			->willReturn($template);
		$this->mailer->expects(self::once())
			->method('createMessage')
			->willReturn($email);
		$this->time->method('getDateTime')
			->willReturn(new \DateTime());

		$announcement = Announcement::fromParams([
			'id' => 10,
			'user' => 'author',
			'time' => 1337,
			'subject' => "first line\nsecond line",
			'message' => 'message',
			'plainMessage' => 'message',
		]);

		$this->manager->expects(self::once())
			->method('getGroups')
			->willReturn($groups);

		self::invokePrivate($job, 'createPublicity', [$announcement, $publicity, $email]);
	}

	public static function dataCreatePublicityAddedGroups(): array {
		return [
			'added group' => [['new']],
			'changed to everyone' => [['everyone']],
		];
	}

	#[DataProvider('dataCreatePublicityAddedGroups')]
	public function testCreatePublicityAddedGroups(array $groups): void {
		$users = [
			$this->getUserMock('u1', 'User One'),
			$this->getUserMock('u2', 'User Two'),
			$this->getUserMock('u3', 'User Three'),
		];
		$this->groupManager->method('get')
			->willReturnMap([
				['old', $this->getGroupMock([$users[0], $users[1]])],
				['new', $this->getGroupMock([$users[1], $users[2]])],
			]);
		$this->userManager->method('callForSeenUsers')
			->willReturnCallback(static function (\Closure $callback) use ($users): void {
				array_map($callback, $users);
			});
		$this->time->method('getDateTime')
			->willReturn(new \DateTime());
		$this->manager->expects(self::never())
			->method('getGroups');

		$notification = $this->createMock(INotification::class);
		$notification->method(self::anything())->willReturnSelf();
		$notification->expects(self::once())
			->method('setUser')
			->with('u3')
			->willReturnSelf();
		$this->notificationManager->method('createNotification')
			->willReturn($notification);
		$this->notificationManager->expects(self::once())
			->method('notify');
		$this->notificationManager->expects(self::once())
			->method('defer');
		$this->notificationManager->expects(self::once())
			->method('flush');
		$this->activityManager->expects(self::once())
			->method('bulkPublish')
			->with(self::anything(), ['u3'], $this->setting);

		$announcement = Announcement::fromParams([
			'id' => 10,
			'user' => 'author',
			'time' => 1337,
			'subject' => 'subject',
			'message' => 'message',
			'plainMessage' => 'message',
		]);

		self::invokePrivate($this->getJob(), 'createPublicity', [$announcement, [
			'activities' => true,
			'notifications' => true,
			'emails' => false,
			'groups' => $groups,
			'excludeGroups' => ['old'],
		]]);
	}

	public function testSetMailBodyGroupsLinesIntoParagraphs(): void {
		$calls = [];
		$template = $this->createMock(IEMailTemplate::class);
		$template->method('addBodyText')
			->willReturnCallback(function (string $text, $plainText) use (&$calls): void {
				$calls[] = ['text', $text, $plainText];
			});
		$template->method('addBodyListItem')
			->willReturnCallback(function (string $text) use (&$calls): void {
				$calls[] = ['item', $text];
			});

		$message = "Line <one>\nline two\n\n\nIntro:\n* first\n- second\nOutro";
		self::invokePrivate($this->getJob(), 'setMailBody', [$template, $message]);

		self::assertSame([
			['text', "Line &lt;one&gt;<br />\nline two", "Line <one>\nline two"],
			['text', 'Intro:', 'Intro:'],
			['item', 'first'],
			['item', 'second'],
			['text', 'Outro', 'Outro'],
		], $calls);
	}

	public static function dataCreatePublicityEveryoneAndGroup(): array {
		return [
			[[
				'activities' => true,
				'notifications' => false,
				'emails' => true,
			], true, false, true],
			[[
				'activities' => false,
				'notifications' => true,
				'emails' => false,
			], false, true, false],
		];
	}

	#[DataProvider('dataCreatePublicityEveryoneAndGroup')]
	public function testCreatePublicityEveryone(array $publicity, bool $activities, bool $notifications, bool $emails): void {
		$event = $this->createMock(IEvent::class);

		$notification = $this->createMock(INotification::class);
		$notification->expects($notifications ? self::exactly(3) : self::never())
			->method('setUser')
			->willReturnSelf();

		$email = $this->createMock(IMessage::class);
		$email->expects($emails ? self::exactly(3) : self::never())
			->method('setTo')
			->willReturnSelf();

		$this->emailValidator->expects(self::any())
			->method('isValid')
			->willReturn(true);

		$job = $this->getJob();
		$this->userManager->expects(self::once())
			->method('callForSeenUsers')
			->with(self::anything())
			->willReturnCallback(function ($callback): void {
				$users = [
					$this->getUserMock('author', 'User One'),
					$this->getUserMock('u2', 'User Two'),
					$this->getUserMock('disabled-u3', 'User Three (disabled)'),
					$this->getUserMock('u4', 'User Four'),
					$this->getUserMock('u5', 'User Five'),
				];
				foreach ($users as $user) {
					$callback($user);
				}
			})
		;

		$this->activityManager->expects($activities ? self::once() : self::never())
			->method('bulkPublish')
			->with($event, ['author', 'u2', 'u4', 'u5'], $this->setting);
		$this->notificationManager->expects($notifications ? self::exactly(3) : self::never())
			->method('notify');
		$this->mailer->expects($emails ? self::exactly(3) : self::never())
			->method('send');

		self::invokePrivate($job, 'createPublicityEveryone', ['author', $event, $notification, $email, $publicity]);
		self::invokePrivate($job, 'flushActivities', [$event]);
	}

	public function testActivitiesAndNotificationsAreSentInChunks(): void {
		$users = array_fill(0, 2 * NotificationQueueJob::CHUNK_SIZE + 1, $this->getUserMock('u1', 'User One'));
		$this->userManager->method('callForSeenUsers')
			->willReturnCallback(static function (\Closure $callback) use ($users): void {
				array_map($callback, $users);
			});
		$event = $this->createMock(IEvent::class);

		$chunks = [];
		$this->activityManager->method('bulkPublish')
			->willReturnCallback(static function (IEvent $event, array $userIds) use (&$chunks): void {
				$chunks[] = count($userIds);
			});
		$this->notificationManager->expects(self::exactly(count($users)))
			->method('notify');
		$this->notificationManager->expects(self::exactly(2))
			->method('flush');
		$this->notificationManager->expects(self::exactly(2))
			->method('defer');

		$job = $this->getJob();
		self::invokePrivate($job, 'createPublicityEveryone', ['author', $event, $this->createMock(INotification::class), $this->createMock(IMessage::class), [
			'activities' => true,
			'notifications' => true,
		]]);
		self::assertSame([500, 500], $chunks);
		self::invokePrivate($job, 'flushActivities', [$event]);
		self::assertSame([500, 500, 1], $chunks);
	}

	#[DataProvider('dataCreatePublicityEveryoneAndGroup')]
	public function testCreatePublicityGroups(array $publicity, bool $activities, bool $notifications, bool $emails): void {
		$event = $this->createMock(IEvent::class);

		$notification = $this->createMock(INotification::class);
		$notification->expects($notifications ? self::exactly(3) : self::never())
			->method('setUser')
			->willReturnSelf();

		$email = $this->createMock(IMessage::class);
		$email->expects($emails ? self::exactly(3) : self::never())
			->method('setTo')
			->willReturnSelf();

		$this->emailValidator->method('isValid')
			->willReturn(true);

		$job = $this->getJob();
		$this->groupManager->expects(self::exactly(4))
			->method('get')
			->willReturnMap([
				['gid0', null],
				['gid1', $this->getGroupMock([])],
				['gid2', $this->getGroupMock([
					$this->getUserMock('author', 'User One'),
					$this->getUserMock('u2', 'User Two'),
					$this->getUserMock('u3', 'User Three'),
					$this->getUserMock('disabled-u6', 'User Six (disabled)'),
				])],
				['gid3', $this->getGroupMock([
					$this->getUserMock('u3', 'User Three'),
					$this->getUserMock('u4', 'User Four', false),
					$this->getUserMock('u5', 'User Five'),
				])],
			]);

		$this->activityManager->expects($activities ? self::once() : self::never())
			->method('bulkPublish')
			->with($event, ['author', 'u2', 'u3', 'u5'], $this->setting);
		$this->notificationManager->expects($notifications ? self::exactly(3) : self::never())
			->method('notify');

		self::invokePrivate($job, 'createPublicityGroups', ['author', $event, $notification, $email, ['gid0', 'gid1', 'gid2', 'gid3'], $publicity]);
		self::invokePrivate($job, 'flushActivities', [$event]);
	}

	public function testCreatePublicityTeam(): void {
		if (!method_exists(ITeamManager::class, 'getLocalMembersOfTeam')) {
			self::markTestSkipped('Teams can only be announced to with Nextcloud 36');
		}
		$event = $this->createMock(IEvent::class);
		$this->manager->method('hasTeamSupport')
			->willReturn(true);
		$this->manager->method('getTeamId')
			->willReturnMap([['team:t1', 't1'], ['gid1', null]]);
		$this->teamManager->method('getLocalMembersOfTeam')
			->with('t1', null)
			->willReturn([$this->getUserMock('u1', 'User One'), $this->getUserMock('u2', 'User Two')]);
		$this->groupManager->method('get')
			->with('gid1')
			->willReturn($this->getGroupMock([$this->getUserMock('u2', 'User Two'), $this->getUserMock('u3', 'User Three')]));

		$this->activityManager->expects(self::once())
			->method('bulkPublish')
			->with($event, ['u1', 'u2', 'u3'], $this->setting);

		$job = $this->getJob();
		self::invokePrivate($job, 'createPublicityGroups', ['author', $event, $this->createMock(INotification::class), $this->createMock(IMessage::class), ['team:t1', 'gid1'], ['activities' => true]]);
		self::invokePrivate($job, 'flushActivities', [$event]);
	}

	public function testCreatePublicityGroupsSkipsInvalidEmail(): void {
		$event = $this->createMock(IEvent::class);
		$notification = $this->createMock(INotification::class);

		$this->emailValidator->method('isValid')
			->willReturnCallback(static fn (string $address): bool => $address !== 'u2@example.org');

		$email = $this->createMock(IMessage::class);
		$email->expects(self::once())
			->method('setTo')
			->with(['u3@example.org'])
			->willReturnSelf();
		$this->mailer->expects(self::once())
			->method('send');
		$this->logger->expects(self::once())
			->method('warning')
			->with('User has no valid email address: u2');

		$this->groupManager->method('get')
			->with('gid1')
			->willReturn($this->getGroupMock([
				$this->getUserMock('author', 'User One'),
				$this->getUserMock('u2', 'User Two'),
				$this->getUserMock('u3', 'User Three'),
			]));

		$job = $this->getJob();
		self::invokePrivate($job, 'createPublicityGroups', ['author', $event, $notification, $email, ['gid1'], [
			'activities' => false,
			'notifications' => false,
			'emails' => true,
		]]);
	}

	public function testFailedMailIsLoggedWithTheUserId(): void {
		$this->emailValidator->method('isValid')
			->willReturn(true);
		$exception = new \RuntimeException('Could not deliver to u2@example.org');
		$this->mailer->method('send')
			->willThrowException($exception);
		$this->logger->expects(self::once())
			->method('error')
			->with('Failed to send announcement mail to user u2', ['exception' => $exception]);
		$this->groupManager->method('get')
			->willReturn($this->getGroupMock([$this->getUserMock('u2', 'User Two')]));
		$email = $this->createMock(IMessage::class);
		$email->method('setTo')->willReturnSelf();

		self::invokePrivate($this->getJob(), 'createPublicityGroups', ['author', $this->createMock(IEvent::class), $this->createMock(INotification::class), $email, ['gid1'], [
			'emails' => true,
		]]);
	}
}
