<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Tests\Activity;

use OCA\AnnouncementCenter\Activity\Provider;
use OCA\AnnouncementCenter\Manager;
use OCA\AnnouncementCenter\Model\Announcement;
use OCA\AnnouncementCenter\Tests\TestCase;
use OCP\Activity\IEvent;
use OCP\Activity\IManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use PHPUnit\Framework\Attributes\DataProvider;

class ProviderTest extends TestCase {
	public static function dataParseAuthor(): array {
		return [
			'other user' => ['author', 'Author A. announced “subject”', ['type' => 'user', 'id' => 'author', 'name' => 'Author A.']],
			'current user' => ['reader', 'You announced “subject”', null],
			'deleted user' => ['', 'Deleted user announced “subject”', ['type' => 'highlight', 'id' => 'deleted_users', 'name' => 'Deleted user']],
			'deleted after the activity' => ['', 'Deleted user announced “subject”', ['type' => 'highlight', 'id' => 'deleted_users', 'name' => 'Deleted user'], 'author'],
		];
	}

	#[DataProvider('dataParseAuthor')]
	public function testParseAuthor(string $author, string $expectedSubject, ?array $expectedActor, ?string $storedAuthor = null): void {
		$l = $this->createMock(IL10N::class);
		$l->method('t')
			->willReturnCallback(static fn (string $text): string => $text);
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')
			->willReturn($l);
		$activityManager = $this->createMock(IManager::class);
		$activityManager->method('getCurrentUserId')
			->willReturn('reader');
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('getDisplayName')
			->willReturnMap([['author', 'Author A.'], ['reader', 'Reader R.']]);
		$manager = $this->createMock(Manager::class);
		$manager->method('getAnnouncement')
			->with(7)
			->willReturn(Announcement::fromParams(['id' => 7, 'user' => $author, 'subject' => 'subject', 'message' => '']));
		$manager->method('replaceMentions')
			->willReturn('');

		$event = $this->createMock(IEvent::class);
		$event->method('getApp')
			->willReturn('announcementcenter');
		$event->method('getSubject')
			->willReturn('announcementsubject');
		$event->method('getSubjectParameters')
			->willReturn(['author' => $storedAuthor ?? $author, 'announcement' => 7]);
		$event->expects(self::once())
			->method('setParsedSubject')
			->with($expectedSubject)
			->willReturnSelf();
		$event->expects(self::once())
			->method('setRichSubject')
			->with(self::anything(), self::callback(static function (array $parameters) use ($expectedActor): bool {
				self::assertSame($expectedActor, $parameters['actor'] ?? null);
				return true;
			}))
			->willReturnSelf();

		$provider = new Provider($factory, $this->createMock(IURLGenerator::class), $activityManager, $userManager, $manager);
		$provider->parse('en', $event);
	}
}
