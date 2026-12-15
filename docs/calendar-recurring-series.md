# Calendar: WordPress-first recurring series

Added in 3.147.218. Admins create weekly or monthly series under **PTA Tools → Calendar → Series**. The plugin writes each series straight into a mapped mailbox calendar with Microsoft Graph, and each date becomes a `pta_event` post that volunteer sign-up sheets can attach to.

## Why

Recurring series such as WatchDOGS used to be Outlook invites sent to a shared mailbox (for example `watchdogscalendar@wilderptsa.net`). Every edit made them lose acceptance, and Exchange won't AutoAccept on a shared mailbox. A series written by the app directly into the mailbox is an event that mailbox organizes, not an invitation, so there is nothing to accept.

## How it works

| Step | What happens |
|---|---|
| Create | `POST /users/{mailbox}/calendars/{calendarId}/events` with `patternedRecurrence`, no attendees, a `transactionId` and a named property `PtaToolsSeries` = `{site}#series-{id}`. |
| Excluded dates | Each excluded date's occurrence is listed with `GET /users/{mailbox}/events/{masterId}/instances` and removed with `DELETE /users/{mailbox}/events/{occurrenceId}`. |
| Edit fields | Title, description or location only: `PATCH` the master with those fields. The schedule is left alone, so Outlook keeps its exceptions. |
| Edit schedule | Pattern, dates, times, time zone, or bringing back an excluded date: `PATCH` the master with `start`, `end` and `recurrence`. Exchange then rebuilds every date, so the plugin deletes the excluded dates again, and also any dates deleted in Outlook unless the admin ticks "Bring these dates back". |
| Website copy | After every write the plugin reads the series' instances (all pages) and writes them through the sync engine's own upsert. Posts for dates Outlook no longer has go to the trash, but only after a complete, successful read. |
| Delete | `DELETE` the master, trash the posts, delete the series record. |

The series record lives in `wp_azure_calendar_series`: the fields, `series_master_id`, the master `iCalUId`, a map of occurrence ID → date, iCalUId, post ID and type, the last Outlook-side state, and the status.

Each occurrence post carries the same meta as a pull sync writes, plus:

| Meta | Value |
|---|---|
| `_outlook_event_id` | occurrence ID |
| `_outlook_series_master_id` | `seriesMasterId` |
| `_outlook_ical_uid` | occurrence `iCalUId` (new; pull sync writes it too) |
| `_outlook_original_start` | `originalStart` (new; pull sync writes it too) |
| `_pta_occurrence_key` | `seriesMasterId` + original local date (new; pull sync writes it too) |
| `_pta_series_id` | series record ID (new; set on any post whose master is a plugin series) |

### No duplicates, no orphaned sheets

Exchange gives an occurrence a new ID when the series' schedule changes (for example a new start time). Before, a pull sync would then create a new post and trash the old one. Trashing deletes that date's sign-up sheet and its sign-ups. Now both the pull sync and the series writer look up a post in this order:

1. `_outlook_event_id`
2. `_outlook_ical_uid`, then `_pta_occurrence_key` (same calendar, not in the trash, and not still owned by another event in the same batch)

A matched post keeps its ID and gets the new occurrence ID. Volunteer series templates key on calendar + `seriesMasterId`, which a `PATCH` doesn't change, so templates keep matching and new dates get sheets through the usual `on_event_synced` path. This also fixes the same problem for series created in Outlook.

A pull sync gives occurrences of a plugin series the series' category instead of the mapping's.

## Conflict rules

The plugin is the source of truth for series it created. Outlook-side changes are detected, shown and logged, and nothing is lost silently.

