<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Tests\Listener;

use OCA\AnnouncementCenter\Listener\GroupDeletedListener;
use OCA\AnnouncementCenter\Model\AnnouncementMapper;
use OCA\AnnouncementCenter\Model\GroupMapper;
use OCA\AnnouncementCenter\Tests\TestCase;
use OCA\Circles\Events\CircleDestroyedEvent;
use OCA\Circles\Model\Circle;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\IGroup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

class GroupDeletedListenerTest extends TestCase {
	protected GroupMapper&MockObject $groupMapper;
	protected AnnouncementMapper&MockObject $announcementMapper;
	protected IAppConfig&MockObject $appConfig;
	protected GroupDeletedListener $listener;

	protected function setUp(): void {
		parent::setUp();

		$this->groupMapper = $this->createMock(GroupMapper::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->announcementMapper = $this->createMock(AnnouncementMapper::class);
		$this->listener = new GroupDeletedListener($this->groupMapper, $this->announcementMapper, $this->appConfig);
	}

	public static function dataHandle(): array {
		return [
			'not an admin group' => [['admin', 'posters'], null, false],
			'one of the admin groups' => [['admin', 'gid1', 'posters'], ['admin', 'posters'], false],
			'only admin group' => [['gid1'], null, true],
		];
	}

	#[DataProvider('dataHandle')]
	public function testHandle(array $adminGroups, ?array $expectedAdminGroups, bool $expectReset): void {
		$group = $this->createMock(IGroup::class);
		$group->method('getGID')->willReturn('gid1');

		$this->groupMapper->expects(self::once())
			->method('deleteForGroup')
			->with('gid1');
		$this->announcementMapper->expects(self::once())
			->method('removeGroupFromScheduled')
			->with('gid1');
		$this->appConfig->method('getAppValueArray')
			->with('admin_groups', ['admin'])
			->willReturn($adminGroups);
		if ($expectedAdminGroups === null) {
			$this->appConfig->expects(self::never())
				->method('setAppValueArray');
		} else {
			$this->appConfig->expects(self::once())
				->method('setAppValueArray')
				->with('admin_groups', $expectedAdminGroups);
		}
		$this->appConfig->expects($expectReset ? self::once() : self::never())
			->method('deleteAppValue')
			->with('admin_groups');

		$this->listener->handle(new GroupDeletedEvent($group));
	}

	public function testHandleDeletedTeam(): void {
		if (!class_exists(CircleDestroyedEvent::class)) {
			self::markTestSkipped('Teams app is not available');
		}
		$circle = $this->createMock(Circle::class);
		$circle->method('getSingleId')->willReturn('t1');
		$event = $this->createMock(CircleDestroyedEvent::class);
		$event->method('getCircle')->willReturn($circle);

		$this->groupMapper->expects(self::once())
			->method('deleteForGroup')
			->with('team:t1');
		$this->announcementMapper->expects(self::once())
			->method('removeGroupFromScheduled')
			->with('team:t1');
		$this->appConfig->method('getAppValueArray')
			->willReturn(['admin']);

		$this->listener->handle($event);
	}
}
