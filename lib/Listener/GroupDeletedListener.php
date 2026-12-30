<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Listener;

use OCA\AnnouncementCenter\Manager;
use OCA\AnnouncementCenter\Model\AnnouncementMapper;
use OCA\AnnouncementCenter\Model\GroupMapper;
use OCA\Circles\Events\CircleDestroyedEvent;
use OCP\AppFramework\Services\IAppConfig;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Group\Events\GroupDeletedEvent;

/**
 * Removes the access of a deleted group or team, so a new one
 * with the same id does not inherit it
 *
 * @template-implements IEventListener<Event>
 */
class GroupDeletedListener implements IEventListener {
	public function __construct(
		protected GroupMapper $groupMapper,
		protected AnnouncementMapper $announcementMapper,
		protected IAppConfig $appConfig,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if ($event instanceof GroupDeletedEvent) {
			$gid = $event->getGroup()->getGID();
		} elseif ($event instanceof CircleDestroyedEvent) {
			$gid = Manager::TEAM_PREFIX . $event->getCircle()->getSingleId();
		} else {
			return;
		}

		$this->groupMapper->deleteForGroup($gid);
		$this->announcementMapper->removeGroupFromScheduled($gid);

		$adminGroups = $this->appConfig->getAppValueArray('admin_groups', ['admin']);
		$remaining = array_values(array_diff($adminGroups, [$gid]));
		if ($remaining === $adminGroups) {
			return;
		}

		if ($remaining === []) {
			// Fall back to the default instead of leaving nobody that can announce
			$this->appConfig->deleteAppValue('admin_groups');
		} else {
			$this->appConfig->setAppValueArray('admin_groups', $remaining);
		}
	}
}
