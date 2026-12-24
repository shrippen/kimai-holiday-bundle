# Working Hours & Holidays

Open-source Kimai plugin for working hours, overtime, absences, and public holidays — an alternative to the commercial [WorkContractBundle / Controlling](https://www.kimai.org/en/store/controlling.html) plugin.

**Requires [Kimai](https://www.kimai.org/) ≥ 2.64.** Do **not** install alongside `WorkContractBundle`; remove the commercial plugin first. Permission names and UX intentionally overlap so existing docs and habits transfer.

> **Status:** vibe-coded and early. Tested in Kimai 2.67 only, with the default role permissions.

**Tested rights on absences** (`dev/tests/RolePermissionsTest.php`, through the web pages):

| Role | Own | Member of a led team, or user in no team | User of another team |
|---|---|---|---|
| `ROLE_USER` | view, create, edit, delete, calendar link | – | – |
| `ROLE_TEAMLEAD` | view, create, edit, delete, calendar link | view, approve, reject, undo | – |
| `ROLE_ADMIN`, `ROLE_SUPER_ADMIN` | all | all | all |

*view* includes the CSV export and the absence calendar. *all*: view, create, edit, approve, reject, delete, undo,
calendar link (show and renew the personal ICS link). Also tested: request → approve → edit (back to *Requested*) →
reject, with the vacation balance. The API has its own tests (`dev/tests/ApiPermissionsTest.php`, without
`ROLE_SUPER_ADMIN`); unlike the pages, it can ask for approval again without an edit.

**Not tested:** custom role permissions on the pages, undo after losing the right to approve, other Kimai
versions, the buttons in a real browser, and rights outside absences (working times, contracts, bookings, public holidays).

| | |
|---|---|
| **Kimai plugin id** | `HolidayBundle` |
| **License** | [GPL-3.0-or-later](LICENSE) |
| **PHP** | ≥ 8.1 |

## Features

- Extends **Profil → Arbeitsvertrag** with vacation days, public-holiday group, and contract start/end
- Extends **Arbeitsvertrag / Arbeitszeiten** (adds **Abwesenheit** — no duplicate sidebar section)
- Absences and public holidays in the core Arbeitszeiten year view (including known future days)
- Absences: vacation (half-day), sickness (+ relative), time off in lieu (Freizeitausgleich), other — approval workflow with bulk approve/reject and undo, email notifications in each recipient's language, with a link to the absence page; requests also go to the supervisor or, without one, to the leads of the person's teams who may approve them
- Edit absences (resets approval when the type requires it)
- Vacation balance (taken, requested, sick days, remaining) on the absence page, with leftover days of the previous year if you want
- Manual bookings, month PDF and month lock on the working-times page
- Per-user ICS calendar feed (public holidays + approved absences) for Outlook / Google / Apple
- Public holiday groups, manual entry and editing, ICS import (curated calendars + custom ICS URL) and sync
- Absences & public holidays on the Kimai calendar
- Absence calendar team report (year or month, requested vs. approved) + CSV export
- System settings: calculation modes (compensate vs reduce), comment required, workday timesheet restriction, auto absence timesheets, update check
- REST API under `/api/holiday/...`

## Installation

1. Remove `WorkContractBundle` if it is installed.
2. Install this plugin as **`HolidayBundle`** under Kimai’s plugins directory (the folder must contain `HolidayBundle.php`).

### From GitHub

```bash
cd /path/to/kimai/var/plugins
git clone https://github.com/shrippen/kimai-holiday-bundle.git HolidayBundle
```

Or download a release archive and extract it to `var/plugins/HolidayBundle/`.

### Activate

```bash
bin/console kimai:reload -n
bin/console kimai:bundle:holiday:install
```

### Docker

Kimai’s app root in the official image is `/opt/kimai/`. Use the full console path, as `www-data` (cache files written as root cause errors 500):

```bash
# Example: plugin mounted at /opt/kimai/var/plugins/HolidayBundle
docker exec -it -u www-data CONTAINER /opt/kimai/bin/console kimai:reload -n
docker exec -it -u www-data CONTAINER /opt/kimai/bin/console kimai:bundle:holiday:install
```

Public-holiday **Import** fetches an ICS calendar over HTTPS (Germany: [ics.tools](https://ics.tools/); other countries: Google holiday calendars or a custom URL). Stored feeds can be refreshed with:

```bash
bin/console kimai:bundle:holiday:sync-ics
```

A calendar that fails does not stop the others; the command names the failed groups and exits with code 1.

Schedule that on the **host** if you want automatic updates (the official image has no cron).

3. Assign permissions under **System → Roles** (section *Working Hours & Holidays*).

## Usage

### Absences

**Employment contract → Absences** lists the absences of one user and year (`/holiday/absence/{year}`, `?user=` for other
users you may access). The tiles at the top show vacation taken, vacation requested, sick days and the remaining vacation
(entitlement from **Profile → Employment contract**).

Leftover vacation moves to the next year once **System → Settings → Carry over vacation** names the first year to carry
over from. Carried days expire at the end of the chosen month (March unless changed) and can be limited to a maximum;
days taken or booked off by then use carried days first (bookings that add days by then are offset against those that
deduct). They are worked out from the recorded data and the entitlement in the contract today, so a later change to either also
changes them; correct a wrong year with a manual booking. A year without any booking, absence or timesheet carries nothing, neither does an overdrawn one. Leftover days booked by hand so far count
in addition: balance them first.

- **Create** opens the absence form in a modal. Vacation, time off in lieu and "other" absences start as *Requested*;
  sickness is approved immediately.
- Without the system setting **Allow half days for holidays** (on by default), new or changed vacation cannot be a half day;
  stored half days stay valid but can only be edited as full days. Other absence types are not affected.
- Click a row (or **… → Edit**) to change an absence. Saving an approved absence that needs approval sets it back to
  *Requested*.
- Approvers select requested absences with the checkboxes and use **Approve** / **Reject** below the table, or the row menu.
  Both run immediately; the notice offers **Undo**, which sets the absences back to *Requested*. Undo works for
  15 minutes, only for the approver who acted, in the same browser session, and only for absences nobody changed since.
- **… → Delete** asks for confirmation. Timesheets created for the absence are removed, exported ones are kept.
- **Export** downloads the year as CSV (UTF-8), in your language. Columns: user, type, status, start, end (YYYY-MM-DD), days counted in that year, half day, duration in hours, comment. Numbers have the decimal sign of your language.

### Personal calendar (ICS)

**Personal calendar (ICS)** on the absence page shows your subscription link (public holidays and approved absences) for
Outlook, Google Calendar or Apple Calendar. **Regenerate link** makes the old link invalid.

### Absence calendar

**Reporting → Absence calendar** shows the absences of your teams per year or month (`/holiday/absence-calendar/{year}`
or `/{year}/{month}`). Approved absences and each user's public holidays are shown as bars,
requested absences as faded icons; today is framed. Filter by team with the team picker.

### Public holidays

**Administration → Public holidays** manages public holiday groups. Select a group on the left, then add single holidays,
import a calendar (curated ICS feeds or a custom HTTPS URL) or sync a subscribed group. The number of imported holidays
is shown after the import. Holidays (date, name, half day) and groups can be edited from their row menu. Sync and import
keep an edited name or half day, but add an imported holiday again on its original date if you moved it.

### Manual bookings

**Employment contract → Working times**, absence menu (umbrella icon) next to the user picker → **Manual booking**, adds working time or vacation days to a user's balance. Bookings
cannot be edited; book the opposite amount to correct a mistake. The same menu opens the month PDFs.

A month PDF lists target hours, hours worked and difference of the month and of each day, with the public holiday or
kind of absence of a day. It is in the language of the page; dates and durations follow your Kimai format.

### Month lock

**Employment contract → Working times**, row menu (**…**) of a month → **Lock absences and bookings** / **Unlock absences and bookings**.
Absences of a locked month cannot be created, changed, approved, rejected or deleted, by anyone, and
manual bookings cannot be added there: book corrections in an open month. Timesheets stay editable. Locking a month
also locks the earlier months of that year; unlocking also unlocks the later ones. Locked months show an umbrella
with a lock next to their name.

This is not Kimai's month approval (lock icon in the first column), which freezes target and actual hours and blocks
absences up to the approved date. The plugin lock neither sets nor removes it.

## Update notice

If there is a newer release, the absence page shows a notice with a link to the release page.

- Fetched: `https://shrippen.github.io/versions.json`, without parameters, at most once a day; without a
  connection, again on the next visit of the page.
- Only in the browser of users with the `plugins` permission.
- Nothing is downloaded or installed.
- Switch it off: **System → Settings → Working Hours & Holidays → Check for updates**.

## User interface

The plugin pages follow the shared UI guidelines and kit for Kimai plugins
([kimai-plugin-ui](https://github.com/shrippen/Kante/tree/main/kimai/kit), `GUIDELINES.md` and `CHECKLIST.md`): Kimai page header with
actions, period navigator, Kimai data tables with row menu, status badges, KPI tiles, Kimai modals for forms and
confirmations. The kit is copied to `Resources/views/_kit/` and `Resources/translations/kpu.*.xlf` with
`kimai/kit/bin/sync.sh` in [Kante](https://github.com/shrippen/Kante) and must not be edited here.

Translation keys of this plugin all start with `holiday.`.

## Permissions

| Permission | Purpose |
|---|---|
| `hours_own_profile` / `hours_other_profile` | Working times screen |
| `contract_other_profile` | Edit other users’ contracts |
| `view_booking_contract` / `create_booking_contract` | PDF / manual bookings |
| `approve_times_contract` / `unlock_times_contract` | Lock / unlock a month for absences and manual bookings |
| `workdays_override_timesheet` | Bypass workday timesheet restriction |
| `absence`, `edit_*_absence`, `delete_*_absence` | Absence UI |
| `view_team_absence` / `view_other_absence` | Team / other users in reports |
| `approve_*_absence` | Approval workflow |
| `approval_other_absence` | No effect; kept because the commercial plugin has the same name |
| `edit_public_holidays` | Admin public holidays |

### Scope of the `*_other_*` permissions

Permissions for other users (`view_other_absence`, `edit_other_absence`, `approve_other_absence`, `delete_other_absence`, `hours_other_profile`, …) only apply to users you may access by Kimai's own rule (`access_user`):

- users with Kimai's **`view_all_data`** permission (by default `ROLE_ADMIN` / `ROLE_SUPER_ADMIN`) — all users,
- **team leads** — only members of the teams they lead (plus users that are in no team at all, same as Kimai core).

A team lead of *Team A* therefore cannot list, approve or reject absences of *Team B*, neither in the UI nor via the API.
The absence calendar only offers teams you lead (`view_other_absence`) or belong to (`view_team_absence`); admins with `view_all_data` see all teams.

The personal **ICS calendar link** is a secret of its owner: it is created when the owner opens their absence page. Admins (`view_all_data` + `edit_other_absence`) can see or regenerate an existing link of another user; team leads cannot. Feeds of disabled users return 404, and comments of sickness absences are never published in the feed. The token is stored in the plugin table `kimai2_ext_holiday_ics_token`, not in the user preferences, so it is not part of `/api/users/…` responses or invoice/export templates.

## API (examples)

- `GET /api/holiday/absences?year=2026`
- `POST /api/holiday/absences` — JSON: `type`, `startDate` (default: today), `endDate` (default: `startDate`), `halfDay`, `duration` (seconds), `comment`
- `PATCH /api/holiday/absences/{id}` — only the sent fields of `POST` change, the owner stays; `null` clears `duration` or `comment`
- `DELETE /api/holiday/absences/{id}` — **204**
- `POST /api/holiday/absences/{id}/approve|reject|request`
- `GET /api/holiday/absences/types`
- `GET /api/holiday/public-holidays?year=2026`
- `GET /api/holiday/public-holidays/calendar`

Every request on absences needs the same permissions as the matching page, e.g. `absence` to list, create, approve and reject, and `edit_other_absence` to create for another user (`user` in the JSON). `request` asks for approval again, also for an approved or rejected absence; sickness needs none and is refused with **400**.

`PATCH` and `DELETE` follow the rules of the edit and delete pages: same permissions, no change in locked months, and an edited absence has to be approved again (types without approval stay approved).

Dates must use `YYYY-MM-DD`. Invalid input (no known field in `PATCH`, unknown type, bad date, `halfDay` not a boolean, end before start, more than one year, `duration` outside 0–86400 seconds, overlap with an existing absence) and approve/reject of an absence that is not `requested` return **400** with a `message`.

## Absence timesheets

With an absence project/activity configured (system settings) and calculation mode *compensate*, approving an absence creates one timesheet per workday. For sickness it covers only the hours missing after the time booked so far, and there is none if the day is already full; it does not follow later changes to that day's bookings, so edit and save the absence after such a change (and approve it again where it needs approval). These entries are tagged with the timesheet meta field `holiday_absence_id`, are **not billable**, and replace the absence credit in the working-time balance (no double counting). They are removed when the absence is rejected, re-requested, edited or deleted — except entries that were already **exported**, which are kept. Absence days skip weekends, non-working days and full-day public holidays.

## Compatibility

- Declared Kimai version: **≥ 2.64** (`extra.kimai.require: 26400`)
- Incompatible with the paid WorkContractBundle (same feature area and permissions)

## Development

Structure: [ARCHITECTURE.md](ARCHITECTURE.md). Checks as in CI:

- `pipx run tools/structure-check.py`
- `php dev/check-translations.php`
- `dev/ci.sh <kimai-dir> <zip>`: installs the release zip into Kimai and runs pages, API, ICS feed and `dev/tests` (needs `DATABASE_URL`)

Report vulnerabilities as described in [SECURITY.md](SECURITY.md).

## Contributing

Issues and pull requests are welcome. Please target Kimai ≥ 2.64 and keep the install folder name `HolidayBundle`.

## License

This program is free software: you can redistribute it and/or modify it under the terms of the **GNU General Public License** as published by the Free Software Foundation, either version 3 of the License, or (at your option) any later version.

See [LICENSE](LICENSE) for the full text.

Copyright (C) 2026 Arian
