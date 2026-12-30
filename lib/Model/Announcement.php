<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Model;

use OCP\AppFramework\Db\Entity;

/**
 * @method void setTime(int $time)
 * @method int getTime()
 * @method void setUser(string $user)
 * @method void setSubject(string $subject)
 * @method string getSubject()
 * @method void setMessage(string $message)
 * @method void setPlainMessage(string $plainMessage)
 * @method void setAllowComments(int $allowComments)
 * @method int getAllowComments()
 * @method void setAllowReactions(int $allowReactions)
 * @method int getAllowReactions()
 * @method void setGroups(string $groups)
 * @method string getGroups()
 * @method void setScheduleTime(?int $scheduleTime)
 * @method ?int getScheduleTime()
 * @method void setDeleteTime(?int $scheduleTime)
 * @method ?int getDeleteTime()
 * @method void setNotTypes(int $notificationTypes)
 * @method int getNotTypes()
 * @method void setEditTime(?int $editTime)
 * @method ?int getEditTime()
 * @method void setEditUser(?string $editUser)
 * @method void setLevel(?string $level)
 * @method ?string getLevel()
 */
class Announcement extends Entity {

	/** @var int */
	protected $time;

	/** @var ?string */
	protected $user;

	/** @var string */
	protected $subject;

	/** @var ?string */
	protected $message;

	/** @var ?string */
	protected $plainMessage;

	/** @var int */
	protected $allowComments;

	/** @var int */
	protected $allowReactions;

	/** @var int */
	protected $scheduleTime;

	/** @var int */
	protected $deleteTime;

	/** @var string */
	protected $groups;

	/** @var int */
	protected $notTypes;

	/** @var ?string One of {@see \OCA\AnnouncementCenter\Manager::LEVELS}, null for a neutral announcement */
	protected $level;

	/** @var ?int Time of the last edit, null when the announcement was never edited */
	protected $editTime;

	/** @var ?string */
	protected $editUser;

	public function __construct() {
		$this->addType('time', 'integer');
		$this->addType('user', 'string');
		$this->addType('subject', 'string');
		$this->addType('message', 'string');
		$this->addType('plainMessage', 'string');
		$this->addType('allowComments', 'integer');
		$this->addType('allowReactions', 'integer');
		$this->addType('scheduleTime', 'integer');
		$this->addType('deleteTime', 'integer');
		$this->addType('groups', 'string');
		$this->addType('notTypes', 'integer');
		$this->addType('level', 'string');
		$this->addType('editTime', 'integer');
		$this->addType('editUser', 'string');
	}

	/**
	 * @return string The user id of the author, empty when the author was deleted (Oracle stores that as null)
	 */
	public function getUser(): string {
		return $this->user ?? '';
	}

	/**
	 * @return string The user id of the last editor, empty when that user was deleted
	 *                (Oracle stores that as null) or the announcement was never edited
	 */
	public function getEditUser(): string {
		return $this->editUser ?? '';
	}

	/**
	 * Oracle stores an empty message as null
	 */
	public function getMessage(): string {
		return $this->message ?? '';
	}

	/**
	 * Oracle stores an empty message as null
	 */
	public function getPlainMessage(): string {
		return $this->plainMessage ?? '';
	}

	public function getParsedSubject(): string {
		return trim(str_replace("\n", ' ', $this->getSubject()));
	}

	/**
	 * @param string $columnName the name of the column
	 * @return string the property name
	 */
	#[\Override]
	public function columnToProperty($columnName): string {
		// Strip off announcement_
		if (str_starts_with($columnName, 'announcement_')) {
			$columnName = substr($columnName, strlen('announcement_'));
		}

		return parent::columnToProperty($columnName);
	}

	/**
	 * @param string $property the name of the property
	 * @return string the column name
	 */
	#[\Override]
	public function propertyToColumn($property): string {
		if ($property !== 'allowComments' && $property !== 'allowReactions') {
			$property = 'announcement' . ucfirst($property);
		}

		return parent::propertyToColumn($property);
	}

	/**
	 * @param string[] $groups
	 */
	public function setGroupsEncode(array $groups): void {
		$this->setGroups(json_encode($groups, JSON_THROW_ON_ERROR));
	}

	/**
	 * Entries that are not a string are returned as an empty id, which no
	 * group can have, so they never widen the audience of the announcement
	 *
	 * @return list<string> a list of groups
	 */
	public function getGroupsDecode(): array {
		$groups = json_decode((string)$this->getGroups(), true);
		if (!is_array($groups)) {
			return [];
		}
		return array_values(array_map(static fn (mixed $group): string => is_string($group) ? $group : '', $groups));
	}
}
