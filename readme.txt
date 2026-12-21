=== RemoteWP ===
Contributors: xhouse
Tags: ai, api, remote management, wordpress development, developer tools, debugging, seo, woocommerce, automation
Requires at least: 5.8
Tested up to: 7.0
Requires PHP: 7.4
Stable tag: 3.10.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect compatible AI agents to WordPress through RemoteWP V2: a controlled REST API for development, debugging, SEO, WooCommerce and maintenance.

== Description ==

RemoteWP securely connects compatible AI agents such as Claude, ChatGPT, Codex, Cursor, Gemini and custom HTTP-capable agents to a real WordPress website through an authenticated REST API.

RemoteWP V2 uses one public customer package: remotewp.zip. Pro capabilities are not distributed as a separate Pro, Full or Master ZIP. Instead, Pro features are delivered dynamically after license validation as an encrypted, domain-bound module from the RemoteWP license server.

With RemoteWP, an AI agent can inspect approved WordPress files, search themes and plugins, identify problems, propose changes, and perform supported operations for design, debugging, SEO, performance, WooCommerce and ongoing maintenance without sharing raw SSH, FTP or hosting-panel credentials.

RemoteWP provides the WordPress connection and supported API operations. The quality and scope of the analysis also depend on the tools available to the connected AI agent.

= What RemoteWP Can Help With =

**Design & Layout**

* Inspect theme templates and stylesheets
* Search CSS related to layout or responsive issues
* Assist with WooCommerce template and layout changes
* Apply approved frontend modifications with backup

**WordPress Debugging**

* Search theme and plugin files
* Investigate PHP, JavaScript and CSS issues
* Locate functions related to WordPress errors
* Apply approved fixes with automatic backups and restore metadata

**SEO**

* Review schema, canonical tags and Open Graph metadata
* Assist with SEO plugin configuration inspection
* Validate technical SEO and meta tags
* Check sitemap and robots directives

**Performance**

* Locate heavy plugins and active scripts
* Review caching and asset loading configurations
* Check database table sizes and query performance issues
* Assist with Core Web Vitals optimization

**WooCommerce**

* Read products, orders, customers and settings
* Audit store configuration and payment gateway status
* Safe product creation and stock management (Pro)
* Assist with WooCommerce-specific fixes and customizations

== Installation ==

1. Upload the `remotewp` folder to the `/wp-content/plugins/` directory, or install the ZIP file via Plugins > Add New > Upload Plugin.
2. Activate the plugin through the 'Plugins' menu in WordPress.
3. Go to RemoteWP in the admin sidebar.
4. Copy the API endpoint and Token to connect your AI agent.
5. If you have a Pro license, enter your license key to unlock full access.

== Frequently Asked Questions ==

= Is RemoteWP safe to use? =
Yes. RemoteWP includes rate limiting, IP whitelisting, permission levels, path restrictions, automatic backups before any file edit, and an immutable audit log. Only authorized AI agents with a valid token can communicate with your site.

= What AI agents are supported? =
Any AI agent that supports custom HTTP/REST API tools, including Claude (Anthropic), ChatGPT (OpenAI), Codex, Cursor, Gemini, and custom agents built with LangChain, LlamaIndex, or AutoGen.

= What is the difference between Free and Pro? =
The Free version provides read-only inspection, file search, and environment diagnostics. The Pro version adds safe file modifications with backups, WooCommerce management, database tools, plugin/theme management, and priority support.

= How do I connect an AI agent? =
Go to RemoteWP in the WordPress admin to copy your API endpoint and Token. Provide these to your AI agent along with the included system prompt or OpenAPI schema.

= Does RemoteWP work with caching plugins and Cloudflare? =
Yes. RemoteWP uses the standard WordPress REST API namespace (`/wp-json/helper/v1/` and `/wp-json/remotewp/v2/`), which is excluded from aggressive page caching by default.

== Screenshots ==

1. Dashboard - Token management and connection info
2. Activity Log - Filterable audit log viewer
3. Settings - Connection diagnostics, rate limiting and IP whitelist; license and capability policy are managed centrally by RemoteWP

== Changelog ==

= 3.10.4 =
* Fix: Pro module no longer shares one temporary file between parallel requests ("include(module.tmp.php): Failed to open stream" warnings, intermittent rest_no_route on Pro routes). Each request uses its own file, verified before include and removed right after.
* Fix: Pro module is decrypted at most once per request and only where it is used (RemoteWP REST routes, wp-admin, WP-CLI), not on every page view, heartbeat or cron run.
* Fix: the license key is stored with a per-site secret that does not depend on WordPress security keys or the site URL. Existing keys are migrated on first read; a key that can no longer be read shows one admin notice instead of repeated log lines.
* Fix: with an unreadable key the site keeps working through its site token (license check, Pro module, activity log), as long as the license is active on remotewp.dev.
* Fix: self-update could fail with a missing argument when removing the Pro module.

= 3.10.3 =

* Fix: sites connected with the site token (no license key) now verify their Pro entitlement with the license server every day. Before, the check was skipped and Pro stayed active after the license was removed or had expired.
* Fix: the daily license check is scheduled whenever Pro is present, not only when the plugin was activated with Pro already installed.
* Fix: the license expiry date is stored for site-token connections, so yearly licenses end on the site when they end on the server.
* Pro is removed only after three consecutive daily denials from the server; network errors never remove it.

= 3.10.1 =

