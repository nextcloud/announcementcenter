<!--
  - SPDX-FileCopyrightText: 2015-2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Announcement center

[![REUSE status](https://api.reuse.software/badge/github.com/nextcloud/announcementcenter)](https://api.reuse.software/info/github.com/nextcloud/announcementcenter)

![](docs/AnnouncementCenterFrontpage.png)

Announce your maintenance window 🎛️, introduce a new colleague 👤 or make sure everyone knows about the big event next month 📅

* 🖌️ Markdown support
* 📑 Comments including @-mentions
* 👪 Group permissions
* ⭕ Dashboard integration
* ⚡ Activities integration
* 🔔 Notifications integration

For further information see the [Changelog](https://github.com/nextcloud/announcementcenter/wiki/Changelog).

## Audit log

When the `admin_audit` app is enabled, these actions are written to the audit log. On Nextcloud 36 and later each entry carries the operation id. Announcers are the members of the groups that are allowed to post announcements.

| Operation | Logged when |
| --- | --- |
| `announcementcenter.announcement.created` | An announcer posts an announcement (id and target groups) |
| `announcementcenter.announcement.published` | A scheduled announcement is published by the background job (id and target groups) |
| `announcementcenter.announcement.updated` | An announcer edits an announcement (id, target groups, the changed fields and whether users were notified again) |
| `announcementcenter.announcement.deleted` | An announcer deletes an announcement, or it is deleted by the background job at its deletion time |
| `announcementcenter.announcement_notifications.deleted` | An announcer removes the notifications of an announcement |
| `announcementcenter.request.denied` | A user without the required permission tries to post, edit or delete an announcement, remove its notifications or search groups |

Actions of the `occ` commands and the background job are not performed by a logged in user. Their entries name `occ` or `cron` as actor instead, and `occ announcementcenter:announce` also logs the author it was given.

The validation rules, the permissions of announcers, the handled data and the full list of log entries are described in [Security and data handling](docs/security.md).

---

### 🛠️ State of maintenance

While there are many things that could be done to further improve this app, the app is currently maintained with **limited effort**, due to the following reasons:

* The main target use-cases are working fine
* I'm a backend developer, but the next bigger features (inline attachments, emoji picker, mentions, reactions, …) require more frontend knowledge and time
* My work-focus shifted away from this app

I will continue to provide the level of maintenance I can afford, which is:

* Taking care that the app continues to work
* Make sure an update is available for compatibility with new Nextcloud server releases
* Provide feedback and background information to new or existing features

While I'm personally limited in resources to further advance this app I would be more than excited if you want to collaborate with me. I will merge pull requests for new features and frontend fixes.
