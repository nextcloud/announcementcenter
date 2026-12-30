<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Tests\Reference;

use OCA\AnnouncementCenter\Manager;
use OCA\AnnouncementCenter\Reference\TeamReferenceProvider;
use OCA\AnnouncementCenter\Tests\TestCase;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

class TeamReferenceProviderTest extends TestCase {
	protected Manager&MockObject $manager;
	protected IUserSession&MockObject $userSession;
	protected TeamReferenceProvider $provider;

	protected function setUp(): void {
		parent::setUp();

		$this->manager = $this->createMock(Manager::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('getAbsoluteURL')
			->willReturnCallback(static fn (string $url): string => 'https://cloud.example' . $url);
		$this->provider = new TeamReferenceProvider($urlGenerator, $this->manager, $l, $this->userSession);
	}

	protected function setUser(?string $userId): void {
		$user = null;
		if ($userId !== null) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($userId);
		}
		$this->userSession->method('getUser')->willReturn($user);
	}

	public static function dataMatchReference(): array {
		return [
			'pretty url' => ['https://cloud.example/apps/announcementcenter/?team=t1', true],
			'index.php' => ['https://cloud.example/index.php/apps/announcementcenter/?team=t1', true],
			'no trailing slash' => ['https://cloud.example/apps/announcementcenter?announcement=7&team=t1', true],
			'no team' => ['https://cloud.example/apps/announcementcenter/?announcement=7', false],
			'empty team' => ['https://cloud.example/apps/announcementcenter/?team=', false],
			'team list' => ['https://cloud.example/apps/announcementcenter/?team[]=t1', false],
			'other app' => ['https://cloud.example/apps/announcementcenter2/?team=t1', false],
			'other server' => ['https://other.example/apps/announcementcenter/?team=t1', false],
		];
	}

	#[DataProvider('dataMatchReference')]
	public function testMatchReference(string $referenceText, bool $expected): void {
		self::assertSame($expected, $this->provider->matchReference($referenceText));
		if (!$expected) {
			self::assertNull($this->provider->resolveReference($referenceText));
		}
	}

	public function testResolveReferenceForMember(): void {
		$this->setUser('uid');
		$this->manager->method('isTeamMember')
			->with('t1', 'uid')
			->willReturn(true);
		$this->manager->method('getGroupDisplayName')
			->with('team:t1')
			->willReturn('Team One');

		$reference = $this->provider->resolveReference('https://cloud.example/apps/announcementcenter/?team=t1');

		self::assertTrue($reference->getAccessible());
		self::assertSame('Announcements', $reference->getTitle());
		self::assertSame('Team One', $reference->getDescription());
		self::assertSame('announcementcenter_team', $reference->getRichObjectType());
		self::assertSame('t1', $reference->getRichObject()['id']);
		self::assertSame(array_values(Manager::REACTIONS), $reference->getRichObject()['reactions']);
	}

	public static function dataResolveReferenceNotAccessible(): array {
		return [
			'not a member' => ['uid', false],
			'not logged in' => [null, false],
			'team not shown to the member' => ['uid', true],
		];
	}

	#[DataProvider('dataResolveReferenceNotAccessible')]
	public function testResolveReferenceNotAccessible(?string $userId, bool $isMember): void {
		$this->setUser($userId);
		$this->manager->method('isTeamMember')
			->willReturn($isMember);
		$this->manager->method('getGroupDisplayName')
			->willReturn('');

		$reference = $this->provider->resolveReference('https://cloud.example/apps/announcementcenter/?team=t1');

		self::assertFalse($reference->getAccessible());
		self::assertNotSame('announcementcenter_team', $reference->getRichObjectType());
		self::assertArrayNotHasKey('reactions', $reference->getRichObject());
	}

	public function testCacheIsPerTeamAndUser(): void {
		$this->setUser('uid');

		self::assertSame('t1', $this->provider->getCachePrefix('https://cloud.example/apps/announcementcenter/?team=t1'));
		self::assertSame('uid', $this->provider->getCacheKey('https://cloud.example/apps/announcementcenter/?team=t1'));
	}
}