| Change | Who wins | What the plugin does |
|---|---|---|
| Whole-series edit in Outlook (title, location, times, pattern) | Plugin copy, until an admin decides | The pull sync records it as drift: a warning in the log and activity log, and a "Changed in Outlook" panel on the series with plugin vs Outlook values. Website posts show what Outlook has. The admin picks **Push plugin version to Outlook** or **Use the Outlook version**, which copies Outlook's values into the plugin and writes nothing to Outlook. A normal save also pushes the plugin version. |
| One date edited in Outlook (moved, retitled, relocated) | Outlook, for that date | Kept and shown on the website. Plugin field edits don't touch it. A plugin schedule edit would make Exchange throw it away, so the save stops and lists the affected dates until the admin ticks "Replace the single-date changes made in Outlook". |
| One date deleted in Outlook | Outlook | Not recreated, and shown as "Deleted in Outlook". When a plugin schedule edit rebuilds the series, the plugin deletes the date again unless the admin ticks "Bring these dates back". Accepting the Outlook version turns these into excluded dates. |
| Series deleted in Outlook | Outlook | Posts are trashed by the pull sync as before. The series is flagged as not in Outlook. Saving it, or pushing, creates a new master, and volunteer series templates are moved to the new master. |
| A plugin edit that removes dates with volunteer sign-ups (exclusion, shorter range, different weekday, delete) | Admin decides | The save stops with the date and sign-up count until the admin ticks the confirmation. |
| Target calendar | Fixed | You can't change it on an edit. Delete the series and create it again. |

Why this split: series-level details are what the plugin form edits, so letting Outlook overwrite them silently would make the form lie. Single-date changes are what people actually do in Outlook ("assembly Friday moves to 8:15"), and they don't conflict with the series definition. Exchange itself throws those away when the schedule is rewritten, so the plugin asks before it triggers that. Website posts always mirror the real calendar, so families see what Outlook has.

The pull sync only reads. It never writes to Outlook or to the plugin's series fields. A pull fetch that hits the 500-event `calendarView` cap is not used for conflict detection, because it may be truncated.

## Microsoft Graph permissions

**What the code uses today:**

- Calendar Embed and pull Sync use a **delegated** token for the signed-in account (`calendar_embed_user_email`), with `Calendars.Read`, `Calendars.ReadWrite`, `Calendars.Read.Shared`, `Calendars.ReadWrite.Shared` and `offline_access`. That doesn't change.
- Series writes use a new **app-only** token: the client credentials grant with scope `https://graph.microsoft.com/.default` for the calendar app registration (or the common credentials). The app needs **`Calendars.ReadWrite` as an application permission** for the target mailboxes, and nothing else. Before this release the plugin used no calendar application permission.

If it's missing, the save fails cleanly and no series record or posts are left behind. Graph's 401/403 becomes an admin message that names the mailbox, the permission and the Exchange role. A token failure shows Entra's reason (for example `AADSTS7000215`). **Calendar → Series → Check access** is a read-only test that also lists the roles in the app's token.

### Checklist for Jamie

**1. Prerequisites (WordPress)**

- [ ] PTA Tools → System → Config has the app's **tenant ID** (a GUID or `wilderptsa.net`, not `common`), client ID and a current client secret. App-only tokens can't use `common`.

**2. Grant the permission, scoped to the calendar mailboxes. Use option A (recommended) or option B, not both.**

**Option A: Exchange Online RBAC for Applications.** This scopes Calendars only and doesn't touch the app's other permissions. No Entra admin consent is needed for this role.

- [ ] Entra admin center → **Enterprise applications** → the PTA Tools app. Note the **Application ID** and the enterprise application's **Object ID**. That is the service principal's ID, not the app registration's Object ID.
- [ ] Entra → **App registrations** → PTA Tools → **API permissions**: make sure Microsoft Graph **Application** `Calendars.ReadWrite`, `Calendars.Read` and `Calendars.ReadBasic` are **not** granted. Entra grants are tenant-wide and add to RBAC, so they would defeat the scoping. No plugin feature uses them: embed and pull sync are delegated. Leave the **Delegated** calendar permissions alone.
- [ ] As an Exchange admin, in PowerShell:

