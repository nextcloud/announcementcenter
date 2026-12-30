# SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
Feature: announcements
  Background:
    Given user "test1" exists
    And user "test2" exists
    And user "test1" is member of group "group1"
    And user "test2" is member of group "group2"

  Scenario: Announcement without groups is visible to everyone
    When user "admin" announces "Hello" with
      | message | World |
    Then user "admin" sees the following announcements
      | subject | message | author_id | level | mentions | groups       | comments | reactions | schedule_time | delete_time | notifications | notification_types                                        | edit_time | editor_id | editor |
      | Hello   | World   | admin     | null  | []       | ["everyone"] | false    | []        | null          | null        | false         | {"activities":false,"notifications":false,"emails":false} | null      | null      | null   |
    And user "test1" sees the following announcements
      | subject | message | author_id | groups | schedule_time | delete_time | notifications | notification_types |
      | Hello   | World   | admin     | null   | ABSENT        | ABSENT      | ABSENT        | ABSENT             |

  Scenario: Announcement options are stored
    When user "admin" announces "Hello" with
      | message    | "  Hi @test1  " |
      | level      | warning         |
      | comments   | true            |
      | reactions  | false           |
      | deleteTime | 4102444800      |
    Then user "admin" sees the following announcements
      | subject | message   | level   | mentions                         | comments | reactions | delete_time |
      | Hello   | Hi @test1 | warning | [{"id":"test1","label":"test1"}] | 0        | false     | 4102444800  |

  Scenario: Announcement is only visible to members of its groups
    When user "admin" announces "Hello" with
      | groups | ["group1"] |
    Then user "admin" sees the following announcements
      | subject | groups     |
      | Hello   | ["group1"] |
    And user "test1" sees the following announcements
      | subject | groups |
      | Hello   | null   |
    And user "test2" sees no announcements

  Scenario: Announcement to unknown groups is rejected
    When user "admin" tries to announce "Hello" with
      | groups | ["group1", "unknown"] |
    Then the request fails with 400 and error "A selected group does not exist"
    When user "admin" tries to announce "Hello" with
      | groups | [1, ["group1"]] |
    Then the request fails with 400 and error "A selected group does not exist"
    When user "admin" tries to announce "Hello" with
      | groups        | [["group1"]] |
      | scheduleTime  | 4102444800   |
    Then the request fails with 400 and error "A selected group does not exist"
    And user "admin" sees no announcements
    And user "test1" sees no announcements

  Scenario: Invalid announcements are rejected
    When user "admin" tries to announce ""
    Then the request fails with 400 and error "The subject is too long or empty"
    When user "admin" tries to announce "Long" with
      | subject | a*513 |
    Then the request fails with 400 and error "The subject is too long or empty"
    When user "admin" tries to announce "Hello" with
      | level | critical |
    Then the request fails with 400 and error "The level is invalid"
    When user "admin" tries to announce "Hello" with
      | groups | ["g*4000"] |
    Then the request fails with 400 and error "Too many groups selected"
    When user "admin" tries to announce "Hello" with
      | message | a*32001 |
    Then the request fails with 400 and error "The message is too long"
    When user "admin" tries to announce "Hello" with
      | scheduleTime | 1000000000 |
    Then the request fails with 400 and error "The publishing time is in the past"
    When user "admin" tries to announce "Hello" with
      | deleteTime | -1 |
    Then the request fails with 400 and error "The deletion time is in the past"
    When user "admin" tries to announce "Hello" with
      | scheduleTime | 4102444800 |
      | deleteTime   | 4102444799 |
    Then the request fails with 400 and error "The deletion time is before the publishing time"
    And user "admin" sees no announcements

  Scenario: Only admins can announce
    When user "test1" tries to announce "Hello"
    Then the request fails with 403 and error "Logged in user must be an announcer"
    When user "anonymous" tries to announce "Hello"
    Then the request fails with 401
    When user "anonymous" tries to list announcements
    Then the request fails with 401
    And user "admin" sees no announcements

  Scenario: Announcements are paginated
    Given user "admin" announces "One"
    And user "admin" announces "Two"
    And user "admin" announces "Three"
    Then user "admin" sees the following announcements before "Three"
      | subject |
      | One     |
      | Two     |
    When user "admin" announces "Four"
    And user "admin" announces "Five"
    And user "admin" announces "Six"
    And user "admin" announces "Seven"
    And user "admin" announces "Eight"
    Then user "admin" sees 7 announcements

  Scenario: Updating an announcement changes its content and audience
    Given user "admin" announces "Old" with
      | message | Before     |
      | groups  | ["group1"] |
    When user "admin" updates announcement "Old" with
      | subject   | New        |
      | message   | After      |
      | groups    | ["group2"] |
      | level     | info       |
      | comments  | true       |
      | reactions | false      |
    Then user "admin" sees the following announcements
      | subject | message | author_id | level | groups     | comments | reactions | editor_id | editor |
      | New     | After   | admin     | info  | ["group2"] | 0        | false     | admin     | admin  |
    And user "test1" sees no announcements
    And user "test2" sees the following announcements
      | subject | author_id | editor_id | editor |
      | New     | admin     | admin     | admin  |

  Scenario: Invalid updates are rejected
    Given user "admin" announces "Hello"
    When user "admin" tries to update announcement "Hello" with
      | subject | "" |
    Then the request fails with 400 and error "The subject is too long or empty"
    When user "admin" tries to update announcement "Hello" with
      | level | critical |
    Then the request fails with 400 and error "The level is invalid"
    When user "admin" tries to update announcement "Hello" with
      | groups | ["g*4000"] |
    Then the request fails with 400 and error "Too many groups selected"
    When user "admin" tries to update announcement "Hello" with
      | deleteTime | 1000000000 |
    Then the request fails with 400 and error "The deletion time is in the past"
    When user "admin" tries to update announcement "Hello" with
      | groups | ["unknown"] |
    Then the request fails with 400 and error "A selected group does not exist"
    When user "admin" tries to update announcement "UNKNOWN"
    Then the request fails with 404
    When user "test1" tries to update announcement "Hello" with
      | subject | Hacked |
    Then the request fails with 403 and error "Logged in user must be an announcer"
    And user "admin" sees the following announcements
      | subject | level |
      | Hello   | null  |

  Scenario: Scheduled announcement is hidden until it is published
    When user "admin" announces "Later" with
      | groups        | ["group1"] |
      | notifications | true       |
      | scheduleTime  | 4102444800 |
    Then user "admin" sees the following announcements
      | subject | groups     | schedule_time | notifications | notification_types                                       |
      | Later   | ["group1"] | 4102444800    | false         | {"activities":false,"notifications":true,"emails":false} |
    And user "test1" sees no announcements
    When user "admin" updates announcement "Later" with
      | groups       | ["group2"] |
      | activities   | true       |
      | scheduleTime | 4102444800 |
    Then user "admin" sees the following announcements
      | subject | groups     | schedule_time | notifications | notification_types                                       |
      | Later   | ["group2"] | 4102444800    | false         | {"activities":true,"notifications":false,"emails":false} |
    And user "test2" sees no announcements
    When user "admin" updates announcement "Later" with
      | groups        | ["group2"] |
      | notifications | true       |
    Then user "admin" sees the following announcements
      | subject | groups     | schedule_time | notifications | notification_types                                       |
      | Later   | ["group2"] | null          | true          | {"activities":false,"notifications":true,"emails":false} |
    And user "test1" sees no announcements
    And user "test2" sees 1 announcements

  Scenario: Notification types can not be changed after publishing
    Given user "admin" announces "Hello" with
      | activities    | true |
      | notifications | true |
    When user "admin" updates announcement "Hello" with
      | emails | true |
    Then user "admin" sees the following announcements
      | subject | notification_types                                      |
      | Hello   | {"activities":true,"notifications":true,"emails":false} |

  Scenario: Notifications can be removed and sent again
    Given user "admin" announces "Hello" with
      | notifications | true |
    And user "admin" sees the following announcements
      | subject | notifications |
      | Hello   | true          |
    When user "admin" removes notifications of announcement "Hello"
    Then user "admin" sees the following announcements
      | subject | notifications |
      | Hello   | false         |
    When user "admin" updates announcement "Hello" with
      | notify | true |
    Then user "admin" sees the following announcements
      | subject | notifications |
      | Hello   | true          |

  Scenario: Notifications for added groups can be removed
    Given user "admin" announces "Hello" with
      | groups        | ["group1"] |
      | notifications | true       |
    And user "admin" removes notifications of announcement "Hello"
    When user "admin" updates announcement "Hello" with
      | groups | ["group1","group2"] |
    Then user "admin" sees the following announcements
      | subject | notifications |
      | Hello   | true          |
    When user "admin" removes notifications of announcement "Hello"
    Then user "admin" sees the following announcements
      | subject | notifications |
      | Hello   | false         |

  Scenario: Only admins can remove notifications of existing announcements
    Given user "admin" announces "Hello" with
      | notifications | true |
    When user "test1" tries to remove notifications of announcement "Hello"
    Then the request fails with 403 and error "Logged in user must be an announcer"
    When user "admin" tries to remove notifications of announcement "UNKNOWN"
    Then the request fails with 404
    And user "admin" sees the following announcements
      | subject | notifications |
      | Hello   | true          |

  Scenario: Deleting an announcement
    Given user "admin" announces "Hello"
    And user "admin" announces "World"
    When user "test1" tries to delete announcement "Hello"
    Then the request fails with 403 and error "Logged in user must be an announcer"
    When user "admin" deletes announcement "Hello"
    And user "admin" deletes announcement "UNKNOWN"
    Then user "admin" sees the following announcements
      | subject |
      | World   |
    And user "test1" sees 1 announcements
