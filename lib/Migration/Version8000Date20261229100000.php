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
 * Add reactions to announcements
 */
class Version8000Date20261229100000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$table = $schema->getTable('announcements');
		if (!$table->hasColumn('allow_reactions')) {
			$table->addColumn('allow_reactions', ColumnType::Smallint, [
				'notnull' => false,
				'length' => 1,
				'default' => 1,
			]);
		}

		if (!$schema->hasTable('announcements_reactions')) {
			$table = $schema->createTable('announcements_reactions');
			$table->addColumn('id', ColumnType::Bigint, [
				'notnull' => true,
				'unsigned' => true,
			]);
			$table->addColumn('announcement_id', ColumnType::Bigint, [
				'notnull' => true,
			]);
			$table->addColumn('user_id', ColumnType::String, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('reaction', ColumnType::String, [
				'notnull' => true,
				'length' => 32,
			]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['announcement_id', 'reaction', 'user_id'], 'announce_react_unique');
			$table->addIndex(['user_id'], 'announce_react_user');
		}

		return $schema;
	}
}
