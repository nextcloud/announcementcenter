<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Tests\Dashboard;

use OCA\AnnouncementCenter\Dashboard\Widget;
use OCA\AnnouncementCenter\Manager;
use OCA\AnnouncementCenter\Model\Announcement;
use OCA\AnnouncementCenter\Tests\TestCase;
use OCP\AppFramework\Services\IInitialState;
use OCP\IDateTimeFormatter;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;

class WidgetTest extends TestCase {
	public static function dataLoad(): array {
		return [
			'user' => ['author', 'Author A.'],
			'deleted user' => ['', 'Deleted user'],
		];
	}

	#[DataProvider('dataLoad')]
	public function testLoadOnlyProvidesTheDisplayedData(string $author, string $expectedAuthor): void {
		$announcement = Announcement::fromParams([
			'id' => 7,
			'user' => $author,
			'time' => 1000,
			'subject' => "first line\nsecond line",
			'message' => '<b>message</b>',
			'scheduleTime' => 500,
		]);
		$manager = $this->createMock(Manager::class);
		$manager->method('getAnnouncements')
			->willReturn([$announcement]);
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('getDisplayName')
			->willReturnMap([['author', 'Author A.']]);
		$l = $this->createMock(IL10N::class);
		$l->method('t')
			->willReturnArgument(0);

		$state = null;
		$initialState = $this->createMock(IInitialState::class);
		$initialState->expects(self::once())
			->method('provideLazyInitialState')
			->willReturnCallback(static function (string $key, \Closure $closure) use (&$state): void {
				$state = $closure();
			});

		$widget = new Widget($manager, $userManager, $this->createMock(IURLGenerator::class), $initialState, $this->createMock(IDateTimeFormatter::class), $l);
		$widget->load();

		self::assertSame([[
			'id' => 7,
			'author_id' => $author,
			'author' => $expectedAuthor,
			'time' => 1000,
			'subject' => 'first line second line',
		]], $state);
	}
}
