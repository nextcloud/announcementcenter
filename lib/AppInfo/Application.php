<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\AppInfo;

use OCA\AnnouncementCenter\Dashboard\Widget;
use OCA\AnnouncementCenter\Listener\BeforeTemplateRenderedListener;
use OCA\AnnouncementCenter\Listener\CommentsEntityListener;
use OCA\AnnouncementCenter\Listener\GroupDeletedListener;
use OCA\AnnouncementCenter\Listener\RenderReferenceListener;
use OCA\AnnouncementCenter\Listener\UserDeletedListener;
use OCA\AnnouncementCenter\Notification\Notifier;
use OCA\AnnouncementCenter\Reference\TeamReferenceProvider;
use OCA\AnnouncementCenter\Team\TeamResourceProvider;
use OCA\Circles\Events\CircleDestroyedEvent;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\Collaboration\Reference\RenderReferenceEvent;
use OCP\Comments\CommentsEntityEvent;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\Teams\ITeamOwnedResourceProvider;
use OCP\User\Events\UserDeletedEvent;

class Application extends App implements IBootstrap {
	public const APP_ID = 'announcementcenter';

	public function __construct() {
		parent::__construct(self::APP_ID);
	}

	#[\Override]
	public function register(IRegistrationContext $context): void {
		$context->registerDashboardWidget(Widget::class);
		$context->registerEventListener(BeforeTemplateRenderedEvent::class, BeforeTemplateRenderedListener::class);
		$context->registerEventListener(CommentsEntityEvent::class, CommentsEntityListener::class);
		$context->registerEventListener(GroupDeletedEvent::class, GroupDeletedListener::class);
		$context->registerEventListener(CircleDestroyedEvent::class, GroupDeletedListener::class);
		$context->registerEventListener(UserDeletedEvent::class, UserDeletedListener::class);
		$context->registerNotifierService(Notifier::class);
		$context->registerReferenceProvider(TeamReferenceProvider::class);
		$context->registerEventListener(RenderReferenceEvent::class, RenderReferenceListener::class);
		// Team owned resources need Nextcloud 36
		if (interface_exists(ITeamOwnedResourceProvider::class)) {
			$context->registerTeamResourceProvider(TeamResourceProvider::class);
		}
	}

	#[\Override]
	public function boot(IBootContext $context): void {
	}
}
