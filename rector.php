<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use Nextcloud\Rector\Set\NextcloudSets;
use Rector\Config\RectorConfig;
use Rector\PHPUnit\Set\PHPUnitSetList;

return RectorConfig::configure()
	->withPaths([
		__DIR__ . '/appinfo',
		__DIR__ . '/lib',
		__DIR__ . '/templates',
		__DIR__ . '/tests',
	])
	->withSkip([
		__DIR__ . '/tests/Integration/vendor',
	])
	->withPhpSets(php83: true)
	->withSets([
		NextcloudSets::NEXTCLOUD_35,
		PHPUnitSetList::COMPOSER_BASED,
	])
	->withTypeCoverageLevel(0);
