<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Model;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<Reaction>
 */
class ReactionMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'announcements_reactions', Reaction::class);
	}

	public function add(int $announcementId, string $userId, string $reaction): void {
		$entity = new Reaction();
		$entity->setAnnouncementId($announcementId);
		$entity->setUserId($userId);
		$entity->setReaction($reaction);

		try {
			$this->insert($entity);
		} catch (Exception $e) {
			if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
		}
	}

	public function remove(int $announcementId, string $userId, string $reaction): void {
		$query = $this->db->getQueryBuilder();
		$query->delete($this->getTableName())
			->where($query->expr()->eq('announcement_id', $query->createNamedParameter($announcementId, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->eq('reaction', $query->createNamedParameter($reaction)))
			->andWhere($query->expr()->eq('user_id', $query->createNamedParameter($userId)));
		$query->executeStatement();
	}

	/**
	 * @return array<string, array{count: int, self: bool}> Keyed by reaction, self tells whether the user gave that reaction
	 */
	public function getSummary(int $announcementId, string $userId): array {
		$query = $this->db->getQueryBuilder();
		$query->select('reaction')
			->selectAlias($query->func()->count('*'), 'num')
			->selectAlias($query->createFunction(
				'SUM(CASE WHEN ' . $query->getColumnName('user_id') . ' = ' . (string)$query->createNamedParameter($userId) . ' THEN 1 ELSE 0 END)'
			), 'self')
			->from($this->getTableName())
			->where($query->expr()->eq('announcement_id', $query->createNamedParameter($announcementId, IQueryBuilder::PARAM_INT)))
			->groupBy('reaction');

		$summary = [];
		$result = $query->executeQuery();
		while ($row = $result->fetchAssociative()) {
			$summary[(string)$row['reaction']] = ['count' => (int)$row['num'], 'self' => (int)$row['self'] > 0];
		}
		$result->closeCursor();

		return $summary;
	}

	/**
	 * @return list<string>
	 */
	public function getUserIds(int $announcementId, string $reaction, int $limit): array {
		$query = $this->db->getQueryBuilder();
		$query->select('user_id')
			->from($this->getTableName())
			->where($query->expr()->eq('announcement_id', $query->createNamedParameter($announcementId, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->eq('reaction', $query->createNamedParameter($reaction)))
			->orderBy('id', \SortDirection::Ascending)
			->setMaxResults($limit);

		$result = $query->executeQuery();
		$userIds = array_map(strval(...), $result->fetchFirstColumn());
		$result->closeCursor();

		return $userIds;
	}

	public function deleteForAnnouncement(int $announcementId): void {
		$query = $this->db->getQueryBuilder();
		$query->delete($this->getTableName())
			->where($query->expr()->eq('announcement_id', $query->createNamedParameter($announcementId, IQueryBuilder::PARAM_INT)));
		$query->executeStatement();
	}

	public function deleteForUser(string $userId): void {
		$query = $this->db->getQueryBuilder();
		$query->delete($this->getTableName())
			->where($query->expr()->eq('user_id', $query->createNamedParameter($userId)));
		$query->executeStatement();
	}
}
