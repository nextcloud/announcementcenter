<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AnnouncementCenter\Tests\Integration\Contexts;

use Behat\Behat\Context\Context;
use Behat\Gherkin\Node\PyStringNode;
use Behat\Gherkin\Node\TableNode;
use Behat\Hook\AfterScenario;
use Behat\Hook\BeforeScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use GuzzleHttp\Client;
use Psr\Http\Message\ResponseInterface;

class FeatureContext implements Context {
	/** Strong enough to also pass the password policy of development instances */
	protected const PASSWORD = 'vF7#kq2!Lm9zRw4x';
	protected const API = '/apps/announcementcenter/api/v1';
	protected const CONFIG_API = '/apps/provisioning_api/api/v1/config/apps/announcementcenter/';

	protected string $baseUrl;
	protected Client $client;
	protected ?ResponseInterface $response = null;
	/** @var string[] */
	protected array $createdUsers = [];
	/** @var string[] */
	protected array $createdGroups = [];
	/** @var array<string, int> Announcement ids by subject */
	protected array $announcements = [];

	public function __construct() {
		$this->baseUrl = getenv('TEST_SERVER_URL');
		$this->client = new Client(['http_errors' => false]);
	}

	#[Given('/^user "([^"]*)" exists$/')]
	public function createUser(string $user): void {
		$this->sendOcs('admin', 'POST', '/cloud/users', [
			'userid' => $user,
			'password' => self::PASSWORD,
		]);
		$this->assertStatus(200);
		$this->createdUsers[] = $user;
	}

	#[Given('/^user "([^"]*)" is member of group "([^"]*)"$/')]
	public function addUserToGroup(string $user, string $group): void {
		if (!in_array($group, $this->createdGroups, true)) {
			$this->sendOcs('admin', 'POST', '/cloud/groups', ['groupid' => $group]);
			$this->assertStatus(200);
			$this->createdGroups[] = $group;
		}

		$this->sendOcs('admin', 'POST', '/cloud/users/' . $user . '/groups', ['groupid' => $group]);
		$this->assertStatus(200);
	}

	#[When('/^user "([^"]*)" is deleted$/')]
	public function deleteUser(string $user): void {
		$this->sendOcs('admin', 'DELETE', '/cloud/users/' . $user);
		$this->assertStatus(200);
	}

	#[When('/^group "([^"]*)" is deleted$/')]
	public function deleteGroup(string $group): void {
		$this->sendOcs('admin', 'DELETE', '/cloud/groups/' . $group);
		$this->assertStatus(200);
		$this->createdGroups = array_diff($this->createdGroups, [$group]);
	}

	#[Given('/^app config "([^"]*)" is set to (.*)$/')]
	public function setAppConfig(string $key, string $value): void {
		$this->sendOcs('admin', 'POST', self::CONFIG_API . $key, ['value' => $value]);
		$this->assertStatus(200);
	}

	#[BeforeScenario]
	#[AfterScenario]
	public function cleanUp(): void {
		// Reset the configs first, so "admin" can manage all announcements again
		foreach (['admin_groups', 'restrict_to_own_groups'] as $key) {
			$this->sendOcs('admin', 'DELETE', self::CONFIG_API . $key);
		}
		while ($announcements = $this->getAnnouncements('admin')) {
			foreach ($announcements as $announcement) {
				$this->sendOcs('admin', 'DELETE', self::API . '/announcements/' . $announcement['id']);
				$this->assertStatus(200);
			}
		}
		foreach ($this->createdUsers as $user) {
			$this->sendOcs('admin', 'DELETE', '/cloud/users/' . $user);
		}
		foreach ($this->createdGroups as $group) {
			$this->sendOcs('admin', 'DELETE', '/cloud/groups/' . $group);
		}
		$this->createdUsers = $this->createdGroups = $this->announcements = [];
	}

	#[When('/^user "([^"]*)" (tries to announce|announces) "([^"]*)"(?: with)?$/')]
	public function announce(string $user, string $action, string $subject, ?TableNode $options = null): void {
		$this->send($user, $action, 'POST', '/announcements', $this->getAnnouncementBody($subject, $options));
		if ($this->response->getStatusCode() === 200) {
			$this->announcements[$subject] = $this->getData()['id'];
		}
	}

	#[When('/^user "([^"]*)" (tries to update|updates) announcement "([^"]*)"(?: with)?$/')]
	public function update(string $user, string $action, string $subject, ?TableNode $options = null): void {
		$id = $this->getAnnouncementId($subject);
		$body = $this->getAnnouncementBody($subject, $options);
		$this->send($user, $action, 'PUT', '/announcements/' . $id, $body);
		if ($this->response->getStatusCode() === 200) {
			$this->announcements[$body['subject']] = $id;
		}
	}

	#[When('/^user "([^"]*)" (tries to delete|deletes) announcement "([^"]*)"$/')]
	public function delete(string $user, string $action, string $subject): void {
		$this->send($user, $action, 'DELETE', '/announcements/' . $this->getAnnouncementId($subject));
	}

	#[When('/^user "([^"]*)" (tries to remove|removes) notifications of announcement "([^"]*)"$/')]
	public function removeNotifications(string $user, string $action, string $subject): void {
		$this->send($user, $action, 'DELETE', '/announcements/' . $this->getAnnouncementId($subject) . '/notifications');
	}

	#[When('/^user "([^"]*)" (tries to add|adds|tries to remove|removes|tries to get users of|gets users of) reaction "([^"]*)" (?:to|from|on) announcement "([^"]*)"$/')]
	public function react(string $user, string $action, string $reaction, string $subject): void {
		$verb = match (true) {
			str_contains($action, 'add') => 'POST',
			str_contains($action, 'remove') => 'DELETE',
			default => 'GET',
		};
		$this->send($user, $action, $verb, '/announcements/' . $this->getAnnouncementId($subject) . '/reactions', ['reaction' => $reaction]);
	}

