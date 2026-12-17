# PTA Tools: volunteer sign-ups over MCP

The Volunteer Sign up module (**PTA Tools → Volunteer Sign up**,
`admin.php?page=azure-plugin-volunteer`) is available to AI assistants through
the AI Connectors MCP server at `/wp-json/pta-tools/v1/mcp`. Use these tools
instead of reading wp-admin pages.

## Handoff for the assistant

> Use the PTA Tools MCP connection. Find the sheet with `vol_list_sheets`
> (search by title or location; add `when: "all"` for past sheets). Read it
> with `vol_get_sheet`. Volunteer names and emails are personal: show them only
> to me and don't copy them anywhere else. If `personal_details` is `"hidden"`,
> my account can only see counts; don't try to get names another way. Before
> `vol_unlink_sheet` or `vol_remove_slot`, tell me exactly what will change and
> wait for me to agree, then send `confirm: true`.

## Who can use what

Enable **Volunteer** and **AI Connectors**. The connector's usual rules still
apply: the person must be allowed to connect (by default `edit_posts`), the
connection's scope must allow writes for write tools, and a role must have the
tool's group ticked in **PTA Tools → Access & AI → AI Connectors → Settings → What
each role can do**. Administrators always get every group.

| Tool | Kind | Group | WordPress capability |
|---|---|---|---|
| `vol_list_sheets` | read | Volunteer sign-ups: sheets, slots and fill counts | `edit_posts` or `access_pta_tools` |
| `vol_get_sheet` | read | Volunteer sign-ups: sheets, slots and fill counts | `edit_posts` or `access_pta_tools` |
| `vol_export_signups` | read | Volunteer sign-ups: names and emails, and exports | `access_pta_tools` |
| `vol_create_sheet` | create | Volunteer sign-ups: create sheets | `access_pta_tools` |
| `vol_update_sheet` | update | Volunteer sign-ups: edit sheets and link them to events | `access_pta_tools` |
| `vol_link_sheet` | update | Volunteer sign-ups: edit sheets and link them to events | `access_pta_tools` |
| `vol_unlink_sheet` | destructive, `confirm: true` | Site admin (administrators only) | `access_pta_tools` |
| `vol_remove_slot` | destructive, `confirm: true` | Site admin (administrators only) | `access_pta_tools` |

`access_pta_tools` is a connector requirement for personal data and writes.
An [assigned volunteer duty](pta-assignment-access.md) in wp-admin is not a substitute.
`vol_get_sheet` returns volunteers' names, emails, user ids and party sizes only
when the account has `access_pta_tools` **and** the "names and emails" group.
Everyone else who can call it gets the same sheet with `"personal_details":
"hidden"` and counts per slot (`spots_needed`, `spots_filled`, `spots_open`,
`signups_count`). The module does not store phone numbers, so no tool returns
them.

Defaults until an administrator saves the grid:

- **Azure AD User** and **Editor**: sheet info and counts only. No personal
  details, exports or writes.
- **Administrator**: everything.
- Custom roles: nothing until ticked, and then only what their capabilities
  allow. A role without `access_pta_tools` never sees names or emails, even
  with the box ticked.

A saved grid keeps its saved rows. To grant more access, an administrator
must tick the relevant Volunteer rows for each role: names and exports,
edit and link, and create are separate choices. An edit grant alone does
not reveal personal details in the write response. All three choices also
require `access_pta_tools`.

## Calls

- `vol_list_sheets`: optional `when` (`upcoming` default, `past`, `all`),
  `from` and `to` (`YYYY-MM-DD`), `search` (title or location), `status`
  (`open`, `closed`, `any`), `limit` (default 50, maximum 100) and `page`.
  Upcoming includes undated sheets and series templates; a date range or
  `past` leaves them out. Each sheet has `id`, `title`, `kind` (`single`,
  `series_template` or `series_date`), `status`, `event_date`,
  `event_location`, `linked_event` (`id`, `title`, `start`, `url`), `series`
  (`template_id`, and `dates` for templates), `slot_count`, `spots_needed`,
  `spots_filled`, `spots_open`, `signups` and `edit_url`.
- `vol_get_sheet`: `id`. The summary above plus `description`, `slots` (each
  with `id`, `name`, times, fill counts, `signups_count` and, when allowed,
  `signups`) and `personal_details`. A series template also lists its dated
  sheets in `series.dates`.
