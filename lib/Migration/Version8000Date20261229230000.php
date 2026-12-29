<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Migration;

use OCP\Migration\BigIntMigration;

/**
 * Store timestamps as 64-bit integers, to support dates after January 2038
 */
class Version8000Date20261229230000 extends BigIntMigration {
	#[\Override]
	protected function getColumnsByTable(): array {
		return [
			'announcements' => ['announcement_time', 'announcement_schedule_time', 'announcement_delete_time'],
		];
	}
}
