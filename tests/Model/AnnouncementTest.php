<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Tests\Model;

use OCA\AnnouncementCenter\Model\Announcement;
use OCA\AnnouncementCenter\Tests\TestCase;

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
}