- `vol_export_signups`: `id`, optional `format` (`rows` default, or `csv`).
  The same columns and rows as the wp-admin CSV: Activity, Time, Name, Email,
  People, Signed up. CSV cells that start with `=`, `+`, `-` or `@` are
  prefixed with `'` so spreadsheets don't run them.
- `vol_create_sheet`: `title`, optional `description`, `event_date`
  (`2026-09-14` or `2026-09-14 15:30`), `event_location`, `status`,
  `allow_group`, `allow_teen`, `grade`, `teacher`, `event_id` (a calendar
  event; the sheet takes its date, and its venue when no location is given)
  and `slots` (up to 50 of `name`, `description`, `spots_needed` 1–500,
  `slot_start`, `slot_end`). A slot time like `15:30` needs the sheet to have
  a date.
- `vol_update_sheet`: `id` plus any of the create fields except `event_id`.
  Slots with an `id` are patched; slots without one are added; slots left out
  are kept. `spots_needed` can't go below the spaces already taken. A sheet
  linked to an event, or in a series, takes its date from the event. On a
  series template, title, description, location, grade, teacher, status and
  the group and teen switches are copied to every date (`series_dates_updated`);
  its slots are edited in wp-admin, because the module's series copy deletes
  signups on slots whose names change.
- `vol_link_sheet`: `id`, `event_id`, optional `series`. Links a single sheet
  to a calendar event and takes the event's date. A sheet already linked to a
  different event must be unlinked first. With `series: true` the sheet
  becomes the template for that event's recurring Outlook series (matched by
  series id, or calendar and title) and is copied onto every date
  (`series_dates_created`). Only sheets with no signups can become templates,
  and a series has at most one template.
- `vol_unlink_sheet`: `id`, `confirm: true`. Stops showing a single sheet on
  its event; the sheet and its signups stay. Series templates and their dates
  can't be unlinked here: removing a series deletes its sheets and signups,
  which is done in wp-admin.
- `vol_remove_slot`: `id`, `slot_id`, `confirm: true`. Deletes the slot and
  everyone signed up for it (`removed_signups`). Not for series templates.

Errors come back as tool errors with a status: 400 for bad input, 404 for an
unknown sheet or slot, 429 when the per-user write limit is reached (it also
applies inside batches), and 500 for a database failure.

Each write is one transaction, including all slots, series dates and signup
deletions. Writes require InnoDB for the volunteer sheets, activities and
signups tables. A failed step rolls back the whole tool call; separate calls
in a batch are independent. Front-end signups recheck the sheet, slot and
capacity after waiting for an edit. If a connection drops during commit,
read the sheet again before retrying.

## Privacy

- The audit log (**AI Connectors → Audit log**) records the actor, time, tool,
  sheet, event and slot ids, filter values and the names of fields that
  changed. It never stores titles, descriptions, search text, names or
  emails, and validation messages for volunteer tools are dropped.
- If a volunteer tool throws, the site log gets the tool name and exception
  class only.
- Teen volunteers' accounts hold only an email; they show as "Teen volunteer"
  with `teen: true`, and their email is treated like anyone else's.

## Testing

Offline, from the repository root:

```bash
php tests/test-ai-connectors-volunteer.php
php tests/test-ai-connectors-volunteer-access.php
php tests/test-ai-connectors-volunteer-transactions.php
php tests/test-volunteer-signup-confirmation.php
bash tests/run-all.sh
```

On a staging site with the Volunteer module on:

1. As an administrator, create a personal access token under **Users → AI
   Connectors** and call `pta_whoami`; the eight `vol_` tools are listed.
2. `vol_list_sheets` matches the Volunteer Sign up list; `vol_get_sheet` on a
   sheet with signups shows the same names as the admin page, and
   `vol_export_signups` with `format: "csv"` matches the CSV download.
3. With default grants, repeat with an Azure AD user and an editor: list and
   get only, with `personal_details: "hidden"`. Grant only edit and link to
   the Azure AD user and check that names and exports remain hidden. Grant
   names and exports separately, verify the export, then restore the grid.
4. Create a test sheet, add and patch slots, link it to an event and check the
   event page, unlink it (confirm), remove a slot (confirm), and check the
   audit log shows ids and field names only.
