# Microsoft PTA - Complete Microsoft 365 Integration for WordPress

[![WordPress](https://img.shields.io/badge/WordPress-5.0%2B-blue.svg)](https://wordpress.org/)
[![PHP](https://img.shields.io/badge/PHP-7.4%2B-purple.svg)](https://php.net/)
[![License](https://img.shields.io/badge/License-GPL%20v2-green.svg)](https://www.gnu.org/licenses/gpl-2.0.html)
[![Version](https://img.shields.io/badge/Version-3.147.150-orange.svg)](https://github.com/jaburges/PTATools)

**A comprehensive Microsoft 365 integration plugin for WordPress** designed for PTAs, nonprofits, and organizations. Features Azure AD Single Sign-On, automated backups to Azure Blob Storage, email newsletters with visual editor, Outlook calendar embedding, a native PTA event calendar (`pta_event` CPT) that syncs from Outlook, PTA role management, WooCommerce class products, and more.

> 💡 **Perfect for nonprofits!** Microsoft offers [300 free Business Basic licenses](https://nonprofit.microsoft.com/en-us/getting-started) and [$2,000 of free Azure credits a year](https://www.microsoft.com/en-us/nonprofits/azure) to qualifying nonprofits.

---

## 🚀 Quick Start

### First-Time Setup (Recommended)
1. **Install the plugin** → Upload to `/wp-content/plugins/` and activate
2. **Complete Setup Wizard** → Follow the guided setup that appears on activation
3. **You're ready!** → The wizard walks you through Azure configuration, module selection, and initial settings

### Manual Setup
1. **Install the plugin** → Upload to `/wp-content/plugins/` and activate
2. **Configure Azure App** → [Create an Azure App Registration](#azure-app-registration)
3. **Enter credentials** → Add Client ID, Secret, and Tenant ID in plugin settings
4. **Enable modules** → Turn on the features you need

📖 **[Full Documentation →](https://github.com/jaburges/PTATools/wiki)**

---

## ✨ Features

### 🔐 Authentication & Security
| Module | Description |
|--------|-------------|
| **[SSO Authentication](https://github.com/jaburges/PTATools/wiki/SSO-Module)** | Azure AD login with claims mapping, auto user creation, role sync |

### 💾 Data Management
| Module | Description |
|--------|-------------|
| **[Backup to Azure](https://github.com/jaburges/PTATools/wiki/Backup-Module)** | Automated backups to Azure Blob Storage with scheduling, granular plugin/theme selection, restore progress tracking, and remote backup sync |

### 📅 Calendar & Events
| Module | Description |
|--------|-------------|
| **[Calendar Embed](https://github.com/jaburges/PTATools/wiki/Calendar-Embed-Module)** | Embed Outlook calendars with shortcodes, shared mailbox support |
| **[Calendar Sync](https://github.com/jaburges/PTATools/wiki/Calendar-Sync-Module)** | Sync Outlook calendars into the native `pta_event` CPT with category mapping |
| **[Upcoming Events](https://github.com/jaburges/PTATools/wiki/Upcoming-Events-Module)** | Display upcoming `pta_event` posts with the customizable `[up-next]` shortcode |

### 📧 Communication
| Module | Description |
|--------|-------------|
| **[Email via Graph API](https://github.com/jaburges/PTATools/wiki/Email-Module)** | Send WordPress emails through Microsoft Graph |
| **[Newsletter](https://github.com/jaburges/PTATools/wiki/Newsletter-Module)** | Visual email editor, campaigns, subscriber lists, analytics, spam testing |
| **[Forms](https://github.com/jaburges/PTATools/wiki/Forms-Module)** | Drag-and-drop forms with `[pta_form]`, entries and CSV export, email rules, optional Turnstile, and parent self-registration |
| **[Home Screen](https://github.com/jaburges/PTATools/wiki/Home-Screen-Module)** | Add-to-home-screen prompt and push notifications to parents by grade or teacher |

### 👥 Organization Management
| Module | Description |
|--------|-------------|
| **[PTA Roles](https://github.com/jaburges/PTATools/wiki/PTA-Roles-Module)** | Manage volunteer roles, departments, O365 group sync, org chart with emails |

### 🛒 E-Commerce
| Module | Description |
|--------|-------------|
| **[Classes (WooCommerce)](https://github.com/jaburges/PTATools/wiki/Classes-Module)** | Create class products that auto-generate `pta_event` sessions on the calendar, variable pricing, commit-to-buy |
| **[Auction](https://github.com/jaburges/PTATools/wiki/Auction-Module)** | Timed manual bidding, Buy It Now, confirm-bid modal, outbid + winner emails, instant updates |
| **[Product Fields](https://github.com/jaburges/PTATools/wiki/Product-Fields-Module)** | Custom checkout fields with children profiles, applied by category |
| **[Donations](https://github.com/jaburges/PTATools/wiki/Donations-Module)** | Round-up at checkout, gift products, suggested giving levels, class competitions, `[pta-donate]`, `[giving-levels]` and `[donations-list]` |

### 🙋 Volunteering
| Module | Description |
|--------|-------------|
| **[Volunteer Sign Up](https://github.com/jaburges/PTATools/wiki/Volunteer-Signup-Module)** | SignUpGenius-style sheets that link to `pta_event` posts, reminders, `[volunteer_signup]` shortcode |

### 📁 Media
| Module | Description |
|--------|-------------|
| **[OneDrive Media](https://github.com/jaburges/PTATools/wiki/OneDrive-Module)** | Store media in OneDrive/SharePoint with recursive sync, cloud serving, and Repair Missing Media tool |

### 🤖 AI
| Module | Description |
|--------|-------------|
| **AI Connectors** | Remote MCP server with OAuth 2.1 sign-in and personal access tokens, so Claude, ChatGPT, Gemini, Copilot or any MCP client can work on the site as the signed-in user, with that user's permissions, an audit log and a downloadable skill file |

---

## 📋 Requirements

### WordPress
- WordPress 5.0 or higher
- PHP 7.4 or higher
- MySQL 5.6 or higher

### Microsoft 365
- Microsoft 365 tenant (Business Basic or higher)
- Azure Active Directory (comes with M365)
- Azure App Registration with appropriate permissions

### Optional Plugin Dependencies
| Plugin | Required For |
|--------|--------------|
| [WooCommerce](https://woocommerce.com/) | Classes, Event Tickets, Auction modules |
| [Event Tickets](https://theeventscalendar.com/products/wordpress-event-tickets/) | Event Tickets module |

---

## ⚡ Installation

### From WordPress Admin
1. Download the latest release ZIP
2. Go to **Plugins → Add New → Upload Plugin**
3. Upload the ZIP file and click **Install Now**
4. Click **Activate**

### Manual Installation
```bash
# Navigate to plugins directory
cd /path/to/wordpress/wp-content/plugins/

# Clone or extract the plugin
git clone https://github.com/jaburges/PTATools.git
cp -R "PTATools/Azure Plugin" "Azure Plugin"
```

### After Installation
1. Go to **Azure Plugin** in the admin menu
2. Enter your Azure App credentials (see below)
3. Enable desired modules
4. Configure each module's settings

---

## ☁️ Azure App Registration

### Step 1: Access Azure Portal
1. Go to [portal.azure.com](https://portal.azure.com)
2. Sign in with your Microsoft 365 admin account
3. Navigate to **Azure Active Directory → App registrations**

### Step 2: Create New Registration
1. Click **New registration**
2. **Name:** `WordPress Integration` (or your preferred name)
3. **Supported account types:** `Accounts in this organizational directory only`
4. **Redirect URI:** 
   - Platform: `Web`
   - URI: `https://yoursite.com/wp-admin/admin-ajax.php?action=azure_sso_callback`
5. Click **Register**

### Step 3: Configure API Permissions

Add these **Microsoft Graph** permissions based on modules you'll use:

| Permission | Type | Required For |
|------------|------|--------------|
| `User.Read` | Delegated | SSO (basic) |
| `User.Read.All` | Application | SSO (user sync) |
| `Calendars.Read` | Delegated | Calendar Embed, Calendar Sync |
| `Calendars.ReadWrite` | Delegated | Calendar Sync (two-way) |
| `Calendars.ReadWrite.Shared` | Delegated (connected account; [how](../docs/calendar-recurring-series.md#microsoft-graph-sign-in-and-permissions)) | Calendar Series (default mode) |
| `Calendars.ReadWrite` | Application, scoped to the series mailboxes | Calendar Series (optional app-only mode) |
| `Mail.Send` | Delegated + Application | Email module |
| `Group.Read.All` | Application | PTA Groups sync |
| `Group.ReadWrite.All` | Application | PTA Groups sync (write) |
| `Files.Read.All` | Delegated | OneDrive Media |

> ⚠️ Click **Grant admin consent** after adding permissions!

### Step 4: Create Client Secret
1. Go to **Certificates & secrets**
2. Click **New client secret**
3. Description: `WordPress Plugin`
4. Expiration: 24 months (recommended)
5. Click **Add**
6. **Copy the secret value immediately** (shown only once!)

### Step 5: Note Your Credentials
You'll need these for WordPress:
- **Client ID** (Application ID) - from Overview page
- **Client Secret** - from Step 4
- **Tenant ID** (Directory ID) - from Overview page

---

## 🔧 Module Configuration

### SSO Authentication
```
Location: Azure Plugin → SSO Settings
Credentials: Required
```
- Azure AD login button on wp-login.php
- Automatic user creation with role mapping
- Azure AD claims sync (name, email, department)
- Optional: Force SSO-only authentication
- Exclusion list with domain filtering (block external domains from sync/login)

**Shortcodes:**
```
[azure_sso_login text="Sign in with Microsoft"]
[azure_sso_logout text="Sign out"]
[azure_user_info field="display_name"]
```

### Backup to Azure
```
Location: Azure Plugin → Backup
Credentials: Azure Storage Account + Access Key
```
- Split, component-based backups (database, plugins, themes, media, content)
- Granular plugin/theme selection — choose individual items to include
- Scheduled or manual backups with real-time progress bar
- Post-backup validation verifies all files exist in Azure Storage
- Restore from local backup jobs or directly from Azure Storage (remote sync)
- Selective component restore with progress tracking
- Cross-site restore support — restore backups onto a different WordPress instance
- Chunked uploads and streamed operations to prevent out-of-memory errors
- Retention policy management

📖 **[Full Backup & Restore Guide →](docs/backup-and-restore.md)**

### Calendar Embed
```
Location: Azure Plugin → Calendar Embed
Credentials: Required (OAuth flow)
```
- Embed Outlook calendars via shortcode
- Shared mailbox support
- Multiple view options (month, week, day, list)

**Shortcode:**
```
[azure_calendar email="calendar@org.net" id="CALENDAR_ID" view="month"]
```

### Calendar Sync
```
Location: Azure Plugin → Calendar Sync
Credentials: Required (OAuth flow)
Dependencies: None (uses the plugin's own pta_event CPT)
```
- Sync Outlook calendars into the native `pta_event` CPT
- Map each Outlook calendar to an event category
- Scheduled synchronization (Calendar Sync owns the cron)
- Recurring event support
- No third-party plugin dependency \u2014 the legacy The Events Calendar
  integration was retired in v3.97

### Calendar Series
```
Location: Azure Plugin → Calendar → Series (administrators only)
Credentials: Connected Microsoft account (delegated, PKCE; Calendars.ReadWrite + Calendars.ReadWrite.Shared), or optionally app-only
```
- Create, edit and delete weekly or monthly series in WordPress; the plugin writes them into a mapped mailbox calendar (organizer-owned, no invitation to accept)
- Excluded dates are deleted as occurrences in Outlook
- Occurrence posts and volunteer sheets stay attached through edits; pull sync never duplicates them
- Outlook-side changes are flagged, not lost. Design, conflict rules and the permission checklist: [docs/calendar-recurring-series.md](../docs/calendar-recurring-series.md)

### Email via Graph API
```
Location: Azure Plugin → Email
Credentials: Required
```
- Send WordPress emails through Microsoft Graph
- Email logging and tracking
- Works with Contact Form 7, WooCommerce, etc.

### Newsletter
```
Location: Azure Plugin → Newsletter
Credentials: Email service (Mailgun, SendGrid, Amazon SES, or Office 365)
```
- Visual drag-and-drop email editor (GrapesJS)
- Pre-built responsive email templates
- Subscriber list management (WordPress users, custom lists)
- Campaign scheduling and analytics
- Open/click tracking with webhooks
- Spam score testing (SpamAssassin integration)
- Dynamic content blocks (Latest Posts, Upcoming Events, PTA Roles)

### PTA Roles
```
Location: Azure Plugin → PTA Roles
Credentials: Required for O365 Groups sync
```
- Manage departments and roles (VP, Treasurer, Secretary, and custom positions)
- User assignments with audit logging
- O365 Groups synchronization at department and role level
- Interactive org chart with O365 group email links (mailto)

**Shortcodes:**
```
[pta-roles-directory columns="3"]
[pta-org-chart department="all"]
[pta-open-positions limit="10"]
```

### Classes (WooCommerce)
```
Location: Azure Plugin → Classes
Credentials: None required
Dependencies: WooCommerce
```
- Custom "Class" product type
- Automatic `pta_event` session generation, one per scheduled occurrence,
  categorised under "Enrichment / Class Name - Year - Season"
- Variable pricing with commit-to-buy flow
- Provider taxonomy management

**Shortcodes:**
```
[class_schedule product_id="123"]
[class_pricing product_id="123"]
```

### Upcoming Events
```
Location: Azure Plugin → Upcoming Events
Credentials: None required
Dependencies: None (uses the plugin's own pta_event CPT)
```
- Display upcoming `pta_event` posts
- Customizable layout and filtering
- No credentials needed

**Shortcode:**
```
[up-next columns="2" exclude-categories="Private"]
```

### OneDrive Media
```
Location: Azure Plugin → OneDrive Media
Credentials: Required (OAuth flow)
```
- Store WordPress media in OneDrive/SharePoint
- Automatic upload on media add, optional local copy removal
- Recursive sync into year-based subfolders
- Repair Missing Media tool (re-downloads files after backup restore)
- Sharing link and thumbnail URL generation
- CDN optimization via Microsoft's global network

### AI Connectors
```
Location: PTA Tools → System → AI Connectors (admins), Users → AI Connectors (PTA staff)
Credentials: None (the site is its own OAuth server)
Endpoint: /wp-json/pta-tools/v1/mcp
```
- MCP Streamable HTTP server; OAuth 2.1 + PKCE with discovery and dynamic client registration, sign-in through the normal WordPress (and Entra SSO) login and a consent screen
- Only PTA staff can connect (`edit_posts` by default; settable to store staff or admins), checked at consent, token creation and on every MCP request
- Authorization codes only go to approved assistant domains (default `claude.ai`, `claude.com`, `chatgpt.com`, `chat.openai.com`); other domains wait under Apps for one-click admin approval. Loopback and app-scheme redirects are not restricted
- Personal access tokens as a fallback: named, optional expiry, read-only option, shown once and stored hashed
- Every tool runs as the connected user and checks their capabilities at call time; Entra (Azure AD User) accounts only get read and update tools, and shop managers only read and update pages and posts (both configurable)
- Destructive tools need `confirm=true`; deleting moves to the trash; report download links are single-use and expire after 15 minutes
- Audit log of every tool call with a retention setting; per-connection rate limit
- Other modules add tools on the `pta_ai_connectors_register_tools` action (see `includes/class-ai-connectors-registry.php`)

---

## 🔒 Security Best Practices

1. **HTTPS Required** - Always use SSL in production
2. **Rotate Secrets** - Regenerate client secrets every 6-12 months
3. **Minimal Permissions** - Only grant required API permissions
4. **Admin Access** - Restrict plugin settings to administrators
5. **Regular Backups** - Use the backup module or external solution

---

## 🐛 Troubleshooting

### Common Issues

| Issue | Solution |
|-------|----------|
| "Invalid Taxonomy" error | Ensure the Classes module is enabled |
| Calendar not loading | Check shared mailbox permissions |
| SSO redirect loop | Verify redirect URI matches exactly |
| Backup stuck | Check PHP memory limit (512M+ recommended). Cancel and retry via the admin page. |
| Media missing after restore | Use OneDrive Media → Repair Missing Media to re-download files |
| Sync shows 0 files | Ensure year-based subfolders are being scanned (v3.40+ recurses automatically) |

### Debug Mode
Add to `wp-config.php`:
```php
define('WP_DEBUG', true);
define('WP_DEBUG_LOG', true);
```

View logs at: **Azure Plugin → System Logs**

---

## 📖 Documentation

- **[Wiki Home](https://github.com/jaburges/PTATools/wiki)** - Full documentation
- **[Prerequisites](https://github.com/jaburges/PTATools/wiki/Prerequisites)** - What you need before installing
- **[Quick Start](https://github.com/jaburges/PTATools/wiki/Quick-Start)** - Get up and running fast
- **[Module Guides](https://github.com/jaburges/PTATools/wiki/Modules)** - Detailed module documentation
- **[Advanced Config](https://github.com/jaburges/PTATools/wiki/Advanced-Configuration)** - Power user settings
- **[Contributing](https://github.com/jaburges/PTATools/wiki/Contributing)** - How to contribute

---

## 🤝 Contributing

Contributions are welcome! Please see our [Contributing Guide](https://github.com/jaburges/PTATools/wiki/Contributing).

1. Fork the repository
2. Create a feature branch: `git checkout -b feature/amazing-feature`
3. Commit changes: `git commit -m 'Add amazing feature'`
4. Push to branch: `git push origin feature/amazing-feature`
5. Open a Pull Request

---

## 📜 License

This project is licensed under the GPL v2 or later - see the [LICENSE](LICENSE) file for details.

---

## 🙏 Credits

- **Microsoft Graph API** - Azure and M365 integration
- **WooCommerce** - E-commerce foundation
- **WordPress** - The platform we love

---

**Version 3.147.150** | [Report Issue](https://github.com/jaburges/PTATools/issues) | [Full changelog](https://github.com/jaburges/PTATools/wiki/Changelog)

### What's new in v3.147.150

Changes since v3.147.116. The full list, version by version, is in the
[changelog](https://github.com/jaburges/PTATools/wiki/Changelog).

**Forms replaces Forminator.** A new Forms module (off by default; turn it on
from the dashboard) builds forms with drag and drop and embeds them with
`[pta_form id="…"]`. Entries have a detail view and CSV export, and old ones are
deleted after a retention period. Forms can show fields conditionally, pick a
child, grade or teacher from the school's class list, and use Cloudflare
Turnstile. A form's *Send responses to* field emails each response, with
Reply-To set to the person who filled it in. Any email in Emails → Messages can
be sent through the new *Form submitted* rule. The Forminator integration is
gone: rebuild each old form and set *Replaces old form* to its Forminator ID so
existing pages keep working.

**Parents can register themselves.** A form with *Create a parent account* on
creates a locked account with the family's children, and emails an activation
link. That link opens WooCommerce's choose-a-password page, so there are no
temporary passwords and no admin approval. Unactivated accounts are deleted
after 8 days, and the form never reveals whether an email is already
registered. Pick the registration page in Forms → Settings to add a *Register*
link under the sign-in form.

**Volunteer sign-up series.** Edit and Delete on a series apply to every date.
A series that has lost its Outlook dates can be reconnected, with a preview of
what will change. Deleting an event deletes its sign-up sheet.

**Calendar and Upcoming.** `[azure_calendar_events include_signups="true"]`
shows spots filled. Outlook descriptions keep their links and formatting, and
portrait images are no longer cropped. `[up-next]` themes add compact cards and
can group events on the same day.

**Membership.** A GiveBacks Export writes one row per member in the GiveBacks
import format.

**Admin menu.** PTA Tools is regrouped into Roles & Access, Scheduling & Events,
Communications, Selling, Backup and System. Calendar → Config moved to System →
Config, and Selling → Rules to System → Rules. Old links redirect.

**Nothing organization-specific ships any more.**
- `[giving-levels]` is the new name for the suggested giving levels block, and
  `[WAG]` still works. The default level names are now Champion, Supporter and
  Friend; names you have saved are unchanged.
- The home-screen icon is the WordPress Site Icon (Settings → General), or a
  generic icon if none is set.
- Class-race lanes use coloured markers.
- A site can supply its own artwork through the `pta_home_screen_icon_file` and
  `pta_class_race_runner_url` filters.


### What's new in v3.143.0

The OneDrive Media module becomes a real backup for the media library instead of
an importer. The media library was already the primary copy — WordPress serves
files from `wp-content/uploads/` and attachment URLs are never rewritten — but
nothing actually copied that library out to OneDrive.

**The whole library can now be backed up.** Previously the only file that ever
reached OneDrive was one being uploaded through wp-admin at that moment, so
every item that predated the module stayed unprotected with no way to catch up.
*OneDrive Media → Back Up Media Library* queues everything missing a backup and
uploads it in batches.

**Uploads no longer block on Microsoft.** The Graph upload ran inline inside the
upload request with a 4GB ceiling, so a large file could time out the editor and
a failure had nowhere to be retried. Attachments are now queued and drained by a
worker with exponential-backoff retries. A file too large for OneDrive is also
no longer rejected by WordPress — it is accepted locally and reported as
unbackable.

**Deleting media keeps its backup.** Deleting an attachment deleted the OneDrive
copy at the same time, which meant the backup could not protect against the most
likely accident. The copy is now retained and its mapping marked orphaned.
Mirroring is still available via *On Deletion* for anyone who wants it.

**Sync direction is honoured.** The setting was saved and then ignored: every
scheduled run performed an import regardless, so a site set to
"WordPress → OneDrive" quietly pulled files in. The default is now
`wp_to_onedrive`.

**The importer respects a year cutoff.** A new *Import Year Cutoff* (default
2026) stops the previous site's back catalogue being pulled into a fresh library
and inflating the uploads volume.

**Coverage is now reported honestly.** Statistics counted only rows the module
had created, so it could show "12 synced" while silently omitting the 83 items
never attempted. The dashboard now shows backed-up versus total library items,
plus queued and failed counts.

Settings that were rendered and saved but never read by any code — CDN
optimization, sharing link type, link expiration, and the media library badge —
have been removed rather than left implying behaviour that did not exist. Upload
chunk size is now actually applied.

### What's new in v3.142.0

A security and correctness release. Upgrading is recommended for every install.

**Credentials no longer leak into the error log.** Saving any setting wrote the
entire settings array to the PHP error log as JSON. That array holds every
client secret and storage account key the plugin stores, so the log was a
plaintext credential dump. If you have run an earlier version with logging
enabled, rotate your Azure client secret and storage keys and clear old logs.

**WooCommerce REST routes now check authorization.** The mobile API's
`permission_callback` validated the bearer token, which proves who the caller is
but not what they may do. The order and product routes had no capability check
on top, so any account that could sign in through your tenant could list
customer orders — names, addresses, purchase history — and issue refunds. Order
routes now require `edit_shop_orders` and product routes `edit_products`.

**Restore no longer trusts archive paths.** Backup extraction used
`ZipArchive::extractTo()`, which honours `../` and absolute entry names (unlike
WordPress's own `unzip_file()`). A tampered or corrupted archive could overwrite
files anywhere the web user can write, including `wp-config.php`. Entry paths are
now validated before anything is written.

**Calendar sync no longer deletes events when Microsoft Graph is unavailable.**
A failed request and a genuinely empty calendar both returned an empty list, and
the sync engine trashes local events missing from the response — so a single
transient `401`, `429` or timeout would trash every synced event in the window.
Failed fetches are now distinguished from empty ones and skip the prune step.

**Seat reservations are only released once they expire.** The hourly cleanup ran
an unconditional delete before the expiry-scoped one, releasing every held seat
including those mid-checkout.

**Tickets are no longer issued twice.** Generation is hooked to both the
`processing` and `completed` order statuses and most orders pass through both,
so orders received a second full set of tickets with duplicate QR codes.

Also fixed: an OAuth state check on the calendar callback that could be bypassed
with a caller-supplied timestamp, now replaced with a single-use server-side
record; refresh tokens being discarded when Microsoft omits them on refresh
(which forced periodic manual re-authorisation of Calendar and OneDrive); an
open redirect in the SSO return URL and a `Host`-header dependency alongside it;
Mailgun webhooks accepting unsigned payloads whenever no signing key was
configured; newsletter tracking tokens containing characters their own routes
rejected, which silently broke open tracking and unsubscribe links; tracked
links being double-encoded; unescaped values interpolated into inline
`<script>` JSON on the calendar and org-chart shortcodes; three read endpoints
that required only a nonce while returning other people's data; activity-log
pruning that targeted a nonexistent table and therefore never ran; and a missing
column that left every queued manager sync without a manager.

### What's new in v3.130

- **`[up-next columns="N"]` is honored regardless of theme.** Earlier
  versions hard-coded the theme's `columns` value into the
  generated grid CSS, so `[up-next theme="ptsa" columns="2"]` was
  silently rendered in whatever the theme's column count was
  (often 1). Now the CSS keys grid rules on the wrapper's
  `.upcoming-columns-N` class instead, so the shortcode attribute
  is the source of truth and the theme's `columns` is just the
  fallback default. Column cap also bumped from 3 → 4 to match
  the admin UI's max.

### What's new in v3.129

- **Fixes `[up-next]` theme styles not appearing in the admin Live
  Preview.** The v3.128 markup was correct but the generated CSS
  never reached admin pages: the CSS was enqueued via
  `wp_enqueue_scripts` (frontend only) so admin Preview showed raw
  unstyled HTML — e.g. "Wed.3" as plain text instead of an orange
  pill, "IN PERSON6/3" running together without spacing. Three
  fixes:
  - **Admin enqueue**: generated CSS now also enqueues via
    `admin_enqueue_scripts`.
  - **Inline on upcoming-events admin page**: the page prints the
    full generated CSS inline at the top, guaranteeing it's
    available before any shortcode renders mid-body.
  - **AJAX preview returns CSS**: response now includes the
    freshly generated CSS alongside the HTML; JS upserts a
    `<style id="upnext-live-theme-css">` in `<head>` before
    injecting the rendered HTML, so saved tweaks reflect
    instantly without a page reload.
- **CSS transient key is now plugin-version-suffixed.** v3.128 was
  silently serving v3.127-built CSS (without outer/header/footer/
  pill rules) because the transient key was static — admins saw
  raw unstyled markup on themes with newsletter-style fields set.
  Version-bump now auto-invalidates.

### What's new in v3.128

- **`[up-next]` theme schema massively expanded for newsletter-style
  layouts.** New fields cover an outer container (frame around all
  events with its own bg / border / radius / padding / max-width), a
  top header text with `{date}` placeholder support (e.g. "Week of
  June 1"), a footer HTML block (calendar URL etc.), a left date pill
  rendering stacked Day/Number on each card, and a location badge
  auto-derived from each event (IN PERSON when the event has no
  online URL, ONLINE when it does).
- **New built-in `newsletter` theme** mirrors a typical PTA weekly
  newsletter layout — dark navy outer container with an orange border,
  centered "WEEK OF JUNE 1" header, orange day/number pills on each
  card, IN PERSON badges, footer with calendar URL. Drop in
  `[up-next theme="newsletter"]` to get it. Clone via the Themes
  panel's Clone button to customize.
- **Clone button** on every built-in theme creates a user-editable
  copy with all 30+ fields pre-filled, so admins can start from a
  preset instead of recreating it.
- **Preview now reflects unsaved tweaks.** v3.127 preview rendered
  the last-saved state; v3.128 POSTs the current form state with the
  preview request so the server saves and renders in one round-trip.
  Tweak a color, click Preview, see it.
- **Edit advanced** disclosure per user-theme row exposes all the new
  fields (outer container, header, footer, date pill, badge) in a
  6-fieldset grid below the main row.

### What's new in v3.127

- **`[up-next]` theme Preview button now actually previews.**
  Clicking Preview on any theme row in **Calendar → Upcoming
  Events → Themes** re-renders the Live Preview section below
  with `[up-next theme="<slug>" cache="false"]` via AJAX, scrolls
  it into view, and shows a banner with the exact shortcode
  (with Copy + Show default buttons). Replaces the placeholder
  message shipped in v3.125. The default-theme HTML is held
  client-side so Show default reverts instantly without a
  round-trip.

### What's new in v3.126

- **Selling → Reports product picker now finds Draft / Pending /
  Private products too.** WooCommerce's stock product search AJAX
  (`woocommerce_json_search_products`) is hard-locked to
  `post_status = 'publish'`, which hid products like a Yearbook
  that's been unpublished pending a new year's variant — even
  though historical orders still reference it. The picker now
  uses our own `azure_or_search_products` AJAX which searches
  publish + draft + pending + private by title, excerpt, content,
  SKU, and exact post-ID, ordered with published results first.
  Non-published results are tagged in the dropdown (e.g.
  `Yearbook — Draft (#25851)`) so admins can tell at a glance
  which products are live versus archived. Already-saved filter
  pills also show the status tag when the product is no longer
  published. Reuses WC's `search-products` nonce so no extra
  asset wiring was needed.

### What's new in v3.125

- **Calendar sync now writes `onlineMeeting.joinUrl` into a
  dedicated meta key.** Graph fetch was extended to select
  `isOnlineMeeting`, `onlineMeeting`, `onlineMeetingUrl`,
  `onlineMeetingProvider`, and `webLink`. During upsert the join
  URL is stored in `_pta_online_meeting_url` (with a `_source =
  'outlook'` marker so future syncs don't trample an editor's
  manual override). The per-event Join button now works reliably
  for Teams-scheduled events whose body doesn't include a
  scrape-able link.
- **`[up-next]` theme presets.** New Themes panel on **Calendar
  → Upcoming Events** lets admins define named visual presets
  (layout, columns, image position, colors, borders, spacing).
  Shortcode accepts `[up-next theme="custom1"]` — the matching
  theme's class is applied to the wrapper and a single generated
  stylesheet (transient-cached, regenerated on save) scopes
  every visual knob under `.up-next-theme-<slug>`. Ships with
  three built-in themes (`default`, `card-light`, `card-dark`)
  that aren't editable so the baseline can't be broken.
- **Featured-image markup on `[up-next]` cards.** Rendered list
  now emits a `.upcoming-thumb` element for events with a
  featured image, hidden by default but shown by any theme with
  `show_image=true`. No auto-attach from Outlook (parked as a
  to-do); editors set the image manually via the standard WP
  Featured Image panel.

### What's new in v3.124

- **Router actually authenticates now.** v3.123 routed correctly but
  Graph dispatches failed silently with "Authentication service not
  available" because `Azure_Email_Mailer::__construct` only wires up
  `Azure_Email_Auth` when the class is already loaded — and it isn't
  unless the entire Email module is enabled (which it isn't on this
  site). Router now force-requires `class-email-auth.php` AND
  `class-email-mailer.php` before instantiating the mailer, so Graph
  works independently of the module's enable toggle.
- **Router captures the real failure reason.** When `send_email_graph`
  / `send_email_acs` returns false, the router now tails `logs.txt`
  for the most recent `[Email] ERROR` line and writes that into
  `wp_azure_email_logs.error_message`. No more empty error fields in
  the Email Preview modal when a route fails.
- **New Strict mode toggle on Sending tab.** Default off (v3.123
  behavior — failed dispatches fall through to other interceptors).
  When on, failed dispatches short-circuit so the ACS App Service
  email plugin can't silently re-deliver from a Microsoft-managed
  subdomain. The Sending tab also lists every other
  `pre_wp_mail` interceptor with priority + class::method so admins
  can see exactly what's competing.

### What's new in v3.123

- **Per-service email routing — new Sending tab.** Emails → Sending now
  hosts a routing table where each row maps an outgoing `From:` matcher
  to a transport + Send-as address. Default seeded rules:
  Newsletter (AcyMailing pass-through, `news@`), WooCommerce shop
  (Graph, `shop@`), WordPress core / default catch-all (Graph,
  `info@`). New `Azure_Email_Router` (`includes/class-email-router.php`)
  hooks `pre_wp_mail` at priority 1 — beats AcyMailing's pre_wp_mail
  and the ACS App Service email plugin's Closure (both ~10). Dispatches
  through `Azure_Email_Mailer::send_email_graph()` /
  `send_email_acs()` with the row's per-call From; passes through for
  AcyMailing/wpmail providers; drops for `none`. Recursion-guarded so
  fallback wp_mail calls don't loop. Always logs to
  `wp_azure_email_logs` with `method=router-<provider>` — fills the
  visibility gap the short-circuit interceptors created.
- **Sending tab UI.** Drag-to-reorder rows (first match wins),
  per-row Test (sends a real wp_mail via that route, surfaces the
  captured log row inline), per-row Check Auth (probes
  `GET /v1.0/users/{from}/` for Graph rows and reports
  `Send-As OK / no Send-As / 404`), Reset to defaults, default
  catch-all row is protected from delete.
- **Graph mailer per-call From.** `send_email_graph()` and
  `send_via_graph_api()` now POST to
  `/v1.0/users/{from}/sendMail` whenever a From is resolvable
  (per-call > legacy `email_send_as_alias` > `/me/sendMail`). Lets
  each row in the routing table send as its own mailbox without a
  global override.
- **HVE removed from the Email Settings tab.** Microsoft retired
  the High Volume Email SMTP relay in early 2025. The radio option,
  the entire SMTP settings block (server / port / user / password /
  encryption / override toggle), and the JS that toggled it are
  gone. Existing stored values are preserved (no destructive
  migration), and sites still on `email_auth_method = 'hve'` get
  silently treated as `graph_api` in the picker UI.

### What's new in v3.122

- **Diagnostics API key now shows on System → Logs.** The
  `Azure_Diagnostics_API` class is lazy-loaded on `rest_api_init`
  only (for page-load perf). That made the admin panel's
  `class_exists` check fail, hiding the API Key row. Fixed by
  requiring the class file at the top of `admin/logs-page.php`.

### What's new in v3.121

- **Generic wp_mail pipeline diagnostic.** New
  `POST /wp-json/pta-tools/v1/diagnostics/wp-mail-test` endpoint
  sends a real `wp_mail()` through whatever `pre_wp_mail`
  interceptor is currently in play (the existing
  `azure_send_test_email` AJAX bypasses it). Returns the wp_mail
  return value, a snapshot of all registered `pre_wp_mail`
  callbacks with priority + `class::method`, and the matching
  `wp_azure_email_logs` row when our logger captured it (absence
  is itself a useful signal that another plugin short-circuited).

### What's new in v3.120

- **Dismiss Recent Email Errors.** The dashboard panel was sticky —
  stale "Maximum credits exceeded" / "SMTP data not accepted" rows
  from a month ago lingered with no way to clear them. Added a per-row
  `\u00d7` button (deletes the underlying log row) and a "Dismiss all"
  button (non-destructive: sets `azure_email_errors_dismissed_until`
  option to now so older errors no longer surface in the panel; rows
  still visible in the Logs tab for audit). Backed by new AJAX
  endpoint `azure_dismiss_email_errors`.

### What's new in v3.119

- **Email Logs preview is real.** Replaced the `alert('Email preview
  functionality will be implemented')` placeholder with a working modal:
  status badge + transport method, sender / recipient / subject /
  plugin source / timestamp / body byte count, a tabbed body view
  (Rendered in a sandboxed iframe via `srcdoc`, HTML source, Headers),
  attachments list, error message banner when status was failed, and
  an empty-body warning when the captured message was 0 bytes (helps
  diagnose AcyMailing/transport pipelines that strip content). New
  AJAX endpoint `azure_get_email_log_detail` returns the full row.
- **Resend from the preview modal.** New `azure_resend_email_log`
  endpoint re-sends a logged email through wp_mail() — including
  whatever `pre_wp_mail` intercepts are installed (so an AcyMailing
  intercept still applies). Optional "override recipient" field lets
  you safely resend to your own address before re-spamming the
  original buyer.

### What's new in v3.118

- **Calendar Sync now removes deleted-in-Outlook events.** The v3.113
  sync engine was upsert-only — events deleted from Outlook lingered
  forever as orphan `pta_event` posts (a "New Event" deleted in Outlook
  would still show on the home page after a manual sync). Added
  `prune_deleted_events()` to `Azure_Calendar_Sync_Engine`: after the
  upsert loop completes for a calendar, any `pta_event` post matching
  the same `_outlook_calendar_id` AND whose `_EventStartDate` falls
  inside the same Graph query window AND whose `_outlook_event_id` was
  NOT in the Graph response is moved to Trash (recoverable for 30 days
  via WP's standard trash retention). Locally-authored events (no
  `_outlook_event_id`) are never touched. Sync results now include
  `events_deleted` alongside `events_synced`, surfaced in the Sync Now
  status line and the Recent Sync History panel.

### What's new in v3.117

- **AcyMailing add-on — namespace + timing fix.** The v3.116 build used
  `AcyMailing\Core\AcymPlugin` (capital A), which is the Joomla
  namespace and doesn't exist on WP installs, so AcyMailing failed to
  instantiate the class and the "PTA Tools" tile never rendered.
  Switched to the WP namespace `AcyMailing\Libraries\acymPlugin`
  (lowercase a) per the canonical
  [Making a custom add-on](https://docs.acymailing.com/developers/making-a-custom-add-on)
  docs. Also moved the loader bootstrap from the `init` action to
  `plugins_loaded` priority 1 so our `acym_load_installed_integrations`
  hook is in place before AcyMailing's plugin scan runs (which can
  fire as early as their own bootstrap).

### What's new in v3.116

- **AcyMailing add-on rebuilt as a proper Dynamic Text plugin.** The
  v3.114 filter-based approach (`onAcymDeclareTags`,
  `acym_replace_user_information`) was inert — AcyMailing populates
  its picker by scanning installed integration classes, not WP
  filters. Rebuilt as a real `AcymPlugin` subclass
  (`plgAcymPtatools`, extends `\AcyMailing\Core\AcymPlugin`) living
  at `acymailing-addon/plugin.php`, registered with AcyMailing via a
  loader hooked on `acym_load_installed_integrations`. The Calendar
  picker now shows a "PTA Tools" tile alongside Subscriber /
  Subscription / Time / Website / WordPress user, whose "Content to
  insert" panel offers six 1-click `[up-next]` presets (default, 2
  columns, 3 columns, this week only, coming up 30 days, coming up
  60 days). At preview AND send time, `replaceContent()` extracts
  `{ptatools:upcoming-events|…}` tokens and substitutes the live
  `do_shortcode('[up-next …]')` output. The deactivation hook
  disables the integration in AcyMailing's plugin registry. See
  [AcyMailing's dynamic-text WordPress docs](https://docs.acymailing.com/developers/making-a-custom-add-on/insert-a-dynamic-text-in-an-email-for-wordpress).

### What's new in v3.115

- **Calendar > Config tab.** New first tab inside the Calendar admin
  (Config | Calendar Embed | Calendar Sync | Upcoming Events | Volunteer
  Sign Up). Houses the Microsoft 365 connection (user account, shared
  mailbox, Authenticate / Re-auth / Revoke), Azure App credential
  inheritance / per-calendar override (with Test Credentials), and the
  global sync defaults (frequency, lookback, lookahead). The v3.113
  Calendar Sync Connection panel has been removed from the global PTA
  Tools Config page — auth lives with the rest of the calendar admin
  now. Unauthenticated admins (and post-OAuth callbacks) land on the
  Config tab automatically.

### What's new in v3.114

- **AcyMailing "Upcoming Events" dynamic tag.** Newsletter editors can now
  insert the `[up-next]` block from AcyMailing's Dynamic Content picker as
  `{upcoming-events}` (with the same options form as the shortcode:
  `columns`, `current-week`, `next-week`, `coming-up-days`,
  `exclude-categories`, `show-time`, `link-titles`, `show-join-meeting`,
  etc.). At preview and send time the tag is substituted with the live
  output of the existing `[up-next]` shortcode so the newsletter and
  the website always render the same upcoming-events set. Self-detects
  AcyMailing and no-ops when it isn't installed. Cross-compatible with
  AcyMailing 6.x / 7.x / 8.x.

### What's new in v3.113

- **Calendar Sync engine restored.** Outlook → `pta_event` sync now runs
  natively again after the v3.97 TEC retirement removed the underlying
  engine. New `Azure_Calendar_Sync_Engine`, `Azure_Calendar_Mapping_Manager`,
  and `Azure_Calendar_Sync_Ajax` classes write directly into `pta_event`
  posts using the existing `_EventStartDate` / `_outlook_event_id` meta
  schema. Per-mapping cron schedules and a global
  `azure_calendar_sync_events` hook are owned by `Azure_PTA_Cron`.
- **Calendar Sync admin UI.** The Calendar Sync tab now exposes the full
  mapping table (add/edit/delete + per-row sync toggle), Sync Now / Repair
  Metadata buttons, and an activity-log-backed Recent Sync History panel.
- **Auth consolidated on Config.** The M365 sign-in (user account, shared
  mailbox, authenticate/revoke buttons) used by both Calendar Embed and
  Calendar Sync now lives on the PTA Tools Config screen. Embed and Sync
  tabs show a deep link to Config when not yet authenticated.

### What's new in v3.112

- **Calendar admin TEC cleanup.** Calendar Sync now loads a native PTA Tools
  `pta_event` sync overview instead of the retired TEC integration page, and
  the Upcoming Events preview no longer checks for The Events Calendar.

### What's new in v3.111

- **PTSA Board iOS REST expansion.** The mobile REST API now exposes dynamic
  WordPress roles, PTA Roles org/assignment endpoints, GitHub-backed backlog
  creation via server-side `PTSA_GITHUB_TOKEN`, robust product image arrays,
  and auction metadata read/write support.

### What's new in v3.110

- **Upcoming Events duplicate identity cleanup.** `[up-next]` now
  de-duplicates by Outlook event ID, with a title/start/end fallback, so
  legacy mirror rows with different post IDs no longer render as duplicate
  visible events.

### What's new in v3.109

- **Upcoming Events de-duplication.** `[up-next]` now de-duplicates event
  rows by post ID before rendering, preventing duplicated list items when
  WordPress query joins return the same `pta_event` more than once.

### What's new in v3.108

- **Upcoming Events category filters.** `[up-next]` now uses the active
  native `pta_event` taxonomy for `exclude-categories`, and safely skips
  taxonomy filtering if the taxonomy is unavailable. This fixes homepage
  shortcodes such as `[up-next exclude-categories="Art"]` returning no
  events after the TEC retirement.

### What's new in v3.107

- **Upcoming Events deployment purge.** Plugin upgrades now also purge
  cached `[up-next]` page output, so deploying/promoting the cache fix clears
  already-stale homepage HTML instead of waiting for the next event edit.

### What's new in v3.106

- **Upcoming Events cache purge.** `[up-next]` now purges the page-cache
  layer whenever a `pta_event` is created, synced, edited, or deleted, so
  newly synced events appear on cached pages such as the homepage without
  waiting for the page cache to expire.

### What's new in v3.99

- **PTSA Board iOS orders hotfix.** The `/wp-json/ptsa/v1/orders`
  endpoint now explicitly queries `shop_order` only and defensively skips
  refund objects, preventing WooCommerce `OrderRefund` rows from causing a
  fatal error during order serialization.

### What's new in v3.98

- **PTSA Board iOS REST authentication hardening.** The `/wp-json/ptsa/v1/*`
  mobile endpoints can now read `PTSA_REST_TENANT_ID`,
  `PTSA_REST_CLIENT_ID`, and `PTSA_REST_ALLOWED_DOMAIN` from Azure App
  Service environment variables before falling back to WordPress options /
  SSO module settings. This lets production validate the iOS app's Entra
  ID id-token audience without reusing the web SSO app registration.

### What's new in v3.97

- **Retired The Events Calendar dependency.** PTA Tools now stores all
  events in its own `pta_event` CPT (added in v3.95) and no longer depends
  on The Events Calendar being installed. The Classes module's auto-event
  generator, Volunteer Sign Up's event linker, the Upcoming Events
  shortcode, Calendar Sync, and the Tickets/seating module all read and
  write directly to `pta_event`. Existing `tribe_events`/`tribe_venue`/
  `tribe_organizer` posts are migrated in place via a one-shot script
  (since removed from the repository) without postmeta rewrites \u2014 the schema
  was kept identical between TEC and pta_event throughout the migration.
- 12 retired source files removed (`class-tec-*.php`, `tec-admin.js`,
  `admin/tec-integration-page.php`, etc.) and 3 retired DB tables dropped
  (`wp_azure_tec_sync_history`, `_conflicts`, `_queue`).
- Calendar mappings table renamed `wp_azure_tec_calendar_mappings` \u2192
  `wp_azure_calendar_mappings`; columns `tec_category_*` \u2192 `category_*`.
- See `docs/tec-retirement-audit-2026-05-22.md` for the full audit.
