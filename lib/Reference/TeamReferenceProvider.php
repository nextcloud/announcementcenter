<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Reference;

use OCA\AnnouncementCenter\Manager;
use OCP\Collaboration\Reference\IReference;
use OCP\Collaboration\Reference\IReferenceProvider;
use OCP\Collaboration\Reference\Reference;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserSession;

/**
 * Resolves links to the announcements of a team for the members of the team.
 * The reference only names the team, the widget loads the announcements itself.
 */
class TeamReferenceProvider implements IReferenceProvider {
	public const string RICH_OBJECT_TYPE = 'announcementcenter_team';

	public function __construct(
		protected IURLGenerator $urlGenerator,
		protected Manager $manager,
		protected IL10N $l,
		protected IUserSession $userSession,
	) {
	}

	#[\Override]
	public function matchReference(string $referenceText): bool {
		return $this->getTeamId($referenceText) !== null;
	}

	/**
	 * @return ?string The team of a link to the app that is limited to a team
	 */
	protected function getTeamId(string $referenceText): ?string {
		foreach (['/index.php/apps/announcementcenter', '/apps/announcementcenter'] as $path) {
			$appUrl = $this->urlGenerator->getAbsoluteURL($path);
			if (!str_starts_with($referenceText, $appUrl) || !in_array($referenceText[strlen($appUrl)] ?? '', ['/', '?'], true)) {
				continue;
			}

			parse_str((string)parse_url($referenceText, PHP_URL_QUERY), $query);
			$teamId = $query['team'] ?? null;
			return is_string($teamId) && $teamId !== '' ? $teamId : null;
		}
		return null;
	}

	#[\Override]
	public function resolveReference(string $referenceText): ?IReference {
		$teamId = $this->getTeamId($referenceText);
		if ($teamId === null) {
			return null;
		}

		$reference = new Reference($referenceText);
		$userId = $this->userSession->getUser()?->getUID();
		$teamName = $userId !== null && $this->manager->isTeamMember($teamId, $userId)
			? $this->manager->getGroupDisplayName(Manager::TEAM_PREFIX . $teamId)
			: null;
		if ($teamName === null || $teamName === '') {
			$reference->setAccessible(false);
			return $reference;
		}

		$reference->setTitle($this->l->t('Announcements'));
		$reference->setDescription($teamName);
		$reference->setRichObject(self::RICH_OBJECT_TYPE, [
			'id' => $teamId,
			'name' => $teamName,
			'reactions' => array_values(Manager::REACTIONS),
		]);
		return $reference;
	}

	#[\Override]
	public function getCachePrefix(string $referenceId): string {
		return $this->getTeamId($referenceId) ?? '';
	}

	/**
	 * Cached per user, as only the members of the team can resolve the reference
	 */
	#[\Override]
	public function getCacheKey(string $referenceId): ?string {
		return $this->userSession->getUser()?->getUID() ?? '';
	}
}
