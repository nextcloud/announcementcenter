<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Model;

use OCP\AppFramework\Db\SnowflakeAwareEntity;

/**
 * @method void setAnnouncementId(int $announcementId)
 * @method int getAnnouncementId()
 * @method void setUserId(string $userId)
 * @method string getUserId()
 * @method void setReaction(string $reaction)
 * @method string getReaction()
 */
class Reaction extends SnowflakeAwareEntity {
	/** @var int */
	protected $announcementId;

	/** @var string */
	protected $userId;

	/** @var string */
	protected $reaction;

	public function __construct() {
		$this->addType('announcementId', 'integer');
		$this->addType('userId', 'string');
		$this->addType('reaction', 'string');
	}
}
