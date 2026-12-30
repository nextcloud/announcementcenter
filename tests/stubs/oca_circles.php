<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Model {
	class Circle {
		public function getSingleId(): string {
		}
	}
}

namespace OCA\Circles\Events {
	use OCA\Circles\Model\Circle;
	use OCP\EventDispatcher\Event;

	class CircleDestroyedEvent extends Event {
		public function getCircle(): Circle {
		}
	}
}
