<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Tests\Model;

use OCA\AnnouncementCenter\Model\ReactionMapper;
use OCA\AnnouncementCenter\Tests\TestCase;
use OCP\IDBConnection;

#[\PHPUnit\Framework\Attributes\Group('DB')]
class ReactionMapperTest extends TestCase {
	protected ReactionMapper $mapper;

	protected function setUp(): void {
		parent::setUp();

		$db = \OCP\Server::get(IDBConnection::class);
		$db->getQueryBuilder()->delete('announcements_reactions')->executeStatement();
		$this->mapper = new ReactionMapper($db);

		$this->mapper->add(1, 'alice', 'thumbs_up');
		$this->mapper->add(1, 'alice', 'thumbs_up');
		$this->mapper->add(1, 'alice', 'heart');
		$this->mapper->add(1, 'bob', 'thumbs_up');
		$this->mapper->add(2, 'bob', 'rocket');
	}

	public function testGetSummary(): void {
		self::assertEquals([
			'thumbs_up' => ['count' => 2, 'self' => true],
			'heart' => ['count' => 1, 'self' => true],
		], $this->mapper->getSummary(1, 'alice'));
		self::assertEquals([
			'thumbs_up' => ['count' => 2, 'self' => true],
			'heart' => ['count' => 1, 'self' => false],
		], $this->mapper->getSummary(1, 'bob'));
		self::assertSame([], $this->mapper->getSummary(3, 'alice'));
	}

	public function testRemove(): void {
		$this->mapper->remove(1, 'alice', 'thumbs_up');

		self::assertEquals([
			'thumbs_up' => ['count' => 1, 'self' => false],
			'heart' => ['count' => 1, 'self' => true],
		], $this->mapper->getSummary(1, 'alice'));
	}

	public function testGetUserIds(): void {
		self::assertSame(['alice', 'bob'], $this->mapper->getUserIds(1, 'thumbs_up', 50));
		self::assertSame(['alice'], $this->mapper->getUserIds(1, 'thumbs_up', 1));
		self::assertSame([], $this->mapper->getUserIds(2, 'thumbs_up', 50));
	}

	public function testDeleteForAnnouncement(): void {
		$this->mapper->deleteForAnnouncement(1);

		self::assertSame([], $this->mapper->getSummary(1, 'alice'));
		self::assertCount(1, $this->mapper->getSummary(2, 'alice'));
	}

	public function testDeleteForUser(): void {
		$this->mapper->deleteForUser('bob');

		self::assertEquals([
			'thumbs_up' => ['count' => 1, 'self' => true],
			'heart' => ['count' => 1, 'self' => true],
		], $this->mapper->getSummary(1, 'alice'));
		self::assertSame([], $this->mapper->getSummary(2, 'alice'));
	}
}
