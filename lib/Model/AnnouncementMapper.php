<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Model;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\Entity;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<Announcement>
 */
class AnnouncementMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'announcements', Announcement::class);
	}

	/**
	 * @param int $id
	 * @return Announcement
	 * @throws DoesNotExistException
	 */
	public function getById(int $id): Announcement {
		$query = $this->db->getQueryBuilder();

		$query->select('*')
			->from($this->getTableName())
			->where(
				$query->expr()->eq('announcement_id', $query->createNamedParameter($id))
			);

		return $this->findEntity($query);
	}

	/**
	 * @param int $id
	 * @return int the number of affected rows
	 * @throws DoesNotExistException
	 */
	public function resetScheduleTimeById(int $id) {
		$query = $this->db->getQueryBuilder();
		$query->update($this->getTableName())
			->set('announcement_time', 'announcement_schedule_time')
			->where($query->expr()->eq('announcement_id', $query->createNamedParameter($id)));
		$query->executeStatement();

		$query = $this->db->getQueryBuilder();
		$query->update($this->getTableName())
			->set('announcement_schedule_time', $query->expr()->literal(0, IQueryBuilder::PARAM_INT))
			->where($query->expr()->eq('announcement_id', $query->createNamedParameter($id)));
		return $query->executeStatement();
	}

	/**
	 * Replace the group in scheduled announcements with an empty id, which no
	 * group can have. It keeps the announcement restricted when it was only
	 * meant for this group, instead of an empty list that means everyone.
	 */
	public function removeGroupFromScheduled(string $gid): void {
		foreach ($this->getAnnouncementsScheduled() as $announcement) {
			$groups = $announcement->getGroupsDecode();
			if (in_array($gid, $groups, true)) {
				$announcement->setGroupsEncode(array_map(static fn (string $group): string => $group === $gid ? '' : $group, $groups));
				$this->update($announcement);
			}
		}
	}

	/**
	 * Keep the announcements of the user, but without them as author or last editor
	 */
	public function removeAuthor(string $userId): void {
		foreach (['announcement_user', 'announcement_edit_user'] as $column) {
			$query = $this->db->getQueryBuilder();
			$query->update($this->getTableName())
				->set($column, $query->createNamedParameter(''))
				->where($query->expr()->eq($column, $query->createNamedParameter($userId)));
			$query->executeStatement();
		}
	}

	/**
	 * @param Announcement $entity
	 * @return Announcement
	 */
	#[\Override]
	public function update(Entity $entity): Entity {
		$fields = array_keys($entity->getUpdatedFields());
		if ($fields === []) {
			return $entity;
		}

		// The parent expects the primary key column to be named "id"
		$query = $this->db->getQueryBuilder();
		$query->update($this->getTableName())
			->where($query->expr()->eq('announcement_id', $query->createNamedParameter($entity->getId(), IQueryBuilder::PARAM_INT)));
		foreach ($fields as $property) {
			$getter = 'get' . ucfirst($property);
			$query->set(
				$entity->propertyToColumn($property),
				$query->createNamedParameter($entity->$getter(), $this->getParameterTypeForProperty($entity, $property)),
			);
		}
		$query->executeStatement();
		$entity->resetUpdatedFields();

		return $entity;
	}

	/**
	 * Deletes an entity from the table
	 * @param Announcement $entity the entity that should be deleted
	 * @return Announcement the deleted entity
	 * @since 14.0.0
	 */
	#[\Override]
	public function delete(Entity $entity): Entity {
		$qb = $this->db->getQueryBuilder();

		$qb->delete($this->getTableName())
			->where(
				$qb->expr()->eq('announcement_id', $qb->createNamedParameter($entity->getId()))
			);
		$qb->executeStatement();
		return $entity;
	}

	/**
	 * @param array $userGroups
	 * @param int $offsetId
	 * @param int $limit
	 * @param ?string $author Also return the announcements of this user, regardless of their groups
	 * @return list<Announcement>
	 */
	public function getAnnouncements(array $userGroups, int $offsetId = 0, int $limit = 7, ?string $author = null): array {
		$query = $this->db->getQueryBuilder();

		$query->select('a.announcement_id')
			->from($this->getTableName(), 'a')
			->orderBy('a.announcement_time', \SortDirection::Descending)
			->groupBy('a.announcement_id', 'a.announcement_time')
			->setMaxResults($limit);

		if (!empty($userGroups)) {
			$query->leftJoin('a', 'announcements_map', 'ag', $query->expr()->eq(
				'a.announcement_id', 'ag.announcement_id'
			));
			$visible = [$query->expr()->in('ag.gid', $query->createNamedParameter($userGroups, IQueryBuilder::PARAM_STR_ARRAY))];
			if ($author !== null) {
				$visible[] = $query->expr()->eq('a.announcement_user', $query->createNamedParameter($author));
			}
			$query->andWhere($query->expr()->orX(...$visible));
		}

		if ($offsetId > 0) {
			$query->andWhere($query->expr()->lt('a.announcement_id', $query->createNamedParameter($offsetId, IQueryBuilder::PARAM_INT)));
		}

		$ids = [];
		$result = $query->executeQuery();
		while ($row = $result->fetchAssociative()) {
			$ids[] = (int)$row['announcement_id'];
		}
		$result->closeCursor();

		if (empty($ids)) {
			return [];
		}

		$query = $this->db->getQueryBuilder();
		$query->select('*')
			->from($this->getTableName())
			->orderBy('announcement_time', \SortDirection::Descending)
			->where($query->expr()->in('announcement_id', $query->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));

		return $this->findEntities($query);
	}

	/**
	 * Get all announcements, that have a schedule time
	 * @return list<Announcement>
	 */
	public function getAnnouncementsScheduled() : array {
		$query = $this->db->getQueryBuilder();
		$query->select('*')
			->from($this->getTableName())
			->orderBy('announcement_schedule_time', \SortDirection::Ascending)  // respect order
			->where($query->expr()->isNotNull('announcement_schedule_time'))
			->andWhere($query->expr()->gt(
				'announcement_schedule_time',
				$query->expr()->literal(0, IQueryBuilder::PARAM_INT)
			));
		return $this->findEntities($query);
	}

	/**
	 * Get all announcements, that have a deletion time
	 * @return list<Announcement>
	 */
	public function getAnnouncementsScheduledDelete() : array {
		$query = $this->db->getQueryBuilder();
		$query->select('*')
			->from($this->getTableName())
			->orderBy('announcement_delete_time', \SortDirection::Ascending)  // highest chance to be deleted
			->where($query->expr()->isNotNull('announcement_delete_time'))
			->andWhere($query->expr()->gt(
				'announcement_delete_time',
				$query->expr()->literal(0, IQueryBuilder::PARAM_INT)
			));
		return $this->findEntities($query);
	}
}
