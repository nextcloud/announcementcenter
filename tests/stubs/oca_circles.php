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

		public function getDisplayName(): string {
		}
	}

	class FederatedUser {
	}
}

namespace OCA\Circles\Model\Probes {
	class CircleProbe {
		public function mustBeAdmin(): self {
		}
	}
}

namespace OCA\Circles {
	use OCA\Circles\Model\Circle;
	use OCA\Circles\Model\FederatedUser;
	use OCA\Circles\Model\Probes\CircleProbe;

	class CirclesManager {
		public function getLocalFederatedUser(string $userId): FederatedUser {
		}

		public function startSession(?FederatedUser $federatedUser = null): void {
		}

		/**
		 * @return list<Circle>
		 */
		public function probeCircles(?CircleProbe $circleProbe = null): array {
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
