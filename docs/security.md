<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Security and data handling

This document describes the rules the Announcement center enforces, who may do what, which data it handles and what it logs. It is meant for administrators who delegate the announcer role and for developers changing the app.

## Roles

| Role | Who | Configured by |
| --- | --- | --- |
| Reader | Every logged in user | – |
| Announcer | Members of the groups in the app config `admin_groups` (default: `admin`) | Administrators, in the settings dialog of the app |
| Administrator | Members of the `admin` group of the instance | Server |

An announcer is not an administrator of the instance, unless `admin_groups` only contains `admin`. The config key and some names in the code still say "admin" for announcers.

## Input validation and limits

All rules are enforced on the server, for the API and for `occ announcementcenter:announce` alike. Creating and editing use the same checks.

| Field | Rule |
| --- | --- |
| Subject | Required, surrounding whitespace is removed, at most 512 bytes. Line breaks are shown as spaces |
| Message | Optional markdown, surrounding whitespace is removed, at most 32 000 characters and 50 mentions |
| Plain text message | Generated on the server from the message, it is used for emails and can not be sent by the client |
| Groups | A list of ids of existing groups, of existing teams as `team:<id>`, or `everyone`. An empty list means everyone. The list is limited to 4 000 characters in its JSON form |
| Level | Empty or one of `info`, `success`, `warning`, `error` |
| Publishing time | Unix timestamp, not in the past |
| Deletion time | Unix timestamp, not in the past and not before the publishing time |
| Reaction | One of 👍 👎 😄 🎉 😕 ❤️ 🚀 👀, once per user and announcement |

Further rules:

* The publishing time and the notification types (activities, notifications, emails) can only be changed until the announcement is published.
* A time that is not changed by an edit is not checked again, so an announcement can still be edited when its time has passed.
* When none of the groups of a scheduled announcement exists anymore at its publishing time, it is not published. It stays scheduled and an error is logged.
* A request that breaks a rule is answered with `400`, a request without the needed permission with `403`, a request for an announcement the user can not see with `404`, and a request above a limit with `429`. Two requests answer `200` without revealing whether the announcement exists: deleting an announcement that does not exist, and marking the own notification of an announcement as read.

### Teams

With the Teams app enabled, an announcement can also be published to teams. A team is handled like a group, its id is prefixed with `team:` wherever groups are given, stored or logged.

* Members are the users the Teams app reports for the team, including members of teams and groups that are a member of it. Visibility is only given to the teams the Teams app lists for the user, so a user that is only a member through another team is notified, but does not see the announcement.
* Announcers find teams with the autocomplete of the server, which only returns the teams the Teams app shows to them.
* Announcers can only announce to teams they are a member of, also when `restrict_to_own_groups` is disabled. Administrators can announce to every team they know the id of. A request for another team is answered with `403`, whether the team exists or not.
* The owner and the admins of a team can announce to that team without being an announcer, unless an administrator disables `team_owners_announce` (default: on). They can not announce to groups, to everyone or to teams they are only a member or moderator of, also not as administrator of the server. They can see and manage their own announcements and the ones that are only visible to teams they are owner or admin of, including announcements of announcers. The role is checked when an announcement is saved, like the membership of announcers.
* The name of a team is only returned to announcers the Teams app shows the team to. Other announcers who can manage the announcement get a placeholder instead of the name. They can keep the team when they edit the announcement, but not add it to another one.
* A group whose id starts with `team:` can not be announced to.
* When a team is deleted, it is removed from the audience of all announcements like a deleted group.
* The list API and the app page accept a `team`, to only show the published announcements of that team. Users that are not a member of the team get an empty list, also announcers and administrators.
* The Teams app lists the subjects of the 5 latest published announcements of a team as resources of the team, to the users it shows the resources of the team to.
* A link to the announcements of a team is shown as a widget with the announcements, in the Teams app and wherever links are previewed, e.g. in Talk. The link is only resolved for members of the team, and the widget loads the announcements with the list API as the user who looks at it. Announcements can be read and reacted to in the widget, but not posted, edited or deleted. The preview is cached per user by the server, so a new member can see a plain link for a while.
* Every team has the list of its announcements in its navigation in the Teams app. The entry shows the widget described above, it gives no access and does not allow to announce. The app stores nothing for it, and it can not be removed from a team.
* When the Teams app is disabled, announcements that were only published to teams are visible to nobody. Their teams are kept and work again when the app is enabled.

Limits per user:

| Action | Limit |
| --- | --- |
| Create an announcement | 20 per hour |
| Edit an announcement | 20 per hour |
| Add a reaction | 100 per hour |
| Remove a reaction | 100 per hour |

Other limits: the list API returns 7 announcements per request, the users of a reaction are limited to the first 50, and the group search for announcers returns at most 25 groups.

## Authorization

### Readers

* A published announcement is visible to the members of its groups, or to every user when it is published to `everyone`. Scheduled announcements are not visible to readers.
* The groups are resolved when the announcement is published. When a group is deleted later, the announcement is no longer visible through it.
* Readers can react when reactions are enabled for the announcement, and comment when comments are enabled. Both require that they can see the announcement.
* Readers see who gave a reaction. Once reactions are disabled for an announcement, the users are no longer returned.
* Readers see the author, and for edited announcements the last editor and the time of the edit.
* Readers do not see the groups, the publishing and deletion time, the notification types or whether notifications exist. These fields are only returned to announcers who can manage the announcement.

### Announcers

By default announcers have full power over all announcements. They can:

