<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Tests\Listener;

use OCA\AnnouncementCenter\Listener\UserDeletedListener;
use OCA\AnnouncementCenter\Model\AnnouncementMapper;
use OCA\AnnouncementCenter\Model\ReactionMapper;
use OCA\AnnouncementCenter\Tests\TestCase;
use OCP\IUser;
use OCP\User\Events\UserDeletedEvent;

class UserDeletedListenerTest extends TestCase {
	public function testHandle(): void {
		$reactionMapper = $this->createMock(ReactionMapper::class);
		$announcementMapper = $this->createMock(AnnouncementMapper::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');

		$reactionMapper->expects(self::once())
			->method('deleteForUser')
			->with('alice');
		$announcementMapper->expects(self::once())
			->method('removeAuthor')
			->with('alice');

		(new UserDeletedListener($reactionMapper, $announcementMapper))->handle(new UserDeletedEvent($user));
	}
}
