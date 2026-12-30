<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Tests\Team;

use OCA\AnnouncementCenter\Manager;
use OCA\AnnouncementCenter\Model\Announcement;
use OCA\AnnouncementCenter\Team\TeamResourceProvider;
use OCA\AnnouncementCenter\Tests\TestCase;
use OCP\Common\Exception\NotPermittedException;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Teams\ITeamOwnedResourceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

class TeamResourceProviderTest extends TestCase {
	protected Manager&MockObject $manager;
	protected TeamResourceProvider $provider;

	protected function setUp(): void {
		parent::setUp();

		if (!interface_exists(ITeamOwnedResourceProvider::class)) {
			self::markTestSkipped('Team owned resources need Nextcloud 36');
		}

		$this->manager = $this->createMock(Manager::class);
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')
			->willReturnCallback(static fn (string $route, array $parameters): string => $route . '?' . http_build_query($parameters));
		$this->provider = new TeamResourceProvider($this->manager, $l, $urlGenerator);
	}

	public static function dataGetOwnedByTeam(): array {
		return [
			'in the navigation' => [true, ['other', 't1'], true],
			'not in the navigation' => [true, ['other'], false],
			'teams not supported' => [false, ['t1'], false],
		];
	}

	#[DataProvider('dataGetOwnedByTeam')]
	public function testGetOwnedByTeam(bool $teamSupport, array $resourceIds, bool $expected): void {
		$this->manager->method('hasTeamSupport')->willReturn($teamSupport);

		$resources = $this->provider->getOwnedByTeam('t1', $resourceIds);

		self::assertCount($expected ? 1 : 0, $resources);
		if ($expected) {
			self::assertSame('t1', $resources[0]->getId());
			self::assertSame('announcementcenter.page.index?team=t1', $resources[0]->getUrl());
			self::assertTrue($resources[0]->canDelete());
			self::assertFalse($resources[0]->canRename());
		}
	}

	public function testGetCreateActions(): void {
		$this->manager->method('hasTeamSupport')->willReturn(true);
		self::assertSame([['id' => 'list', 'label' => 'Show announcements']], $this->provider->getCreateActions('t1', 'uid', null));
	}

	public function testGetCreateActionsWithoutTeamSupport(): void {
		$this->manager->method('hasTeamSupport')->willReturn(false);
		self::assertSame([], $this->provider->getCreateActions('t1', 'uid', null));
	}

	public static function dataCreateResourceForAction(): array {
		return [
			'member' => ['list', true, null],
			'not a member' => ['list', false, NotPermittedException::class],
			'unknown action' => ['folder', true, \InvalidArgumentException::class],
		];
	}

	#[DataProvider('dataCreateResourceForAction')]
	public function testCreateResourceForAction(string $actionId, bool $isMember, ?string $exception): void {
		$this->manager->method('hasTeamSupport')->willReturn(true);
		$this->manager->method('isTeamMember')
			->with('t1', 'uid')
			->willReturn($isMember);

		if ($exception !== null) {
			$this->expectException($exception);
		}
		self::assertSame('t1', $this->provider->createResourceForAction($actionId, 't1', 'Team One', 'uid', null)->getId());
	}

	public function testRenameResourceIsNotPermitted(): void {
		$this->expectException(NotPermittedException::class);
		$this->provider->renameResource('t1', 't1', 'uid', 'News');
	}

	public function testDeleteResourceOfAnotherTeam(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->provider->deleteResource('t1', 't2', 'uid');
	}

	public function testSharedWith(): void {
		$announcement = new Announcement();
		$announcement->setId(7);
		$announcement->setSubject("Office\nclosed");
		$this->manager->method('getTeamAnnouncements')
			->willReturnMap([['t1', 5, [$announcement]], ['t2', 5, []]]);
		$this->manager->method('getTeamsOfAnnouncement')
			->willReturnMap([[7, ['t1']], [8, []]]);

		$resources = $this->provider->getSharedWith('t1');
		self::assertCount(1, $resources);
		self::assertSame('7', $resources[0]->getId());
		self::assertSame('Office closed', $resources[0]->getLabel());
		self::assertSame('announcementcenter.page.index?announcement=7', $resources[0]->getUrl());
		self::assertSame([], $this->provider->getSharedWith('t2'));
		self::assertTrue($this->provider->isSharedWithTeam('t1', '7'));
		self::assertFalse($this->provider->isSharedWithTeam('t2', '7'));
		self::assertFalse($this->provider->isSharedWithTeam('t1', '8'));
		self::assertSame(['t1'], $this->provider->getTeamsForResource('7'));
		self::assertSame([], $this->provider->getTeamsForResource('t1'));
	}
}
