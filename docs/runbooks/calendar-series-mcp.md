# PTA Tools: calendar series over MCP

AI assistants connected through **PTA Tools MCP** can list, preview, create, change and delete the recurring series managed on **Calendar → Series**. Series are written into a mapped calendar's mailbox (see [calendar-recurring-series.md](../calendar-recurring-series.md)) through the Microsoft connection an administrator sets up under **PTA Tools → Settings → Calendar → Connection & defaults**. Calendar sync and embeds use the same connection. Callers never need their own Microsoft or Exchange access, and no tool returns token material.

## Handoff for the assistant

- Start with `cal_list_calendars` to see the mapped calendars and which ones have `mcp_control: true`.
- Before creating or changing a series, call `cal_preview_series` and show the user the dates. Propose excluded dates from `suggested_exclusions`, quoting each one's `source_label`. Each comes from one of three sources:
  - `calendar`: events already on the mapped calendars that clash or are all-day.
  - `federal_holidays`.
  - `district`: the school district calendar, if an admin set one. Each suggestion has `likely_no_school`.

  Let the user confirm them; a suggestion is a hint, not a fact. Pass on any `warnings` (for example, the district feed couldn't be read).
- Create with `cal_create_series` and the agreed `excluded_dates`. Add more later with `cal_update_series` and `add_excluded_dates`.
- If `cal_update_series` comes back with `confirm_required` and a `preview` (volunteer sign-ups or Outlook single-date changes that would be lost), show it and call again with `confirm=true` only after the user agrees. `cal_delete_series` works the same way.
- **MCP control off means read-only.** On calendars with `mcp_control: false`, `cal_list_calendars`, `cal_list_series`, `cal_get_series` and `cal_preview_series` still work. `cal_create_series`, `cal_update_series` and `cal_delete_series` are refused with `mcp_control_off` (403), even with `confirm=true`. Ask an administrator to turn the switch on, or make the change on the Series tab.

## Who can use what

With Calendar and AI Connectors enabled, use a write-enabled connection for changes. Three more checks apply:

1. **Capability:** `pta_manage_calendar_series` (the **Event Manager** role) or `manage_options`.
2. **Role grid:** PTA Tools → Access & AI → AI Connectors → Settings → *What each role can do*.
   - **Calendar series: list, read and preview** (`calendar_series`) for the read tools.
   - **Calendar series: create, change and delete** (`calendar_series_edit`) for the write tools.
   - Both are **unticked for every role by default**. Administrators always have them.
3. **Per-calendar switch:** **Allow MCP control** under **PTA Tools → Settings → Calendar → Sync & mappings**, one per mapped calendar. It's **off by default** and only an administrator can change it.
   - Off means **read-only**, deliberately: list, get and preview work on every calendar and report `mcp_control`.
   - Create, update and delete check the switch server-side in the tool handlers (`guard_calendar`) and are refused when it's off.
   - The Series tab ignores this switch.

| Tool | Kind | Group |
|---|---|---|
| `cal_list_calendars` | read | `calendar_series` |
| `cal_list_series` | read | `calendar_series` |
| `cal_get_series` | read | `calendar_series` |
| `cal_preview_series` | read (dry run, never writes) | `calendar_series` |
| `cal_create_series` | create | `calendar_series_edit` + MCP control |
| `cal_update_series` | update; `confirm=true` when sign-ups or Outlook changes would be lost | `calendar_series_edit` + MCP control |
| `cal_delete_series` | destructive, `confirm=true` | `calendar_series_edit` + MCP control |

- Event Managers can connect an assistant even without `edit_posts`, but need the relevant groups for series tools.
- With `calendar_series_edit` ticked, Event Managers (not only administrators) can delete a whole series. `confirm=true` is still required, and without it the call returns a preview of what would be lost.

Connect/Disconnect, the sign-in mode and the MCP control switches stay with administrators (`manage_options`).

## Calls

**Preview a new series**

```json
{"name": "cal_preview_series", "arguments": {
  "mapping_id": 2, "title": "Art docent", "pattern_type": "weekly", "days_of_week": ["wednesday"],
  "start_date": "2027-01-06", "end_date": "2027-06-09", "start_time": "12:30", "end_time": "13:30",
  "excluded_dates": ["2027-02-17"]}}
```

The result includes:

- `pattern_dates`, `excluded_dates`, and `occurrences` (date, weekday, times) with a `count`.
- `suggested_exclusions`: one entry per date and source, each with `date`, `source`, `source_label`, `reason` and, for district entries, `likely_no_school`. The sources are:

  | `source` | `source_label` | Where it comes from |
  |---|---|---|
  | `calendar` | `Calendar: <calendar name>` | Events already synced into WordPress from **any** mapped calendar that clash with the series time, or are all-day or multi-day on that date. Plugin data only, with no extra Microsoft calls. The series' own dates are ignored when previewing an edit. |
  | `federal_holidays` | `US federal holiday` | Computed. |
  | `district` | `District calendar` | All-day and multi-day events from the school district ICS feed in **Sync & mappings** (blank by default). Timed, cancelled and repeating events are ignored. |

- `exclusion_sources`: the status of each source (`ok`, `not_configured`, `error` or `skipped`), with a count and any message.
- `warnings`: for example, the district feed couldn't be read. The preview still works with the other sources.
- `overlaps`: time clashes only, kept for older clients.
- `calendar.mcp_control`, and `valid`/`errors`.

Pass `"exclusion_sources": ["district", "federal_holidays"]` to use only some sources. The default is all of them.

**District calendar feed.**
- An administrator sets the URL under **PTA Tools → Settings → Calendar → Sync & mappings → School district calendar**. http(s) and webcal links are accepted; webcal becomes https.
- It's fetched on the server with `wp_safe_remote_get`, which refuses private and loopback hosts, with a 10-second timeout and a 2 MB cap.
- The parsed feed is cached for 6 hours. A failure is cached for 15 minutes, so a dead feed isn't hammered.
- Nothing is district-specific: every site points at its own district.
- ICS only for now; RSS and JSON feeds aren't supported.

**Preview an edit:** send `id` plus the fields that change. `changes` then lists `added_dates`, `removed_dates`, `signups_on_removed`, whether the schedule is rebuilt, and any `outlook_exceptions_discarded`.

**Create with a volunteer sheet:** `volunteer_sheet: {"title": "Docent helpers", "slots": [{"name": "Docent", "spots_needed": 2}]}` creates a sheet and makes it the series template, so every date gets a sheet. `{"sheet_id": 12}` links an existing sheet instead.

- This runs through the `vol_create_sheet` / `vol_link_sheet` code, so it needs the same access as those tools: `access_pta_tools` plus the volunteer create/edit grid groups.
- Access is checked before anything is written.

**Update:** send only what changes. `excluded_dates` replaces the list and `add_excluded_dates` appends to it. `restore_outlook_deleted=true` brings back dates deleted in Outlook when the schedule is rebuilt. The target calendar can't be changed.

**Delete:** without `confirm=true` the call returns a preview: website events, dates and sign-ups that would be lost. Volunteer series templates are kept.

Write errors carry a status:

| Status | Meaning |
|---|---|
| 400 | Validation |
| 403 | MCP control off, Graph permission, or volunteer access |
| 404 | Not found |
| 409 | Confirmation needed, or the series was deleted in Outlook |
| 503 | The shared sign-in needs an administrator to reconnect |

## Privacy

- Series data holds no personal details. Previews count volunteer sign-ups but never name them.
- `cal_` tools are a private family. Their audit log keeps only ids, enums, dates, how many dates were sent, and the *names* of changed fields; never titles, descriptions or locations. Error messages are blanked as for `vol_`.
- Tokens stay server-side, encrypted at rest. No tool, preview or log line contains them.

## Testing

```bash
php tests/test-calendar-series-mcp.php           # MCP control (read-only when off), Event Manager (UI + MCP, incl. delete), confirm paths, preview/exclusion sources, several calendars, shared sign-in, volunteer sheet, audit, uninstall
php tests/test-calendar-series-skip-sources.php  # calendar/holiday/district sources, ICS parsing (fixtures/district-calendar.ics), URL validation, caching, safe failure
tests/run-all.sh
```
