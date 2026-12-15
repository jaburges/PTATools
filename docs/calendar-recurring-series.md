# Calendar: WordPress-first recurring series

Added in 3.147.220; sign-in, AI tools, the Event Manager role and skip-date sources in 3.147.221. Admins create weekly or monthly series under **PTA Tools → Calendar → Series**. The plugin writes each series straight into a mapped mailbox calendar with Microsoft Graph, and each date becomes a `pta_event` post that volunteer sign-up sheets can attach to.

## Why

Recurring series such as WatchDOGS used to be Outlook invites sent to a shared mailbox (for example `watchdogscalendar@wilderptsa.net`). Every edit made them lose acceptance, and Exchange won't AutoAccept on a shared mailbox. A series written directly into the mailbox calendar (by Jamie's connected account, or optionally by the app) is an event in that mailbox, not an invitation, so there is nothing to accept.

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

## Who can manage series

| Who | Series tab (create, edit, delete, preview, check access) | Series MCP tools | Connect / Disconnect, sign-in mode, Allow MCP control |
|---|---|---|---|
| Administrator (`manage_options`) | Yes (Calendar → Series) | Yes | Yes |
| **Event Manager** (`pta_event_manager`, capability `pta_manage_calendar_series`) | Yes (its own **Calendar Series** menu, since PTA Tools needs `access_pta_tools`) | When the role is ticked in the AI Connectors grid | No |
| Anyone else | No | No | No |

- The role is created on upgrade and activation without touching an existing role or re-adding a capability an admin removed.
- Deleting the plugin (`uninstall.php`) removes the role and capability, turns its members into subscribers (never role-less), and deletes the stored series tokens, their encryption key and the MCP switches. Module tables are kept.

**One shared credential for the whole Calendar module.**
- Calendar sync, calendar discovery on the Sync tab, embeds and every series write (Series tab, Event Managers, AI assistants) go through the single Microsoft sign-in an administrator connected on the Series tab, or the app-only token in app mode.
- The old per-user sign-in on System → Config (`calendar_embed_user_email`) is retired. That page now only lists the shared mailboxes.
- Nobody else needs their own Exchange delegate access or their own Connect, and nobody else can see or use the tokens.
- If the sign-in is missing or revoked, sync pauses without deleting anything (the fetch counts as failed), and PTA Tools screens show Connect or Reconnect.

## AI assistants (MCP)

The `cal_*` tools let assistants list, preview, create, change and delete series on any mapped calendar. Writes only work on calendars whose **Allow MCP control** switch is on (Calendar → Sync, admin-only, off by default). With the switch off, the calendar is read-only for AI tools: list, get and preview still work. `cal_preview_series` returns the dates and skip-date suggestions without writing, so an assistant can propose excluded dates for the admin to confirm. Each suggestion is labelled `calendar` (clashing or all-day events already on the mapped calendars), `federal_holidays` or `district` (the school district ICS feed, if an admin set one on Calendar → Sync). See [runbooks/calendar-series-mcp.md](runbooks/calendar-series-mcp.md).

## Microsoft Graph sign-in and permissions

Series writes support two sign-in modes, chosen under **Calendar → Series → Sign-in mode**. The default is **delegated**.

| | Delegated (default) | App-only (optional) |
|---|---|---|
| Who Graph sees | The Microsoft account an admin connects on the Series tab (the mailbox owner or a delegate) | The app registration itself |
| Graph permissions | Delegated `Calendars.ReadWrite` and `Calendars.ReadWrite.Shared`, plus `offline_access`, `openid` and `profile` | Application `Calendars.ReadWrite` |
| Mailbox access comes from | That account's Exchange rights on the mailbox calendar (Editor/delegate, or Full Access) | Exchange RBAC for Applications or an application access policy |
| Admin consent | Not needed, unless your tenant blocks user consent | Needed (or an Exchange RBAC role) |

Since 3.147.221, Calendar Embed and pull Sync use this same sign-in too, and the old per-user Calendar Config sign-in is retired. The delegated scopes above already cover reading the shared mailbox calendars. The account must be able to read every mapped mailbox calendar; Editor or Full Access includes that.

### Delegated mode: how it works

