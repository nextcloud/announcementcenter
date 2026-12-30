<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Tests\Model;

use OCA\AnnouncementCenter\Model\Announcement;
use OCA\AnnouncementCenter\Model\AnnouncementMapper;
use OCA\AnnouncementCenter\Tests\TestCase;
use OCP\IDBConnection;

#[\PHPUnit\Framework\Attributes\Group('DB')]
class AnnouncementMapperTest extends TestCase {
	protected AnnouncementMapper $mapper;

	protected function setUp(): void {
		parent::setUp();

		$db = \OCP\Server::get(IDBConnection::class);
		$db->getQueryBuilder()->delete('announcements')->executeStatement();
		$this->mapper = new AnnouncementMapper($db);
	}

	protected function tearDown(): void {
		// Scheduled announcements would be published by the next cron run
		\OCP\Server::get(IDBConnection::class)->getQueryBuilder()->delete('announcements')->executeStatement();
		parent::tearDown();
	}

	protected function insert(string $subject): Announcement {
		$announcement = new Announcement();
		$announcement->setSubject($subject);
		$announcement->setMessage('message');
		$announcement->setPlainMessage('message');
		$announcement->setUser('author');
		$announcement->setTime(1000);
		$announcement->setAllowComments(1);
		$announcement->setAllowReactions(1);
		$announcement->setGroupsEncode([]);
		$announcement->setScheduleTime(1500);
		$announcement->setNotTypes(7);
		return $this->mapper->insert($announcement);
	}

	public function testRemoveGroupFromScheduled(): void {
		$only = $this->insert('only');
		$only->setGroupsEncode(['gid1']);
		$this->mapper->update($only);
		$mixed = $this->insert('mixed');
		$mixed->setGroupsEncode(['gid1', 'gid2']);
		$this->mapper->update($mixed);
		$other = $this->insert('other');
		$other->setGroupsEncode(['gid2']);
		$this->mapper->update($other);
		$everyone = $this->insert('everyone');

		$this->mapper->removeGroupFromScheduled('gid1');

		self::assertSame([''], $this->mapper->getById($only->getId())->getGroupsDecode());
		self::assertSame(['', 'gid2'], $this->mapper->getById($mixed->getId())->getGroupsDecode());
		self::assertSame(['gid2'], $this->mapper->getById($other->getId())->getGroupsDecode());
		self::assertSame([], $this->mapper->getById($everyone->getId())->getGroupsDecode());
	}

	public function testRemoveAuthor(): void {
		$announcement = $this->insert('subject');
		$other = $this->insert('other');
		$other->setUser('author2');
		$other->setEditTime(2000);
		$other->setEditUser('author');
		$this->mapper->update($other);

		$this->mapper->removeAuthor('author');

		self::assertSame('', $this->mapper->getById($announcement->getId())->getUser());
		$other = $this->mapper->getById($other->getId());
		self::assertSame('author2', $other->getUser());
		self::assertSame(2000, $other->getEditTime());
		self::assertSame('', $other->getEditUser());
	}

	public function testUpdate(): void {
		$other = $this->insert('other');
		$announcement = $this->insert('subject');

		$announcement->setSubject('new subject');
		$announcement->setAllowComments(0);
		$announcement->setScheduleTime(null);
		$this->mapper->update($announcement);

		$updated = $this->mapper->getById($announcement->getId());
		self::assertSame('new subject', $updated->getSubject());
		self::assertSame(0, $updated->getAllowComments());
		self::assertNull($updated->getScheduleTime());
		self::assertSame('message', $updated->getMessage());
		self::assertSame('other', $this->mapper->getById($other->getId())->getSubject());
	}
}
