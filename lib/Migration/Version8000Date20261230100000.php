<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Schema\ColumnType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Store who edited an announcement last and when
 */
class Version8000Date20261230100000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$table = $schema->getTable('announcements');
		if ($table->hasColumn('announcement_edit_time')) {
			return null;
		}

		$table->addColumn('announcement_edit_time', ColumnType::Bigint, [
			'notnull' => false,
			'length' => 20,
		]);
		$table->addColumn('announcement_edit_user', ColumnType::String, [
			'notnull' => false,
			'length' => 64,
		]);
		return $schema;
	}
}
