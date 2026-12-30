<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Team;

use OCA\AnnouncementCenter\AppInfo\Application;
use OCA\AnnouncementCenter\Manager;
use OCA\AnnouncementCenter\Model\Announcement;
use OCP\Common\Exception\NotPermittedException;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Teams\ITeamOwnedResourceProvider;
use OCP\Teams\TeamFolder;
use OCP\Teams\TeamResource;

/**
 * The latest announcements of a team are the resources shared with it, their id
 * is the id of the announcement.
 *
 * The list of announcements of a team is the only resource a team owns, its id is
 * the id of the team. Every team has it, so it can not be created or deleted and
 * nothing is stored for it.
 */
class TeamResourceProvider implements ITeamOwnedResourceProvider {
	/** Number of announcements listed as resources of a team */
	public const int MAX_SHARED = 5;

	protected const string ICON = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24"><path d="M18 11v2h4v-2h-4zm-2 6.61c.96.71 2.21 1.65 3.2 2.39.4-.53.8-1.07 1.2-1.6-.99-.74-2.24-1.68-3.2-2.4-.4.54-.8 1.08-1.2 1.61zM20.4 5.6c-.4-.53-.8-1.07-1.2-1.6-.99.74-2.24 1.68-3.2 2.4.4.53.8 1.07 1.2 1.6.96-.72 2.21-1.65 3.2-2.4zM4 9c-1.1 0-2 .9-2 2v2c0 1.1.9 2 2 2h1v4h2v-4h1l5 3V6L8 9H4zm11.5 3c0-1.33-.58-2.53-1.5-3.35v6.69c.92-.81 1.5-2.01 1.5-3.34z"/></svg>';

	public function __construct(
		protected Manager $manager,
		protected IL10N $l,
		protected IURLGenerator $urlGenerator,
	) {
	}

	#[\Override]
	public function getId(): string {
		return Application::APP_ID;
	}

	#[\Override]
	public function getName(): string {
		return $this->l->t('Announcements');
	}

	#[\Override]
	public function getIconSvg(): string {
		return self::ICON;
	}

	#[\Override]
	public function getSharedWith(string $teamId): array {
		return array_map(fn (Announcement $announcement): TeamResource => new TeamResource(
			$this,
			(string)$announcement->getId(),
			$announcement->getParsedSubject(),
			$this->urlGenerator->linkToRouteAbsolute('announcementcenter.page.index', ['announcement' => $announcement->getId()]),
			iconSvg: self::ICON,
		), $this->manager->getTeamAnnouncements($teamId, self::MAX_SHARED));
	}

	#[\Override]
	public function isSharedWithTeam(string $teamId, string $resourceId): bool {
		return in_array($teamId, $this->getTeamsForResource($resourceId), true);
	}

	#[\Override]
	public function getTeamsForResource(string $resourceId): array {
		return ctype_digit($resourceId) ? $this->manager->getTeamsOfAnnouncement((int)$resourceId) : [];
	}

	#[\Override]
	public function getOwnedByTeam(string $teamId, array $resourceIds): array {
		return $this->manager->hasTeamSupport() ? [$this->getResource($teamId)] : [];
	}

	#[\Override]
	public function getCreateActions(string $teamId, string $userId, ?TeamFolder $folder): array {
		return [];
	}

	#[\Override]
	public function createResourceForAction(string $actionId, string $teamId, string $teamName, string $userId, ?TeamFolder $folder): TeamResource {
		throw new \InvalidArgumentException('Invalid action');
	}

	#[\Override]
	public function renameResource(string $teamId, string $resourceId, string $userId, string $name): TeamResource {
		throw new NotPermittedException();
	}

	#[\Override]
	public function deleteResource(string $teamId, string $resourceId, string $userId): void {
		throw new NotPermittedException();
	}

	#[\Override]
	public function getOwningTeamId(string $objectType, string $objectId): ?string {
		return null;
	}

	protected function getResource(string $teamId): TeamResource {
		return new TeamResource(
			$this,
			$teamId,
			$this->l->t('Announcements'),
			$this->urlGenerator->linkToRouteAbsolute('announcementcenter.page.index', ['team' => $teamId]),
			iconSvg: self::ICON,
			// Relative, so the Teams app resolves it for the origin the browser uses
			referenceUrl: $this->urlGenerator->linkToRoute('announcementcenter.page.index', ['team' => $teamId]),
		);
	}
}
