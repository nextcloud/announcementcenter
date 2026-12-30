<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Controller;

use OCA\AnnouncementCenter\AppInfo\Application;
use OCA\AnnouncementCenter\Manager;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IAppConfig;
use OCP\AppFramework\Services\IInitialState;
use OCP\Comments\ICommentsManager;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Util;

class PageController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		protected Manager $manager,
		protected ICommentsManager $commentsManager,
		protected IInitialState $initialState,
		protected IAppConfig $appConfig,
		protected IAppManager $appManager,
		protected IGroupManager $groupManager,
		protected IUserSession $userSession,
	) {
		parent::__construct($appName, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/')]
	public function index(int $announcement = 0, string $team = ''): TemplateResponse {
		$this->initialState->provideInitialState(
			'isAdmin',
			$this->manager->canAnnounce()
		);
		$activityEnabled = $this->appManager->isEnabledForUser('activity');
		$notificationsEnabled = $this->appManager->isEnabledForUser('notifications');
		$this->initialState->provideInitialState(
			'activityEnabled',
			$activityEnabled
		);
		$this->initialState->provideInitialState(
			'notificationsEnabled',
			$notificationsEnabled
		);
		$this->initialState->provideInitialState(
			'createActivities',
			$activityEnabled && $this->appConfig->getAppValueBool('create_activities', true)
		);
		$this->initialState->provideInitialState(
			'createNotifications',
			$notificationsEnabled && $this->appConfig->getAppValueBool('create_notifications', true)
		);
		$this->initialState->provideInitialState(
			'sendEmails',
			$this->appConfig->getAppValueBool('send_emails', true)
		);
		$this->initialState->provideInitialState(
			'allowComments',
			$this->appConfig->getAppValueBool('allow_comments', true)
		);
		$this->initialState->provideInitialState(
			'allowReactions',
			$this->appConfig->getAppValueBool('allow_reactions', true)
		);
		$this->initialState->provideInitialState(
			'availableReactions',
			array_values(Manager::REACTIONS)
		);
		$this->initialState->provideInitialState(
			'groupRequired',
			$this->manager->isRestrictedToOwnGroups()
		);
		$this->initialState->provideInitialState(
			'teamsEnabled',
			$this->manager->hasTeamSupport()
		);
		$this->initialState->provideInitialState(
			'team',
			$team
		);
		$this->initialState->provideInitialState(
			'teamName',
			$team !== '' && $this->manager->canAnnounceTo([Manager::TEAM_PREFIX . $team]) ? (string)$this->manager->getGroupDisplayName(Manager::TEAM_PREFIX . $team) : ''
		);
		if (!$this->manager->checkIsAdmin()) {
			$this->initialState->provideInitialState(
				'managedTeams',
				$this->manager->getManagedTeams()
			);
		}
		$this->initialState->provideInitialState(
			'activeId',
			$announcement
		);
		$user = $this->userSession->getUser();
		if ($user !== null && $this->groupManager->isAdmin($user->getUID())) {
			$this->initialState->provideInitialState(
				'adminGroups',
				$this->appConfig->getAppValueArray('admin_groups', ['admin'])
			);
			$this->initialState->provideInitialState(
				'restrictToOwnGroups',
				$this->appConfig->getAppValueBool('restrict_to_own_groups')
			);
			$this->initialState->provideInitialState(
				'teamOwnersAnnounce',
				$this->appConfig->getAppValueBool('team_owners_announce', true)
			);
			$this->initialState->provideInitialState(
				'userGroups',
				$this->groupManager->getUserGroupIds($user)
			);
		}

		$this->commentsManager->load();
		Util::addScript('announcementcenter', 'announcementcenter-main', 'comments');

		return new TemplateResponse(Application::APP_ID, 'main', [
			'app' => Application::APP_ID,
			'id-app-content' => '#app-content-vue',
			'id-app-navigation' => null,
		]);
	}
}