- **Connect** (admins only: `manage_options` plus a nonce) runs the OAuth 2.0 authorization code flow with **PKCE (S256)** against the tenant from PTA Tools → System → Config. It uses `organizations` when the tenant is unset or `common`, and the confidential client secret is also sent when redeeming the code.
- The `state` is random, single-use, valid for 10 minutes, and bound to the WordPress admin who started it. The callback `admin-post.php?action=azure_calendar_series_oauth` also requires `manage_options`. A sign-in that didn't grant `Calendars.ReadWrite.Shared` is refused, and nothing is stored.
- The refresh token and access token are stored **encrypted** (libsodium secretbox, or AES-256-GCM as a fallback) in a non-autoloaded option. They are never logged, and the admin screens only ever see the account, the granted scopes and the status.
  - The key comes from `PTA_TOOLS_TOKEN_KEY` (a `wp-config.php` constant or an environment variable), or else a random key kept in its own option.
  - `wp_salt()` isn't used, because `wp-config.php` is regenerated on every container revision of wilderptsa.net.
  - The option fallback survives deploys but sits in the same database as the tokens, so set `PTA_TOOLS_TOKEN_KEY` for real separation. Changing the key later just means reconnecting.
- Access tokens refresh automatically shortly before they expire, and rotated refresh tokens are saved.
- If Microsoft rejects the refresh for good (`invalid_grant`, `interaction_required`, `consent_required`, `invalid_client`, `unauthorized_client`, for example after a password reset, revoked consent or 90 days without use), the tokens are deleted. The connection is then flagged, and every PTA Tools admin screen shows **"Microsoft sign-in needs reconnecting"** with a **Reconnect** button. Saving a series says the same. Network errors and other temporary failures don't drop the connection.
- **Disconnect** deletes the stored tokens. To also remove the grant on the Microsoft side, remove the app under My Apps (user) or Enterprise applications → Permissions (admin).
- **Check access** reads the target calendar's `canEdit` flag, which Exchange computes for the signed-in account, and checks the granted scopes. It never writes anything.

Errors are written for an admin to act on. A 403 names the account and the mailbox, and says to grant Editor/delegate rights in Exchange. A 401 or a revoked sign-in says Reconnect. A blocked consent says an administrator may need to approve the app.

### Checklist for Jamie (delegated, default)

**1. Entra: app registration** (the existing PTA Tools app registration, or a new one)

- [ ] **Authentication → Web platform → Redirect URIs**: add `https://wilderptsa.net/wp-admin/admin-post.php?action=azure_calendar_series_oauth`. The exact value is shown on the Series tab; add the lwptsa.net one too if needed. Leave the existing redirect URIs alone.
- [ ] **API permissions → Add a permission → Microsoft Graph → Delegated permissions**: `Calendars.ReadWrite` and `Calendars.ReadWrite.Shared`. `offline_access`, `openid` and `profile` are standard OpenID permissions; add them if they aren't listed.
- [ ] **Admin consent is not required** for these delegated permissions: Jamie consents for himself on first Connect. Only if the tenant's user-consent setting blocks it (Enterprise applications → Consent and permissions → User consent settings) does a Global Administrator, Cloud Application Administrator or Application Administrator need to click **Grant admin consent** for these delegated permissions. That still only lets the app act as whoever signs in, within that person's own mailbox rights.
- [ ] **Certificates & secrets**: make sure the client secret in PTA Tools → System → Config is current. The tenant ID should be set; `common` falls back to `organizations`.
- [ ] No **application** `Calendars.*` permission is needed for delegated mode. If one was added for the earlier app-only design, remove it.

**2. Exchange: give Jamie edit rights on every mapped mailbox calendar** (`watchdogscalendar@`, `artcalendar@`, `calendar@`, …). Sync reads them and series write to them through his sign-in. He may already have them; Check access will tell you.

- [ ] Least privilege (recommended): Editor on the calendar folder:

```powershell
Connect-ExchangeOnline -UserPrincipalName <admin>@wilderptsa.net
Get-MailboxFolderPermission -Identity 'watchdogscalendar@wilderptsa.net:\Calendar'
Add-MailboxFolderPermission -Identity 'watchdogscalendar@wilderptsa.net:\Calendar' -User jamie@wilderptsa.net -AccessRights Editor
# If Jamie already has an entry, change it instead:
# Set-MailboxFolderPermission -Identity 'watchdogscalendar@wilderptsa.net:\Calendar' -User jamie@wilderptsa.net -AccessRights Editor
```

