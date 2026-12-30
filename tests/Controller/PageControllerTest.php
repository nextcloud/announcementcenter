<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Tests\Controller;

use OCA\AnnouncementCenter\Controller\PageController;
use OCA\AnnouncementCenter\Manager;
use OCA\AnnouncementCenter\Tests\TestCase;
use OCP\App\IAppManager;
use OCP\AppFramework\Services\IAppConfig;
use OCP\AppFramework\Services\IInitialState;
use OCP\Comments\ICommentsManager;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * @package OCA\AnnouncementCenter\Tests\Controller
 */
class PageControllerTest extends TestCase {
	protected IRequest&MockObject $request;
	protected Manager&MockObject $manager;
	protected ICommentsManager&MockObject $commentsManager;
	protected IInitialState&MockObject $initialState;
	protected IAppConfig&MockObject $appConfig;
	protected IAppManager&MockObject $appManager;
	protected IGroupManager&MockObject $groupManager;
	protected IUserSession&MockObject $userSession;

	protected function setUp(): void {
		parent::setUp();

		$this->request = $this->createMock(IRequest::class);
		$this->manager = $this->createMock(Manager::class);
		$this->commentsManager = $this->createMock(ICommentsManager::class);
		$this->initialState = $this->createMock(IInitialState::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->appManager = $this->createMock(IAppManager::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->userSession = $this->createMock(IUserSession::class);
	}

	protected function getController(): PageController {
		return new PageController(
			'announcementcenter',
			$this->request,
			$this->manager,
			$this->commentsManager,
			$this->initialState,
			$this->appConfig,
			$this->appManager,
			$this->groupManager,
			$this->userSession,
		);
	}

	public static function dataIndex(): array {
		return [
			[true, true, true, true, true, false, false, false, false, false, false, true],
			[false, true, true, false, false, true, true, true, true, true, true, true],
			[false, true, true, false, false, false, false, true, true, true, true, false],
			[true, false, true, true, false, true, true, true, true, true, true, false],
			[true, true, false, true, true, true, false, true, true, true, true, false],
		];
	}

	#[DataProvider('dataIndex')]
	public function testIndex(bool $isAdmin, bool $activityEnabled, bool $notificationsEnabled, bool $createActivitiesConfig, bool $createActivities, bool $createNotificationsConfig, bool $createNotifications, bool $sendEmailsConfig, bool $sendEmails, bool $allowCommentsConfig, bool $allowComments, bool $isServerAdmin): void {
		$this->manager->method('checkIsAdmin')
			->willReturn($isAdmin);
		$this->manager->method('canAnnounce')
			->willReturn($isAdmin);
		$this->manager->method('getManagedTeams')
			->willReturn([]);
		$this->manager->method('isRestrictedToOwnGroups')
			->willReturn(!$isServerAdmin);
		$this->appConfig->method('getAppValueBool')
			->willReturnMap([
				['create_activities', true, $createActivitiesConfig],
				['create_notifications', true, $createNotificationsConfig],
				['send_emails', true, $sendEmailsConfig],
				['allow_comments', true, $allowCommentsConfig],
				['allow_reactions', true, !$allowCommentsConfig],
				['restrict_to_own_groups', false, true],
				['team_owners_announce', true, false],
			]);

		$this->appManager->method('isEnabledForUser')
			->willReturnMap([
				['activity', null, $activityEnabled],
				['notifications', null, $notificationsEnabled],
			]);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')
			->willReturn('user');
		$this->userSession->method('getUser')
			->willReturn($user);
		$this->groupManager->method('getUserGroupIds')
			->with($user)
			->willReturn(['admin']);
		$this->groupManager->method('isAdmin')
			->with('user')
			->willReturn($isServerAdmin);
		$this->appConfig->method('getAppValueArray')
			->with('admin_groups', ['admin'])
			->willReturn(['admin', 'editors']);

		$calls = [
			['isAdmin', $isAdmin],
			['activityEnabled', $activityEnabled],
			['notificationsEnabled', $notificationsEnabled],
			['createActivities', $createActivities],
			['createNotifications', $createNotifications],
			['sendEmails', $sendEmails],
			['allowComments', $allowComments],
			['allowReactions', !$allowComments],
			['availableReactions', ['👍', '👎', '😄', '🎉', '😕', '❤️', '🚀', '👀']],
			['groupRequired', !$isServerAdmin],
			['teamsEnabled', false],
			['team', ''],
			['teamName', ''],
		];
		if (!$isAdmin) {
			$calls[] = ['managedTeams', []];
		}
		$calls[] = ['activeId', 0];
		if ($isServerAdmin) {
			$calls[] = ['adminGroups', ['admin', 'editors']];
			$calls[] = ['restrictToOwnGroups', true];
			$calls[] = ['teamOwnersAnnounce', false];
			$calls[] = ['userGroups', ['admin']];
		}
		$this->initialState->method('provideInitialState')
			->willReturnCallback(function () use (&$calls): void {
				$expected = array_shift($calls);
				$this->assertEquals($expected, func_get_args());
			});

		$controller = $this->getController();
		$response = $controller->index();

		self::assertSame([], $calls);
		self::assertSame('user', $response->getRenderAs());
		self::assertSame('main', $response->getTemplateName());
	}

	public static function dataIndexOfTeam(): array {
		return [
			'can announce to the team' => [true, 'Team One'],
			'can not announce to the team' => [false, ''],
		];
	}

	#[DataProvider('dataIndexOfTeam')]
	public function testIndexOfTeam(bool $canAnnounceTo, string $teamName): void {
		$this->manager->method('canAnnounceTo')
			->with(['team:t1'])
			->willReturn($canAnnounceTo);
		$this->manager->method('getGroupDisplayName')
			->with('team:t1')
			->willReturn('Team One');
		$this->manager->method('getManagedTeams')
			->willReturn([['id' => 'team:t1', 'label' => 'Team One']]);
		$states = [];
		$this->initialState->method('provideInitialState')
			->willReturnCallback(static function (string $key, mixed $value) use (&$states): void {
				$states[$key] = $value;
			});

		$this->getController()->index(0, 't1');

		self::assertSame('t1', $states['team']);
		self::assertSame($teamName, $states['teamName']);
		self::assertSame([['id' => 'team:t1', 'label' => 'Team One']], $states['managedTeams']);
	}

	public function testIndexDoesNotMarkNotificationAsRead(): void {
		$this->manager->expects(self::never())
			->method('markNotificationRead');

		$this->getController()->index(42);
	}
}
