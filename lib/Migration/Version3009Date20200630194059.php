<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Schema\ColumnType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version3009Date20200630194059 extends SimpleMigrationStep {
	/**
	 * @param IOutput $output
	 * @param Closure $schemaClosure The `\Closure` returns a `ISchemaWrapper`
	 * @param array $options
	 * @return null|ISchemaWrapper
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options) {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('announcements')) {
			$table = $schema->createTable('announcements');
			$table->addColumn('announcement_id', ColumnType::Integer, [
				'autoincrement' => true,
				'notnull' => true,
				'length' => 4,
			]);
			$table->addColumn('announcement_time', ColumnType::Integer, [
				'notnull' => true,
				'length' => 4,
				'default' => 0,
			]);
			$table->addColumn('announcement_user', ColumnType::String, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('announcement_subject', ColumnType::String, [
				'notnull' => true,
				'length' => 512,
			]);
			$table->addColumn('announcement_message', ColumnType::Text, [
				'notnull' => false,
			]);
			$table->addColumn('allow_comments', ColumnType::Smallint, [
				'notnull' => false,
				'length' => 1,
				'default' => 1,
			]);
			$table->setPrimaryKey(['announcement_id']);
		}

		if (!$schema->hasTable('announcements_groups')) {
			$table = $schema->createTable('announcements_groups');
			$table->addColumn('announcement_id', ColumnType::Integer, [
				'notnull' => true,
				'length' => 4,
			]);
			$table->addColumn('gid', ColumnType::String, [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addUniqueIndex(['announcement_id', 'gid'], 'announce_group');
		}
		return $schema;
	}
}
