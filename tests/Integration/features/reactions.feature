# SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
Feature: reactions
  Background:
    Given user "test1" exists
    And user "test2" exists
    And user "test2" is member of group "group2"
    And user "admin" announces "Hello"

  Scenario: Users react to an announcement
    When user "test1" adds reaction "👍" to announcement "Hello"
    Then the response data is
      """
      [{"reaction":"👍","count":1,"self":true}]
      """
    When user "test2" adds reaction "🎉" to announcement "Hello"
    And user "test2" adds reaction "👍" to announcement "Hello"
    Then the response data is
      """
      [{"reaction":"👍","count":2,"self":true},{"reaction":"🎉","count":1,"self":true}]
      """
    And user "admin" sees the following announcements
      | subject | reactions                                                                           |
      | Hello   | [{"reaction":"👍","count":2,"self":false},{"reaction":"🎉","count":1,"self":false}] |
    When user "admin" gets users of reaction "👍" on announcement "Hello"
    Then the response data is
      """
      [{"id":"test1","label":"test1"},{"id":"test2","label":"test2"}]
      """

  Scenario: Reacting twice counts once
    When user "test1" adds reaction "👍" to announcement "Hello"
    And user "test1" adds reaction "👍" to announcement "Hello"
    Then the response data is
      """
      [{"reaction":"👍","count":1,"self":true}]
      """

  Scenario: Users remove their own reaction
    Given user "test1" adds reaction "👍" to announcement "Hello"
    And user "test2" adds reaction "👍" to announcement "Hello"
    When user "test1" removes reaction "🎉" from announcement "Hello"
    And user "test1" removes reaction "👍" from announcement "Hello"
    Then the response data is
      """
      [{"reaction":"👍","count":1,"self":false}]
      """

  Scenario: Unsupported reactions are rejected
    When user "test1" tries to add reaction "🦄" to announcement "Hello"
    Then the request fails with 400
    When user "test1" tries to remove reaction "🦄" from announcement "Hello"
    Then the request fails with 400
    When user "test1" tries to get users of reaction "🦄" on announcement "Hello"
    Then the request fails with 400
    And user "admin" sees the following announcements
      | subject | reactions |
      | Hello   | []        |

  Scenario: Reactions can be disabled
    Given user "admin" announces "Quiet" with
      | reactions | false |
    When user "test1" tries to add reaction "👍" to announcement "Quiet"
    Then the request fails with 403
    When user "test1" tries to remove reaction "👍" from announcement "Quiet"
    Then the request fails with 403

  Scenario: Users of reactions are hidden once reactions are disabled
    Given user "admin" announces "Hello"
    And user "test1" adds reaction "👍" to announcement "Hello"
    When user "admin" updates announcement "Hello" with
      | reactions | false |
    And user "test2" tries to get users of reaction "👍" on announcement "Hello"
    Then the request fails with 403

  Scenario: Users can not react to announcements they can not see
    Given user "admin" announces "Secret" with
      | groups | ["group2"] |
    And user "test2" adds reaction "👍" to announcement "Secret"
    When user "test1" tries to add reaction "👍" to announcement "Secret"
    Then the request fails with 404
    When user "test1" tries to remove reaction "👍" from announcement "Secret"
    Then the request fails with 404
    When user "test1" tries to get users of reaction "👍" on announcement "Secret"
    Then the request fails with 404
    When user "test1" tries to add reaction "👍" to announcement "UNKNOWN"
    Then the request fails with 404
    When user "anonymous" tries to add reaction "👍" to announcement "Hello"
    Then the request fails with 401

  Scenario: Reactions of deleted users are removed
    Given user "test1" adds reaction "👍" to announcement "Hello"
    When user "test1" is deleted
    Then user "admin" sees the following announcements
      | subject | reactions |
      | Hello   | []        |
