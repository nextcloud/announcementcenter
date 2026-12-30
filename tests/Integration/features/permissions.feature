# SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
Feature: permissions
  Background:
    Given user "test1" exists
    And user "test2" exists
    And user "test1" is member of group "posters"
    And user "test1" is member of group "group1"
    And user "test2" is member of group "group2"
    And app config "admin_groups" is set to ["admin","posters"]

  Scenario: Members of the admin groups manage all announcements
    Given user "admin" announces "Hello" with
      | groups | ["group2"] |
    When user "test1" announces "World" with
      | groups | ["group2"] |
    And user "test1" updates announcement "Hello" with
      | subject | Updated |
    And user "test1" removes notifications of announcement "Updated"
    Then user "test1" sees the following announcements
      | subject | author_id | groups       |
      | Updated | admin     | ["everyone"] |
      | World   | test1     | ["group2"]   |
    When user "test1" deletes announcement "Updated"
    Then user "admin" sees 1 announcements
    When user "test2" tries to announce "Hello"
    Then the request fails with 403 and error "Logged in user must be an announcer"

  Scenario: Administrators outside of the admin groups can not announce
    Given app config "admin_groups" is set to ["posters"]
    When user "admin" tries to announce "Hello"
    Then the request fails with 403 and error "Logged in user must be an announcer"

  Scenario: Members of the admin groups can search all groups
    When user "test1" searches groups for "group"
    Then the response data is
      """
      [{"id":"group1","label":"group1"},{"id":"group2","label":"group2"}]
      """
    When user "test2" tries to search groups for "group"
    Then the request fails with 403 and error "Logged in user must be an announcer"

  Scenario: Restricted posters can only announce to their own groups
    Given app config "restrict_to_own_groups" is set to yes
    When user "test1" announces "Hello" with
      | groups | ["group1"] |
    And user "test1" tries to announce "Other" with
      | groups | ["group2"] |
    Then the request fails with 403 and error "You can only announce to groups you are a member of"
    When user "test1" tries to announce "Both" with
      | groups | ["group1","group2"] |
    Then the request fails with 403 and error "You can only announce to groups you are a member of"
    When user "test1" tries to announce "Everyone"
    Then the request fails with 403 and error "You can only announce to groups you are a member of"
    When user "test1" tries to update announcement "Hello" with
      | groups | ["group2"] |
    Then the request fails with 403 and error "You can only announce to groups you are a member of"
    And user "admin" sees the following announcements
      | subject | author_id | groups     |
      | Hello   | test1     | ["group1"] |

  Scenario: Restricted posters can only manage announcements of their own groups
    Given user "admin" announces "Mine" with
      | groups | ["group1"] |
    And user "admin" announces "Shared" with
      | groups        | ["group1","group2"] |
      | notifications | true                |
    And user "admin" announces "Other" with
      | groups        | ["group2"] |
      | notifications | true       |
    And app config "restrict_to_own_groups" is set to yes
    Then user "test1" sees the following announcements
      | subject | groups     | notifications |
      | Mine    | ["group1"] | false         |
      | Shared  | null       | ABSENT        |
    When user "test1" updates announcement "Mine" with
      | message | Updated    |
      | groups  | ["group1"] |
    And user "test1" tries to update announcement "Shared" with
      | groups | ["group1"] |
    Then the request fails with 403
    When user "test1" tries to update announcement "Other" with
      | groups | ["group1"] |
    Then the request fails with 404
    When user "test1" tries to remove notifications of announcement "Shared"
    Then the request fails with 403
    When user "test1" tries to remove notifications of announcement "Other"
    Then the request fails with 404
    When user "test1" tries to delete announcement "Shared"
    Then the request fails with 403
    When user "test1" deletes announcement "Other"
    And user "test1" deletes announcement "Mine"
    Then user "admin" sees the following announcements
      | subject | author_id | groups              | notifications |
      | Shared  | admin     | ["group1","group2"] | true          |
      | Other   | admin     | ["group2"]          | true          |

  Scenario: Restricted posters keep access to their own scheduled announcements
    Given app config "restrict_to_own_groups" is set to yes
    When user "test1" announces "Later" with
      | groups       | ["group1"] |
      | scheduleTime | 4102444800 |
    Then user "test1" sees the following announcements
      | subject | groups     | schedule_time |
      | Later   | ["group1"] | 4102444800    |

  Scenario: Restricted posters can only search their own groups
    Given app config "restrict_to_own_groups" is set to yes
    When user "test1" searches groups for "group"
    Then the response data is
      """
      [{"id":"group1","label":"group1"}]
      """

  Scenario: Administrators are not restricted to their own groups
    Given user "test1" announces "Hello" with
      | groups | ["group1"] |
    And app config "restrict_to_own_groups" is set to yes
    When user "admin" announces "Everyone"
    And user "admin" updates announcement "Hello" with
      | groups | ["group2"] |
    And user "admin" searches groups for "group"
    Then the response data is
      """
      [{"id":"group1","label":"group1"},{"id":"group2","label":"group2"}]
      """
    And user "admin" sees the following announcements
      | subject  | author_id | groups       |
      | Everyone | admin     | ["everyone"] |
      | Hello    | test1     | ["group2"]   |

  Scenario: A new group does not inherit the access of a deleted group with the same id
    Given user "admin" announces "Hello" with
      | groups | ["group1"] |
    When group "group1" is deleted
    And group "posters" is deleted
    And user "test2" is member of group "group1"
    And user "test2" is member of group "posters"
    Then user "test2" sees no announcements
    And user "admin" sees the following announcements
      | subject | groups |
      | Hello   | []     |
    When user "admin" tries to update announcement "Hello" with
      | groups | [] |
    Then the request fails with 400 and error "The groups of this announcement do not exist anymore, select who should see it"
    And user "test2" sees no announcements
    When user "test2" tries to announce "World"
    Then the request fails with 403 and error "Logged in user must be an announcer"

  Scenario: A new group does not inherit the scheduled announcements of a deleted group with the same id
    Given user "admin" announces "Later" with
      | groups       | ["group1"] |
      | scheduleTime | 4102444800 |
    When group "group1" is deleted
    And user "test2" is member of group "group1"
    Then user "admin" sees the following announcements
      | subject | groups | schedule_time |
      | Later   | []     | 4102444800    |
    When user "admin" tries to update announcement "Later" with
      | groups | [] |
    Then the request fails with 400 and error "The groups of this announcement do not exist anymore, select who should see it"

  Scenario: Announcements of a deleted user are kept without author
    Given app config "restrict_to_own_groups" is set to yes
    And user "test1" announces "Hello" with
      | groups | ["group1"] |
    When user "test1" is deleted
    Then user "admin" sees the following announcements
      | subject | author_id | author       | groups     |
      | Hello   |           | Deleted user | ["group1"] |
    When user "test1" exists
    And user "test1" is member of group "posters"
    Then user "test1" sees no announcements
    When user "test1" tries to update announcement "Hello" with
      | subject | Taken over |
    Then the request fails with 404

  Scenario: Edits of a deleted user are kept without editor
    Given user "admin" announces "Hello"
    And user "test1" updates announcement "Hello" with
      | subject | Updated |
    And user "admin" sees the following announcements
      | subject | author_id | editor_id | editor |
      | Updated | admin     | test1     | test1  |
    When user "test1" is deleted
    Then user "test2" sees the following announcements
      | subject | author_id | author | editor_id | editor       |
      | Updated | admin     | admin  |           | Deleted user |
