<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Allow longer group lists on announcements
 */
class Version8000Date20261229000000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$column = $schema->getTable('announcements')->getColumn('announcement_groups');
		// Keep in sync with Manager::MAX_GROUPS_LENGTH, the class might be loaded in an older version during the update
		if ($column->getLength() >= 4000) {
			return null;
		}

		$column->setLength(4000);
		return $schema;
	}
}
