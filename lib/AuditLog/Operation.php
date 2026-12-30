<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\AuditLog;

use OCP\Log\Audit\CriticalActionPerformedEvent;

/**
 * Admin audit log operations of this app.
 */
enum Operation: string {
	case AnnouncementCreated = 'announcementcenter.announcement.created';
	case AnnouncementPublished = 'announcementcenter.announcement.published';
	case AnnouncementUpdated = 'announcementcenter.announcement.updated';
	case AnnouncementDeleted = 'announcementcenter.announcement.deleted';
	case AnnouncementNotificationsDeleted = 'announcementcenter.announcement_notifications.deleted';
	case RequestDenied = 'announcementcenter.request.denied';

	/**
	 * Builds the audit event; the operation is attached on servers whose event supports it (Nextcloud 36+).
	 * Null parameters are logged as empty strings, as admin_audit drops entries with null parameters.
	 *
	 * @param array<string, string|int|null> $parameters named scalar parameters
	 */
	public function event(string $message, array $parameters = []): CriticalActionPerformedEvent {
		$parameters = array_map(static fn (string|int|null $value): string|int => $value ?? '', $parameters);
		$arguments = [$message, $parameters, false];
		if (method_exists(CriticalActionPerformedEvent::class, 'getOperation')) {
			$arguments[] = $this->value;
		}
		return new CriticalActionPerformedEvent(...$arguments);
	}
}
