<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Team owned resources of Nextcloud 36, until nextcloud/ocp is updated to it

namespace OCP\Common\Exception {
	class NotPermittedException extends \Exception {
	}
}

namespace OCP\Teams {
	class TeamFolder {
	}

	class TeamResource {
		public function __construct(
			private ITeamResourceProvider $teamResourceProvider,
			private string $resourceId,
			private string $label,
			private string $url,
			private ?string $iconSvg = null,
			private ?string $iconURL = null,
			private ?string $iconEmoji = null,
			private ?string $referenceUrl = null,
			private bool $canRename = false,
			private bool $canDelete = false,
		) {
		}
	}

	interface ITeamOwnedResourceProvider extends ITeamResourceProvider {
		/**
		 * @param list<string> $resourceIds
		 * @return list<TeamResource>
		 */
		public function getOwnedByTeam(string $teamId, array $resourceIds): array;

		/**
		 * @return list<array{id: string, label: string}>
		 */
		public function getCreateActions(string $teamId, string $userId, ?TeamFolder $folder): array;

		public function createResourceForAction(string $actionId, string $teamId, string $teamName, string $userId, ?TeamFolder $folder): TeamResource;

		public function renameResource(string $teamId, string $resourceId, string $userId, string $name): TeamResource;

		public function deleteResource(string $teamId, string $resourceId, string $userId): void;

		public function getOwningTeamId(string $objectType, string $objectId): ?string;
	}
}
