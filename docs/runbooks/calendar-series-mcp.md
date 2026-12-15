# PTA Tools: calendar series over MCP

AI assistants connected through **PTA Tools MCP** can list, preview, create, change and delete the recurring series managed on **Calendar → Series**. Series are written into a mapped calendar's mailbox (see [calendar-recurring-series.md](../calendar-recurring-series.md)) through the one Microsoft sign-in an administrator connected. Callers never need their own Microsoft or Exchange access, and no tool returns token material.

## Handoff for the assistant

- Start with `cal_list_calendars` to see the mapped calendars and which ones have `mcp_control: true`.
- Before creating or changing a series, call `cal_preview_series` and show the user the dates. Propose excluded dates: no-school days, school breaks, and the `suggested_exclusions`, which are US federal holidays still in the series. Let the user confirm them; school calendars differ, so never present a guess as fact.
- Create with `cal_create_series` and the agreed `excluded_dates`. Add more later with `cal_update_series` and `add_excluded_dates`.
- If `cal_update_series` comes back with `confirm_required` and a `preview` (volunteer sign-ups or Outlook single-date changes that would be lost), show it and call again with `confirm=true` only after the user agrees. `cal_delete_series` works the same way.
- Calendars with `mcp_control: false` can be read and previewed but not changed. Ask an administrator, or make the change on the Series tab.

## Who can use what

Three things must all allow a call:

1. **Capability:** `pta_manage_calendar_series` (the **Event Manager** role) or `manage_options`.
2. **Role grid:** PTA Tools → System → AI Connectors → Settings → *What each role can do*.
   - **Calendar series: list, read and preview** (`calendar_series`) for the read tools.
   - **Calendar series: create, change and delete** (`calendar_series_edit`) for the write tools.
   - Both are **unticked for every role by default**. Administrators always have them.
3. **Per-calendar switch:** **Allow MCP control** on Calendar → Sync, one per mapped calendar. It's **off by default** and only an administrator can change it. It's enforced in the tool handlers for create, update and delete. Read tools and previews work on every calendar and report `mcp_control`. The Series tab ignores this switch.

| Tool | Kind | Group |
|---|---|---|
| `cal_list_calendars` | read | `calendar_series` |
| `cal_list_series` | read | `calendar_series` |
| `cal_get_series` | read | `calendar_series` |
| `cal_preview_series` | read (dry run, never writes) | `calendar_series` |
| `cal_create_series` | create | `calendar_series_edit` + MCP control |
| `cal_update_series` | update; `confirm=true` when sign-ups or Outlook changes would be lost | `calendar_series_edit` + MCP control |
| `cal_delete_series` | destructive, `confirm=true` | `calendar_series_edit` + MCP control |

Event Managers can connect an assistant even without `edit_posts`, but they get no tools until their row is ticked.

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

- `pattern_dates`, `excluded_dates`, and `occurrences` (date, weekday, times) with a `count`
- `suggested_exclusions` (holidays still in the series)
- `overlaps` (other events on that calendar at the same time)
- `calendar.mcp_control`, and `valid`/`errors`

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
php tests/test-calendar-series-mcp.php   # MCP control, Event Manager (UI + MCP), confirm paths, preview/exclusions, several calendars, shared sign-in, volunteer sheet, audit, uninstall
tests/run-all.sh
```