* read, edit and delete every announcement, including scheduled ones and those published to groups they are not a member of, and read its comments
* announce to every group and to everyone
* search all groups of the instance by name, independent of the sharing settings
* send notifications and emails to all users of the audience, again when editing, and remove the notifications of an announcement for all users

Editing keeps the original author. Any announcer who can manage an announcement can edit it.

Administrators can enable `restrict_to_own_groups` (default: off). Announcers who are not administrators can then only:

* announce to groups they are a member of, and not to everyone
* see and manage their own announcements and the ones that are only visible to groups they are a member of
* search their own groups

The membership of the announcer is checked when a scheduled announcement is saved, not when it is published. An announcer who leaves a group afterwards still has that announcement published to it.

Creating, editing and deleting announcements does not ask for the password again. Changing `admin_groups`, `restrict_to_own_groups` and `team_owners_announce` does.

### Mentions

A mention of an existing user (`@userid`) is shown with the display name of that user to every reader of the announcement. This is independent of the sharing settings that limit the user search. Announcers can therefore tell whether a user id exists.

### Links

Links in the message open in a new tab without a warning. The browser does not pass the opener or the referrer to the target.

### Command line

The `occ announcementcenter:*` commands need shell access to the server and do not check any of the permissions above. `announcementcenter:announce` posts in the name of the user it is given.

## Communication

The app does not open connections to other systems itself. Everything goes through the server:

| Channel | Sent by | Content |
| --- | --- | --- |
| Email | Mail configuration of the server | Subject, plain text message and a link, one mail per recipient |
| Notifications and push | Notifications app | Author, subject and message |
| Activities | Activity app | Author and id of the announcement |
| Webhooks | `webhook_listeners` app, when an administrator configured a listener for `OCA\AnnouncementCenter\Events\AnnouncementPublished` | Subject, message, plain text message, publishing and deletion time |

Recipients are the members of the groups of the announcement that have logged in at least once and are enabled. Guests are only included when the app is on the allow list of the guests app. Push notifications are prepared right after the recipients are selected and are not checked a second time.

Sending is done by a background job, so it depends on the background jobs of the server being executed. This job is the resource-heavy part of the app: it handles all recipients of an announcement in one run. Activities and notifications are sent in batches of 500, emails one by one. Scheduled publishing and deletion are done by a second job that runs at most once per minute, so both can be late by the interval of the background jobs.

## Data handled by the app

| Data | Where | Who can read it |
| --- | --- | --- |
| Subject, message, level, times of an announcement | `announcements` table | Readers of its groups, all announcers (see above) |
| Author and last editor (user ids) | `announcements` table | Readers of the announcement |
| Target groups | `announcements` and `announcements_map` tables | Announcers |
| Reactions (user id and emoji) | `announcements_reactions` table | Readers of the announcement |
| Mentioned user ids | Part of the message | Readers of the announcement |
| Comments | Comments of the server | Readers of the announcement |
| Notifications and activities | Notifications and Activity app | The recipient |
| Email addresses of the recipients | Not stored, read from the account when the mail is sent | – |
| Queued jobs (announcement id, notification types, group ids) | Background jobs of the server | – |
| Number of unread announcements per user | Cache, 5 minutes | – |
| `admin_groups`, `restrict_to_own_groups`, `team_owners_announce` and the feature toggles | App config | Administrators |

Announcements can contain personal data and internal information. Their confidentiality depends on the groups they are published to and on who is an announcer.

### Retention

* An announcement is kept until an announcer deletes it, `occ announcementcenter:delete` is used, or its deletion time is reached.
* Deleting an announcement also deletes its group links, reactions, comments and notifications. Activities and emails that were already sent are not removed.
* When a user is deleted, their reactions are deleted. Their announcements are kept without author, and they are removed as last editor. The interface, notifications and activities show "Deleted user" instead. The activity of an announcement that was deleted as well keeps the id of the author.
* When a group is deleted, it is removed from the audience of all announcements, published and scheduled, and from `admin_groups`. An announcement that loses all its groups this way is visible to nobody, a scheduled one is not published. It only gets an audience again when an announcer selects groups or everyone while editing it.

## Logging

### Audit log

When the `admin_audit` app is enabled, the following is written to the audit log:

* The operations of this app that are listed in the [README](../README.md#audit-log): announcements created, published, updated and deleted, notifications removed, and denied requests.
* Changes of `admin_groups`, `restrict_to_own_groups` and the other app config values, as the server operations `config.app_value.updated` and `config.app_value.deleted`.

Audit entries contain the id of the announcement, its groups and the actor, but not the subject or the message.

### Server log

| Level | Entry | Contains |
| --- | --- | --- |
| Info | Announcement posted, updated or deleted through the API | User id and id of the announcement |
| Info | Announcement posted, deleted or notifications removed with `occ` | Author and id of the announcement |
| Info | Scheduled announcement published or expired announcement deleted | Id of the announcement |
| Info | Request denied | User id and what was tried |
| Warning | Recipient without a valid email address | User id |
| Error | Email could not be sent | User id of the recipient and the exception of the mailer, which can contain the email address |
| Error | Scheduled announcement could not be published or deleted | Id and exception |
| Debug | Scheduler started and finished | – |

The subject and the message of an announcement are never logged.

## Reporting security issues

Please report security issues through [HackerOne](https://hackerone.com/nextcloud) and not as a public issue.

The [security policy of the Nextcloud server](https://github.com/nextcloud/server/blob/master/SECURITY.md) applies to this app. It describes what to include in a report, when to expect an answer, how fixes are released and which versions are supported.

The dependencies of a release are the ones pinned in `composer.lock` and `package-lock.json` of its tag. A software bill of materials (SBOM) is not published with the releases, it is available on request.