- For a secondary calendar in that mailbox, use its folder path, for example `'watchdogscalendar@wilderptsa.net:\Calendar\Volunteers'`.
- Alternatively, Full Access to the whole mailbox: `Add-MailboxPermission -Identity watchdogscalendar@wilderptsa.net -User jamie@wilderptsa.net -AccessRights FullAccess -InheritanceType All -AutoMapping $false`.
- Or in Outlook, from the shared mailbox's calendar: **Sharing and permissions** → add Jamie → **Can edit** (or **Delegate**).

**3. WordPress**

- [ ] Optional but recommended: set `PTA_TOOLS_TOKEN_KEY` (a long random string) as a Container App secret mapped to an environment variable, or in `wp-config.php` on lwptsa.net, **before** connecting.
- [ ] PTA Tools → Calendar → **Series** → **Connect Microsoft account** → sign in as Jamie → accept the consent prompt. **After upgrading to 3.147.221, do this first:** calendar sync no longer uses the old Calendar Config sign-in and stays paused until this is connected. Nothing is deleted while it's paused.
- [ ] Optional: PTA Tools → Calendar → **Sync** → *School district calendar*: paste your district's ICS link so series previews suggest its no-school days.
- [ ] **Check access** for each mapped calendar you'll use. Expect "can read and edit … Nothing was written."
- [ ] Create a two-date test series on a test calendar, confirm it shows up in that mailbox's calendar with no invitation, edit it, then delete it.

### Alternate: app-only mode

Choose **App-only** under Sign-in mode only if you'd rather not depend on a person's sign-in. The app then needs `Calendars.ReadWrite` as an **application** permission, ideally scoped to the calendar mailboxes:

- **Exchange RBAC for Applications.** No Entra application grant at all:

```powershell
New-ServicePrincipal -AppId <appId> -ObjectId <enterprise-app-object-id> -DisplayName 'PTA Tools (WordPress)'
Set-Mailbox watchdogscalendar@wilderptsa.net -CustomAttribute10 'PTATools-Calendar'
New-ManagementScope -Name 'PTA Tools calendar mailboxes' -RecipientRestrictionFilter "CustomAttribute10 -eq 'PTATools-Calendar'"
New-ManagementRoleAssignment -App <appId> -Role 'Application Calendars.ReadWrite' -CustomResourceScope 'PTA Tools calendar mailboxes'
Test-ServicePrincipalAuthorization -Identity <appId> -Resource watchdogscalendar@wilderptsa.net
```

- **Or:** add the Entra application permission `Calendars.ReadWrite` with admin consent, plus `New-ApplicationAccessPolicy … -AccessRight RestrictAccess`. Note that such a policy restricts all of the app's Exchange application permissions, including `Mail.Send`.

App-only needs the tenant ID (not `common`). Its Check access lists the token's application roles.

## Testing

```bash
php tests/test-calendar-series.php              # create, edit, exclude, re-include, sync without duplicates, sheets, conflicts, delete
php tests/test-calendar-series-auth.php         # PKCE connect, encrypted token store, refresh, revocation, disconnect, mode selection, delegated access check
php tests/test-calendar-series-permissions.php  # app-only mode: missing permission, token failures, roles; admin-only gates
php tests/test-calendar-series-mcp.php          # MCP tools, MCP control switch, Event Manager, confirm paths, preview, several calendars
php tests/test-calendar-series-skip-sources.php # skip-date sources: calendar events, federal holidays, district ICS
php tests/test-calendar-graph-fetch-errors.php  # calendar reads use the shared sign-in; no token is a fetch error
tests/run-all.sh
```

Graph is mocked with a fake Exchange mailbox (`tests/fake-exchange.php`). It changes occurrence IDs when the schedule changes, brings back deleted dates and drops exceptions on a schedule rewrite, as Exchange does. Microsoft's token endpoint is mocked per test.

## Known limits

- Weekly, monthly on a day (1–28), and monthly on the first, second, third, fourth or last weekday. Series always have an end date, run for at most two years, and can't run overnight. "Last day of the month" isn't offered.
- Bringing back an excluded date needs a schedule rewrite, because Graph can't restore a deleted occurrence. Exchange then drops single-date Outlook changes, and the plugin asks first. If Outlook still doesn't restore the date, the admin gets a warning.
- Website posts for dual-write `tribe_events` sites are written, but only `pta_event` posts are pruned by the series writer. The pull sync prunes both as before.
