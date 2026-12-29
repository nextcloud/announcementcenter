<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Tests\Listener;

use OCA\AnnouncementCenter\Listener\BeforeTemplateRenderedListener;
use OCA\AnnouncementCenter\Manager;
use OCA\AnnouncementCenter\Tests\TestCase;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\INavigationManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;

class BeforeTemplateRenderedListenerTest extends TestCase {
	protected IUserSession&MockObject $userSession;
	protected Manager&MockObject $manager;
	protected INavigationManager&MockObject $navigationManager;
	protected BeforeTemplateRenderedListener $listener;

	protected function setUp(): void {
		parent::setUp();

		$this->userSession = $this->createMock(IUserSession::class);
		$this->manager = $this->createMock(Manager::class);
		$this->navigationManager = $this->createMock(INavigationManager::class);
		$this->listener = new BeforeTemplateRenderedListener(
			$this->userSession,
			$this->manager,
			$this->navigationManager,
		);
	}

	public function testSetsUnreadCounter(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$this->userSession->method('getUser')->willReturn($user);

		$this->manager->method('getUnreadCount')->with('alice')->willReturn(3);

		$this->navigationManager->expects($this->once())
			->method('setUnreadCounter')
			->with('announcementcenter', 3);

		$this->listener->handle(new BeforeTemplateRenderedEvent(true, $this->createMock(TemplateResponse::class)));
	}

	public function testNoUnreadCounterForGuests(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$this->navigationManager->expects($this->never())->method('setUnreadCounter');

		$this->listener->handle(new BeforeTemplateRenderedEvent(false, $this->createMock(TemplateResponse::class)));
	}
}