* Fix: Resolved fatal error in System API and Personal Data API permission checks by aligning callback with `validate_request()`.
* Fix: Hardened `POST /wp/sql` against user credential extraction (`user_pass`, `user_activation_key`, `session_tokens`), blacklisted options/usermeta, dangerous functions (`INTO OUTFILE`, `INTO DUMPFILE`, `LOAD_FILE`, `SLEEP`, `BENCHMARK`), and multi-statement queries.
* Security: Added defensive `authenticate()` alias on `RemoteWP_Auth`.

= 3.10.0 =

* Feature: Scoped tokens & Central Level Authorization Matrix (Level 1 Free, Level 2 Approval challenge 428, Level 3 GDPR Consent).
* Feature: Granular WordPress Content REST API for Posts, Pages, WooCommerce Products, Taxonomies, Terms and Media metadata.
* Feature: Full Plugins & Themes lifecycle with arbitrary zip hashing, health checks, and automatic rollback on fatal PHP errors.
* Feature: Level 3 Personal Data API for Users, Comments, and WooCommerce Orders (HPOS & Classic) with mandatory reason and GDPR masking by default.
* Feature: System Operations API for Media upload, Menus, Widgets, Complete Options with key blacklist, Cron, Cache Clear, Rewrite Flush, Core Updates, and read-only SELECT SQL.
* Security: Strict metadata and options blacklist with normalized case-insensitive checks on read and write. Absolute prohibition of user_pass exposure or direct password setting.
* Resilience: Automatic WordPress revision plus complete database row and metadata snapshot backup before any write operation.
* Encoding: Transparent PHP serialized metadata to JSON conversion, safe object-injection protection, and Elementor JSON string handling with backslash preservation.
* E-Commerce: Automatic WooCommerce transient cache flushing on price and stock updates.

= 3.9.0 =

* New: GET/POST /wp/constants - read and set an allowlist of 13 wp-config.php constants (memory limits, revisions, debug flags, script compression). wp-config.php contents and database credentials/salts are never exposed.
* New: GET/POST/DELETE /wp/htaccess-block - manage a RemoteWP-owned, allowlist-validated block in .htaccess (compression, expires, cache-control, Vary). The rest of the file is never read back or modified.
* New: POST /wp/options - write allowlisted performance options (image sizes, LiteSpeed, WP Rocket, W3TC, Autoptimize, Perfmatters). Credential-like options and sub-keys are refused; the previous value is returned for rollback.
* New: POST /wp/maintenance - named database maintenance with dry_run: delete_revisions, delete_expired_transients, delete_orphaned_postmeta, delete_spam_comments, optimize_tables. Irreversible; operator must hold a hosting-level database backup.
* Safety: every new write requires explicit operator approval (HTTP 428), file writes are backed up (backup_id returned), verified after writing, and rolled back automatically on failure.

= 3.8.5 =

* Fix: Pro 48h trial begins upon initial domain activation, ensuring trial access when plugin is installed.
* Optimization: Clean free license provisioning avoiding premature trial expiry.

= 3.8.4 =

* UI/UX: Removed "Copy Token Only" button from Overview to prevent accidental connection failure with raw tokens.
* UX: Kept single unambiguous "Copy Agent Prompt" action for seamless agent onboarding.

= 3.8.3 =

* UI/UX: Streamlined activation and onboarding flow for newly connected sites.
* Fix: Accurate connection indicator and conditional prompt copying on active token.
* UI/UX: Replaced decorative emojis with native WordPress Dashicons.
* Improvement: Safe default inspection command in English upon successful license activation.

= 3.8.0 =

* Feature: Instant server-driven handshake connection flow for AI agents.
* UI/UX: Simplified 1-line clean connection prompt in dashboard with dynamic server instructions.
* Performance: Instant handshake response under 2 seconds, preventing unsolicited script execution or recursive file scanning on initial connect.

= 3.7.11 =

* Fix: Eliminated blocking synchronous network requests on normal WordPress frontend and admin pageviews.
* Performance: Pro loader now decrypts cached local module with zero network latency; remote module fetches are guarded by a 12h cooldown and explicit activation events.
* Stability: Prevented PHP worker exhaustion and site timeouts on newly connected or Free sites.

= 3.7.10 =

* Central server is the authority for license, trial, Pro/Lifetime entitlement and capabilities.
* Connected sites can receive the encrypted Pro module through the site token without manual keys or WordPress settings.
* Removed editable local permission/path/mutation controls from the plugin workflow.
* Sensitive mutations continue through automatic backup and operator approval.

= 3.7.9 =

* Pro/Lifetime/trial entitlements automatically recover the encrypted Pro module when it is missing or invalid.
* Pro module payloads are removed automatically on deactivation, downgrade to Free, or expiry.
* Added bounded module refresh and preserved the backup/approval workflow for sensitive mutations.

= 3.7.8 =

* Removed the legacy External Handoff Consent gate. Authenticated Pro/trial sites now submit redacted handoff logs automatically through the central service.

= 3.7.7 =

* Agent skill instructions are now resolved exclusively from the RemoteWP central server; the plugin package no longer ships a local SKILL.md or skill reference files.

= 3.7.6 =

* Added authenticated V2 handoff relay. Agents submit handoff logs with the site token; the plugin forwards them through the encrypted license connection without requesting a Master/Agency key.

= 3.7.5 =
* Improvement: Added an embedded Quick Start tutorial video directly below the connection status.
* Improvement: Moved capability details out of the first page into Docs & Support for a clearer onboarding flow.
* Fix: Handoff delivery now waits for and verifies the central HTTP response instead of reporting success after dispatch.
* Security: Removed embedded internal license and shared encryption material from the public package.

= 3.7.4 =
* Release RemoteWP plugin 3.7.4.
