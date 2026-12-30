<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Tests\Model;

use OCA\AnnouncementCenter\Model\Announcement;
use OCA\AnnouncementCenter\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class AnnouncementTest extends TestCase {
	public function testEmptyMessagesReadFromOracle(): void {
		$announcement = Announcement::fromRow([
			'announcement_message' => null,
			'announcement_plain_message' => null,
		]);

		self::assertSame('', $announcement->getMessage());
		self::assertSame('', $announcement->getPlainMessage());
		self::assertSame('', $announcement->getParsedMessage());
	}

	public function testDeletedAuthorReadFromOracle(): void {
		self::assertSame('', Announcement::fromRow(['announcement_user' => null])->getUser());
		self::assertSame('author', Announcement::fromRow(['announcement_user' => 'author'])->getUser());
	}

	public static function dataGetGroupsDecode(): array {
		return [
			'never set' => [null, []],
			'empty' => ['[]', []],
			'groups' => ['["gid1","everyone"]', ['gid1', 'everyone']],
			'not a list' => ['{"a":"gid1"}', ['gid1']],
			'invalid entries' => ['[1,["gid1"],"gid2",null]', ['', '', 'gid2', '']],
			'invalid json' => ['[', []],
		];
	}

	#[DataProvider('dataGetGroupsDecode')]
	public function testGetGroupsDecode(?string $stored, array $expected): void {
		$announcement = Announcement::fromRow(['announcement_groups' => $stored]);

		self::assertSame($expected, $announcement->getGroupsDecode());
	}
}