```powershell
Install-Module ExchangeOnlineManagement -Scope CurrentUser   # once
Connect-ExchangeOnline -UserPrincipalName <your-admin>@wilderptsa.net

$appId = '<Application (client) ID>'
$spObjectId = '<Enterprise application Object ID>'

New-ServicePrincipal -AppId $appId -ObjectId $spObjectId -DisplayName 'PTA Tools (WordPress)'

# Tag every mailbox the plugin may write series to (check the attribute is unused first:
# Get-Mailbox -ResultSize Unlimited | Where-Object CustomAttribute10 | ft Name,CustomAttribute10)
Set-Mailbox watchdogscalendar@wilderptsa.net -CustomAttribute10 'PTATools-Calendar'

New-ManagementScope -Name 'PTA Tools calendar mailboxes' -RecipientRestrictionFilter "CustomAttribute10 -eq 'PTATools-Calendar'"
New-ManagementRoleAssignment -App $appId -Role 'Application Calendars.ReadWrite' -CustomResourceScope 'PTA Tools calendar mailboxes'

# Expect InScope = True for the calendar mailbox and False for anyone else
Test-ServicePrincipalAuthorization -Identity $appId -Resource watchdogscalendar@wilderptsa.net
Test-ServicePrincipalAuthorization -Identity $appId -Resource <some-other-user>@wilderptsa.net
```

- [ ] To add another mailbox later, run `Set-Mailbox <mailbox> -CustomAttribute10 'PTATools-Calendar'`. Changes can take 30 minutes to 2 hours to apply.

**Option B: Entra application permission + application access policy.** This is the older method, which Microsoft is replacing with option A.

- [ ] Entra → App registrations → PTA Tools → **API permissions** → Add a permission → Microsoft Graph → **Application permissions** → `Calendars.ReadWrite` → Add.
- [ ] Click **Grant admin consent for Wilder PTSA**. This needs a Global Administrator or Privileged Role Administrator.
- [ ] Create a mail-enabled security group, for example `pta-tools-calendars@wilderptsa.net`, and add `watchdogscalendar@wilderptsa.net` and any other target mailbox.
- [ ] In Exchange Online PowerShell:

```powershell
Get-ApplicationAccessPolicy | Where-Object AppId -eq '<Application (client) ID>'   # see what already applies
New-ApplicationAccessPolicy -AppId '<Application (client) ID>' -PolicyScopeGroupId pta-tools-calendars@wilderptsa.net -AccessRight RestrictAccess -Description 'PTA Tools: calendar series mailboxes only'
Test-ApplicationAccessPolicy -Identity watchdogscalendar@wilderptsa.net -AppId '<Application (client) ID>'   # Granted
Test-ApplicationAccessPolicy -Identity <some-other-user>@wilderptsa.net -AppId '<Application (client) ID>'  # Denied
```

- [ ] **Caution:** an application access policy restricts **all** of the app's Exchange application permissions, not just calendars. If the same app registration sends mail with the `Mail.Send` application permission from mailboxes outside the group, those sends start failing. That is another reason to prefer option A.

**3. Verify**

- [ ] WordPress → PTA Tools → Calendar → **Series** → Check access for the WatchDOGS mapping. Expect a green notice. With option A the token shows no `Calendars.ReadWrite` role, which is expected, because Exchange enforces RBAC for Applications server-side.
- [ ] Create a short test series (two dates) on a test calendar, check it appears in Outlook as an event of that mailbox with no invitation, edit it, then delete it.

The shared mailbox needs no licence, password or sign-in. App-only access works even though its user account is disabled in Entra, which is how shared mailboxes are set up.

## Testing

```bash
php tests/test-calendar-series.php              # create, edit, exclude, re-include, sync without duplicates, sheets, conflicts, delete
php tests/test-calendar-series-permissions.php  # missing permission, token failures, roles, admin-only gates
tests/run-all.sh
```

Graph is mocked with a fake Exchange mailbox (`tests/calendar-series-fixture.php`). It changes occurrence IDs when the schedule changes, brings back deleted dates and drops exceptions on a schedule rewrite, as Exchange does.

## Known limits

- Weekly, monthly on a day (1–28), and monthly on the first, second, third, fourth or last weekday. Series always have an end date, run for at most two years, and can't run overnight. "Last day of the month" isn't offered.
- Bringing back an excluded date needs a schedule rewrite, because Graph can't restore a deleted occurrence. Exchange then drops single-date Outlook changes, and the plugin asks first. If Outlook still doesn't restore the date, the admin gets a warning.
- Website posts for dual-write `tribe_events` sites are written, but only `pta_event` posts are pruned by the series writer. The pull sync prunes both as before.