	#[When('/^user "([^"]*)" (tries to search|searches) groups for "([^"]*)"$/')]
	public function searchGroups(string $user, string $action, string $search): void {
		$this->send($user, $action, 'GET', '/groups', ['search' => $search]);
	}

	#[When('/^user "([^"]*)" tries to list announcements$/')]
	public function listAnnouncements(string $user): void {
		$this->sendOcs($user, 'GET', self::API . '/announcements');
	}

	#[Then('/^the request fails with (\d+)(?: and error "([^"]*)")?$/')]
	public function assertFailure(int $status, ?string $error = null): void {
		$this->assertStatus($status);
		$data = $this->getData();
		if ($error !== null && ($data['error'] ?? $data['message'] ?? null) !== $error) {
			throw new \RuntimeException('Unexpected error: ' . $this->response->getBody());
		}
	}

	#[Then('/^the response data is$/')]
	public function assertResponseData(PyStringNode $expected): void {
		if (json_decode($expected->getRaw(), true, flags: JSON_THROW_ON_ERROR) !== $this->getData()) {
			throw new \RuntimeException('Unexpected response: ' . $this->response->getBody());
		}
	}

	/**
	 * Only the columns of the table are compared, "ABSENT" expects the field
	 * to be missing and groups are reduced to their sorted ids. The order of
	 * the announcements is ignored, as the ones of the same second have none.
	 */
	#[Then('/^user "([^"]*)" sees the following announcements(?: before "([^"]*)")?$/')]
	public function assertAnnouncements(string $user, ?string $before = null, ?TableNode $expected = null): void {
		$announcements = $this->getAnnouncements($user, $before === null ? 0 : $this->getAnnouncementId($before));
		$expected = array_map(
			fn (array $row): array => array_map($this->parseValue(...), $row),
			$expected->getHash(),
		);

		$actual = [];
		foreach ($announcements as $announcement) {
			if (is_array($announcement['groups'] ?? null)) {
				$announcement['groups'] = array_column($announcement['groups'], 'id');
				sort($announcement['groups']);
			}
			$row = [];
			foreach (array_keys($expected[0]) as $column) {
				$row[$column] = array_key_exists($column, $announcement) ? $announcement[$column] : 'ABSENT';
			}
			$actual[] = $row;
		}

		$bySubject = static fn (array $a, array $b): int => $a['subject'] <=> $b['subject'];
		usort($expected, $bySubject);
		usort($actual, $bySubject);
		if ($expected !== $actual) {
			throw new \RuntimeException('Unexpected announcements: ' . json_encode($announcements, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
		}
	}

	#[Then('/^user "([^"]*)" sees (\d+|no) announcements$/')]
	public function assertAnnouncementCount(string $user, string $count): void {
		$announcements = $this->getAnnouncements($user);
		if (count($announcements) !== (int)$count) {
			throw new \RuntimeException('Unexpected announcements: ' . json_encode($announcements, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
		}
	}

	protected function getAnnouncements(string $user, int $offset = 0): array {
		$this->sendOcs($user, 'GET', self::API . '/announcements', ['offset' => $offset]);
		$this->assertStatus(200);
		return $this->getData();
	}

	/**
	 * "UNKNOWN" is an announcement that does not exist
	 */
	protected function getAnnouncementId(string $subject): int {
		if ($subject === 'UNKNOWN') {
			return 0;
		}
		return $this->announcements[$subject] ?? throw new \RuntimeException('Announcement ' . $subject . ' was not created');
	}

	protected function getAnnouncementBody(string $subject, ?TableNode $options): array {
		return array_map($this->parseValue(...), $options?->getRowsHash() ?? []) + [
			'subject' => $subject,
			'message' => '',
			'plainMessage' => '',
			'groups' => [],
			'activities' => false,
			'notifications' => false,
			'emails' => false,
			'comments' => false,
		];
	}

	/**
	 * Table cells are JSON, falling back to plain strings. "a*5" is expanded to "aaaaa".
	 */
	protected function parseValue(string $value): mixed {
		$value = preg_replace_callback('/(\w)\*(\d+)/', static fn (array $match): string => str_repeat($match[1], (int)$match[2]), $value);
		return $value === 'null' ? null : json_decode($value, true) ?? $value;
	}

	/**
	 * Sends a request to the API of the app, which has to succeed unless the user only "tries to"
	 */
	protected function send(string $user, string $action, string $verb, string $url, array $body = []): void {
		$this->sendOcs($user, $verb, self::API . $url, $body);
		if (!str_starts_with($action, 'tries to')) {
			$this->assertStatus(200);
		}
	}

	protected function sendOcs(string $user, string $verb, string $url, array $body = []): void {
		$this->response = $this->client->request($verb, $this->baseUrl . 'ocs/v2.php' . $url, [
			'auth' => $user === 'anonymous' ? null : [$user, $user === 'admin' ? 'admin' : self::PASSWORD],
			'headers' => [
				'OCS-APIREQUEST' => 'true',
				'Accept' => 'application/json',
			],
			$verb === 'GET' ? 'query' : 'json' => $body,
		]);
	}

	protected function getData(): array {
		return json_decode((string)$this->response->getBody(), true)['ocs']['data'];
	}

	protected function assertStatus(int $expected): void {
		if ($this->response->getStatusCode() !== $expected) {
			throw new \RuntimeException('Unexpected status code ' . $this->response->getStatusCode() . ': ' . $this->response->getBody());
		}
	}
}
