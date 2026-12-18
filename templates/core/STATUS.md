# Core v3 — build status & remaining work

Ground-up rebuild of the CaptainCore Manager `/account` UI — **the DEFAULT
template since 2026-08-22** (`templates/core.php`; the shell reads this
directory's modules). The old Vue app was renamed to `templates/core-legacy.php`
and stays reachable behind `?ui=legacy` / `?ui=v1`; the retired `?ui=v3`
dev-gate param is still accepted (it's simply the default) and the SPA router
strips it from pushed URLs. This file is the **hand-maintained source of
truth**; the Claude Design project "Anchor Hosting UI Revamp" (Anchor Home.dc.html,
project `aa0b3f96-96ce-4fd8-bdc2-e5cfb72f64b1`) is now a visual reference only.
Historical notes below that mention `core-v3.php` / `?ui=v3` refer to the
pre-rename filenames, and this directory itself was `templates/core-v3/` until
2026-08-23 (renamed to `templates/core/` once it became the primary UI).

Full design brief: `../../captaincore-v2-design-spec.md` (Appendix B is the
"nothing gets lost" completeness contract; §10 is the slice rollout order).

## External SSH environments & per-environment provider (2026-12-18)

- **Per-environment provider override** (`app/Environments.php`, `app/HostConfigs.php`, `app/Site.php`, `app/Providers/Kinsta.php`, `captaincore.php`, CLI `models/environment.go`, `models/site.go`, `cmd/site.go`): `Environments::host()` and CLI `Site.ProviderFor()` now honor an optional `details.provider` (e.g. `custom`, preserved in `HostConfigs::MANAGER_DETAILS`) when `server_id` is 0. External SSH environments linked to a Kinsta (or other provider) site now use `home_directory` over SSH instead of Kinsta's `cd public/`, are skipped by Kinsta `remote_sync` / `link_map` / `ssh-refresh` / `logs archive` (never auto-pruned), omit Kinsta PHP/backups/phpMyAdmin controls, and populate a direct `ssh` command in `Site::environments()`.
- **Add environment → External server (SSH)** (`templates/core/environments.js`, `app.html`, `site-settings.js`, `version-recovery.js`, `site-overview.js`, `app.js`): operators get an **External server (SSH)** option in the Add Environment modal (`POST /sites/{id}/environments` with `provider: 'custom'`, optional `start: 'plain'` and `updates_enabled: 0`, `home_directory`, `home_url`). Plain external environments hide WordPress-only tabs/deploy options and show an "External server" card without linking to a Hosting tab. Also fixes `version-recovery.js` (`loadKinstaBackups`/`computeKinstaBackups`) and `site-settings.js` (`siteSettingsHost`) to check the environment's own `host` rather than only the site's provider.
- **Non-WordPress vault backups** (CLI `lib/remote-scripts/vault`): `vault_create()` treats `setup_wp_cli` as optional so non-WordPress Linux servers without PHP/WP-CLI run file-only restic backups cleanly, and `_get_private_dir()` prefers `$HOME/private` over `../private` when cwd is outside `$HOME`. Verified via `php -l`, `node --check`, `wp eval` (15 checks), `go test ./models/... ./cmd/...`, non-WP `vault create` dry-run, and Playwright.

## Kinsta site links resolver (2026-11-26)

- **Settings → Providers → Kinsta site links** (`app/KinstaLinks.php`, `templates/core/kinsta-links.js`, `app.html`, `app.js`, `core.php`): admin-only `GET /kinsta/links` fetches the live site list once per configured Kinsta provider row and audits active non-stacked Kinsta sites into three buckets: **Missing ID** (`provider_site_id` empty), **Wrong account** (`provider_site_id` found live under a different Kinsta provider row), and **Not found** (absent from all connected Kinsta accounts, skipped if any provider API failed), plus an **Unclaimed at Kinsta** tab. Nothing auto-links silently; rows with an exact unclaimed SFTP-username (`slug`) match surface it as an optional one-click **Link & pull** suggestion, and **Pick Kinsta site…** opens a searchable live picker (unclaimed by default, toggle to include linked, plus paste a MyKinsta URL or UUID). `POST /sites/{id}/kinsta-link` parses a MyKinsta URL or site UUID, verifies ownership across configured Kinsta accounts, guards against active duplicate links (HTTP 409 unless `force`), saves `provider_site_id` + `provider_id` + Production `kinsta_env_id`, runs `Site::remote_sync()` to pull fresh SSH/SFTP details, refreshes the environment cache, and pushes to the CLI. `POST /kinsta/links/fix-accounts` moves all confirmed wrong-account sites in one pass.
- **Edit site → Link Kinsta site** (`templates/core/site-detail.js`, `app.html`): when a Kinsta site is unlinked or not found in any configured account, Edit site shows an inline MyKinsta URL / UUID **Link & pull** input (refreshing Kinsta account badges, Pull from Kinsta, and staging controls in place) plus a **Review all unlinked →** jump straight to Settings → Providers. Verified locally via `php -l`, `node --check`, `wp eval`, and Playwright (light and dark modes, inline MyKinsta URL link + pull on a customer site, resolver jump, picker search/toggle, tabs).

## Kinsta bot protection (2026-11-24)

- **Settings card → Bot protection** (`app/KinstaBots.php`, `templates/core/kinsta-bots.js`, dialog in `app.html`): `GET/POST /sites/{id}/{env}/bot-protection`, one change per POST (`level`, `ai_blocked`, `wp_automations`, `add`, `remove`, `allow_monitor`), gated by site access plus reach to every other active site on the same Kinsta site for changes. Changes are Kinsta operations through `captaincore_kinsta_op_*` (kind `bots`, labels carried on the operation). Levels above the baseline block automated clients, so `KinstaBots::allow_monitor()` adds an IP exception for the uptime monitor and waits for it before the level changes; the address comes from the CLI's `monitor-state` calls (`captaincore_monitor_ips`). If the CLI server moves, existing exceptions keep the old address; the dialog offers to add the new one. Names use the `kbot` prefix (`kb` belongs to Kinsta backups). Verified live on a staging environment 2026-11-24: every kind of change takes about 10 s as an operation and is enforced about 60 s after that; country values are ISO two-letter codes (Kinsta refuses unknown ones); at Block automations and Challenge everyone the monitor's address stayed at 200 while the same request from elsewhere got 403. Kinsta lowercases user agent values.

## MyKinsta access (2026-11-24)

- **Invites from the site page** (`app/KinstaAccess.php`, `templates/core/kinsta-access.js`, `app.html` Accounts card + dialog): `GET/POST /sites/{id}/kinsta-access` (`email` up to ten addresses separated by commas or whitespace, `role` site-admin | site-developer) and `POST …/kinsta-access/remove` (emails the team; Kinsta's API has no way to cancel an invite or remove a user). Kinsta's key is company-wide, so every guard is ours: URL site id only, site access, `captaincore_can_share_site()` (shared with `/sites/{id}/invite`), active + not up for removal, house Kinsta connection, UUID link, reach every other site on the same Kinsta site (same Kinsta id, or same SSH user, never by address or port, which go stale), then Kinsta's own record must match (company id, and site name = our SSH username). Company members and existing site members are never sent a role. 20 invites a day per customer; every attempt is in the activity log. `/sites/{id}/details` carries `kinsta_access` so the row only shows where it works.

## API & analytics improvements (2026-11-24)

- **Stats default environment** (`app/Site.php`, `captaincore.php`): omitting `environment` on `GET /sites/{id}/stats`, `/stats/top-pages`, `/stats/top-referrers`, and `POST /site/{id}/analytics` now defaults to `production` instead of passing `null` (which matched no environment). Requesting an unknown environment returns HTTP 404 (`environment_not_found`) instead of `null`.
- **`/run/code` escaping, errors, and large payloads** (`captaincore.php`, `app/Run.php`, `app/Mcp.php`, CLI `server/server.go`, `cmd/run.go`, `app/run`): removed `stripslashes_deep()` so backslashes survive verbatim; `Run::execute()` now surfaces CLI HTTP failures as `WP_Error` (502) and reads `X-CaptainCore-Exit-Code` (`status: "failed"` + `exit_code` on non-zero exits); scripts over 64 KB base64 travel via the CLI server's structured `payload` file instead of `--code=` argv/envp.
- **Read-only site stats token** (`captaincore.php`, `templates/core/stats.js`, `app.html`, `api-docs.md`): `GET/POST/DELETE /sites/{id}/stats/token` manages a per-site `ccst_…` bearer token (SHA-256 hash stored in `site.details.stats_token`) accepted only on that active site's three read-only `GET /stats*` endpoints. Surfaced as a card on the Stats tab (generate, one-time copy, rotate, revoke). Verified locally via `php -l`, `node --check`, and `wp eval`.

## Behavioral & persistence security signals (2026-11-21)

Closed three detection gaps on the unified Security → Signals bus (`MalwareFindings`):
- **Existing-admin application passwords** (`app/SessionAnomalyDetector.php`, `app/AdminWatches.php`): Rule 7 (`new_admin_app_password`, severity `high`) detects any newly created application password on an existing admin-capable account (guarded so legacy snapshots without `app_passwords` never false-alarm) and automatically opens a 7-day `AdminWatch` (label "New app password" in `security.js`).
- **Google Web Risk → Signals** (`app/WebRiskCheck.php`, `app/MalwareFindings.php`): `WebRiskCheck::run()` now calls `MalwareFindings::sync_state(..., 'web-risk', ...)` per checked production environment so Safe Browsing hits appear immediately on the priority attention list and auto-resolve when cleared.
- **Behavioral log sources** (`app/MalwareFindings.php`, `templates/core/security.js`): `security-log` (high-risk `captaincore_security_log` events) and `runtime-log` (PHP `eval()'d code` error-log tells) are wired into `is_priority()` (critical → immediate attention list, high/medium → daily review) and labelled in the Signals UI. Verified locally via `php -l`, `node --check`, and `wp eval`.

## Backups tab: snapshot wording (2026-11-13)
The backup row's "Restore…" never restored anything: it runs `snapshot
generate <site> --backup-id=<id>`, which zips the site as it was at that
backup and emails the link (the job shows as "snapshot"). Renamed to
**Download snapshot** on the row and in the browse dialog header (brand
colour, not the red destructive hover), "Browse & download" became **Browse
files** (per-file download still lives inside the dialog), and the header line
and the omitted-uploads banner say "snapshot download" instead of "restore".
Handlers renamed to match (`doSnapshot`, `bkDlgSnapshot`,
`realBackupSnapshot`). A real in-place restore is not built.

## Sending → Email log viewer (2026-11-11)

"View all logs →" on a domain's Sending tab was an inert span. It now opens
an Email log dialog (`mgLogOpen`, Escape closes it):

- **List.** Newest first, 100 a page from `GET /domain/{id}/mailgun/events`
  (`limit`, `event`), with Load older events following Mailgun's `paging.next`
  through the existing `page_url` param (which `Remote\Mailgun::page()` already
  pins to this zone's event feed). A short page ends the log. Filters: All,
  Delivered, Failed, Accepted, Rejected, Spam reports (server side); the text
  box filters loaded rows by subject, address, event, SMTP message or reason.
  Temporary failures read "retrying". Dates show unless the event is today;
  the Recent events rows on the tab do the same and each opens its event.
- **Detail.** A plain-English summary (delivered to which MX and how fast,
  permanent vs retrying, suppression reasons with what to do), then When,
  From, To, Subject, SMTP response, Reason, receiving server, TLS, recipient
  provider, attempt, sending IP, DKIM, size, attachments, tags, test mode,
  message and event ids. Message history is every event for the same
  message-id (`events?message-id=`; note `ascending=yes` without `begin`
  returns nothing from Mailgun, so the trail is sorted in the browser).
  Raw event shows the JSON.
- **View message.** New `GET /domain/{id}/mailgun/message?url=<storage.url>`
  (`captaincore_domain_mailgun_message_func`, `Domains::verify` like the
  other domain routes) → `Remote\Mailgun::stored_message()`, which accepts
  only `https://storage[-region].api.mailgun.net/v3/domains/<this zone>/messages/<key>`
  (no query, port or userinfo) since the request carries the account API key.
  Returns subject, from, recipients, HTML, plain text, headers and attachment
  names (never their contents). HTML renders in a `sandbox=""` srcdoc iframe.
  Mailgun keeps stored copies a few days; past that the route answers
  `message_expired` (404) and the dialog says so.

Verified via Playwright as a local administrator against a real zone: list,
Failed filter (33 events, no Load older), delivered detail with history
accepted → delivered, failed detail (No MX), stored message HTML/headers for
today's mail, expired notice for a 5 day old one, Recent events row opens its
event, Escape closes, no page errors. URL guard checked with `wp eval`: other
host, look-alike host, another zone, `..`, query string all refused.

## Servers (2026-11-09)

Operate → Servers (`servers.js` mixin, `/account/servers`, operators only) lists the servers CaptainCore runs itself: the hosting nodes of the self-hosted tier, not sites at a host. Each card shows status, role, the provider it is rented from plus location and the provider's own server name, IPv4 (Copy SSH builds `ssh <user>@<ip> [-p port]`) and IPv6, hardware, sites against `max_sites`, monthly cost, the last health check and notes. The header sums servers, sites placed and monthly cost over everything not retired. Add server / Edit open one dialog (`serverDialogVals`): role and status as chips, "Rented from" chips list only hosting-type provider connections (`SRV_PROVIDER_TYPES`), Remove asks first and never touches the machine. Right-click a card (or its ⋯ button) for Add site…, Edit server…, Copy SSH command, Copy IPv4, Mark <status> (one-click PUT) and Remove server…; Add site… only says it is the next slice until node provisioning is scripted (`addSiteToServer`). Settings → Providers gained OVHcloud and Vultr types.

Storage: `captaincore_servers` (DB v73, `CaptainCore\Servers`): name, provider_id (0 = none), provider_server_id, role (node | standby | spike), status (provisioning | active | draining | maintenance | retired), address, address_v6 (an address or a /64), ssh_port, ssh_user, location, specs JSON (cpu, ram_gb, disk), max_sites, monthly_cost, details JSON (written by health checks: os, last_seen), notes. `Servers::sanitize()` validates every write (IP formats, port range, POSIX user name, provider exists); `Servers::present()` decodes JSON and names the provider. REST (admin only): `GET/POST /servers`, `GET/PUT/DELETE /servers/{id}`, body `{ server: {…} }`. `sites` counts active sites with an environment whose `server_id` (DB v74, `captaincore_environments.server_id`, 0 = at a provider) points at the server (`Servers::site_count`; `Servers::sites_on` lists them, not shown in the UI yet). Nothing sets `server_id` yet except by hand; provisioning (Add site…) and a node scan will. The card's site count (and Show sites in its menu) opens Sites with the **Server** facet (`fServer`, matched on the server name). `/sites` rows carry `server` for operators: the name of the server their Production environment is on (one query in `Sites::list`); the facet is offered only while some site is on a server. Not built yet: health checks through the CLI (fills `details`), an OVH adapter (verify keys, import servers, reboot and rescue), placing sites on a node. Verified locally in Playwright (light, dark, edit and save).

### Hosting tab (2026-11-10)

Site → Hosting (`hosting.js`, leaf `hosting`, operators only, sites with provider `captaincore`; the group is filtered out of the tab bar otherwise). Edits a draft of the environment's hosting configuration; Save & apply (optional note) stores a new revision and starts `captaincore host apply <site>[-env]` (`Run::background_task`); the tab polls every 4 s while the revision is `pending`. Cards: status bar (revision, Applied/Applying/Failed + error, server, Apply again), Domains (rows with Primary/Temporary badges, www alias, DNS "Points here / Not pointed yet" with the A records found, SSL issued/pending from the last apply's certificate list, Make primary, Remove; add-domain row with Add www.; Force HTTPS; Redirect other domains to primary; Add temporary domain), PHP (version chips, only versions with an image are selectable; workers, burst workers, memory limit, upload size, max execution time, container memory, with the allowed ranges), History (every revision, who, note, status, Restore).

Storage: `captaincore_host_configs` (DB v76, `CaptainCore\HostConfigs`), append-only revisions per environment (UNIQUE environment_id+revision), status pending → applied | failed | superseded, `result` = the CLI's report (changes, health codes, certs). `HostConfigs::sanitize` validates hostnames, one primary, no duplicates, no hostname used by another site on our servers (`domains_in_use`), PHP version must have an image (`PHP_IMAGES`, only 8.4 = `cc-wp-php84` today) and numbers within `LIMITS`. With no revision the config is `default_for()` the environment. REST (admin): `GET/PUT /sites/{id}/hosting` (`environment`), `POST /sites/{id}/hosting/apply|restore|temporary-domain`. `/api`: `host-config` (latest revision, hostnames, primary, image, container + container_ip from environment details, server ssh) and `host-config-applied`. DNS status is `dns_get_record` A lookups cached 60 s.

Temporary domains: `HostConfigs::add_temporary_domain` creates `<slug>-<4 hex>.anchorhost.xyz` (zone = Manager domain `captaincore_hosting_temp_domain_id` option, else the domain named anchorhost.xyz; DNS on Constellix) as a CNAME to the server's own record `<server minus cc->.nodes.anchorhost.xyz` (A, created on first use, TTL 300), so moving a site is one record change; added to the config (`temporary: true`) and applied. anchorhost.xyz also carries live customer subdomains; only new names are added. CLI: `cmd/host.go` + embedded `cmd/host_apply.py` (run with sudo on the node over ssh with the management key) writes `/etc/caddy/sites/<container>.caddyfile`, `99-captaincore.ini` and the FrankenPHP Caddyfile in the container, `limits.memory`; only what changed, validates before reload, health checks container and edge, rolls back on a failed container check, schedules one Caddy reload 4 min later when a hostname has no certificate yet (NXDOMAIN is cached 180 s on anchorhost.xyz). Verified locally: add domain + workers, temporary domain issued by Let's Encrypt, remove a domain from the UI.

Slice 2 (2026-11-10): Redirects (from = path, exact or ending in `*`; to = path or http(s) URL; 301/302/307/308; max 500), Access (IP deny: addresses/CIDRs → 403; password protection: HTTP basic auth, a new password arrives as `password` and is stored only as a bcrypt hash, `for_browser()` swaps the hash for `has_password`, and a hash sent by the browser is ignored in favour of the previous revision's) and Tools (WordPress debugging: WP_DEBUG + WP_DEBUG_LOG on, WP_DEBUG_DISPLAY off, set with wp-cli as the site user). The edge block is now an ordered `route { encode; deny; redirects; basicauth; reverse_proxy }` so a denied address gets 403 before any password prompt. Note: behind Cloudflare, IP deny would need `client_ip` with trusted proxies. Verified live: 401/401/200 for no/wrong/right password, 301 redirect, deny rule rendered, debug on/off, all turned off again from the UI.

Outgoing email (2026-11-10): containers have msmtp-mta as /usr/sbin/sendmail, configured by `host apply` (/etc/msmtprc: host 10.77.0.1 port 2525, from wordpress@<primary>, log ~/logs/mail.log, no credentials). The node runs Postfix as a relay only (port 2525, reachable from the bridge only via ufw, no port 25 listener, no local delivery) to Mailgun smtp.mailgun.org:587 over TLS as relay@mg.anchorhost.xyz (credential in /etc/postfix/sasl_passwd, root 0600). /etc/postfix/cc_clients (cidr, kept by `host apply`) gives each container a `PREPEND X-Mailgun-Tag: <container>` line, or `REJECT` when the site's hosting config has `mail: off`; per-client limits 30 messages, 100 recipients, 60 connections a minute (no exceptions for the bridge). Mailgun domain mg.anchorhost.xyz (created 2026-11-10, active; SPF, DKIM 2048 and MX in the anchorhost.xyz zone; open/click/unsubscribe tracking off so mail is never rewritten). `HostConfigs::mail_domain()`; `GET /sites/{id}/hosting/mail` returns the site's recent Mailgun events by tag. Hosting → Email: Send outgoing email toggle, the from address, Fully authenticated for sites on the hosting zone (relaxed DMARC alignment) or a note for their own domains, recent messages with status. Verified: sendmail and wp_mail through the relay (Mailgun accepted and delivered in test mode, tagged), mail off → 554 from the relay, back on restored. Own-domain sending records are the next step.

Sign-in protection, edge upgrade, shell commands, apply to all (2026-11-10). Edge: the node now runs Caddy 2.11.9 from Caddy's own apt repository instead of Ubuntu's 2.6.2 (the live config validated against the new binary first; the restart took under 0.1 s with no failed probe; that repository is not in unattended-upgrades, so edge updates are by hand). `host apply` now owns `/etc/caddy/Caddyfile` (imports `guard.caddyfile`, then `sites/*.caddyfile`; the previous file is kept beside it once) and writes Caddy 2.8+ syntax when the edge has it. Sign-in protection: every site block logs only POSTs to wp-login.php and xmlrpc.php to `/var/log/caddy/auth.log` (headers stripped); fail2ban jails `cc-wp-login` (10 failed sign-ins, the form answering 200, in 5 minutes) and `cc-xmlrpc` (60 POSTs in 5 minutes, Jetpack's ranges ignored) block for 1 hour, doubling up to a day for repeat offenders. A block is not a firewall rule: the node tool keeps the addresses in the `(cc_guard)` snippet every site imports, so a blocked address gets the 429 page on wp-login.php and xmlrpc.php of every site on the server and can still browse. Reloads are batched (3 s); measured under load a reload dropped no request on open connections and about one brand-new connection. Files Caddy reads are written 0644 explicitly (fail2ban creates root-only files, and an unreadable import would stop the edge starting). `captaincore node guard <server-id>`, `node unblock <server-id> <address>`, `GET|POST /servers/{id}/guard`, and a Sign-in protection card on the server page with Unblock. Verified: 11 failed sign-ins → 429 on that site and another site, xmlrpc 429, pages still 200, unblock from the CLI and from the card. PHP shell commands: `php.shell` (default off) decides whether FrankenPHP starts with `php_ini disable_functions exec,passthru,shell_exec,system,proc_open,popen,pcntl_exec`; set on the web server only, so WP-CLI and WP-Cron keep them; Hosting → PHP has the switch. Verified off/on/off over the web, available in WP-CLI throughout, and `wp_mail` from a web request with them off (PHP's mail() does not go through them). Apply to all: `captaincore host apply --all [--server=<id>]` (targets from `/api host-environments`), and Apply settings to every site… in a server's menu (`POST /servers/{id}/apply-all`). A change to what `host apply` writes reaches a site only when it is applied again; new sites get it at creation. Mail regression found and fixed here: the first 8.4 image predated mail support (msmtp had been installed into containers by hand), so containers created from it, or rebuilt onto it during PHP switching, had no /usr/sbin/sendmail and sent nothing; the image script now fails a build that lacks any program a site needs, `host apply` reports a warning when mail is on and the container has no mail program, the 8.4 image was rebuilt and the three test environments moved onto it with `host rebuild`.

PHP in upload folders (2026-11-10): the container's web server answers 404 for any PHP-like file (`.php`, `.php7`, `.phtml`, `.phar`, `.pht`, `.phps`, any letter case, and the path-info form `/x.php/y.jpg`) under `wp-content/uploads`, `wp-content/upgrade` and `wp-content/blogs.dir`, wherever WordPress is installed in the site (`@cc_upload_php` in cmd/host_apply.py). Before, an uploaded `.php` ran as the site user and a `.phtml` was sent as source. Includes from plugin code are not affected. Audit the same day, not yet acted on: the container's root filesystem has no size limit (it sees the whole pool); no security headers are sent (HSTS, nosniff); `/wp-cron.php` and `/xmlrpc.php` answer the public; `disable_functions` is empty; wp-config.php is mode 664; the edge has no access log and no login rate limit; the edge is Ubuntu's Caddy 2.6.2.

Error pages and what the public can see (2026-11-10): every failure was simulated on a throwaway site and captured as a visitor gets it. Before: a stopped container or stopped PHP gave a 502 with an empty body after the edge's 15 second wait; saturated PHP threads gave FrankenPHP's plain text `maximum request handling time exceeded` (503); every response carried `Server: Caddy`, `Server: FrankenPHP Caddy` and `X-Powered-By: PHP/8.4.27`; and the container's web server sent any file that exists, including `.env`, `.git/config`, `.htpasswd`, `wp-content/debug.log`, `*.sql` and `wp-config.php.bak` (as plain text). WordPress's own pages for a database failure and for a fatal error were already clean (display_errors off). Now `host apply` writes shared pages to `/etc/caddy/errors/` on the node (403, 404, 502, 503, 504, error, suspended: one template in cmd/host_apply.py, light and dark, no hostnames, addresses, software names or versions) and every site block gets `handle_errors` serving them; the edge proxy drops `Server` and `X-Powered-By`, turns the container's bare answers (plain text 502/503/504, an empty 404) into those pages, and gives up on a container that accepts a connection but never answers after `max_execution_time + 30` seconds (504). An IP deny is now an `error 403`, and a suspended site serves suspended.html with 503. In the container: `@cc_private` answers 404 for any hidden file or folder (except `/.well-known/`), `*.log`, `*.sql`, `*.sql.gz`, `*.bak`, `*.old`, `*.orig`, `*.save`, `*.swp`, `*.swo` and `*~`; php.ini sets `expose_php`, `display_errors` and `display_startup_errors` off. Pages made by WordPress or an app pass through unchanged. Also found there: with plain permalinks WordPress answers the home page at any path, and the page cache was saving each one (a scanner had already filled the throwaway site's cache with `/.git/HEAD`, `/.ssh/id_rsa` and similar within minutes of its certificate being issued); the cache now saves only `/` on a plain-permalink site, new installs get `/%postname%/`, and a change to the cache's PHP file clears saved pages. Verified after: stopped container and stopped PHP (502 page), saturated PHP (503 page), frozen PHP (504 page at 150 s), denied address (403 page), suspended, the planted files (404), a websocket app still connecting. Left as it is: a request to the server's IP or an unknown hostname is redirected to HTTPS and fails the TLS handshake; `readme.html` and `license.txt` are still served; PHP files under uploads still run.

PHP versions and rebuilds (2026-11-10): `HostConfigs::PHP_IMAGES` now maps 8.3, 8.4 and 8.5 to `cc-wp-php83/84/85`. A site's PHP version is the image its container was made from. Images are built on a server by `captaincore node image build <server-id> --php=8.x` from the CLI's cmd/host_image.sh (Debian 13, FrankenPHP and PHP from pkg.henderkes.com's per-branch repository, MariaDB, sshd, WP-CLI; about 80 seconds); `node image list <server-id>` shows each build and the containers on it. `host apply` asks the node which image the container runs (`image-of`, noted on the container as `user.cc_image`) and, when the hosting config wants another, runs the node tool's `rebuild <ct> <image>` before its script: local backup (pre-deploy), SSH host keys saved, container stopped, its volumes, address override and SSH proxy moved to a new container made from the other image with the same limits and security settings, start, wait for its address and MariaDB, host keys restored, health check. The apply script then writes every setting into the new root filesystem (PHP settings, web server rules, page cache, mail, hardening, apps). A site that answers an error twice on the new image, or does not answer in 20 seconds, is refused: the new container is deleted and the old one put back with its devices. The replaced container is kept stopped as `<ct>-oldroot-<UTC datetime>` (no volumes; one per site, purged by the daily run after 7 days). `host rebuild <site>` does the same onto the current build of the site's own image, for a refreshed PHP or FrankenPHP release; `--check` exits 1 when the site is on an older build. Measured: container offline 5 to 12 seconds, and with a request every half second none failed, because the edge holds requests for up to 15 seconds; an incompatible site showed errors for about 6 seconds before the old container was back. Verified: 8.4 → 8.3 → 8.5 → 8.4 on a throwaway site (posts, uploads, SSH host key, SSH login, limits, address, page cache, mail config intact), the same from the Hosting tab, a round trip on a hand-built container, a same-image rebuild of a site with an app (its service and websocket came back), a missing image (refused before anything stops) and the deliberate failure. Hosting → PHP shows what a version change does before it is saved. The server page labels parked, replaced and build containers. Not built: a PHP choice in the Add site dialog (new sites start on 8.4), a fleet view of sites on older builds, images on more than one server kept in step.

Container log viewer (2026-11-10): every Logs control on the container page (program cards, SSH, WP-Cron, apps) opens a viewer at once (`openContainerLog`, state `cxLogOpen`, closes on Escape) instead of loading for two to three seconds off screen and then scrolling to the Logs card. `fmtLog` renders journal lines as local time plus message and turns the web server's JSON lines into `LEVEL message [logger] key=value`; Raw shows them as stored. The server page's log card uses the same formatter. An empty log says so.

Page cache and static files (2026-11-10): no plugin and nothing in WordPress. Hosting config `page_cache` = `{enabled, ttl (15|60|360|1440|10080 minutes), exclude[]}` (`HostConfigs::sanitize_page_cache`; on for new sites, off for a config saved before it existed or a caller that leaves it out). `host apply` installs, in the container: `/etc/captaincore/page-cache.php` (the CLI's cmd/host_page_cache.php, linted before it replaces the live file) named by `auto_prepend_file` in 99-captaincore.ini; `/etc/captaincore/page-cache.json` (enabled, hostnames, exclusions); `cc-page-cache-gc.timer` (every 5 minutes: drops pages older than the ttl, everything past 1 GB); and two matchers in the FrankenPHP Caddyfile that answer from `/var/cache/captaincore/page/<host>/<path>/index.html` (`index-noslash.html` for an address without the trailing slash) with `X-Cache: HIT`, before PHP. Served only for GET/HEAD over HTTPS with no login, password-post, comment or cart cookie, no Authorization header, and no query string except tracking parameters (utm_*, fbclid, gclid and the like). The prepend file saves a page only when it is a 200 text/html document with no Set-Cookie, no no-cache/private Cache-Control, no security header of its own (CSP, X-Frame-Options, HSTS, Referrer-Policy, Permissions-Policy, Cross-Origin-*: a saved file could not send it again), no DONOTCACHEPAGE, not a 404, search, feed, preview or password-protected post, on an ASCII path with no file extension outside /wp-admin, /wp-json, /cart, /checkout, /my-account, /search and the site's exclusions. PHP answers `X-Cache: MISS` (saved) or `BYPASS`. Clearing: the prepend file pre-seeds `$wp_filter['muplugins_loaded']`, so hooks run for web, WP-CLI and cron: a post changing to or from publish clears its page, the home page, its archives (post type, terms, author, year) and the posts page; a comment, stock change or `clean_post_cache` clears that post's page; theme, menu, widget, customizer, plugin, upgrade, term and site-title changes clear everything. Restore, deploy and rehost clear it too. The cache directory is in the container's root filesystem, outside the site volume, so it is not in backups or the customer's files. `GET|POST /sites/{id}/hosting/cache` (count, size, age | clear) via `host cache status|clear`; Hosting → Cache card (toggle, keep-for chips, never-cache paths, Clear cache). Static files that exist on disk (css, js, fonts, images, audio, video) get `Cache-Control: public, max-age=31536000` on every site. The container now compresses with zstd and gzip only and sets GOMEMLIMIT to a quarter of its memory: on-the-fly Brotli cost 650 MB at 50 concurrent cached requests and the kernel killed FrankenPHP once in the load test (zstd 188 MB). Measured on the test copy, 50 concurrent visitors over 7 pages: 100 requests/s at 481 ms before, 3,028 requests/s at 16 ms (p95 33 ms) after; Lighthouse TTFB 60 ms → 15 ms and its cache audit clean. Verified: hit, miss, each bypass, 304s, HEAD, edits by WP-CLI and REST, comments, unpublish, tagline, expiry, exclusions saved from the UI, off and on again, and a brand-new site cached from its first apply. Known limits: pages on non-ASCII addresses are not cached; a page that sets a cookie on every anonymous view is never cached (the home page result is on each apply: `page_cache.home`); engines that do not build hooks from `$wp_filter` (Minn) only get expiry.

Lifecycle fixes found by the cache work (2026-11-10): a parked container kept its address reserved in Incus and its DHCP lease alive, so the next new site was refused the address or booted on a random one. `site-park` now notes the address and SSH port on the container (`user.cc_parked_ip`, `user.cc_parked_ssh_port`) and removes its network override and proxy devices (removing the device is what drops the lease; stopping or unsetting the address does not). `site-create` checks the container came up on its address (one restart, then fails) and removes the instance and volumes it made when any step fails. Restoring a parked container: rename it back, `incus config device override <ct> eth0 ipv4.address=<ip> security.port_isolation=true`, add the ssh proxy device, `host apply`.

Site lifecycle (2026-11-10): Add site… on a server card is a real dialog (servers.js `addSiteVals`/`submitAddSite`: name, Fresh WordPress or Empty, optional account) that posts `POST /servers/{id}/sites` and streams `host site create <id>` as a Build site job. Suspend is the hosting setting `suspended` (Hosting → Tools): `host apply` renders the site block, and any hostname app, as a holding page (503, Retry-After 3600, no-store); the container keeps running; a banner shows on the Hosting tab and a line on the container page. Remove is Hosting → Remove from this server: the operator types the site's name or slug, `POST /sites/{id}/hosting/remove` checks it and dispatches `host site remove <site>[-env]`, which takes a last local backup, runs the node tool's `site-park` (stop, rename `<ct>-removed-<YYYYMMDD>`, drop the edge file, the SSH firewall port and the relay line) and reports `/api host-site-removed`; `HostConfigs::remove_environment` then deletes the environment's records in the hosting zone, clears `server_id`, records `removed_container`, and marks a production site inactive (a staging environment row is deleted). The node's daily run purges parked containers after 7 days with their volumes and snapshots (`purge_parked`; our own zfs snapshots block `incus storage volume delete`, so it destroys the dataset and retries); `cc-backups site-purge <parked>` does one now and refuses a live container name. After a removal the dashboard returns to Servers. Verified with two throwaway sites through the UI: add 53 s and 68 s to a 200 with WordPress installed, suspend → 503 in 3 s and back, remove in 5 s and 12 s (container parked, edge, port, relay line and DNS record gone, site inactive), purge of one parked container leaves no instance, volume or dataset. Not built: restoring a parked container from the UI (rename it back and `host apply` by hand), suspend for billing automation.

Illustrations and polish (2026-11-10): templates/core/illustrations.js holds spot illustrations drawn for the hosting screens (server, rack, container, wordpress, realtime, app, database, edge, visitor, backups) and 24 px line icons; `this.illo(name, hue)` and `this.icon(name)` are ref callbacks that write those constant SVGs (never data) into the element; `appIllo(app)` picks realtime for socket/chat apps. Colors come from classes in app.html (`.illo .l/.f/.t/.t2/.a/.s/.la/.ok/.d/.w`) mixing the holder's `--h` hue with `--paper`/`--ink`, so they follow light, dark and the brand color; shared `.cc-card`, `.cc-card-h`, `.cc-meta` (not `.cc-sub`, which the app hides under 760 px), `.cc-btn`, `.cc-pill`, `.cc-chip`, `.cc-hide-sm`. Used on the Servers list (server drawing per card, rack empty state, key chip), the server page (header drawing, container drawing per row, section chips), the container page (illustrated header, fact tiles with meters, the request path drawn visitor → edge → each program with its drawing → MariaDB, program cards with tinted headers, icon buttons, chips on every section) and the Hosting tab (container card listing what runs, section chips, backups empty state). App memory caps: each app has `memory_mb` (default 256, 32 to the site's memory less 512 MB), rendered as MemoryMax plus MemoryHigh at 90% and TasksMax=256 in its unit; proven in the container (cgroup memory.max set; a runaway process was killed at its cap while PHP, MariaDB and the app stayed up). Shown on the app card and editable in the app editor.

Hardening (2026-11-10). Node (state on the box, not in a repo): ufw lets containers reach the host only on 53, 67/udp, 80/443 (their own sites through the edge) and denies the rest on incusbr0, which also closes the host's SSH and the other containers' SSH proxy ports to containers; forwarded tcp/25 out of the bridge is denied (465/587 stay open for mail services); sshd drop-in /etc/ssh/sshd_config.d/10-captaincore.conf (AllowUsers ubuntu, no root, no forwarding, MaxAuthTries 3); fail2ban sshd jail (1 h bans after 5 failures in 10 min, bridge ignored); pending security updates installed. Containers: `host apply` keeps an sshd drop-in (only site, `AllowTcpForwarding local` + `PermitOpen 127.0.0.1:3306` so a database tunnel works and nothing else does), LLMNR/mDNS off and `limits.cpu` = config `cpus` (default 4); every container has its own idmap range and a 1000-process limit; unattended-upgrades on and sudo purged in each (and in ~/cc/image-php84.sh for the next image). Still open: SSH 22 allowlist (needs the operator and core server addresses), Livepatch (Ubuntu Pro token), a current Caddy for the edge.

Site creation (2026-11-10): `POST /servers/{id}/sites` {name, start: wordpress|empty, account_id} → `HostConfigs::create_site` (slug, next free container IP 10.77.0.10-250 and SSH port 2201-2999 via `Servers::allocate`, a temporary <slug>-<4hex> domain on the hosting zone, the site with provider captaincore and a Production environment as user `site`, revision 1 with the temporary domain primary), then a `Run::task` job `host site create <site_id>`: the CLI syncs the site, asks `/api host-site-prepare` for the build info, runs the node tool's `site-create` (volumes, isolated user IDs, port isolation, 1000-process limit, SSH proxy port, ufw, MariaDB database `wordpress`, a placeholder page), authorizes the management key, `wp-install` for start=wordpress, then `ssh-keys deploy` and `host apply`. The server card's Add site… menu item is still a stub; the route is what it will call.

Apps (2026-11-10): hosting config `apps` (max 5): name `^[a-z][a-z0-9-]{0,19}$`, command (one line), port 3000-3999, route `path` (path like /ws, not / or /wp-…, optional `strip_prefix`) or `hostname`, `env` (KEY=value, ≤30), `enabled`. `host apply` writes /etc/captaincore/apps/<name>.sh (cd ~/apps/<name>; exec command) and <name>.env (0600, root only; systemd reads it), and a `cc-app-<name>` systemd unit (User=site, PORT set, Restart=always, NoNewPrivileges, PrivateTmp, ProtectSystem=full); path apps get an edge `route` ahead of redirects and the password, hostname apps their own edge block; units no longer in the config are removed. Proven with Groddle's Go realtime server on /ws of a test site (WebSocket 101 through the edge for the site's own origin, 403 for others). `HostConfigs::save` compares through a JSON round trip, so re-saving an unchanged config is refused.

Container page (2026-11-10): `/account/servers/<id>/<container>` (route `container`, `openContainer`, container.js), opened from the container name on the server page or Hosting → "Open container →" (the hosting response now carries `container`). `GET /servers/{id}/containers/{ct}?range=` → `Run::execute node container <id> <ct> --range=` (CLI cmd/server_stats.go) → node tool `cc-backups container`: each systemd unit (frankenphp, mariadb, ssh, wp-cron timer + service, cc-app-*) with state, since, restarts, memory; listening ports; versions; database size and connections; WordPress traffic from the last 15 minutes of ~/logs/access.log (requests/min, 2xx-5xx, p95); both Caddyfiles (edge block and the container's own); the container's CPU/memory history from the minute samples; limits and isolation (port isolation read from the NIC). The Manager adds the environment's site and hosting config. Page: header (status, IP, SSH, versions, Restart PHP, Restart container, Hosting settings), facts (memory of limit, disk of quota, CPU share, isolation), "How a request is served" (visitor → edge with its rules → each path route to its program with a live status dot, WordPress for the rest, MariaDB behind it; hostname apps listed under), program cards (WordPress, each app, MariaDB: status, uptime, memory, restarts, details, Logs, Restart, Edit for apps), app editor (saves through `PUT /sites/{id}/hosting`, a new revision + apply), background line (SSH, WP-Cron last run), web server rules (Edge / Container tabs, the generated file read-only, each rule naming where it is edited), CPU and memory charts (`srvChart`, memory scaled to the limit), journals per program. `POST /servers/{id}/containers/{ct}/restart` {what: php|database|cron|app-<name>|container} → `node restart` → `cc-backups restart` (systemctl restart, or incus restart), returns the site's health and leaves a process log entry. Verified in light, dark and at 390 px: restart of an app, an env var added and removed from the editor (revisions applied, env file 0600, `/ws` still 101), the Hosting tab link.

Search engines (2026-11-10): hosting config `noindex` (Hosting → Tools, "Hide from search engines"), true unless set false: `default_for`, `sanitize` and `for_browser` treat a missing field as true, and staging is always true. `host apply` puts `header X-Robots-Tag "noindex, nofollow"` at the top of every edge block for the environment (the site, the redirect-to-primary block, hostname apps), so WordPress, static files, apps and redirects all carry it, and sets `blog_public` 0 when it is not; turning it off leaves `blog_public` alone. Every environment on cc-vin1 got a noindex revision the same day; verified the header on pages, static files, robots.txt, wp-login and the /ws upgrade.

Local backups (2026-11-10): Hosting → Local backups lists the node's ZFS snapshots of the environment (one atomic `zfs snapshot` of the files volume and the database volume), with Create backup, Restore… (files and database / files only / database only, confirm) and Delete for manual ones; each action is a dashboard job (`Run::task` argv `host backup create|restore|delete <site>[-env] [name] [--what=]`), the list is `GET /sites/{id}/hosting/backups` → `Run::execute host backup list --json` (about 3 s). Node side: `cc-backups` (CLI cmd/host_backups.py, installed to /usr/local/sbin by `host backup` whenever its sha256 differs, with `cc-backups-daily.timer` at 08:30 UTC ±20 min): types daily (the newest 30 per site, by count), manual (newest 10), pre-restore and pre-deploy (every one younger than 30 days; retention changed 2026-11-10 from 14/7 days); restores rsync out of `<mount>/.zfs/snapshot/<name>` (keeping `.ssh/`), stop/start MariaDB around a database restore, take a pre-restore snapshot first, and never roll back, so every other backup survives. Verified: changed an option and added a file, restored both, both reverted, SSH keys kept.

Staging on our own servers (2026-11-10): the Overview Deploy card branches on `real.site.provider === 'captaincore'` (`realHostDeploy`): Pull production → staging with no Staging row runs `POST /sites/{id}/hosting/staging` (→ `host staging create <site>`), Push/Pull with a Staging row runs `POST /sites/{id}/hosting/deploy` `{to, what}` (→ `host deploy <site> --to= --what=`), both as streamed jobs; the confirm dialog adds Files and database / Files only / Database only chips (`depWhatShow`, `state.depWhat`) and our-server wording. Manager: `HostConfigs::prepare_staging` (via `/api host-staging-prepare`) creates the Staging environment on production's server with `Servers::allocate` (next free 10.77.0.x and SSH port 2201–2999), container `<prod container>-staging`, a temporary domain `<slug>-staging-<hex>.anchorhost.xyz` (`temporary_dns`, split out of `add_temporary_domain`) and config revision 1 copied from production's (domains, redirects, password, debug reset). Node: `cc-backups clone` (incus init from the source's `volatile.base_image`, `incus storage volume copy` both volumes, same memory limit, fixed IP, SSH proxy port, ufw), `rehost` (search-replace + blog_public), `sync` (pre-deploy backup of the target, a pre-deploy snapshot of the source to read from, rsync files keeping `.ssh/` and `wp-config.php`, rsync the database with MariaDB stopped, then the target keeps its own URLs and blog_public). Verified: staging built in 41 s; staging DB pushed to production from the UI (production kept its URL and setting); restored production from the pre-deploy backup; pulled production to staging.

Server detail page (2026-11-10): `/account/servers/<id>` (route `server`, `openServer`, server name, Details, or View details in the card menu). `GET /servers/{id}/stats?range=1h|24h|7d` → `Run::execute node stats <id> --range=` (CLI cmd/server_stats.go; `/api server-get` hands it the address, the management key connects) → the node tool's `stats`; the route also stores a health summary in the server's details (last_seen, os, kernel, uptime, pool health/cap, updates pending, reboot required, cpu), which the Servers card now shows instead of "Not checked yet", and names each container's site from environment details. Node: `cc-backups sample` every minute (`cc-metrics.timer`, installed with the tool) appends CPU %, load, memory total/available, ZFS ARC, swap, pool used/size, uplink rx/tx bytes/s and per-container CPU %/memory to /var/lib/captaincore/metrics/<date>.jsonl, kept 14 days; `stats` downsamples to ≤240 points. Page: status pills (pool health, updates, reboot), tiles (CPU, memory in use excluding the ZFS cache, disk, network, containers), four charts (CPU, memory stacked in use + ZFS cache, network in/out, load) drawn as SVG into refs (`srvChart`) with a crosshair tooltip (textContent only), containers table (site link, status, CPU, memory bar, disk + backup space, IP, SSH port), system facts; refreshes every 30 s. Chart colors `--chart-1/2` (#2a78d6/#eb6834 light, #3987e5/#d95926 dark) passed the dataviz palette validator on both surfaces. The ZFS ARC on cc-vin1 is capped at 8 GiB (/etc/modprobe.d/zfs.conf).

Logs (2026-11-10): each site container writes `~/logs/access.log` (inner Caddy, JSON lines with request headers/TLS dropped, `client_ip` = the visitor via trusted_proxies, rolled at 25 MiB × 4) and `~/logs/php-error.log` (PHP `error_log`, logrotate 25 MiB × 4), so the site's existing Activity → Logs (remote script fetch-log-files globs `~/logs/*access.log*` / `*error.log*`) lists them with no Manager change. Server page → Logs card: `GET /servers/{id}/logs?source=&lines=` → CLI `node logs <id> <source>` → node tool `logs`, fixed sources only (edge, ssh, backups, kernel, incus, updates, `ct:<container>:php|database|ssh|cron`). host apply now validates the FrankenPHP config as the site user from /srv/site (validating as root created a root-owned access.log and PHP could not start: a two-minute outage on 2026-11-10) and puts the previous PHP config back if PHP will not restart. Access: customers SSH only as `site` (no password, no sudo, AllowUsers site, PermitRootLogin no); root is reached only with `incus exec` from the node.

Plain sites (2026-11-13): Add site… offers a third start, Plain site (HTML files, no WordPress or database). `create_site` stores `start: plain` in the environment's details (`HostConfigs::stack()` reads it back: plain or wordpress) and starts the config with the page cache off, 512 MB and 1/2 PHP workers. `/api host-config` and the Hosting response carry `stack`. CLI `host site create` passes it to the node tool's `site-create`, which keeps the usual files + database volumes (database 1 GiB) so backups, restores, rebuilds and parking work unchanged, marks the container `user.cc_stack=plain`, masks MariaDB and disables the wp-cron timer, and skips wp-install and sync-data. A rebuild carries the mark and switches MariaDB off again in the new root. `host apply` skips the page cache, WP_DEBUG and blog_public for plain sites, and the edge turns every 404 from a plain container into its own page (PHP answers a missing .php with "No input file specified."). Hosting tab: the container strip shows Plain site instead of WordPress + MariaDB, the debug switch and the Cache card are hidden. Staging is refused for plain sites. Also: `site-create` now gives every new container its own SSH host keys; the image carried the build container's keys, so every site built from one image shared them. Verified on cc-vin1 with a customer splash page: built in 20 s, idle 70 MiB used, all five files 200 through the edge, 404s uniform, local backup, same-image rebuild (5.2 s offline, MariaDB still masked, host key kept), the WordPress site's dry-run apply unchanged. Site header (app.js `dIsWp`, from the environment's `details.start`): a plain site shows "Plain site" instead of the WP version and no Sync or Login to WordPress buttons. Not done: existing containers still share their image's host key, files are uploaded over SFTP by hand.

Install WordPress on a plain site (2026-11-13): the container page reads what the node finds (`CT_PROBE` reports `wordpress` = the version in wp-includes/version.php and `wp_config` = 1 when wp-config.php exists; the node reply carries `stack` from `user.cc_stack`). Without WordPress the program card and the request diagram say Web server (files in ~/public); with MariaDB off (plain) the MariaDB card, the diagram's database row, WP-Cron and their log sources are left out. A plain production site gets Install WordPress on that card: `POST /servers/{id}/containers/{ct}/wordpress` dispatches `host wordpress install <site>` as a job (verb Installing WordPress). The CLI checks the Manager agrees (`host-site-prepare` start=plain), runs the node tool's `wp-enable` (pre-deploy backup, MariaDB unmasked with the wordpress database from the shared `DB_SETUP`, cron timer on, ~/public moved to ~/html-before-wordpress-<UTC datetime>, `user.cc_stack` unset), `wp-install` on the primary domain, `/api host-wordpress-installed` (`HostConfigs::wordpress_installed`: details start=wordpress, new revision "WordPress installed" with page cache on, 1024 MB and 2/4 workers where the plain defaults were still set), `site sync`, `host apply`, `sync-data`. The `sync-data` and `update-environment` ingests no longer let a CLI's cached details overwrite `HostConfigs::MANAGER_DETAILS` (container, container_ip, start, wp_admin, removed_container): the first test run flipped back to plain because the CLI's cache still said so. Verified twice with throwaway sites (through the browser, 51 s, and from the CLI): files moved aside, WordPress 7.1.4 at the temporary domain, blog_public 0, /%postname%/, page cache HIT, MariaDB and WP-Cron running, Manager record WordPress after a second sync; both test sites removed and purged.

Hosting alerts as signals (2026-11-15): our servers report what needs someone, kept in the signals table with source `hosting` (`HostingHealth`). The node tool's `health` returns a complete state: server items (storage pool 70% high / 85% critical, pool not ONLINE, system disk 85%, memory under 10% available, the edge (Caddy) down, metrics / backups timer or fail2ban stopped, last local backup run failed, a reboot pending over 3 days) and per site container (not running, FrankenPHP or MariaDB down, an out-of-memory kill in the last day from its cgroup memory.events, a files or database volume 95% full (growth failed or at the ceiling), no local backup for 30 hours). CLI `node health <server-id>... | --all` (`/api host-servers`, `/api hosting-health`) posts it; `HostingHealth::ingest` syncs the server items as site 0 with environment `server:<name>` and each environment on the server with its container's items (`sync_state`: reported is open, gone is resolved by "scanner"); an environment whose container the server does not have gets "Container is missing"; a server the CLI cannot reach gets one critical "Server cannot be reached" signal (record, so the rest stay as they were) that the next good report clears. `is_priority`: hosting critical and high go on the attention list at once, so Grok Bot's security-signal routine sees them. Signals screen: source chip Hosting, server rows read "<name> (server)". Paths: `server:<name>/<key>`, `ct:<container>/<key>`; signature ids `hosting-<key>`. Verified: FrankenPHP stopped in a test container opened a critical signal and starting it resolved it; an unreachable report and its recovery; a simulated pool warning shown and cleared. Needs a cron line on the CLI server (`captaincore node health --all` every 5 minutes); no email is sent (security emails stay off).

Container limits and growth (2026-11-15, CLI): `host apply` caps the container's root disk at 5 GiB, sets `zfs.use_refquota` on its files and database volumes (snapshots stop counting against the site: one test volume had 492 of 967 MB in our snapshots), caps the NIC at `bandwidth_mbit` (default 250) each way, removes setuid from programs a site never needs (dpkg-statoverride, so updates keep it off) and, with mail off, adds a ufw route deny for 465/587/2525 from the container's address (site-park drops it). New sites: 50 GiB files, 10 GiB database (`site_build_info` disk_gib 50), pool default refquota. The node tool's `grow` (every 15 minutes from the metrics sample, and `cc-backups grow`) grows a volume past 80% by half, at least 5 GiB, up to 200 GiB files / 50 GiB database, logging to /var/lib/captaincore/growth.jsonl; `node stats` returns `growth` and `pool_alert` (70% warning, 85% critical), not yet shown on the server page. The server (no Ubuntu Pro, so no Livepatch; Ubuntu kept for its in-kernel ZFS): /etc/apt/apt.conf.d/52captaincore adds Caddy's repository to unattended upgrades with Automatic-Reboot off; needrestart (`restart = 'a'`, lxcfs excluded by its defaults) restarts services after library updates; `cc-kernel-reboot.timer` at 09:00 UTC reboots only when a newer kernel is installed, with kexec (`--force` to test; a kexec that did not take is followed by a normal reboot). Forced test 2026-11-15: server back in 20 s, yoursbymk.com in 43 s, every running container restarted on its own (Incus starts them one by one), health clean. Checked from inside a container as the site user: no sudo, su fails, user namespaces refused, dmesg and kernel pointers hidden, unprivileged BPF off, 19 processes visible, host SSH and other containers unreachable; after apply no setuid programs, 186 Mbit/s against 334 on the host, SMTP ports closed for mail-off containers only. Disk I/O cannot be limited per container on ZFS datasets.

Environments UI, step 3 (2026-11-15): `environments.js`. A + after the environment tabs (operators) opens Add environment: for a Kinsta site, Check Kinsta for environments (a real `remote-sync`, which links premium ones); then a new environment on our servers: name (Development, then Dev2…), Copy of (any environment, its latest backup), server, cron switch → `POST /sites/{id}/environments-on-server` and the `host site create --environment` job; the new tab shows at once. Deploy card → Deploy between environments… (operators, two or more environments): Copy and Onto chips, and how is decided by who hosts each (`captaincore_environment_deploy_plan`, mirrored by `envDeployPlan`): same one of our servers → `host deploy <site> --from= --to= --what=` (node copy; files, database or both); onto ours from anywhere else → `host refresh <site>-<to> --from=<from>` (the source's latest backup replaces it, a local backup first, then apply + sync); both at the site's provider → the existing provider push (`realPushTo`); ours to the provider → refused, "not possible yet". `POST /sites/{id}/environments/deploy` (admin). The site header shows the selected environment's WordPress version, visits and storage, and "(on our servers)" when its host differs from the site's. Kinsta `link_map` leaves environments on our servers out (their names are taken: a premium "Development" beside ours is Development2). Bugs found on the way, fixed in the CLI: copies between two of our containers kept the source's user id range (each container has its own), so MariaDB would not start in the target, and kept the source's database user password while the target kept its own wp-config.php; both broke the existing staging deploy too. The CLI server read a job's stdout to its end before its stderr. Local only: the CLI server as a LaunchAgent blocks on opening files in ~/Documents until macOS grants it access, which hung `site sync` (key-generate) when the Manager dispatched it. Verified: Development → Testing (node, both and database), Production (Kinsta) → Testing (refresh, 84 s), austingindercc production → staging again, the four plans in the browser and on the server.

Environments on our servers for any site, step 2 (2026-11-15): who hosts an environment is decided per environment: `Environments::host($env)` is captaincore when `server_id` is set, else the site's provider; `Site::environments()` returns it as `host` (SSH command and Kinsta database links follow it). UI: the Hosting tab (hosting.js `computeHosting`), the Domains tab and the deploy pair (`ownHostPair`) and Swap check the environment's host, not the site's. `HostConfigs::add_environment($site_id, $server, $name, $user, $from, $backup_id, $cron)`: a new environment row on one of our servers (container `s<site_id>-<name>`, next free address and SSH port, temporary domain `<site>-<name>-xxxx`, start `restore` from `$from`'s backup, `latest` by default; revision 1 with mail off and cron off), route `POST /sites/{id}/environments-on-server` {name, server_id, from, backup_id, cron} (admin) returning the `host site create <id> --environment=<name>` job. `site_build_info`, `host-site-prepare` and `restored` take the environment. CLI: `Environment.ServerID` (synced from the Manager) and `Site.ProviderFor(env)` replace `site.Provider` in ssh, drift, logs archive, quicksave, `site get` and the team key targets; nodes are reached with the default key (`nodeKeyPath`), since 586 active sites have a key of their own the nodes do not trust. Verified locally with a Kinsta site: Development built on cc-vin1 from Production's latest backup in 1 min 38 s (Kinsta's must-use plugin moved aside, page cache HIT, noindex), and `captaincore ssh` reaches Kinsta for Production and Staging and the container for Development; the site page shows three tabs with Hosting only on Development. Not done: an Add environment dialog, the header's facts follow Production, deploys between any two environments.

More than two environments, step 1 (2026-11-14): a site can have any number of environments; the groundwork that kept that from going wrong. Names: `Environments::valid_name` (one word of letters and digits starting with a letter, 20 at most, not "both" or "all"), `display_name` ("development" is "Development", "UAT" stays) and `for_site` (by name, any case). `create_environment` and the site form (which used to name every new row Staging) enforce them. `DB::fetch_environments` orders Production, Staging, then the rest by id (it sorted by name, and callers read [0] as production and [1] as staging, so "Development" would have become production). `Run::safe_environment` passes any valid name through instead of turning it into production, and the seven routes that allowed only production|staging (captures, performance monitor, update logs, sync, logs) now take any environment the site has. Restore-to-server, the hosting lookup, CoreUpdateRun and the MCP run_command tool take any environment. Kinsta: its `name` does not tell environments apart (the standard staging and every premium environment are all "staging"; `is_premium` and the id do), so environments are linked by Kinsta environment id, kept in the environment's details as `kinsta_env_id` (a `HostConfigs::MANAGER_DETAILS` key, so CLI syncs keep it). `Kinsta::link_map($site_id, $envs)`: a recorded id wins; older rows pair Production with live and Staging with the standard (non-premium) staging, whatever MyKinsta calls it; anything else is named after its MyKinsta name as one word, numbered when taken (a premium one called "Staging" is Staging2). `match_environment` is the one way back; `fetch_remote_environments` (which labelled every non-live environment Staging, so a provider sync gave the Staging row whichever came last), `sync_environments` (records the ids), `get_kinsta_env_id_from_cc_env`, `resolve_env_id` and `connect_staging` (now the standard staging only, not the first "staging") all go through it. `connect_premium_environments` adds a site's premium environments under those names (production's SFTP login, Kinsta's address and port each) and records ids on the rest; `remote_sync` calls it when not a dry run; the standard staging stays an explicit Link. Verified on a real site with Live, a renamed standard staging ("Testing") and a premium "Staging": linked as Staging2, the CLI reached it over SSH on its own host and sync-data filled its record. Site page: the environment switch is one tab per environment (app.js `envTabs`). CLI: 26 bash scripts guessed production for anything not ending in -staging; they now ask `site get <site> --field=environment` and stop when it is unknown. Not done yet: per-environment provider, `@<env>` bulk targets, deploy between any two environments, adding an environment on our servers.

Restore to a new site (2026-11-14): any site's long-term backup (its restic repo) becomes a new site on one of our servers. Operators get Restore to new site in the backup dialog's header (version-recovery.js `openRestoreToServer`/`restoreVals`, dialog `rs*` in app.html, `rsOpen` in closeAllDialogs): name (default `<slug>restore<MMDD>`), server, and an optional "Run WordPress cron" switch. `POST /sites/{id}/{production|staging}/backups/{backup_id}/restore-to-server` (admin, `HostConfigs::restore_to_new_site`) creates the site through `create_site` with start `restore` and `details.restore` = {site_id, environment, backup_id, cron}, no account, hosting revision 1 with `mail: off` and `cron: false` (noindex is on for every new site), a process log line on both sites, and returns the `host site create <id>` job. The CLI reads `restore` from `host-site-prepare`, checks the snapshot and sizes the files volume to it (backup × 1.25 + 2 GiB, at least 10, at most 200), builds the container, and runs the node tool's `site-restore <ct> <host> <on|off> restic`: the credentials for the repo's B2 remote (read from rclone's config, plus the restic password) go to the node on stdin as one JSON line, and the node runs `restic restore` itself, straight from B2 into the files volume with a cache for that run only (without one restic fetched each tree blob as its own request: a 373 MB backup took over 15 minutes, with the cache 8 seconds). Ownership then becomes the container's site user (`chown -hR` to idmap base + uid, never following a symlink out of the volume). A repo that is not on B2 falls back to piping `restic dump … --archive tar` through ssh. On the node: an older snapshot holding the full original path is hoisted to the folder with the dump; Freighter tenant backups and subdomain multisites are refused; database-backup.sql and the old host's drop-ins (object-cache.php, Kinsta and WP Engine must-use plugins) move to ~/restore-<datetime> outside the web root; wp-config gets the container's database, DISABLE_WP_CRON and the edge's HTTPS header; the dump is imported; the old home's host is replaced with the temporary domain (https and http, then bare); blog_public 0; the cron timer follows the switch. `/api host-site-restored` (`HostConfigs::restored`) turns start into wordpress and keeps `details.restored` (source, backup, old home, where the dump is kept). Then keys, `host apply`, sync-data as for any new site. New hosting setting `cron` (default on; Hosting → Tools "WordPress cron"): `host apply` enables or disables the container's wp-cron.timer, so a rebuild (which starts from an image with the timer on) turns it off again. Also: the node tool's `run()` no longer hands its stdin to children (`incus exec` forwarded it into the container and swallowed the backup), and `site-create` refuses an address or SSH port another container already holds. Verified on cc-vin1 from the local CLI with a 356 MB WordPress backup: 17 s restore, 58 s for the whole job, home 200 from the page cache, every link on the new address, cron off, the relay refusing its mail; and once through the browser. Real Kinsta backup (2026-11-14, the operator's own site, 597 MB, 9,490 files): restored on the node in 57 s, Kinsta's must-use plugin moved aside, every link on the temporary domain, home, login, feed, REST and inner pages 200. It ran Gravity SMTP on Mailgun port 587, which the relay switch does not touch, so `mail: off` now also defines `wp_mail` in the host prepend (CLI: `/etc/captaincore/prepend.php` requires `mail-off.php` and/or the page cache; WP-CLI and cron load it too): Gravity SMTP, FluentSMTP and WP Mail SMTP all define `wp_mail` only when nothing has, so none can send; attempts go to ~/logs/mail.log. Verified both ways by reflection on `wp_mail`, with no mail sent. Not built yet: restoring onto an existing site, staging copies of a restore, multisite with subdomains, Freighter tenants.

### Team SSH keys (2026-11-09)

Servers → Team SSH keys (operators only): public keys that can SSH into every site on our own servers. `captaincore_public_keys` (DB v75, `CaptainCore\PublicKeys`): title, key_type, public_key (`type base64`, no comment, no options), fingerprint (SHA256, unique; matches `ssh-keygen -l`). `PublicKeys::parse` accepts ed25519, ecdsa, sk- and RSA ≥ 2048 (bits read from the blob), refuses multi-line input and `command=`-style options. REST (admin): `GET/POST /public-keys`, `DELETE /public-keys/{id}`, `POST /public-keys/deploy`; add and delete start `ssh-keys deploy --all` through `Run::background_task` (a `/tasks` job would wait for a browser websocket) and return its token. `/api` commands for the CLI: `authorized-keys` (the managed lines, comment `cc:<id>:<title>`, empty unless the environment has a `server_id`) and `authorized-keys-deployed` (hash + count into environment details `ssh_keys_hash`/`ssh_keys_deployed_at`). The section shows "Current on N of M sites" by comparing each environment's hash with `PublicKeys::lines_hash()`. CLI side: `captaincore ssh-keys deploy <site>|--all [--dry-run]` (cmd/ssh_keys.go) writes `# BEGIN/END CaptainCore managed keys`, keeps lines outside it (minus duplicates of managed keys) and always adds the public half of the key it connects with. Verified: add → file updated in seconds, temp key logs in, delete → it is refused.

## New site dialog redesign, Request removed (2026-11-09)

The New path of the New site dialog is now a two-column, friendlier form (`new-site.js` mixin, markup in `app.html` under "New site dialog", `.ns-*` rules in the stylesheet). Left: the web address input names the site (`nsNameFromDomain`, `mybakery.com` → `mybakery`; editing Site name stops the sync, clearing it resumes), account cards for customers with more than one account (`nsAccountId` falls back to the first account if the dialog opened before accounts loaded), Fresh WordPress / Copy an existing site cards (`nsStart`; shown only with clone sources, the copy picker is the old `ddNsClone` dropdown), region tabs + city cards for the datacenter (`nsDcGroup`, distances from the Photon place search show on the cards), operator settings (provider + shared/customer/billing accounts, unchanged logic), and a notes box. Right: a browser mock with `<name>.kinsta.cloud`, a canvas dot globe (`nsGlobeAttach`/`nsGlobeDraw`: Natural Earth 110m land sampled on a 1.6° equal-area grid in `NS_LAND`, drag to spin, click a datacenter, turns to the selection, draws the searched place with an arc) and a live summary. Under 760px the preview moves below the form and the globe hides.

Request is gone from the dialog for everyone (customers now see no tab row). Requests already on file still show in the queue (`site-requests.js`), and the `/site-requests` routes stay for that queue and the legacy UI. Notes go to `POST /providers/kinsta/new-site` as `site.notes` (2000 chars max); `captaincore_provider_new_site_func` emails them to the admin address with `Mailer::send_new_site_notes` only once Kinsta returned an operation id, and they are never stored on the provider action. Verified locally in Playwright (operator light, customer dark, customer at 400px) and the email with a `pre_wp_mail` capture; a real create was not run, since anchor.localhost holds the live Kinsta credentials.

## CaptainCore Chat (2026-11-06)

Replaces the Intercom embed. Rules and storage live in `app/Chat.php` (REST `/chat/*`). Live delivery comes from the captaincore-chat relay (Go, separate repo), through `app/ChatRelay.php`. `chat.js` holds the UI:
- **Operators:** Operate → Chat (badge = waiting count) opens a full-screen overlay at `/account/chat[/<id>]`. It has a list with Waiting/Open/Snoozed/Closed/All filters and server search (`q`: contact name, email, subject, and the text of replies and internal notes), the thread, a Reply/Internal note composer, Close/Reopen, a Snooze menu (ctx menu), and a customer sidebar with their other conversations.
- **Customers:** a launcher and a 392px panel in the corner, the home list and the bubble thread. The panel hides while the dock is open, like Intercom did. The Accounts help banner opens it.
- **Customer Support page:** Workspace → Support (badge = unread replies), `/account/support[/<id>]`, a threaded inbox of the customer's whole history inside the shell. Their conversations on the left (All/Open/Resolved, search that also matches message text, server side), the thread in flat rows with Staff tags (`chatThreadHtml` uses the flat style on this route), a composer, Resolve, and a details column (team online state, dates, the linked site, how email replies work) from 1280px. "View history →" on the panel's list and the expand button in its header open it on the conversation the panel had open; the launcher hides on this page. A new message can be tagged with one of the customer's sites ("About a site", optional: eight of their sites plus a search, in the details column, or under the hint below 1280px); it is sent as `site_id`, which `Chat::create` checks against what they can reach, and shows in the operator sidebar's About. The page opens on Open (`c.supFilter`, remembered for the visit); the corner panel always lists everything recent, so opening it switches the shared list back to All. Wide screens open the newest conversation on arrival (`chatSupportPick`); phones show the list or the thread. For customers "Open" includes snoozed and the chip never says Snoozed. The home "Get help" card opens it.
- **Boot:** `CC_BOOT.chat` = `{enabled, live, operator, userId}`. `core.php` skips Intercom whenever chat is enabled for the user. Customer access follows `captaincore_chat_mode` (off | preview + user meta `captaincore_chat_preview` | on).
- **Live:** `GET /chat/token` returns a 10-minute token. `chat.js` refreshes it in place every 8 minutes, reconnects with backoff, refetches the list and open thread on every `ready` (the first connect too: anything published while it was still connecting would otherwise be missed), and polls every 30s when `live` is false.

Reactions (DB v68, `captaincore_chat_reactions`, Groddle's set: like 👍, heart ❤️, laugh 😂, wow 😮, sad 😢, tada 🎉): `POST /chat/messages/<id>/reactions` `{e, on}` (`Chat::react`) toggles one and publishes `message.reacted` with the message's full list (internal for a note's, so customers never get those; customers get 404 on notes). Messages carry `reactions: [{key, by: [{id, name}]}]`. Every message and note shows pills (emoji, count, pressed when one is yours, "Heart: You and Austin Ginder" tooltip, eight names then "and N others") and a hover button opening a six-emoji picker (`chatReactPicker`, plain DOM); a pill or a pick toggles optimistically (`chatReact`) and settles on the server's list.

Composer emoji (2026-11-20, no DB change): a smiley button (`data-emoji-btn`, `.ccc-emobtn`) sits before the textarea in all four composers (corner panel, Support page, operator inbox, New message). `chatEmojiPicker(btn)` finds the composer through `btn.closest('.ccc-cbox')`, opens `.ccc-epick` (fixed popover, 8-column grid, `CHAT_EMOJI` groups Smileys/Gestures/Things plus a Recent row from localStorage `ccChatEmojiRecent:<user>`, 16 max), remembers the selection when it opened and inserts with `setRangeText`, then runs `chatBodyInput` so the Send state, typing frames and drafts follow. Arrow keys move by 1/8, Esc closes and refocuses, Shift+click keeps it open, a second click on the button closes it. Shares `_chatPick` with the reaction picker so only one is open. Verified in Playwright as operator (inbox, light), customer (Support page, dark) and the corner panel at 390px (no overflow).

Thread rendering: the thread is built as escaped HTML through a ref (`chatThreadRef`). Bodies are plain text with basic markdown (`chatText`, applied to the escaped text so nothing typed becomes markup except these rules): ``` fences, > quotes, - / * and 1. lists, paragraphs with line breaks, `code`, [text](https://…) (http/https only), bare links, **bold**, *italic* / _italic_ (not inside words, so snake_case and 2*3 stay), ~~strike~~. Reply emails render the same through `Chat::markdown_html` (inline styles); subjects taken from a first message and list previews drop the marks (`Chat::markdown_plain`). Composer attachments: drop files anywhere on the thread pane (Support page, inbox) or the corner panel (`chatDropRef`, a dashed overlay while dragging), paste a screenshot into the composer, or use the paperclip. They wait as chips above the composer (`c.files`, thumbnails for images, ✕ to drop one) and go with the message as multipart (`files[]` plus `body`/`kind`/`site_id`; `api()` passes FormData through). A message may be only files; a new conversation from files alone is titled "Sent <name>". Limits: 10 files, 50 MB each (`Chat::MAX_FILE_SIZE`; email attachments 25 MB, Mailgun's per-message cap, `ChatNotify::MAX_FILE_SIZE`), capped by this server's PHP (`CC_BOOT.chat.maxFile`/`maxPost`, checked before upload; `Chat::uploads` checks again). Stored like imports (`ChatNotify::store_file`, private dir, deduped by sha256). Attachments are `/chat/attachments/<id>?_wpnonce=` (`&download=1` forces a download for images too). Clicking an image in any thread opens `chatLightbox`, a plain-DOM viewer over everything: the thread's images in order (← → or the arrows), Download, open in a new tab, Esc or a click outside to close. Cmd/Ctrl-click still opens a new tab. Videos (`Chat::VIDEO_TYPES`: mp4, webm, quicktime, ogg, sniffed from the bytes) play inline in every thread (`.ccc-vid`, `preload=metadata`, `#t=0.1` so Safari paints a first frame) with a "Play larger" button that opens the same viewer with a big player; the viewer steps through images and videos together, and a video carries its position into the big player and back. A thread re-render keeps a playing video's place. A video the browser can't decode (HEVC on some browsers) turns back into a 🎬 download chip. `send_attachment` answers byte ranges (206/416, `Chat::byte_range`) so videos seek and Safari plays them; video responses drop the CSP `sandbox` (a video opened in its own tab is a media page that must load itself again) and keep `default-src 'none'; media-src 'self'`. Reply emails show images and videos as pictures (`Chat::email_thumb`, used by `Mailer::send_chat_replies`): a JPEG stored beside the file as `<storage_path>-thumb` (at most 1120×840, shown at half size, max 520 px), served by the public signed route `GET /chat/attachments/<id>/thumb?sig=` (HMAC from `ChatRelay::derived_key('thumb.v1')`; 404 for a bad sig or an internal note's file). Images get theirs made by GD when the email goes out. anchor.host has no ffmpeg, so a video's comes from a browser: the first viewer allowed to (an operator, or the person who sent it) draws a frame (`chatMakeThumbs`/`chatVideoFrame`, after each thread render) and posts it to `POST /chat/attachments/<id>/thumb` (`Chat::save_thumb`: first one wins, re-encoded by GD with a play button). A video nobody has opened yet when the email goes out is listed by name, as before. The picture links to the conversation, with "Watch in the conversation" under a video.

Relay outages: the relay stores nothing, so history is safe in the Manager. While a client's socket is down it refreshes from the Manager every 30s (`chatFallbackPoll`, label "Reconnecting… (refreshing every 30s)") until `ready`, which refetches what's on screen. A failed publish sets the `captaincore_chat_relay_down` site transient (5 min), and publishes then time out after 1s instead of 3 until one succeeds. Unknown delivery means the email fallback uses the offline delay and push goes to every operator.

Edits (DB v70): people edit only what they wrote: customers their own comments, operators their own comments and notes (`Chat::can_edit`; operators could edit anyone's until 2026-11-10). `POST /chat/messages/<id>` `{body}` (`Chat::edit_message`) copies the replaced text into `captaincore_chat_revisions` (body, who wrote that version and when) before it changes `body`/`edited_at`/`edited_by`; same text is a no-op, attachments/reactions/original email stay, nothing is re-sent (a reply email still in its delay goes out with the new text). Everyone gets `message.updated`. `GET /chat/messages/<id>/revisions` is operators only (an edit is often a correction the customer shouldn't read back); customers see "edited" with who and when. UI: pencil beside the reaction button on your own messages, "Edit message" in the right-click menu, Up in an empty composer edits your last one; inline editor in the thread (Enter saves, Shift+Enter new line, Esc cancels; survives re-renders). The thread patches row by row (`chatThreadRef`): unchanged rows keep their nodes, and a rebuilt row takes over its old live `<video>` elements, so edits and reactions no longer reload every player. Operators click "edited" (or "Show edit history") for a dialog of every version with a word diff against the one before (`chatWordDiff`).

Deleting (DB v78, 2026-11-12): operators only (`captaincore_admin_permission_check` on the routes and `Chat::is_operator` in each method). `DELETE /chat/conversations/<id>` (`Chat::delete_conversation`: every message, note and event, attachments + their files and `-thumb`s, reactions, revisions, read marks, draft, participants; removes the empty `<conversation>` folder), `DELETE /chat/messages/<id>` (`delete_message`: the row with its files, reactions and revisions; a deleted comment re-derives the clocks with `recount`, so removing a reply puts an open thread back to Waiting from the first unanswered customer comment; a comment or note leaves an internal event "A message from X sent <UTC> deleted by Y", never the text), `DELETE /chat/attachments/<id>` (`delete_attachment`: unlinks the file only when no other attachment in the conversation shares it; a message left with no text, files or logs is deleted instead; internal event "A file (<type>) on a message from X deleted by Y"), `DELETE /chat/messages/<id>/revisions/<revision>` (`delete_revision`: one earlier version out of Edit history, no event; `GET …/revisions` now carries each version's `id`). Every delete writes `captaincore_chat_deletions` (kind conversation|message|attachment|revision, who, when, a summary with counts/dates/file type and no content, plus `source`, `conversation_external_id`, `external_id`). Relay events: `conversation.deleted` (both sides; clients drop the row and leave the thread, customers go back to the panel home) and `message.deleted` ({id, conversation_id, kind, internal}; internal ones reach operators only), followed by `conversation.updated`; the relay passes event types through untouched. UI: "Delete conversation…" in the conversation menu (inbox rows, header, sidebar), "Delete message… / note… / event…" and "Delete file…" at the end of the thread menu, confirms through `uiConfirm`; Edit history has Remove → "Remove for good?" on each earlier version. Intercom: `import-intercom` reads `Chat::deleted_external()` and skips a deleted conversation and deleted messages (report line "Left out because operators deleted them"); `--conversation=<Intercom id> --restore` clears that conversation's deletion rows and imports it again from the archive. The archive itself (intercom.db, the export bundle, intercom-files) is never touched by a delete. Not undone by delete: emails already sent, Mailgun's stored copies (3 days) and server backups. A customer reply to an email from a deleted conversation is refused (unknown address, 406) and lost. Verified locally: 24 PHP checks (customer 403s, shared-file refcount, recount, tombstones, no content in summaries, files and folder gone), the import skip/restore round trip on a real Intercom thread, and the operator UI in headless Chrome.

Intercom import, richer mapping (2026-11-12, DB v79): intercom-cli f25c9bf syncs with `Intercom-Version: 2.14` (purely additive over 2.11, checked field by field) and keeps per part `email_headers` (From/To/Cc/Reply-To JSON from `email_message_metadata`), per conversation `source_recipients`, `custom_attributes` (AI Title etc.) and `raw_detail` (the whole GET /conversations/{id} response, gzcompressed; `Database::rawDetail()`), DETAIL_VERSION 3. `import-intercom` reads those columns when present (`PRAGMA table_info`, so older archives and bundles still import) and now maps: customer-side parts with email headers, and the opening message of an email conversation, as `via = 'email'` with `email_from` = the From address (existing imported rows are filled where `via` is still ''; report column `email`); the other contacts on a conversation, every To/Cc (and From on customer-side emails) and the opening email's recipients as `suggested` participants through `ChatNotify::suggest_imported` (never the customer, staff, Intercom teammates, our reply domain, this site's own domain or any intercom address; existing rows untouched, so a dismissal sticks; guest conversations take none; report column `cc`); `admin_assignee_id` → `assignee_user_id` (Manager operators only); `source_url` (http/https, ≤500) into the new `chat_conversations.source_url`, shown to operators as "from <host/path>" after the header line; Intercom's own notes (bot `note` = "Message delivery failed", `unknown_participant_for_email_conversation_note` = "related to / started a new conversation") as internal notes by "Intercom". Assignee and source_url fill only where still empty. After each run `relink_intercom_notes` swaps app.intercom.com conversation links in those notes for the conversation's chat link once it exists. Still skipped: reply-time notices, language/attribute bot parts, participant_added/removed events (the people are in the contacts list), `attachments_dropped`.

Drafts (DB v71): one waiting reply per conversation in `captaincore_chat_drafts`, operators only, never sent to customers. `GET|PUT|DELETE /chat/conversations/<id>/draft` (`Chat::save_draft` `{body, kind: comment|note, agent}`; `agent` is a `Chat::AGENTS` key, `claude` or `grok-bot`, and names the writer). `based_on_message_id` records the newest message when it was written. An operator comment clears the draft, a note clears only a note draft (`Chat::clear_draft`). Operators get `draft.updated` (internal, no customer). `GET /chat/conversations?drafts=1` lists conversations with one; operator list rows carry `draft` (`comment`/`note`/'') and `GET /chat/conversations/<id>` carries `draft`. Written by AI models through `/draft-chat` (app password + `agent=claude`). UI (`chatDraft*` in chat.js): opening the thread puts the draft in the reply box (mode follows its kind) with a strip beside Reply/Internal note: "Draft by Claude · 4m ago", a warning when the customer wrote after it (`based_on_message_id`), Discard. Typing in the box saves back to the draft 1.2s after you stop (author stays the agent; switching threads flushes it); an emptied box leaves it. A newer draft arriving live replaces the box only if you haven't changed the text, otherwise "Use the new draft" offers it. Inbox rows show a "Draft reply"/"Draft note" chip.

Triage (DB v80, 2026-11-14): a first pass over open conversations so an operator can work them in groups. `captaincore_chat_triage`, one row per conversation: `category` (close | reply | attention, `Chat::TRIAGE`: Likely close, Draft ready, Needs you), a one-line `reason` (≤500), `agent` (a `Chat::AGENTS` key) or the operator's `user_id`, and `based_on_message_id` = the newest comment then. A newer comment from either side makes it `stale`, so the conversation counts as untriaged again; closing a conversation (`Chat::update`) and deleting it drop its row. Routes: `GET /chat/triage` (`triage_board`, operators: every open conversation, presented, plus `last_author`, `preview` and `triage`), `GET /chat/triage/pending?limit=&quiet=&messages=` (`triage_pending`, admin: open ones never triaged or stale, newest first, each with `agent_context()`, the same link/customer/access/site/messages payload `unattended()` returns, plus `draft`; a conversation whose last comment is an operator's newer than `quiet` seconds (default 2 days) waits on the customer and stays out), `POST|DELETE /chat/conversations/<id>/triage` (`set_triage` `{category, reason, agent, draft, draft_kind}`: an agent must give a reason, and an agent's `reply` needs a comment draft, sent along as `draft` (saved through `save_draft` as that agent) or already waiting). Operators get `triage.updated` (internal). Written by AI models through `/triage-chat` (app password + `agent=claude`). UI (`chat-triage.js`, `cct*`): an Inbox | Triage switch in the chat top bar, `/account/chat/triage` (router). Four tabs with counts (Likely close, Draft ready, Needs you, Not triaged), a note on what the group means, rows with the reason (or the last comment when untriaged) and chips (waiting, you replied last, draft, new message since the pass, guest, Intercom). The right pane: subject, who, "3 of 112" with ↑/↓, the agent's call and reason, Move to the other groups, the latest 6 messages (`?limit=40`, Show N earlier), and a reply box holding the draft (the ref sets its text when the selection changes, since `value` only seeds; leaving the box saves it back as the draft, author kept). Close / Send / Send & close / Open thread / Skip; the group's main action is the primary button. Every action moves to the next conversation in the group; the selected one and the next two load ahead. Close shows a 10-second Undo that reopens it and restores its triage. Keys (when not typing): J/K or ↓/↑, C close, S send, R reply box, O open thread, 1/2/3 move, Z undo; in the box ⌘Enter sends, ⇧⌘Enter sends and closes, Esc leaves it. Phones show the list or one conversation. Live events keep the board current (closed elsewhere leaves, a new comment marks it stale, a new conversation reloads it). Verified locally in headless Chrome, light and dark, desktop and phone, with mail blocked by a capture mu-plugin and throwaway conversations for Send and Close.

Logs in messages (DB v72): operators link CaptainCore logs (site timeline entries) into a message. The 📄 button beside the paperclip (operator composer, or "Link a log…" in the thread's right-click menu) opens `chatLogPicker`: a site autocomplete (focus lists the customer's sites plus the conversation's own; typing filters them and adds up to 8 more from the whole fleet, `this.FLEET`, by name or site ID, marked "Not theirs"; arrows/Enter/Tab pick, Esc closes the list before the picker), a search, and the newest 30 logs on that site from `GET /chat/conversations/<id>/logs?site=&q=` (`Chat::log_options`). A pick becomes a chip above the composer (max 5, `Chat::MAX_LOGS`) and goes with the message as `log_refs` = `"<process_log_id>:<site_id>,…"` (stored on `chat_messages.log_refs`). `Chat::log_refs` checks each log is on that site's timeline; a reply also needs a public log on a site the customer can access (internal logs show disabled in Reply mode), a note takes any. A message may be only logs. Messages carry `logs` (`Chat::logs_for`, read live: title = process name or the first line, which then comes off the body; site, date, author, files changed, `url` to `/account/sites/<id>/timeline`; a deleted log is `{missing: true}`). Cards (`chatLogsHtml`) render the log's markdown through `chatText`, long ones clipped with Show all, plus a Site timeline link. Reply emails show the same card (`Mailer::send_chat_replies`). Drafts take `log_refs` too (left out on a save keeps the draft's; left-out `kind` keeps its kind), so `/draft-chat` can link the log Claude just wrote; they load as chips.

Typing frames: an operator's carries `customer_user_id` (0 while writing a note, so the customer never sees it). A customer's goes to operators, and `chat.js` shows it only on that customer's own conversation. Customers' frames also carry their draft (`text`, last 1,000 characters, one frame per 600ms with a trailing send, `""` once cleared; relay 9d1eb63 passes it to operators only and drops an operator's text). Operators see it as a faded italic message at the end of the thread and as "✎ …" in the inbox row; customers only ever see "<name> is typing". An older relay ignores `text`, so operators just see the dots.

Gotchas:
- `value="{{ }}"` only seeds a field, so `_chatClear` empties the composer through `chatInputRef`.
- Composer and search fields carry inline `border:none` so the global focus ring skips them.
- Imported messages have `imported: true`, and the "Seen" receipt skips them, because their read marks come from the importer.
- Under the last staff reply (operators only, until the customer writes again): "Seen by <first name>" once their read mark reaches it, otherwise "Not seen by <first name> yet", plus " · emailed" once ChatNotify's "… emailed to …" event follows it. Imported replies show neither: Intercom's API never says what a customer saw.

Email (`app/ChatNotify.php`, DB v66):
- **Out:** an operator reply the customer hasn't read is emailed after 20 minutes if it reached an open tab (the relay's publish response counts the customer's connections), or 5 minutes if not. Replies inside the wait go out together. A read (thread on screen, tab visible) or a customer message cancels it (`notify_after` = NULL). `notified_message_id` stops resends. WP-Cron `captaincore_chat_notify` runs every minute; `/chat/token` and the list route nudge it too. Each send leaves an internal event ("2 unread replies emailed to …").
- **Earlier in this conversation (2026-11-10):** under the button, the email repeats the public comments before the new replies, newest first, as context (`ChatNotify::earlier`): up to 3 (`EARLIER_MAX`), stopping at a gap of more than 7 days (`EARLIER_GAP`), and always the customer's latest message, which is what the reply answers. Notes and events never. Each body is cut at 500 characters (`EARLIER_CHARS`) with "Read the rest", attachments as names only. It sits below the reply marker, so `clean_reply` drops it when the customer replies with the email quoted.
- **Others on the email (DB v77, 2026-11-10):** `captaincore_chat_participants` (`ChatParticipants`, rules in `ChatNotify`). Addresses on the To/Cc of an email the customer (or a participant) sends in become `suggested` (`ChatNotify::suggest`), less the customer's own, our reply domain, staff (operators), and anyone already active, suggested or removed. Nothing is added on its own: an operator adds them (`active`) or dismisses them (`removed`, never suggested again) with `POST /chat/conversations/<id>/participants` `{email, status: active|removed, name}` (operators only, at most 10 active, not for guest conversations). Each change leaves an internal event and sends `participants.updated` (clients reload the conversation). Active participants are Cc'd on reply emails that hold something new for them (`notified_message_id` per participant, set to the newest message when added). When the customer has nothing unread (they read it in chat) the email goes to the participants alone, without the Open conversation button. A participant's emailed reply posts as a visible comment, `author_kind` customer with `author_user_id` 0 and their name, so it starts the waiting clock and pushes like the customer's; it doesn't count as the customer's own comment for `unread_replies`. After removal their replies are internal notes again. `GET /chat/conversations/<id>` carries `participants` (operators: active + suggested; customer: active). UI: operators get a bar under the header (`chatCcVals`): "Also emailed" chips with ✕, "<name> was on <first>'s email" with Add/Dismiss, "+ Add" (also "Cc someone on the emails…" in the header's right-click menu) taking `Name <email>` or a bare address. The customer's Support header says "Replies also emailed to …". Participant messages (`chatFromOther`: customer kind, by email, no user id) show under their own initials, never the customer's avatar, and on the other side of the corner panel.
- **Teammates, shared conversations (DB v84, 2026-11-20):** an active participant with `user_id` set is a teammate (`ChatNotify::member_ids`/`is_member`, cached per request). `Chat::viewable` lets them in, so they read, post, react, edit their own and resolve like the customer; the customer list query adds `OR EXISTS` an active participant row for the viewer. Who adds: operators anyone (an address that belongs to a non-staff login becomes a teammate); the customer who owns it only people from `GET /chat/conversations/<id>/teammates` (`ChatNotify::teammates`: users on accounts where the owner's tier has `users`, less the owner and staff, max 50) via `{user_id}`, and may remove anyone active; a teammate may only remove themselves (leave). Events about teammates are visible to the customer side ("X added Y to the conversation", "Y left the conversation"); email-only changes stay internal. Emails: a teammate's read (`mark_read`) or reply (`post_message`, inbound email) moves their participant `notified_message_id` up (`member_seen`, which then runs `cancel_if_read` for the owner), and `send()` Cc's only participants with something newer than their mark; an email that reaches only teammates with chat on keeps the Open conversation button. Live: `ChatRelay::publish` adds `also` (member ids, never the owner, max 20) to non-internal publishes, and a removed teammate is named once more for that request (`also_for`) so their screens drop it; a relay older than captaincore-chat 2b9cf12 answers 400, so the Manager retries without `also` and stops sending it for an hour (transient `captaincore_chat_relay_no_also`). Operators' typing frames carry `also` too (older relays ignore it). Operators get `member_reads` for "Seen by" with every reader; `read` events carry `user_id`. UI: operator bar "Teammates" chips (`chatCcMembers`) and, while adding, the customer's teammates as one-click suggestions (`chatCcTeam`, `chatLoadTeam`); the Support page has a people bar (`chatTeamVals`, not `chatPeopleVals`, which chat-people.js owns) with "+ Add a teammate" for the owner and Leave for a teammate; `chatFromOther` now means anyone on the customer side who isn't the customer, and a teammate's own bubbles are the ones with their `author_user_id`. Existing email participants with logins stay email only until re-added. Faces (2026-11-20): `chatFaces()` lists who is in a shared conversation (staff who wrote a comment, the customer, the teammates; "You" first), `chatFacesRef(el, size)` writes overlapping avatars (initials under the picture, `.ccc-face`, first on top) and "You, Austin and Colby" into a ref; participants now carry `avatar`. Shown only once a teammate is on it: the corner panel header (replaces the online line, `chatWShared`) and the Support page people bar (`supFaces*`); there a teammate gets a Leave button (uiConfirm) and the customer keeps the remove chips under "Shared with". @mentions (2026-11-20, client only): `chatThreadPeople()` (staff who wrote a comment, the customer, teammates, each with a role) feeds both. Typing "@" at a word start in any composer opens `.ccc-mpick` (`chatMentionCheck` from `chatBodyInput`, `chatMentionKey` first in `chatKey`: arrows, Enter/Tab pick, Esc; mousedown picks so focus stays; blur closes), and a pick types "@Full Name " as plain text, so emails and API readers see it as written. `chatMentions(html, people)` runs on rendered bodies and wraps "@Full Name", and "@First" when that first name is unique on the thread, in `.ccc-mention` (`.ccc-mention-me` for the viewer), skipping code, pre and links. No notification is tied to a mention yet. New message (operators) can include others: `POST /chat/conversations` takes `teammates` (user ids, array or comma list, max 10), added through `set_participant` before the opening message so their mark is below it and the unread opening message is emailed to them too; a failed add leaves an internal event. The To picker offers the customer's teammates from `GET /chat/customers/<id>/teammates` (`ChatNotify::teammates_of`, admins) plus a search of every user (`c.newAlso`, `chatAlso*`). Verified: 26 checks in a `wp eval-file` run as the owner, a teammate, a stranger and an operator; Playwright as owner (add), teammate (reply, list, panel at 390px, leave) and operator (chips, suggestions).
- **In:** Reply-To is `chat-<id>-<hmac16>@<reply domain>` (HMAC key derived from the chat signing key). A Mailgun route forwards to `POST /chat/inbound`, which checks Mailgun's signature (`timestamp`+`token`, webhook signing key), the address HMAC, a 12-hour window and token/Message-Id dedupe, then cleans the text (`clean_reply`: Mailgun's `stripped-text`, then our cuts for the marker line, "On … wrote:", Outlook header blocks, "Sent from my iPhone", `-- ` signatures, quoted lines). Messages get `via: 'email'` and keep `original`, which operators can open under the message. A sender that isn't the customer's address becomes an internal note. Small inline images (<30KB, signature logos) are dropped; other attachments are stored like imports. Answers 406 for permanent rejects so Mailgun stops retrying.
- **Forwarded addresses (DB v69):** many customers' login email only forwards to another mailbox, so the reply comes from an address we don't know. Each chat email carries a signed Message-ID, `chat-<conv>-<last message>-<hmac16>@<reply domain>` (`ChatNotify::message_id`, key `derived_key('message-id.v1')`; `Mailer::message_id_setter` stops PHPMailer adding a second one, API connectors pass it as `h:Message-ID`). Automatic forwarding keeps that id, so a reply from the forwarded mailbox has it as its In-Reply-To. `answers_our_email` checks it belongs to this conversation, and then the reply counts as the customer's. A hand forward ("Fwd:") is a new message, so a colleague's reply to it still becomes a note. Every emailed-in message stores the address it came from in `email_from`; operators see "by email from <address>" when it differs from the customer's. Emails sent before v69 have random ids, so replies to those from another address stay notes.
- **CleanTalk:** its general contact-form check blocks Mailgun's form POST with a "You sent forms too often" page at HTTP 200, so Mailgun logs it as delivered and the reply is lost silently. anchor.host excludes `/wp-json/captaincore/v1/chat/inbound` in CleanTalk's URL exclusions; any site running this with CleanTalk needs the same.
- **Settings:** `captaincore_chat_reply_domain` (mg.anchor.host) and `captaincore_chat_mailgun_signing_key`, or the `CAPTAINCORE_CHAT_REPLY_DOMAIN` / `CAPTAINCORE_CHAT_MAILGUN_SIGNING_KEY` constants. Without a reply domain the email only links to the chat.
- **Customer link:** `/account/chat/<id>` opens that thread on the customer's Support page.

Phone notifications (`app/ChatPush.php`, `app/WebPush.php`, DB v67):
- **How:** standard web push with no library. `WebPush` does RFC 8291 encryption (checked against the RFC's own test vector) and VAPID (ES256 JWT) on openssl. The VAPID key pair is generated into `captaincore_push_vapid` on first use (or `CAPTAINCORE_PUSH_VAPID_PRIVATE`); changing it invalidates every subscription.
- **Device:** Router.php serves `/account/push-sw.js` (the service worker, `templates/core/push-sw.js`) and `/account/app.webmanifest` (start_url `/account/chat`); core.php adds the manifest, apple-touch-icon and home-screen meta tags. On iPhone, push works only from the home-screen app, so Safari gets an "Add to Home Screen" hint. Tapping a notification focuses the app (`cc-open` message → `applyUrl`) or opens the conversation. The SW sets the app badge to the waiting count.
- **Inbox:** the bell in the top bar turns it on (permission, subscribe, `POST /chat/push`, then `POST /chat/push/test`), and when on offers "Send a test" / "Turn off on this device". Every load re-sends an existing subscription. Logging out (`logoutGo`) removes this device's subscription; an expired session does not.
- **Who gets one:** each customer message (chat, new conversation, email reply) pushes to every operator's devices except operators the relay reports as watching: the inbox sends `focus` frames (inbox route, visible tab, input in the last 5 minutes) and the publish response lists them. Operator status is checked at send time. 404/410 deletes a subscription; 20 failures in a row too. Endpoints must be a known push service (Apple, FCM, Mozilla, Windows). `captaincore_chat_push_preview` = `name` hides the message text on the lock screen.
- **Phone layout:** at ≤760px the inbox shows the list or the thread (`data-view` on `.ccc-body`) with a back button; inputs are 16px so iOS doesn't zoom.
- Verified in real Chrome through FCM: turning it on delivers the test, a customer message while watching does not push, after leaving it does.

Grok Bot triage (read-only, notes only): `GET /chat/unattended` (admins; `min_wait` 600s, `max_wait` 48h so old imported threads stay out, `limit` 10) lists open conversations whose customer message has waited that long with no agent note since, oldest first, each with the thread (notes included, 40 messages), the customer, their access (`customer_access`), the tagged site and the inbox link. The routine posts its findings as an internal note with `agent: "grok-bot"` (`Chat::AGENTS`): stored as via `bot`, author "Grok Bot", shown with a purple Bot tag; the conversation stays Waiting and the row gets a "Triaged by Grok Bot" chip until the customer writes again. Agents may only write notes (403 otherwise), so the bot can't reach the customer. Routine draft: `~/Documents/grok-routines/chat-triage.md`.

Operator alerts: a customer message whose conversation is not on screen (other tab, other page, other conversation) plays a two-note chime (Web Audio, no file; browsers allow it after the first click or key press) and counts in the tab title "(n) …" and as a red badge on the favicon (`#cc-favicon`, drawn on a canvas). The count is conversations; one clears when opened on screen or when an operator answers it. The bell in the inbox bar is now a menu: notifications on/off/test (or blocked/iPhone hints) plus Mute/Turn on the chime (localStorage `cc-chat-sound`). The service worker and manifest are served at `<app>/push-sw` and `<app>/app-manifest` with no extension: Kinsta's nginx 404s any .js/.webmanifest URL before PHP, which silently broke "Turn on notifications" on anchor.host.

Files on Kinsta: web PHP cannot read ~/private (open_basedir) and ~/tmp is not backed up, so chat and AI Relay storage sit in wp-content/uploads under folder names with a random part (CAPTAINCORE_CHAT_DIR, CAPTAINCORE_AI_RELAY_DIR). Kinsta's nginx serves any file there that has an extension, whatever its permissions, so stored files never have one (chat: `<conversation>/<sha256>`, AI Relay: `<random id>`); an extensionless URL falls through to WordPress and 404s. Each base gets an index.php and a deny-all .htaccess.

Context menus (right-click, the app's shared `openCtxMenu`; Shift+right-click keeps the browser's own): **inbox and Support rows, the conversation header and the sidebar's other conversations** (`chatConvCtx`): Open, Open in new tab, Mark as read / Mark as unread, Close/Reopen, Snooze 1 hour / until tomorrow 9am / until Monday 9am or Unsnooze, Open site, New message to <customer> (`chatNewTo`), Copy email, Copy link; customers get Open, Open in new tab, Mark as resolved/Reopen and Copy link. **The thread** (`chatThreadCtx`, one listener on the thread; rows carry `data-mid`): Copy selection, View image / Open in new tab / Download for attachments, Open/Copy for links, Copy message (or note/event), Quote in reply (`chatQuote`, "> " lines into the composer on screen), Add reaction…, Show original email and Copy sender address for operators, Copy link to conversation. **The customer card** (`chatCustCtx`): New message, Access as <customer> (User Switching link, `customer_access.switch_url`), Copy email/name/user ID. **Can access** items (`chatAccessCtx`): sites use the app's site menu (`siteCtxEntries`, plus Open in new tab), accounts and domains get Open, Open in new tab, Copy (and Visit for domains). `chatPatch(patch, done, id)` takes a conversation id so rows act without opening. Mark as unread is `POST /chat/conversations/<id>/read {unread: true}` (`Chat::mark_unread`, operators only): the read mark moves to just before the customer's latest message. The inbox counts customer messages after both the read mark and the last operator reply, so it is offered only while the customer spoke last (`waiting_since`). `{message_id: 0}` marks read up to the latest message.

Operators start conversations: the pencil beside the inbox search opens New message (To: any non-admin user from GET /users, searched client-side; optional site from that customer's own sites via /chat/customers/<id>/access; optional subject; message with attachments). `POST /chat/conversations` from an operator takes `customer_user_id` (`Chat::create_for_customer`): the first message is the operator's, so nothing waits. The customer sees it live (unread) when chat is on for them. Unread operator messages are emailed by ChatNotify after 10 minutes if they reached an open tab, 5 if not, and right away when chat is not on for the customer (that email has no Open conversation button; replying to it lands in the thread). The first email of an operator-started conversation reads "X sent you a message". Reply email subject (2026-11-14): `[<site>] ` + `Chat::email_topic(subject)`, which strips leading greetings ("Hi Austin ,", "Good evening.", "Hope you are doing well."), Intercom's `mailto:` text and a trailing period, and cuts at a word (70 chars); the stored subject is untouched (1,422 of 2,626 subjects open with a greeting). Same subject on every email of a conversation so mail apps thread them. Header: "X replied" over "In your conversation from <opened date>" (an operator-started one keeps the topic as its subheading). `markdown_html` blocks are 14px apart, the last flush. `customer_access` now carries `chat` (whether chat is on for them).

Avatars: conversations carry `customer_avatar` and messages `author_avatar`, Gravatar URLs built on the server (`Chat::avatar`, `get_avatar_url` with d=404) so a browser never needs anyone's email. Clients lay the picture over the colored initials (`.ccc-avimg`) in the thread, inbox rows and the customer card; a 404 (no Gravatar) is hidden, remembered for the session (`_avFail`), and dropped on the next render. Never remove a template-managed node from a ref (the runtime throws removeChild).

`openSite`/`openDomain`/`openAccount` take numbers or strings (ids are strings in FLEET/DOMAINS/ACCOUNTS); chat passed numbers, so a site opened from the chat sidebar showed "This site is no longer here" until a reload.

Customer access (operator sidebar, "Can access"): `GET /chat/customers/<id>/access` (`Chat::customer_access`) runs `User`, `Sites` and `Domains` as that customer (then restores the operator), so it lists exactly what they can reach: accounts with their level (Owner/Full/Sites only/Domains only), sites with their URL, domains. Each links into the Manager (`openAccount`/`openSite`/`openDomain`; modified clicks open the real URL). Six per group, then "Show all N". Below 1100px the sidebar is a slide-over opened by the conversation header's Customer button.

Local relay: `~/Cove/App/directives/anchor.localhost` proxies `/chat-relay/*` to 127.0.0.1:8490. `wp captaincore chat relay --relay-url=https://anchor.localhost/chat-relay --publish-url=http://127.0.0.1:8490` prints the relay's config.json.

Production relay: `chat.anchor.host` on its own droplet. Set it up with `wp captaincore chat relay --relay-url=https://chat.anchor.host`.

Verified in two Playwright browsers (operator and a preview customer):
- Messages arrive live in both directions.
- Typing reaches both sides.
- A note never reaches the customer.
- The "Seen" receipt appears.
- Dark mode and imported threads with inline images render.

## Kinsta backups on the Backups tab (2026-11-20)

`Providers\Kinsta::backups|create_backup|delete_backup|restore_backup` (site access checked by the routes with `captaincore_verify_permissions`; ids from the URL only): `GET|POST /sites/{id}/{env}/kinsta-backups`, `DELETE /sites/{id}/{env}/kinsta-backups/{backup_id}`, `POST /sites/{id}/{env}/kinsta-backups/{backup_id}/restore {target}`. `backup_context()` sets the site's own connection key and maps the environment to its Kinsta id with `get_kinsta_env_id_from_cc_env` (premium environments too). Kinsta calls: `GET sites/environments/{kid}/backups` (types seen: `autodaily`, `systemgen` with notes `pushToEnvTarget` / `Before Restore`, `manual`; `created_at` in ms), `POST .../manual-backups {tag}` (refused here at 5 manual, Kinsta's documented limit), `DELETE sites/environments/backups/{id}` (manual only, and only a backup listed for this environment), `POST sites/environments/{target kid}/backups/restore {backup_id, notified_user_id}`. Restore targets (`restore_to`): a Production backup to any environment of the site, any other only back onto itself (Kinsta's rule for standard staging); Kinsta needs the target environment to exist, so a site with no staging gets a hint instead. Each call registers a provider action (`kinsta-backup`, `kinsta-backup-delete`, `kinsta-restore`) that `check()` polls and `run()` closes with an activity row. UI: `computeKinstaBackups` / `kbRun` in version-recovery.js, card markup `.kb-*` in app.html; `trackProviderOp` now asks `GET /provider-actions/{id}` when an action leaves the active list and reports a failure instead of "Done" (pushes too), and takes `job.doneText` / `job.onDone`. Customer pushes are tracked too (the old operator-only gate in `realPushTo` is gone; check/run are owner-scoped). Verified live on a test site's staging through the local Manager: backup (about 1 min), restore of it onto staging (about 6 min, then the staging sync), delete (about 1 min); a customer gets their own site's list and 403 on another's.

## Swap staging and production (2026-10-26)

Deploy card → **Swap staging ⇄ production** (`canSwap`: Kinsta-linked site
with both environments). `POST /providers/{p}/swap-environments {site_id}` →
`Kinsta::swap_environments` pushes staging over live (the same
`PUT sites/{id}/environments` as deploy-to-production) and records a
`swap-environments` provider action with `started_at`. Kinsta backs up the
target of every push first: a backup of `type: systemgen`, `note:
pushToEnvTarget` (MyKinsta → Backups → System-generated, kept 30 days), listed
by `GET sites/environments/{live}/backups` about 20 seconds after the push
starts. When the push finishes, `ProviderAction::run()` step 1 takes the
oldest such backup with `created_at` (milliseconds) at or after `started_at`
minus 30 seconds and `POST`s it to `sites/environments/{staging}/backups/restore`.
Kinsta rewrites the URLs for the target environment, as with the pull. Step 2
completes the chain and writes the activity row. If the backup is not listed
yet, the action goes back to `waiting` (10 tries, then failed with the reason
on `action.error`). An `add_option` lock stops the two browser pollers from
starting the restore twice. The dock job is `swapProgress`/`swapProgressDone`/
`swapProgressGone` in app.js; `swapProgressGone` reads the new owner-scoped
`GET /provider-actions/{id}` to show a failure's reason. Both environments
sync when it finishes.

Verified live on a test site twice (marker option + file on each side): by
hand with the raw API calls, then end to end through `swap_environments` and
`check()`/`run()`. Push about 4.5 min, restore about 6.5 min. Both markers
traded places, staging kept its own home/siteurl, no lock left behind. The
card and dialog were checked in Playwright with the swap route mocked.

## Claude connector (2026-10-23)

A remote MCP server so Claude chat, Cowork, Desktop, mobile and Claude Code
can work on a user's sites: `POST /wp-json/captaincore/v1/mcp` (`app/Mcp.php`).
Stateless Streamable HTTP (plain JSON replies, GET answers 405, no session
id). Two tools: `list_sites` (the caller's active sites with each
environment's URL and WordPress version, `search`, first 200) and
`run_command` (site by id, name or URL, `production|staging`, any WP-CLI or
bash; dispatched as `run <site>-<env> --code=<b64>` through
`Run::execute`, the same path `/run/code` uses for API callers). Scope is the
signed-in user's, via `Sites` / `verify()`, so an agency login sees its
roster and a customer their own sites. Each command is an ActivityLog row
(`ran`, context `command` + `via: claude`) before it runs.

Sign-in is `app/McpAuth.php`, a minimal OAuth 2.1 server because the hosted
Claude apps only take OAuth (request-header API keys are a Team/Enterprise
Owner beta). Discovery at `/.well-known/oauth-protected-resource[/…]` and
`/.well-known/oauth-authorization-server`, served on `parse_request` (before
WordPress's trailing-slash 301). `/oauth/authorize` validates the request,
stashes it in a 15-minute transient, sends a signed-out user through
`/account/login?redirect_to=/oauth/authorize?request=<id>` (`/oauth/` is
added to `captaincore_login_redirect_paths`), and shows the approve page
(`templates/core-authorize.php`, nonce + frame-ancestors none, admin and
loopback warnings). Codes are single use, 2 minutes, hashed in a transient;
`/captaincore/v1/oauth/token` checks client, redirect and S256 PKCE and mints
a WordPress application password named "Claude connector" / "Claude Code
connector" with `app_id` `McpAuth::APP_ID`; the access token is
`ccmcp_` + base64url(`<user_id>:<password>`). No token table, no expiry, no
refresh (a refresh grant gets `invalid_grant`, so Claude signs in again).
Revoking the password on Profile disconnects. `restrict()` refuses those
passwords everywhere except the connector (Basic on any REST route, XML-RPC),
and the connector refuses ordinary app passwords. `/oauth/register` is
stateless DCR; CIMD is advertised. Redirects are allowlisted to
`https://claude.ai/api/mcp/auth_callback` plus `http://localhost|127.0.0.1:<any
port>/callback` (filter `captaincore_mcp_redirect_uris`).

Profile gets an **AI connector** card (profile.js `mcpVals`): the endpoint
URL plus copyable CLI commands for Claude Code, OpenAI Codex, Gemini CLI and
Grok Build.

**Multi-client MCP support (2026-12-12).** Opened `McpAuth::redirect_allowed()`
to ChatGPT (`https://chatgpt.com/connector_platform_oauth_redirect`,
`https://chatgpt.com/connector/oauth/<id>`,
`https://platform.openai.com/apps-manage/oauth`), Google Antigravity
(`https://antigravity.google/oauth-callback`), Gemini Enterprise / Vertex AI
(`https://vertexaisearch.cloud.google.com/oauth-redirect`), xAI / Grok
(`https://console.x.ai/connectors-oauth-exchange-code`), VS Code / Copilot
(`https://vscode.dev/redirect`, `https://insiders.vscode.dev/redirect`), Cursor
(`https://www.cursor.com/agents/mcp/oauth/callback`,
`cursor://anysphere.cursor-mcp/oauth/callback`), OpenCode Console
(`https://opencode.ai/console/auth/integrations/callback`), Cline
(`vscode://saoudrizwan.claude-dev/mcp-auth/`,
`vscode-insiders://saoudrizwan.claude-dev/mcp-auth/`) and RFC 8252 loopback callbacks
on any clean path (`localhost`, `127.0.0.1`, `[::1]`) so Gemini CLI
(`/oauth/callback`), VS Code (`/`), Grok Build, Codex, OpenCode, Amp, Kimi,
Command Code, T3 Code, Cursor, Zed and other local
agents all connect cleanly. Added RFC 9207 issuer identification
(`authorization_response_iss_parameter_supported: true` in discovery metadata,
`iss` parameter on `redirect_back()`). Stateless DCR tags client ids so
`client_label()` and the minted application password name distinguish Claude,
Claude Code, ChatGPT, Codex, Gemini, Gemini CLI, Antigravity, Grok, Grok Build,
Grok Bot, OpenCode, Amp, Kimi, Command Code, T3 Code, Cline, Zed, Cursor,
Windsurf and VS Code; `McpAuth::current_client()` feeds
`Mcp::run_command()` and `Mcp::log_api_call()` so ActivityLog records the real
client instead of hardcoding Claude. Profile card renamed to **AI connector**
with CLI commands for Claude Code, Codex, Gemini CLI and Grok Build.

Verified locally with curl as a customer (2 sites listed, a foreign site
refused, a bad verifier / code replay / foreign redirect rejected, the
password refused on `wp/v2/users/me`, revoke returns 401 `invalid_token`) and
as an administrator through a loopback redirect, where `run_command` ran
`wp option get home` on austinginder.com through the local CLI server.
claude.ai cannot reach anchor.localhost, so the hosted-app round trip is the
post-deploy check.

## Billing → Renewals (2026-10-22)

v1's admin Billing → Subscriptions (Listing + By the Month) is now one
**Renewals** tab on Billing, administrators only (`/account/billing/renewals`,
⌘K "Go to Billing → Renewals"; billing.js `realRenewalVals`). Tiles give the
next 30 days, the next 12 months and the subscription count with how many pay
manually. A bar per month (current month first, hover for the amount and
count, click to select) drives the list of that month's renewals below it,
each tagged Overdue, Charges / credits or Manual pay and linked to its
account. The full subscription list underneath searches by account or plan,
and a row expands to its invoice lines. Accounts with no billing user are
named in a warning and left out of the totals, because their renewal makes no
invoice.

It reads `GET /upcoming_subscriptions`, now built by `RenewalForecast`. That
class prices each renewal the way `Account::generate_order()` does: plan or
per-site count (Freighter tenants excluded), the $2 managed WordPress sites,
addons, usage overages, then charges and credits on the first renewal only
(`process_renewals()` clears them), with a negative first invoice carried as a
credit. The old builder priced only plan + addons. It also walks every
interval the way the cron advances `next_renewal` instead of only 1/3/6/12. The
window is the next 12 months: from the 2nd of a month on it starts with next
month (this month's renewals ran on the 1st), and anything due before it opens
(overdue, or later this month) counts in the first month under its real date. The response keeps `revenue` / `transactions` /
`renewals` for the legacy chart and adds `months`, `subscriptions` (with
`lines`), `skipped` and `total`. One site query instead of a full account load
per account: 832 accounts price in 0.24s locally, where `/subscriptions` takes
10s, and every account's total matches `/subscriptions` to the cent.

## Signals → On watch (2026-10-27)

A new administrator, new super admin or injected-capability account goes on a
seven day watch (`admin_watches`, DB v64, app/AdminWatches.php), whatever its
signal's verdict. The **On watch** view on the Signals tab lists
`GET /admin-watches` (watching only, count in the pill from the search
response's `counts.watch`). A row shows days left, the site, `db:user/<login>`,
the trigger and whether a review is due (a snapshot newer than the last
review). Expanding it loads `GET /admin-watches/{id}`: a one-line summary (IPs,
new IPs, IPs shared with other admins, new application passwords, posts
touched, other signals since), one monospace line per snapshot from the day
before the account appeared, the latest review note, and the original
signal's trail. The template's verdict label is now `r.btnLabel` (Verdict: on
signals, Watch: here); Clear watch and Flag post the note box (10+ characters)
to `/admin-watches/{id}/review`, and Flag puts an actionable critical
`session-admin-watch-flag` signal on Needs attention. Add note writes to the
original signal's trail. Checked in light and dark with a seeded watch; the
Flag round trip was run in the browser and the test rows removed.

## Security → Signals (2026-10-22)

The Security Alert emails (malware, injection, core checksum, role settings,
session anomalies) are now collected silently into the findings table
(`malware_findings`, DB v62) and reviewed in a new **Signals** tab
(`/account/security/signals`, security.js `realSignalVals`). Views: Needs
attention (open compromise / actionable / residue / needs-human rows plus
unreviewed priority rows that nobody has picked up), Unreviewed, Open,
Resolved, All, each with a count; source chips (Injection, Core checksum, Role
settings, Sessions, Database, Files, Root files…) and a debounced search over
site, path, signature and verdict reason. A row expands to the signature, the
matched text, the verdict and its reviewer, the resolution, and the follow-up
trail (`malware_finding_notes`: every verdict, acknowledgement, resolution,
reopening and note, with who wrote it; agents pass `agent=grok-bot` or
`agent=claude` so the trail says which). The note box doubles as the reason
for a verdict (25+ characters), the note for Mark picked up, and the cleanup
note for Resolve after cleanup. The header pill turns security emails back on
(`captaincore_security_alert_emails` site option, off by default) behind a
confirm. Checked in light and dark against local rows; Add note round-trips.

## Import zone takes real provider exports (2026-10-12)

Austin: pasting a Cloudflare zone export into Import zone blanked the page with
`renderVals(): typeBg is not defined`. 8f967570 moved the record colours to
`DNS_TYPE_BG` (domains.js) but left one `typeBg[...]` in the dialog's preview,
so any paste that parsed a record threw. The preview now reads
`this.DNS_TYPE_BG`.

Past the crash, `parseZone` would have staged a broken zone from that export,
so it was rewritten (app.js) and now takes the domain name
(`parseZone(text, d.name)`, all three callers):

- **Owners** become names relative to the zone. `example.com.` is `@`,
  `www.example.com.` is `www`, a bare name already ending in the zone is
  taken as absolute (Cloudflare drops the dot on its SOA), a blank owner
  repeats the previous line's, and `$ORIGIN` / `$TTL` apply. Before, every
  FQDN owner was kept whole, so Save would have created
  `www.example.com.example.com`.
- **Comments**: `;` outside quotes ends the line, so Cloudflare's
  `; cf_tags=cf-proxied:…` no longer lands in the value. `( … )`
  continuations fold into one record.
- **TXT/SPF** keep their quoted strings as written (one space between
  strings), so a 2-string DKIM saves as `"…" "…"`. Constellix already stores
  long DKIM that way, and `dnsNormalizeValue` leaves quoted values alone.
- **Targets** (CNAME, ANAME, MX server, SRV host): `@` and single labels
  resolve against `$ORIGIN`, and dotted names gain the final dot.
- **TTL 1** reads as the default. Cloudflare exports its "Auto" TTL as 1.
- Rows carry `subs`, so the save path does not re-split a value on commas
  (a DMARC `rua=` list).
- SOA, NS, CAA and other types the editor cannot manage, and owners outside
  the zone, are skipped and counted. The dialog says `28 records parsed ·
  skipped 1 SOA, 2 NS`, and a paste for another domain reads `Nothing to import
  · skipped … 28 outside <domain>` instead of the "preview here" hint
  (`zoneEmptyText`).

Verified in Chrome (Playwright) on one of Austin's own zones with a
Cloudflare export rewritten to that domain: 28 rows previewed and staged
through Replace zone with no page error. Save was not pressed. The staged
rows were then run through `dnsGroupRecs` + `saveDnsReal`'s body builder in
node: 23 POSTs, the 5 MX folded into one apex record, the DKIM kept its
chunks.

## DNS and Sending tabs re-check on click (2026-10-08)

Austin: the DNS and Sending panels went stale while records were being edited
elsewhere, and clicking the tab did not reload them. DNS only ever loaded on
`openDomain()`; Sending re-ran `loadMailgun()`, but that only re-reads
Mailgun's last verdict, so records added since kept reading Pending.

Every domain tab click now goes through `refreshDomainTab(id)`:

- **DNS** calls `loadDnsZone(true)`. Quiet mode skips the "Loading DNS
  records…" notice and skeleton (the current rows stay up), stays silent on a
  failed fetch, and backs off when `dnsHasStaged()` (dirty flag, open editor,
  queued deletes, new/edited/struck rows) or a save/full load is in flight.
  The check runs again when the response lands, in case editing began mid-fetch.
- **Sending** calls `recheckMailgun()`. When the panel already holds Mailgun
  data and the domain is not `active` or any sending/receiving record is not
  `valid`, it POSTs `/mailgun/verify` first, then reloads through GET
  `…/mailgun` (verify's response lacks the record-name cleanup). Otherwise,
  including the first visit, it is the plain `loadMailgun()` as before.
  `dom.mgChecking` keeps repeat clicks from stacking verifies.
- **Email forwarding** is unchanged (`loadForwards()` already reloaded).

`/domain/{id}` itself is not re-read on a tab click, since it calls the
registrar, so a Mailgun zone set up from another session still needs the
domain reopened.

Verified with Playwright against mocked `/dns` and Mailgun routes: a delayed
DNS reload kept the old rows visible with no notice and then swapped in the
changed record; Sending verified once while Pending (then showed Verified)
and not again once valid; a staged Delete survived a Sending → DNS round trip
with zero zone fetches.

## Home activity and Running now rows open the site (2026-09-22)

Customer request: from Home, clicking a "Provisioned new site …" row in
Recent activity should open that site, the same for Running now, and the
feed should pick up a just-provisioned site without a reload.

- **Activity rows link to their entity.** `/activity-logs` already returns
  `entity_type` / `entity_id` / `entity_name` (it is `SELECT *`), so
  `activityTarget(x)` maps site / environment / file rows to `openSite`,
  domain / dns_record / email_forward rows to `openDomain` and account rows
  to `openAccount`, but only when that id is still in the hydrated FLEET /
  DOMAINS / ACCOUNTS lists (a deleted site has nowhere to go). The link is
  resolved at RENDER time (`activityLinkVals(row)`, applied in
  `computeHome`'s `activity` and in `computeActivityPage`), because the
  feed usually lands before the fleet list does; resolving at fetch time
  linked nothing. A clickable row gets a pointer cursor, hover, and the
  entity name inside the sentence in brand colour (`textParts`), which is
  the visible affordance. Same treatment on the full Activity page.
- **Running now rows.** A job row on Home opens the site whose name equals
  the job's target (a provisioning job names the new site); a bulk target
  ("12 sites") or a preview row opens the console with that job selected.
  Right-click keeps the job context menu.
- **Feed refresh.** The feed loader moved out of `hydrateHome` into
  `loadHomeActivity()`, and the provider-actions poll calls it when a
  new-site action completes, next to the fleet rehydrate it already did.

Verified with Playwright as the operator: 14 of 20 feed rows linked (the
rest are entities no longer in the lists), pointer cursors on those rows,
clicking one landed on `/account/sites/<id>` with the site's h1; the
Activity page linked 80 of 100 rows and clicked through the same way. No
job was running locally, so the Running now click path was checked by
reading the code only. Zero page errors.

## Coverage dialog site counts open the Sites list (2026-09-22)

The findings dialog the coverage map opens said "Installed on 50 sites · …
on 7 sites · 1 site runs a nulled or malware-flagged build" with no way to
see which sites. Every site count in that meta line is now a link that
closes the dialog and opens Sites filtered to the plugin (or theme):

- "Installed on N sites" → the slug, every build;
- "showing the worst legitimate build, on N sites" → the slug plus that
  build's content hash;
- "N sites run a nulled or malware-flagged build" (and the flagged view's
  "on N sites") → the slug plus the flagged hash.

Exact-build filtering needed one server change: a `versions` entry sent to
`POST /filters/sites` may carry `hash` (64 hex) instead of a version
`name`, and `DB::fetch_sites_filtered` matches it against the `"hash"` key
the sync stores in the environment's plugins/themes JSON (same REGEXP
builder, one more key). Checked locally on a plugin with 147 sites: version
3.2 matched 142, its most-installed hash 93, a bogus hash 0.

Client side, the theme/plugin chips gained a hash sub-filter (`fPlugHash` /
`fThemeHash`, in `SUB_KEYS` as `hash`): the chip reads
"Plugin · slug · build ad24f099", the request sends the hash entry instead
of the version one, picking a version in the popover drops the hash, and
Remove filter / Clear reset it. `openSitesForBuild(kind, slug, version,
hash)` in sites-filters.js is the entry point; the router syncs the URL to
`/account/sites` on its own. `rgFleet.meta` is now a string OR a list of
`{text, go?}` parts (`rgMetaParts` in registry.js), so the site-detail
Registry tab, which never sets rgFleet, is untouched. The list header also
stopped saying "1 sites · 1 environments".

Verified with Playwright on a flagged cell: the dialog rendered "50 sites",
"7 sites" and "1 site" as links; "7 sites" landed on Sites with the build
chip, the POST body carried `{name:'', hash, slug, type, mode}` and the
header read "7 sites · 7 environments"; "1 site" did the same with the
flagged hash and one row. Zero page errors.

## Security → Coverage no longer shows design samples while loading (2026-09-22)

Opening `/account/security/coverage` showed "87% · 92% · 128 / 128 · 74%"
and the Core/Plugins/Themes/Must-use bars for several seconds before the
real numbers replaced them. `computeSecurity` in app.js carried the design's
sample `covTiles` / `covBars` unguarded, and `realSecurityVals` only
overrode threats and checksum rows while its fetch was in flight, so the
samples leaked through on a booted dashboard. The samples are now
`window.CC_BOOT ? [] : […]` like THREATS / CORE_FAILS, the not-yet-loaded
branch of `realSecurityVals` returns empty tiles and bars, and a new
`covSkelRows` list renders four shimmer cells in the tiles strip and four
shimmer rows under "Coverage by component type" (the threat-list skeleton
markup) until `security-coverage` answers. Verified with Playwright with the
four security endpoints delayed: no sample text during the load, 24
skeleton cells, then the real "Fleet coverage" / "Audited builds" tiles and
zero skeleton cells once the payload landed.

## Accounts in the ⌘K palette (2026-09-22)

The palette's placeholder already promised "sites, domains, accounts" but
`realPalItems` only listed sites and domains. Every hydrated account now
appears as a palette row (plan · site count as the subtitle, the Accounts
icon, kind "account") and Enter or click runs `openAccount`, which already
closes the palette. The demo shell has one account row so the design view
matches. Ranking changed with it: commands still lead, but the remaining hits
interleave by kind (site, domain, account) instead of listing every site
first, since a name shared by four sites and four domains filled the
eight-row cap before the account it belonged to could show. Help dialog text
updated. Verified with Playwright: typing a name that matches sites, domains
and an account showed site/domain/account alternating, and clicking the
account row landed on `/account/accounts/<id>` with the palette closed.

The "New rows stay open until you save the zone." hint beside + Add record
was removed at Austin's request the same day.

## DNS editor: legacy table semantics, unclipped type picker (2026-09-22)

Three asks against the DNS tab, all restoring what the legacy Vue table did.

1. **The type dropdown was cut off.** The add bar's picker opened upward
   (`bottom:38px`, absolute) inside the records card, which has
   `overflow:hidden`, so the filter box and the top options were clipped. It
   is now a fixed overlay anchored through `ddToggleAt` (the pattern the New
   site dialog uses), one per pending row, and opens downward from the chip.
2. **Delete strikes the row through and offers Undo.** `del` used to drop the
   row from the list and queue its id in `dnsDel`, so a mis-click could only
   be reversed with Discard. It now toggles a `deleted` flag: the row stays in
   place in red with a line through every column and a grey background, the
   link reads Undo, clicking the row no longer opens the editor, and Save
   turns each struck row into a DELETE call.
3. **Add record appends an open row; press it as often as you like.** The
   type / name / value add bar and its Add record gate are gone. The button
   appends a blank row (`isNew`) that renders as its own editor: per-row type
   chip + picker, name, the sub-value rows for multi-value types (MX pairs,
   SRV quads, round-robin lists with + Add value / ✕), TTL, and a ✕ that
   removes the pending row. Picking a new type resets the value shape the way
   the legacy `changeRecordType` did. The rows stay open until Save; a row
   left blank is dropped at save time.

The editor bindings moved into one `dnsEditorVals(s)` in domains.js, spread
by both `computeDomain` (demo shell) and `realDomainVals`, so the template has
a single editor block: `r.editing` covers an existing row opened in place
(Done / Cancel) and a pending new row (✕), switched by `r.isNew`. Existing
edits keep the `dnsEdit` / `dnsEN` / `dnsEV` / `dnsETtl` / `dnsESubs` state;
new rows edit themselves through `dnsPatchRow(uid, patch)`. Because the DC
runtime keys `sc-for` items by index and binds `value` like `defaultValue`,
every editor input seeds through a keyed ref (`uid` for new rows,
`uid:dnsEditSeq` for an existing row's edit session, `suid` for sub-values),
so removing a row above never leaves stale text in a reused input. `dnsDirty`
is derived: any new, edited or struck row, or the state flag zone import sets.

`saveDnsReal` now filters struck rows into the delete list, cleans each new
row's sub-values (blank rows dropped), folds duplicates through
`dnsGroupRecs`, and runs the DELETE calls to completion before the POST/PUT
writes, so a name+type deleted and re-added in one save does not collide with
the record it replaces at Constellix.

Verified 2026-09-22 with Playwright on a local domain page with the zone GET
mocked and every write captured: Delete struck the row (line-through, red)
and showed Undo plus the Save bar; Undo restored it and hid the bar; three
presses of Add record gave three open editors and ✕ removed one; the type
picker's filter box was the element under the pointer at its own top edge
(nothing clipped) and took focus; picking MX swapped in priority/server rows,
+ Add value added a second pair, and removing the first pair kept the
second's text; a new MX @ row folded into the existing MX @ record as a PUT;
a new CNAME www row posted; an in-place edit of the A record put; and the
struck TXT record's DELETE finished ~300 ms before the first write started.
Zero page errors.

## History dates always carry the year (2026-09-15)

Customer feedback: the Backups list showed "Sep 15, 12:21 AM" and the year was
only knowable by tracking how far you had scrolled, so a 2023 snapshot was
grabbed instead of a 2025 one. `fmtEpoch` in version-recovery.js now always
prints the year in one shape, "Sep 15, 2026 · 12:21 AM" (it used to add the
year only when it differed from the current one), and the backups loader
routes restic's ISO times through `parseTs` + `fmtEpoch` instead of its own
year-less `toLocaleString`. The helper is shared, so Versions, Snapshots, the
site timeline and invoice dates pick up the same label. Verified in the
browser on a customer site's Backups and Versions tabs (rows spanning 2021,
2023 and 2025 all read with their year).

## Mailgun sending tab empty after setup (2026-09-10)

Clicking **Set up sending** created the Mailgun zone (the header flipped to
"Transactional sending via mg.{domain}") but left DNS verification, usage, and
recent events blank. Leaving the tab and coming back filled them in. Setup
called `loadDomainDetail()`, which rebuilds `_domain` with `info: null` and
never fetched the Mailgun payload — `loadMailgun()` only ran from the Sending
tab click.

Setup now applies the returned domain in place and calls `loadMailgun()` (and
reloads the DNS zone, since setup may have written Constellix records).
`loadDomainDetail()` also hydrates whichever lazy tab is visible once `/domain/{id}`
returns, so a domain reload while already on Sending or Email forwarding no
longer renders an empty panel. The setup button reads "Setting up…" while the
request is in flight, and the DNS card shows "Loading DNS records…" until the
rows land.

Verified with Playwright on a domain that already has a zone: opening Sending
loaded five records, then `loadDomainDetail()` while staying on that tab
refilled records and usage without switching away. A mocked setup on a domain
with no zone flipped the panel to the active sending view with five Pending
rows and Copy DNS records, still on Sending.

## Billing details required before a card (2026-09-09)

A new customer could not pay their first invoice. The invoice screen offered
"Pay with a new card", took the card, and failed — because the account had no
billing address on file yet, and both Stripe (owner address, AVS) and
WooCommerce (a customer to bill) need one. v1 collected the address in the
same dialog as the card and validated it before it would let you pay
(`dialog_invoice.customer` plus a Vuetify form with rules); the v3 card dialog
shipped with the Stripe element alone, so there was no way for a first-time
customer to supply what the charge needed.

The card dialog now carries the billing details it requires. When the address
on file is complete it renders as a summary with an Edit link; when anything
required is missing — first name, last name, street address, city, ZIP,
country, email, and state where the country has states — the form opens
instead, seeded from what is on file plus the profile name and account email.
Country and state are the app's searchable dropdown, fed by
`/billing/`'s new `countries` / `states` (WooCommerce's allowed-country lists,
~50KB, which is why they ride the billing fetch rather than the page boot).
Submit validates first, marks the empty required rows, then saves the address
(`PUT /billing/update`) BEFORE creating the source, and passes `owner` through
to `stripe.createSource` the way v1 did. Stripe's own ZIP box is hidden now
that the form asks for the postcode.

Two other doors got the same gate: the Billing address dialog marks required
fields and says what is still needed, and paying an invoice with a saved card
sends the customer to that dialog instead of firing a charge that cannot
settle. `captaincore_billing_add_payment_func` and the `source_id` branch of
`captaincore_billing_pay_invoice_func` refuse a card with an incomplete
address server-side, so the API says what is missing rather than surfacing a
bare gateway error, and `captaincore_billing_update_func` reads a partial
payload defensively instead of off an assumed shape.

Verified locally end to end: a fresh customer with no address got the form,
submitting empty named all six missing fields and outlined them, and filling
it saved the WooCommerce billing address and added the card; an existing
customer saw the summary and "Add card & pay" carried a $1 test invoice to
completed. Both themes checked.

## Snapshot downloads: the .zip that matched no route (2026-09-10)

Every Download and Copy link on the Snapshots tab returned
`rest_no_route` 404. The download route's last segment is
`(?P<snapshot_name>[a-zA-Z0-9-]+)` and the handler appends `.zip` itself, so
the URL has to carry the *stem*. The emailed link (`substr($name, 0, -4)`)
and the legacy dashboard (`item.snapshot_name.slice(0, -4)`) both trim it;
`mapSnapshot` passed `encodeURIComponent(r.snapshot_name)` whole, dot and
all, and a dot cannot match that character class. Reproduced exactly against
a shaped URL: with `.zip` → 404 rest_no_route, without → 403 token_invalid
(the route matched and the token check ran).

Fixed at both ends. version-recovery.js strips a trailing `.zip` when it
builds `_url`, and the route now reads `[a-zA-Z0-9-]+(?:\.zip)?` with the
handler appending the extension only when it is absent, so the emailed links
already in mailboxes and the dashboard links both resolve. Only the literal
`.zip` is admitted: `…-deadbeef.php` and `../../etc/passwd` still 404.

Two more bugs surfaced while testing that one:

**The countdown was off by the viewer's UTC offset.** The CLI writes
`expires_at` as `"2006-01-02 15:04:05"` in UTC (cmd/snapshot.go) and
`captaincore_sites_snapshot_link_func` writes the same shape. A space
separated datetime with no zone is parsed as LOCAL time by every browser, so
`new Date(r.expires_at)` shifted every countdown. That is the "27h left" in
the report: a 24 hour link, read in US Eastern. New `parseTs()` treats a
zone-less timestamp as UTC and leaves anything carrying `Z` or `±HH:MM`
alone. Verified by running the helper under three zones: New York read 27h
before and 23h after, Berlin 21h before and 23h after. Berlin is the
dangerous direction, where a live link can read as expired. The legacy
`0000-00-00 00:00:00` rows parse to 0 and still render "expired".

**A dispatch error became the redirect target.** The handler did
`header('Location: ' . captaincore_snapshot_download_link($id))` with no
check, and that helper returns the response body verbatim — so a snapshot the
storage server cannot find sent `Location: Error: Snapshot not found.` Now
the body must look like an http(s) URL and pass `wp_http_validate_url()`,
else a 502 `snapshot_unavailable` with a sentence a person can read.

Also: the Download link no longer renders on an expired row (the handler
always 403s there; "New 24h link" was already the real affordance), and the
row label read "Link expires in 27h left" because `expires` carried its own
"left" — it now holds just the duration.

One thing left alone: snapshots from 2017-2018 carry names like
`austinginder.com-2018-01-31.tar.gz`. The interior dot and the `.tar.gz` can
never match the route, so they are undownloadable no matter what token is
minted. They all have empty tokens and a zero expiry, so they render as
expired and now offer no Download link at all. Not worth widening the route
for archives that old.

Verified live on anchor.localhost: a seeded snapshot row proved the whole
guard chain (correct name+token → expiry gate; wrong token → token_invalid;
wrong site id → token_invalid; a JSON body trying to override the URL token
→ ignored, the URL segment wins), and the browser was driven to the tab to
capture the URL the Download link actually opens. The seeded row was deleted
afterwards.

## Manual update and update exclusions, findable (2026-09-07)

Austin reviewed the legacy Updates tab and asked for two things he could not
find in the new UI: the "Manual update" button and a way to exclude plugins
or themes from updates per environment. Both had been ported on 2026-08-23
but were hidden: "Update all (N)" only rendered when the fleet update-queue
counted pending targets, which reads zero for most sites even when the site
itself has updates waiting, and the exclusions editor was a single
"Update settings…" link at the bottom of the overview's Environment card.

Now: **Run managed update** is a permanent entry in the overview Tools card
(tools.js `toolManagedUpdate`, first row) and the Inventory action bar
always shows the button, labelled "Update all (N)" in warn colours when the
queue knows of pending targets and "Run managed update" otherwise. Both go
through the same in-app confirm (which states how many components are
excluded) and dispatch the CLI `update` via `/sites/bulk-tools`, the same
run v1's button made. `doUpdateAll` now delegates to the tool instead of
carrying its own copy.

Exclusions surface where the plugins are: each Inventory row wears an
**Excluded** pill when its slug is in the env's `updates_exclude_*` csv, the
action bar reads "N excluded from updates", the row context menu (operators)
offers "Exclude from / Include in managed updates" (site-detail.js
`toggleAddonExclusion`, PUT /sites/{id}/settings with the env's current
policy and just that slug flipped), and "Update settings…" sits in the action
bar and the Tools card as well as the Environment card. The Environment row
reads "On · N excluded". The dialog gained a one-line explanation, "N of M
excluded" counters per kind, and no longer lists must-use plugins or
drop-ins (nothing to exclude; `wp plugin update` never touches them).

Verified live on anchor.localhost against a real site as the operator:
right-click → Exclude wrote the slug to `updates_exclude_plugins`, the pill,
counter and "1 of 9 excluded" appeared, Include removed it again (column
back to empty), and the Run managed update confirm was opened and cancelled
without dispatching anything. Note the settings route itself is only gated
by `captaincore_verify_permissions`, so customers could reach it too; the UI
keeps Austin's earlier operator-only call for the policy editor.

## Stale session: nonce refresh + login bounce (2026-09-06)

Bug: a dashboard tab left open past the wp_rest nonce lifetime (12 to 24
hours) failed every REST call with a silent 403 `rest_cookie_invalid_nonce`.
`api()` threw `'auth'`, only `hydrate()` redirected, and every other caller
swallowed it, so cards sat on "Loading" and the console filled with 403s.
The legacy Vue app had an axios interceptor for this (re-fetch the nonce,
retry once, else `/login`); the new UI had nothing.

Fix (data.js): `api()` reads the error body on a 401/403 and, on
`rest_cookie_invalid_nonce`, calls `refreshNonce()` (core's `rest-nonce`
admin-ajax action, `CC_BOOT.ajaxUrl`; deduped so a burst of stale polls
shares one refresh) and replays the request once. The replay is safe for
writes because the nonce check runs before any handler. If the refresh
fails (admin-ajax answers 400, the WordPress session is gone),
`sessionExpired()` sends the tab to `CC_BOOT.loginUrl?redirect_to=<path>`.
Any other 401/403 still throws `'auth'` so a genuine denial (customer on an
operator route) never bounces to login. Proactive half: `startSessionWatch()`
(mounted in app.js, cleared on unmount) refreshes every 30 minutes and on
visibilitychange when the nonce is over 5 minutes old, and a failed refresh
there redirects immediately. The raw fetch/XHR callers that read
`boot.nonce` directly (invoice PDF, audit HTML, zip upload) pick up the
refreshed value for free. core-login.php honours `redirect_to` only for a
path inside the app (no host, no `//`, no login loop) on both the
already-logged-in redirect and the form's post-sign-in `HOME`.

Verified 2026-09-06 with Playwright: two concurrent calls on a forged nonce
produced one admin-ajax refresh and two 200 replays; cleared cookies plus a
stale call landed on `/account/login?redirect_to=%2Faccount%2Fsites` and,
once signed in, back on that page; `redirect_to` of a foreign host, `//`,
`/account/login` and `/wp-admin/` all fell back to the app home; the focus
trigger fired exactly one refresh after a simulated 6-minute hide and none
under 5 minutes.

## Site detail for an id not in the fleet (2026-09-02)

Bug: `/account/sites/{id}` for a deleted site (or one the user cannot see)
rendered ANOTHER site's header — `computeDetail()` fell back to `FLEET[0]`
when the id was not in the fleet, so the page wore the first fleet row's name,
stats and domains while its own detail fetches 404'd and the cards sat on
"Loading". Fix: once hydrated, a miss resolves to the empty placeholder, and
the template shows a not-found panel (`siteMissing` / `siteFound` /
`siteMissingId` in the global vals; the rest of the site block is wrapped in
`siteFound`, the "← Sites" link stays). Copy: "This site is no longer here.
Site #N is not in your fleet. It may have been deleted, or your account may
not have access to it." with Back to Sites and, for operators, Open Archives
(deleted sites' final backups live there). The FLEET[0] fallback remains only
for the pre-hydration demo shell. Verified with Playwright: operator on a
bogus id → panel + Archives button, no h1; customer on a site they do not
own → panel without the Archives button; real sites unchanged in both roles.

## No more window.confirm(): one in-app confirm for everything (2026-09-02)

All 36 browser `confirm()` calls across the modules (domain / zone / account /
addon / file / env / user deletes, payment-method removal, app-password
revoke, bulk-op kill, bulk tool runs, report send, ownership transfer, MX
overwrite prompts, maintenance mode, staging create, …) now go through
`this.uiConfirm(message, opts)` in toast.js, which returns a Promise<boolean>
and renders ONE dialog (`ucOpen` / `ucTitle` / `ucParas` / `ucLabel` /
`ucBtnBg` / `ucGo` / `closeUc`, bound via `confirmVals()` spread into the
global vals in app.js; markup beside the Request-removal dialog in app.html,
z-index 80 so it sits above other dialogs). Each call site became
`if (!(await this.uiConfirm(…))) return;` and its enclosing function was
marked async — node --check on every module is the proof each await is legal.

Message handling: a plain string splits at its first "?" into title + body
(a leading statement before the question drops into the body, e.g. "This
domain already has MX records." + "Replace them…?"); blank lines start new
paragraphs; the body section collapses when there is none. The action button
defaults to the title's verb for Delete / Remove / Revoke, else "Confirm",
and 16 call sites pass an explicit label (Transfer ownership, Send report,
Kill process, Cancel request, Deploy defaults, Reset permissions, Migrate
and overwrite, Enable maintenance / Restore site, Cancel script, the bulk
action's own label, Run update, Add records, Replace / Overwrite MX records,
Set as primary, Create staging). Red button when the verb is destructive
(Delete/Remove/Revoke/Kill/Cancel/Overwrite/Migrate) or the text says
"cannot be undone" / "OVERWRITES"; blue otherwise. A newer uiConfirm while
one is open resolves the older one false. Side fix: the zone-delete confirm
said "this domain" because GET /domain/{id} carries no name; it now falls
back to the Domains list row. Verified with Playwright as the operator:
Delete domain (two-paragraph body, red Delete), Delete DNS zone (named
domain), Deploy defaults (no body, blue button) — each cancelled, zero
mutating requests, zero browser dialogs, no page errors. Anything that needs
a typed input or a picker (delete site, request removal, new-site flows)
keeps its purpose-built dialog.

## Request removal: in-app confirm + the "Could not update" false alarm (2026-09-02)

Two fixes on the site page's Request site deletion / Mark for removal action.

**False error toast.** Every removal request (and cancel) showed "Could not
update the removal request" for customers AND operators, yet the flag saved
and the operator email went out. Root cause: `captaincore_site_update_func`
ended in a bare `return;`, which on this WordPress build serialises to a
200 with an EMPTY body (not the JSON `null`), and data.js `api()` called
`r.json()` on it, which throws → the `.catch` toast. Confirmed by fetching
the route from both roles (`len: 0`, content-type json). Fixed on both ends:
the handler now returns `{ success, site_id, removed }`, and `api()` reads
`text()` and treats an empty body as `null` so any other bare-return route
stops masquerading as a failure. The legacy UI ignored this response, so the
new shape breaks nothing there.

**In-app confirm.** `requestSiteRemoval()` no longer calls `confirm()`; it
opens `rmOpen` (site-detail.js computeRemoval: rmTitle / rmSub / rmGoLabel /
closeRm / rmGo; markup beside the Delete site dialog in app.html). Title and
button follow the role: "Request site deletion" / "Request deletion" for
customers, "Mark for removal" / "Mark for removal" for operators. app.js
resets `rmOpen` on route change with the other dialogs. Follow-up the same
day: instead of "Every environment will be removed", the dialog lists the
environments the request covers as rows (`rmEnvs`: PRODUCTION / STAGING badge
+ host, from `this._detail.envs` name + home_url, falling back to the list
row's env summary while the bundle loads) under a count line (`rmEnvCount`),
and the removal banner names them ("The Production and Staging environments
will be removed…"). Verified as a customer
(user-switched session) on a local site: no browser dialog fired, the in-app
dialog rendered, the POST returned `{"success":true,…,"removed":true}` with
the success toast and the removal banner, and Cancel removal request returned
`removed:false` and restored the Request link. No page errors.

## Version IS / IS NOT, and the popover on the Theme chip too (2026-09-02)

The plugin chip's Version list gains the same IS / IS NOT toggle the Status
list had, and the whole Version/Status popover now also opens from the Theme
chip (the versions/statuses endpoints already searched themes by name; only
the UI was plugin-only). Sub-facet state is described once in
`SUB_KEYS` (sites-filters.js: name/ver/verIs/status/statusIs keys + the
component type per kind) and the popover bindings are per chip
(`subFacetVals()` spread into the facet row: `fc.verOpts`, `fc.verIsChips`,
`fc.statusOpts`, `fc.isChips`, `fc.clearSub`, `fc.removeLabel`) instead of the
old plugin-only globals. `loadSubfilters(kind, name)` picks the endpoint row
whose entries carry the chip's type, so a theme and a plugin sharing a slug do
not cross-feed. The chip label now appends the sub-filter so a negation is
legible without opening the popover: `Theme · astra · ≠ 4.12.3 · parent`.

Server: each `versions[]` / `statuses[]` entry may carry its own `mode`
(`include` | `exclude`), which `DB::query_sites_matching_versions_statuses`
prefers over the request-wide `version_mode` / `status_mode` (still sent, for
older servers, as the all-exclude summary). That is what lets a theme version
be included while a plugin version is excluded in one request. Verified with
Playwright locally: plugin 10 sites → 7 on the picked version → 3 with IS NOT
(exact complement); theme chip lists versions and statuses, IS NOT flips the
set, status stacks independently, the body carried
`{type:"themes", mode:"exclude"}` for the version and `mode:"include"` for the
status, and Remove theme filter restored the full list. No page errors.

## Edit registrar on the domain page (2026-09-02)

Legacy Edit Domain parity, second half: the accounts half shipped earlier as
the Account chips + Assign… picker; this adds the Provider field. The
Registrar tab's Registration card gets an operator-only Edit link on the
Registrar row (`regCanEdit` / `openRgDlg` in domains.js realDomainVals) that
opens a picker (`drgOpen` / `drgRows`, markup beside the Assign-account dialog
in app.html; the `drg` prefix is deliberate: `rgOpen`/`rgLoading` already belong
to the Registry detail dialog, and the first cut reused `rgOpen`, which opened
that dialog as a ghost panel behind the picker on prod) listing every registrar connection from `GET /providers`
filtered to `REGISTRAR_KINDS` (hoverdotcom, spaceship — the legacy
autocomplete's filter) plus a "Registered externally" row that clears the
link. Picking one calls `saveDomainRegistrar()` → the same
`PUT /domains/{id}/account { account_ids, provider_id }` the legacy dialog
used (the handler writes both fields unconditionally, so the current account
ids ride along), toasts, patches the Domains list row's registrar column in
place (same mapping as data.js hydrate: provider name for operators, brand
for customers, "External" when unlinked) and reloads the detail.
`saveDomainAccounts()` now sends the provider_id from the loaded detail
(`domainProviderId()`), not the possibly-stale list row. The Registrar row
and the header status read "Spaceship · registered" / "Registered through
Spaceship" instead of the raw provider status. Demo-mode defaults for the new
bindings live in app.js computeDomain. Verified with Playwright on
austinginder.com: Spaceship → Registered externally (row "External", header
"Registered externally", list column "External", DB provider_id NULL) →
Spaceship again (all three restored, DB back to 8); one GET /providers and
one PUT per change, no page errors.

## DNS add bar merges into the existing name+type record (2026-09-02)

Constellix keeps ONE record per name+type and stacks the values inside it, so
adding a second TXT `@` (or MX / A / SRV / … for a name that already has one)
must fold into the existing row; posting it as a new record is rejected. The
legacy editor's `groupDNS()` did this silently on save. Ported as
`dnsGroupRecs(recs, del)` in domains.js: every multi-value type groups by
`type|lowercased name` (blank == `@`), later rows append their sub-values to
the first, the survivor is marked `edited` when it exists at Constellix, and a
swallowed row that had its own record id is queued for DELETE (legacy only
dropped it locally). CNAME/HTTP (`DNS_SINGLE_TYPES`) never group. Applied in
two places: the add bar (`addRec` override in realDomainVals, so the value
visibly lands under the existing row the moment you click Add record) and at
the top of `saveDnsReal()` as a safety net for zone import and edit-renames.
Verified live on austinginder.com: add bar TXT `@` → row count unchanged,
Save sent a single `PUT /dns/94/records/{rid}` (200) with the new value
quote-wrapped alongside the existing two; removing it via the edit pane put
the record back (second PUT 200). Node harness covered MX merge, CNAME
non-merge, and the rename-onto-existing → DELETE queue case.

## Uptime monitor switch on the Environment card (2026-09-01)

v1 parity for the legacy site card's "Up-time Monitor" v-switch. For
operators the Environment card's read-only "Uptime monitor: On/Off" row is
replaced by a switch row (umShow / umToggle in site-detail.js
computeUptimeMonitor; realEnvRows drops the static row when isOp) that
POSTs `/sites/{id}/{env}/monitor { monitor: "1"|"0" }` with an optimistic
flip that reverts on failure. Follow-up the same day: the Uptime monitor
and Managed updates rows are hidden for everyone except operators (the
envRows filter in computeDetail), so a customer's Environment card stops
at Visits / wk. Verified with Playwright in both roles.

The route is now administrator-only server-side: the legacy UI only
showed the switch to operators but the handler accepted any site owner.
`captaincore_site_environment_monitor_update_func` gates on
`User::is_admin()`, normalises the flag to "1"/"0", 404s on an unknown
environment, writes a `monitor_on` / `monitor_off` activity-log row, keeps
dispatching `site sync`, and returns the new state (it returned nothing
before). Verified: a non-admin user gets 403 from the handler; Playwright
as the operator flipped a customer site On → Off → On (two 200 POSTs, the
row repainted each time, DB back to 1) and both activity rows landed.
Note for local testing: `Sites::verify` lists real rows only, so a site id
from a production screenshot 403s locally if the local DB lacks it.

## Credentials: URL rows open the site (2026-09-01)

On the site Overview, the Site URL and WP admin rows in the Credentials
card now open the address in a new tab on row click (safeOpen, https only,
noopener), with an "Open ↗" hint before the pill. The Copy pill got its
own stopPropagation handler so copying still works on those rows; every
other row keeps copy-on-row-click. mkCopy detects a URL row by value
(`^https?://`), so the sample-data rows behave the same. Verified with
Playwright: row click opened a popup for the site URL, the pill flipped to
"Copied ✓" without opening anything, and the Address row still copied.

## Delete site: in-app confirm + final Kinsta backups (2026-09-01)

The operator's "Delete site permanently…" action no longer uses a browser
`prompt()` with a typed site name. It opens an in-app confirm dialog
(`delOpen`, markup beside the deploy confirm dialog in app.html) in the
Minn Admin style: title + site name subtitle, a plain-language body, and a
red Delete site button beside Cancel. Escape and the backdrop close it
through closeAllDialogs like every other dialog.

The dialog copy was also corrected. The old prompt claimed the delete
"removes every environment at the host"; it never did. The whole path is
REST DELETE /sites/{id} → `captaincore_run_background_command("site
delete <slug>")` → the CLI's siteDeleteNative (drops the local SQLite row,
posts `site-delete`) → the Manager ingest deletes the Sites row, plus
`mark_inactive`. The Kinsta provider class has no site or environment
delete at all (its only DELETE verb is the domains endpoint). So the copy
now says nothing is deleted at the host, and the Kinsta variant explains
the backup step below.

New on the server side: for a Kinsta site the delete handler first calls
`Providers\Kinsta::request_final_backups( $site_id )`, which lists the
site's environments at Kinsta (using the site's own provider connection)
and POSTs `sites/environments/{env_id}/downloadable-backups` for each one
(production and staging), so a final full snapshot is generating at Kinsta
when the operator later removes the site in MyKinsta. A refused request
(Kinsta allows one downloadable backup per environment per day) does not
block the delete; the per-environment outcome goes into the response
message (the success toast) and a `final_backup_requested` activity-log
row with the raw results in context. `Remote\Kinsta::post` gained the same
429 backoff `get` already had, since two POSTs in one second trip Kinsta's
limiter. Note the delete handler reads `Sites::get()` for provider fields:
the `Site->get()` bundle omits provider_site_id and customer_id.

Verified locally: the helper run against a real customer Kinsta site with
the backup POST intercepted via `pre_http_request` (env listing hit Kinsta
for real) produced one request on a production-only site and two on a
site with staging; Playwright opened the dialog on a Kinsta site, saw the
Kinsta copy, and closed it via Cancel and via Escape. The live delete
itself is the first production use.

## Next renewal estimate on the Plan tab (2026-08-31)

Closes the last v1 Plan gap (PARITY.md's `dialog_breakdown`): the Plan tab showed
the base price only, so an account whose real invoice is mostly overages and
credits had no upcoming-cost preview at all. A full-width **Next renewal
estimate** card now sits under Usage / Plan with the renewal date, the estimated
total per interval, and the line items behind it — inline rather than v1's modal,
since the preview is the point.

- `planEstimate(plan)` (accounts.js) mirrors `Account::generate_invoice()` line
  for line: base plan (or `usage.sites × price` in `per_site` mode), then extra
  sites / storage / visits, then addons, charges and credits, floored at 0. The
  required "Managed WordPress sites" addon rides in already — `Account::account()`
  prepends it to `plan->addons`.
- Overage costs are quoted against their OWN interval in `usage_pricing`, so each
  is rescaled to the plan's interval before it is multiplied out (v1 parity).
- Blank limits (Custom plans) price NO overages: every overage test is `> 0` on a
  bare `parseInt`, and `parseInt("")` is NaN. Do not "fix" that into `|| 0` — it
  would bill every site on a Custom plan as an extra site.
- One deliberate divergence from v1's dialog: a partial storage overage bills a
  full block. v1's JS gated the row on `>= 1` WHOLE GB over the limit and showed
  nothing for a 0.5GB overage that the invoice generator does charge for.
- `usage_pricing` reaches the client via `CC_BOOT.usagePricing` (core.php) rather
  than a Plan-tab fetch. It is already in the public allow-list in
  `captaincore_configurations_for_current_user()`, so this exposes nothing new.
- Gated on `plan.next_renewal`, which is also the deactivation sentinel, and the
  plan payload only reaches full-billing/admin — customers below that tier get
  `{name}` and no card. Verified in the browser against one account with three
  identities: administrator and the full-billing owner both get the Plan tab and
  the card; a `full` member gets no Plan tab AND an `account.plan` of `{name}`
  only, so there is nothing to price even if the tab were forced.
- Dates render as "December 1st 2026" (`fmtLongDate`, also used by the Plan
  card's Next renewal row so the same date is not shown two ways on one screen).
  The date part is split by regex rather than handed to `Date()` — the stored
  string carries no zone and engine parsing can land the renewal a day early.

## Legacy UI light-mode canvas (2026-08-31)

In `core-legacy.php` the theme's `accent` is a page/chrome TINT, not a brand fill.
One value paints the `v-app` background, the app bar, every site-list header bar
(`bg-accent`, :4342) and the new-site / edit-site dialog toolbars. The accent was
restyled to a saturated brand blue (`#5C97F7`) for v3, so all of those went solid
blue and clashed with v3 beside it.

The fix is one line at the theme, not per-surface: the LIGHT theme gets
`captainCoreLightColors` — the configured palette with `accent` overridden to v3's
canvas `#f6f6f7`. Vuetify derives `on-accent` from luminance, so text on every one
of those surfaces flips to dark on its own (no hardcoded white anywhere in the
chrome). The `v-app` binding stays `rgb(var(--v-theme-accent))`, so page and chrome
remain in sync — which is what a first pass at this got wrong: neutralizing ONLY
the page background left the accent bars popping as blue stripes over a grey page.

The configured accent is untouched (account portals on custom domains supply their
own via `Configurations::colors()`), and the dark theme keeps its own hardcoded
accent `#313131` — dark mode renders byte-for-byte as before.

## Security Core tab (2026-08-26)

Fourth pill on `/account/security` next to Vulnerabilities / Checksums / Coverage.
Shows stored `core-update-runs` (latest first, searchable autocomplete to pick a prior run).
Tiles for site/pass/fail/version, expandable error_class groups, per-site core
before/after, Resolve. Live app never paints the design-sample 4160-site tiles.
Deep link `/account/security/core` (and checksums/coverage) so recap emails open
the tab. Admin REST only. Empty until a fleet probe has been stored.

## Security Core — CLI info notices (2026-09-19)

`update-core` no longer treats CLI boot/render fatals as frontend failures. It soft-continues
to the HTTP loopback probe; when HTTP is clean the site is stored as `result=ok action=info`
(`stage=cli-render`). Known CLI-only signatures (Oxygen `verify_signature` / soflyy#1808) classify
as `cli-oxygen`. New CLI-only fatals classify as `cli-new`. The Core tab shows them under **CLI info**,
separate from **Failure groups**. Only HTTP/db/apply (and CLI OOM) stay `result=fail`.


## Design language: Minn Admin (2026-07-19)

The UI was restyled to the Minn Admin design system (Austin's ask, mockup first at
`anchor.localhost/core-v3-minn-mockup.html`). What changed and the rules that follow:

- **Tokens, not markup.** The `:root` / `[data-theme="dark"]` blocks in `app.html`'s
  helmet now carry Minn's palette (from `minn-admin/assets/css/app.css`), keeping the
  ORIGINAL token names (`--paper`/`--panel`/`--panel-2`/`--rule`/`--ink`/`--ink-dim`/
  `--canvas` + `--ok`/`--warn`/`--bad` softs). All 1,500+ inline styles and every
  `app.js`-computed color ride those tokens, so restyling stays a token edit. `--brand`
  is still injected by `applyBrand()` from `CC_BOOT.brandColor`.
- **Fonts are bundled** (Hanken Grotesk + JetBrains Mono variable woff2 in
  `public/fonts/`, @font-face in `core-v3.php`). No Google Fonts requests; do not
  reintroduce external font links.
- **Shell = Minn sidebar + slim topbar.** 240px sidebar: bare brand-ink anchor glyph
  (matches the anchor-theme lockup — no tile), ⌘K search button,
  grouped nav (Workspace / Operate / Manage labels), user card pinned bottom
  (`goProfile`, shows `userName` + `userRole`). Topbar: `screenTitle` (route-mapped in
  the shell section of `app.js`) + jobs chip (`runningLabel`, amber, opens dock) +
  activity bell + theme toggle. Static section `<h1>`s were removed (the topbar carries
  the title); detail screens keep their name `<h1>`s.
- **Shell variants retired.** `shellVariant` slim/topnav are no longer wired in the
  markup (sidebar is fixed-width; the old top header is gone). `railWidth`/
  `labelDisplay`/`railJustify`/`showTopNav` still compute in `app.js` but nothing
  consumes them; remove them if they get in the way.
- **Dock is bottom-right always** (`dockSide: 'right'`) so it never overlaps the
  sidebar user card.
- **Tabs are Minn segmented pills** (container: paper bg + rule border + radius 10 +
  padding 3; active tab: `--panel-2` bg + `--ink`). Tab builders emit `fg`/`bg` now,
  NOT `fg`/`line` — new tab groups must follow (accTab/billTab/secTab/setTab/domTab/
  siteTab in app.js, accTab in accounts.js, dlg*/aa* dialog tabs). Site-overview KPI
  strip is Minn stat cards (separate cards, 24px/800 values) and the sidebar shows
  live Sites/Domains counts via `navItem`'s `count`/`countDisplay` (hydration-gated).
- **Segmented controls share the pill language** (Sites Table/Cards, env
  Production/Staging, Addons Plugins/Themes, diff Unified/Side-by-side, AND/OR +
  plugin is/is-not chips): same pill container, active segment `--panel-2` + `--ink`.
  Sites filter facet chips are quiet (sentence case, `font:500 13px`, height 30) —
  no uppercase micro-labels in new chrome.
- **Users page** (`/users` route, Manage nav group, operator-only, 2026-07-19): v1
  parity for fleet user management in users.js — list + client-side filter over
  `GET /users/`, Add dialog (`POST /users`: first/last/email/username + account
  picker; server creates a subscriber with generated password + welcome email),
  Edit dialog (`GET/PUT /users/{id}`; PUT re-assigns `account_ids`, username is
  immutable so the field hides in edit mode), per-row "Access as" link when
  User Switching provides `switch_to_url`. Server-side validation errors from
  the routes render in the dialog. Nav entry is gated on isOp; the routes are
  admin-gated server-side regardless. Switched sessions get a Minn-style amber
  "Switch back to <admin>" pill above the sidebar user card — core-v3.php puts
  the User Switching back-link in CC_BOOT (switch_back_url() output is
  HTML-ESCAPED; it is entity-decoded there or the nonce breaks) with a
  redirect_to back into ?ui=v3. Dialog dropdowns must render IN-FLOW, not
  position:absolute — the dialog body scrolls, so absolute panels clip against
  it and collide with the footer (bit the account picker).
- **Site thumbnails** (2026-07-19, v1 parity): screenshots ride the public B2
  bucket — `CC_BOOT.remoteUploadUri + {site}_{site_id}/{env}/screenshots/
  {screenshot_base}_thumb-{100|800}.jpg` (thumbOf in computeList prefers the
  Production env's base, falls back to any env with one; data.js keeps `site`
  slug on FLEET records). Table rows carry a 48px thumb column, cards a 130px
  hero image; both fall back to a two-letter monogram placeholder when no
  screenshot exists. Card action is "WP Login" (label shortened 2026-08-23; shared
  `magicLogin(siteId, envLower, user)` in site-detail.js — realMagicLogin
  delegates to it; production env from the list, runJob sample fallback in
  design mode). The card Terminal chip is gone (terminal = topbar/⌃`/palette).
- **Standard list-page header** (2026-07-19): every list route follows the Sites
  pattern — count pill beside the topbar title (route-gated `screenSub` via
  conditional spreads in each compute; later spreads override listVals'
  default), primary action in the topbar (sc-if per route: New site / New
  domain / New account / Add user), search field LEADS the page toolbar
  (250px, height 36, radius 9). No in-page count lines or in-page primary
  buttons on list pages. Applies to Sites, Domains, Accounts, Users, Activity.
- **Sortable table columns** (2026-07-19, Minn pattern): shared `mkSortCols(
  stateKey, cols)` + `sortRows(stateKey, cols, list)` in app.js; per-route sort
  state (`sitesSort`/`domSort`/`accSort`), header cells render via sc-for with
  direction arrows (click toggles asc/desc; numeric-aware localeCompare).
  Sites (name/env count/provider/core/visits), Domains (name/registrar/dns),
  Accounts (name/users/sites/domains/plan/billing-due). NOTE for tests: header
  rows are CSS-uppercased — assert against "REGISTRAR ↑", not "Registrar ↑".
- **Environment pills + List view** (2026-07-19): `openSite(id, env)` takes an
  optional environment (BOTH copies — app.js AND the site-detail.js OVERRIDE;
  the mixin replaces the class method, so signature changes must land in both).
  Table and card env labels are now per-env pills via rows' `envChips`
  (stopPropagation + openSite at that env; falls back to parsing `envs` string
  in design mode). Third Sites view "List" (`view: 'list'`) mirrors v1's
  per-environment listing via rows' `envCards` (env badge, WP chip, home_url
  link, per-env visits/storage from environmentsRaw, per-env `_thumb-800`
  screenshot, Manage site + WP Login per env).
- **Terminal is available to all roles** (2026-07-19): `termShow` is now `true`
  (was `isOp`); customers get the dock console + @ target picker, not just an
  activity feed. SAFE because the server scopes `/run/code`: the callback runs
  `captaincore_verify_permissions($site_id)` PER environment and 403s if no
  owned targets remain, and the client @ picker reads FLEET which `/sites/` has
  already scoped to the caller. The topbar dock button + idle console line are
  no longer role-split (terminal glyph / "$ idle …" for everyone). The
  site-detail header terminal button (`dTerm`) now opens a working console for
  customers too (was the original "terminal not loading the site" report).
- **Intercom chat** (2026-07-19, v1 parity): core-v3.php boots the messenger for
  NON-admin sessions only, when `configurations->intercom_embed_id` is set —
  server-rendered `window.intercomSettings` (name/email/created_at + `user_hash`
  HMAC from User->profile()) + the standard async loader at the end of body.
  The `intercom_secret_key` stays server-side (same rule as the configurations
  REST route). Admin pages ship zero Intercom bytes.
- **Right-click context menus** (2026-07-19, Minn pattern): shared primitive in
  app.js — `openCtxMenu(e, entries)` (viewport-clamped fixed menu + full-screen
  click-catcher, state `ctxMenu`, closed by `go()` on route change) with entries
  built FROM each row's own actions so menu and row can never drift (Minn rule).
  Wired on Users, Sites (table + cards), Domains, Accounts, and home pinned-site
  rows via `onContextMenu` (the DC runtime forwards React events fine). `ctxCopy`
  = clipboard + toast. New list rows should add a `ctx` builder alongside `open`.
- **Activity page** (`/activity` route, Operate nav group, 2026-07-19): full fleet
  event log from `GET /activity-logs?per_page=100` (self-scoped for customers),
  lazy-loaded on first visit via `computeActivityPage`/`loadActivityPage` in home.js.
  The home launcher's Terminal card became the Activity card ("N today" derived from
  the home feed's relTime suffixes); Recent activity's "View all →" routes here. The
  terminal keeps three entry points: topbar icon, ⌃`, and the palette.
- **Dock entry lives in the topbar** (terminal icon button, running dot; jobs chip
  while running). The floating bottom-right pill/circle is GONE (`dockClosed`/
  `dockIdle`/`liveTail` computed values are now unused). Dock opens with the quicker
  `ccpop .12s` animation; close is unmount (instant).
- **Home launcher tiles read as stat cards** (20px/700 meta values, 16px/700 labels),
  home card titles are 16px/700, all paper cards are radius 13. Light sidebar surface
  is pure white (`--panel:#ffffff` light) and the sidebar search field sits on
  `--paper` (Minn's search-btn treatment, both themes). TRAP that shipped once:
  making light `--panel` white made every `style-hover="background:var(--panel)"`
  row hover INVISIBLE (white on white). Row hovers must use `--panel-2` (Minn's
  `--hover` value in both themes) — swept 17 of them 2026-07-19; new rows follow.
- **Buttons: radius 9 regular / 7 small** (primary + ghost normalized). **Focus rings
  are global CSS** in the helmet (`--ring` token, `box-shadow` on `:focus`); borderless
  composed inputs are excluded via `[style*="border-style: none"]` — NOTE the runtime
  serializes `border:none` to longhand `border-style: none`, so both attribute forms
  are in the selector. New borderless inputs must keep `border:none` inline to opt out.

## How it's wired

- **`core-v3.php`** — thin PHP shell. Redirects logged-out users to the v1 login,
  injects `window.CC_BOOT` (nonce, restRoot, role→dcRole, userFirstName, brandColor,
  path, loginUrl, socket, userEmail), then `readfile()`s the parts below into the DC
  runtime. `$v3_scripts` lists the JS modules concatenated into the one dc-script tag
  (order matters: `app.js` defines `Component`, the rest extend `Component.prototype`).
- **`app.html`** — the DC template markup (visual design).
- **`app.js`** — `class Component extends DCLogic`; `renderVals()` returns the binding
  object, `compute*(s)` build per-route slices. Site detail reads `real = this._detail`
  when it matches the open site, falling back to the design's sample data otherwise.
- **`data.js`** — REST helper `api(path,{method,body})` + fleet hydration (`/sites/`,
  `/accounts/`, `/domains/`) into FLEET/ACCOUNTS/DOMAINS. Sets `this._hydrated`.
- **`processes.js`** — fleet bulk-process monitor (v1's bulk-progress dashboard).
  Operator-only 15s poll of `GET /progress/` (Manager proxies the CLI dispatch
  server's progress files — the runs started by `captaincore ssh @staging …`,
  update, backup, etc. on the CLI server or a local dev CLI). Rows render in the
  dock above the job strip (pulse dot, mini bar, `545/1157 · 47.1% · ETA 27m`,
  Stale chip + dismiss ✕ for dead runs); clicking opens the detail dialog
  (`bp*` bindings): progress bar, Elapsed/ETA/Parallel/Failed/PID/Target stats,
  args, Pending/Completed/Failed pill tabs with per-site chips (capped at 400,
  fed by `GET /progress/{pid}`, refreshed on each poll while open), Kill process
  (`DELETE /progress/{pid}`, confirm() first) and Dismiss for stale. The topbar
  running chip counts fleet runs too — a lone fleet run reads as live progress
  ("update · 47.1%"). A run that finishes deletes its progress files server-side
  and vanishes from the list — the poll toasts "<command> finished across N
  sites" and closes its dialog if open. Local dev: the topbar chip reflects
  bulk runs of the LOCAL `captaincore` CLI via the local daemon
  (`CAPTAINCORE_CLI_ADDRESS` → captaincore-api.localhost).
- **`registry.js`** — WP Registry audit coverage as a site tab (v1 parity with
  core.php's showAuditCoverage/showAuditFindings dialogs). `loadRegistry()` hits
  `GET /sites/{id}/environments/{envId}/audit-coverage` (summary + every
  installed component's content hash matched against findings.wpregistry.io via
  RegistryClient), cached per environment_id on `_detail.reg`. `computeRegistry`
  renders severity chips + a coverage bar, then groups rows by kind
  (plugin/theme/mu-plugin/loose files). Clicking an AUDITED row opens the
  findings dialog (`rg*` bindings) — per-hash `GET …/audit-coverage/{hash}`,
  accordion findings with description/location/CVE/code/recommendation.
  **Links go to the PUBLIC registry**: `https://wpregistry.io/finding/<hash>`
  (the worker's public per-hash page — findings.wpregistry.io is the private
  origin and 401s for customers). The per-hash route is the public projection,
  so embargoed findings never reach the browser and the tab is customer-safe.
  Env switch clears the dialog and reloads (both setEnv and the tab handler).
  **Summary chips are filters** (2026-08-07): clicking "3 high" etc. filters
  the component groups to that bucket (`rgFilter` state; active chip wears its
  text color as a ring; re-click or "total" clears; status labels match
  non-malware rows only — a malware row shows only under its malware chip,
  mirroring the chip-label logic). Cleared on env switch and openSite.
- **`tools.js`** — the v1 Scripts tab's **System Tools**, rehomed into the site
  Overview (the old "Actions" card split into **Deploy** and **Tools**). Six
  tools, all streaming through `startJob` like any other action:
  deploy-defaults · apply-https (www variant) · launch (domain) go through
  `POST /sites/bulk-tools {tool, environments:[envId], params}`;
  reset-permissions · migrate (`value` + `update_urls`, compared to the STRING
  "true" server-side) · maintenance on/off go through `POST /sites/cli`
  (bulk-tools' deactivate can't carry the visitor-facing subject/status/action
  copy). Both endpoints return a job token — a bare string from `Run::task`,
  `{token}` from `background_task` — and `dispatchJob` already accepts either.
  **No role gate**, matching v1: the routes are site-scoped
  (`captaincore_verify_permissions` per environment), so a customer can only
  act on their own sites. Maintenance defaults its business name/link from
  `CC_BOOT.name`/`homeLink` (no fetch), preferring a loaded Settings config.
  Also owns **Activity → Scheduled** (`computeScheduled`): the list needs NO
  fetch — `Site::environments()` already attaches `scheduled_scripts` to every
  environment — plus the edit dialog (`POST /scripts/{id}`, note POST not PUT)
  and cancel (`DELETE /scripts/{id}`). **Its bindings use an `ss` prefix, not
  `sched`** — reports.js owns `schedRows`/`schedEmpty` for scheduled REPORTS
  and spreads after computeDetail, so the `sched` names get silently clobbered
  (this bit once: the count read "1 scheduled script" beside an empty list).
- **`jobs.js`** — the job engine. `startJob({label,target,command,dispatch,onFinish})`
  → daemon token → WebSocket `{token,action:"start"}` → plain-text frames → `"Finished."`
  sentinel → `onFinish`. The activity dock renders `activeJob()`.
- **`terminal.js`** — the dock-footer terminal (loads after jobs.js; owns `termRun`).
  **`termRef` SEEDS the textarea from `state.termCmd` on mount** — do not
  simplify it back to `el => { this._termEl = el; }`. The textarea has no value
  binding (the runtime treats `value` like `defaultValue`), so anything that
  fills the input while the dock is CLOSED was silently lost the moment the
  dock mounted a fresh empty node. That was the Cookbook → Run bug: the recipe
  only appeared if the terminal happened to be open already. The `_seeded` flag
  lives on the DOM node so it re-seeds per real remount while surviving the
  ref(null)/ref(el) churn of ordinary re-renders. Any NEW "send this text to the
  terminal" entry point gets this for free; it also means a typed draft now
  survives closing and reopening the dock.
  **Schedule** (v1's terminal_schedule): a button beside Run, shown once
  something is typed, opens a date/time dialog and POSTs `/scripts/schedule`
  once per selected target (`{environment_id, code, run_at:{date,time,timezone}}`).
  The server parses date+time in the SUPPLIED IANA zone and stores UTC, so send
  the local wall-clock values plus the zone — never a pre-converted time. On
  success it clears the input and reloads the open site so Activity → Scheduled
  picks the new row up.
  Multi-target @ picker (search + multi-select over `FLEET[].environmentsRaw`
  `environment_id`s, falls back to the open site's current env), cookbook popup
  (`GET /recipes` lazily, click inserts `content` into the input — never auto-runs),
  auto-growing textarea (Enter = newline, ⌘⏎ = run; cleared via `this._termEl` ref
  because the DC runtime binds value like defaultValue). Dispatch:
  `POST /run/code { environments: [ids], code }` → one combined streamed job.
- **`term-history.js`** — command history for the dock terminal (2026-11-24).
  Browser only: `localStorage['ccTermHistory:<userId>']` (200 commands, 90 days;
  per user id so User Switching never mixes two people's commands), nothing on
  the server. Commands that look like they hold a secret (`HIST_SECRET`), start
  with a space, run past 4000 characters, or run while saving is off
  (`ccTermHistoryOff:<userId>`) stay in `_termMem` until reload. ↑ on the first
  line / ↓ on the last walk history (`termHistMove`, readline-style: the line
  being typed and edits to recalled lines survive the walk); a fresh recall keeps
  walking through multi-line commands. ⌃R or the History chip opens the popover
  (search, pick, remove one, clear, saving on/off). Picking only fills the input,
  never runs. Recalling never changes the target. `setTermInput(v)` is the one
  way to put text in the command line from code. Recipe runs by id are not kept.
  The keydown listener is bound in `termRef` on real mount; the popover's Esc is
  a document capture listener, since the shell's Esc would close the dock.
- **`home.js`** — home-screen truth. `hydrateHome()` (fired from `componentDidMount`,
  parallel to `hydrate()`) pulls `/activity-logs?per_page=20` (both roles, self-scoped)
  plus `/security-threats` and `/update-queue` (operator only — a 403 in `api()` would
  bounce to login, so gate on `dcRole` before fetching). `realAttention()` builds the
  needs-attention rows; unassigned sites are derived from `FLEET[].unassigned`.
- **`site-detail.js`** — `openSite()` override loads `/sites/{id}/environments|details|
  users`; real overview credentials, env rows, addons, users, logs, env switcher, magic
  login, sync, push/pull. **Env names are LOWERCASE in URL paths.**
- **`addons.js`** — the Addons-tab "+ Add" dialog (plugin or theme by `addonKind`).
  Three sources, v1 parity: **Upload** (drag & drop .zip → `upload.php` w/ REST nonce →
  install returned URL; admin-only, tab hidden for customers; the DC runtime has no
  `onDrop` prop so drop/change listeners bind natively via `ref` callbacks),
  **WordPress.org** (`GET /wp-plugins|/wp-themes` passthrough; search + pagination;
  fetches carry a sequence guard — slow local REST let a dialog-open browse response
  land AFTER a search response and clobber it), **Envato** (`GET
  /providers/envato/plugins|themes` cached purchase list, client-side filter; install
  resolves a signed URL via `.../{id}/download`). Installs dispatch `POST /run/code`
  on the current env and chain `realSync` so the list refreshes; wp.org cards show
  Installed/Uninstall when the slug is already in the env JSON. Titles run through
  `aaCleanName` — Minn Admin's keyword-stuffing trimmer — full name in the tooltip.
- **`stats.js`** — site Stats tab (Fathom). `loadStats()` hits `/sites/{id}/stats`
  (+ the new `/stats/top-pages` & `/stats/top-referrers` routes) with the tracker code
  from the current env's `fathom_analytics[0]`. Chart series is zero-filled client-side
  (Fathom omits empty buckets; labels must byte-match PHP `date('M d Y'/'M Y'/'Y')`).
  Sharing chips POST `/stats/share`; private password auto-saves debounced. No Chart.js
  needed — the design's bar chart renders the series directly.
- **`domains.js`** — Domains/DNS/Email. `openDomain()` override loads `GET /domain/{id}`
  (registrar `provider`, accounts, mailgun `details`) + `GET /dns/{id}` (Constellix zone;
  `no_zone` → Activate flow). DNS edits stage locally, then commit per-record via
  `POST|PUT|DELETE /dns/{domain_id}/records[/{rid}]` — **not** v1's bulk endpoint, whose
  `{id}` is the Constellix `remote_id` (audited trap). `dnsNormalizeValue()` applies the
  legacy editor's pre-save autocorrect to the API-shaped value: CNAME/ANAME value, MX
  `server` and SRV `host` get a missing trailing `.`; bare TXT values are quote-wrapped
  (nothing server-side fixes these; Constellix rejects them). `dnsGroupRecs()` folds same
  name+type rows into one multi-value record (legacy `groupDNS()`), on add and on save. Forwarding/Sending tabs lazy-load
  Mailgun routes / sending-domain records; registrar toggles hit `lock_`/`privacy_` routes.
- **`accounts.js`** — Accounts/Users/Access. `openAccount()` loads `GET /accounts/{id}`
  (tier-gated bundle: users w/ levels, pending invites, sites, domains, plan
  limits+usage). Levels map `full-billing→Owner / full / sites-only / domains-only`;
  ownership = `plan.billing_user_id`. Invites POST/DELETE under `/accounts/{id}/invites`;
  member remove DELETE `/accounts/{id}/users/{uid}`. Activity lazy via
  `/activity-logs?account_id=`. Trusted devices have NO REST surface — section hidden.
- **`billing.js`** — Billing (WooCommerce-backed). Lazy `GET /billing/` on first billing
  render → invoices (+PDF blob download, pay-invoice w/ confirm), payment methods
  (set-primary/remove; add needs Stripe elements — hidden), WC billing address.
- **`security.js`** — Security (admin) + Site Audits. `GET /security-threats` (track/note/
  resolve), `/security-coverage`, `/checksum-failures`, `/plugin-checksum-failures`;
  `GET /site-audits` list + request/publish/cancel + report view (report_url or /html
  nonce→blob).
- **`reports.js`** — Reports. `POST /report[/account-report]/preview` renders the server
  HTML in an iframe dialog; `/send`; `/default-recipient` prefill; scheduled-reports CRUD.
- **`settings.js`** — Settings (admin). `GET /configurations/` (branding), `/providers`,
  `/defaults/`, `/keys/`, `/recipes/` (Cookbook), `/processes/` (Handbook); save branding
  via `PUT /configurations/global`; provider verify; key delete; recipe→terminal.
- **`archives.js`** — Archives (admin). `GET /archive` rclone list filtered to .zip;
  `POST /archive/share` 7-day B2 link; `POST /archive/store` + `/my-jobs/{token}` poll.
- **`profile.js`** — Profile (self-service). `PUT /me/profile`; TFA via `/me/tfa_*`
  (secret shown for manual entry); app password via `/me/application-password`; sessions
  via `GET/DELETE /sessions`. Initial tfa/name/email from CC_BOOT (`User::profile()`).
- **`router.js`** — deep-linking. `initRouter()` (mount) parses `location` → state +
  popstate listener; `syncUrl()` (in `componentDidUpdate`) pushState's the path when
  route/detail-id/site-tab drift. Routes: `/account/<seg>[/<id>[/<tab>]]`. `?ui=v3`
  preserved during the dev gate; URL re-applied after hydration so deep-linked details
  fetch. **This is what makes v3 production-navigable.**
- **`toast.js`** — `this.toast(text,{kind})` (loading/success/error/info) → dismissable
  pills, bottom-center. `updateToast` flips a loading toast to a result. Background jobs
  and magic login use it; `finishJob` resolves a job's dispatch toast.
- **`sites-filters.js`** — theme/plugin Sites-list filters. `GET /site-filters`
  (fleet-wide option list), pick → `POST /filters/sites` → intersect matched site-ids
  with the fleet. Picking a plugin also loads its Version/Status sub-filter options
  (`GET /filters/<name>/versions/` + `/statuses/`, per-option site counts, sorted
  largest-count first); selections ride the same POST as `versions`/`statuses`, and
  the IS / IS NOT chip maps to `status_mode: include|exclude`. AND/OR + IS chips +
  clears re-run the server filter when hydrated.
- **Filter builder UI** (app.js `facetDefs` + app.html): only ACTIVE facets render
  as chips (label + ▾ + ✕); adding one goes through a "+ Filter" two-level menu
  (category list → searchable options). The active Plugin chip opens a popover
  holding Version list, Status list, IS/IS NOT, and Remove — picks keep the popover
  open for stacking. AND/OR pill only shows with ≥2 active conditions. "Unassigned"
  moved out of the filter row into the Labels row as an operator-only pseudo-label
  (warn-colored chip toggling `fUnassigned`).
- **`version-recovery.js`** — Versions/Backups/Snapshots/Captures/Timeline (see below).
  Captures tab: `loadCaptures()` (GET `/site/{id}/{env}/captures`, cached per env on
  `_detail.caps`) + `computeCaptures()` (history rail w/ show-older paging, per-page
  screenshot cards with broken-image fallback, Overview teaser via env `captures`
  count). Tab sits after Snapshots; deep-links via `/account/sites/{id}/captures`.
- **Invoice detail page** (`billing.js` `openInvoice`/`computeInvoice` + `invoice`
  route): `/account/billing/{order_id}` renders a full-page invoice (line items from
  GET `/invoices/{id}`, WC price HTML flattened to text, PDF download + pay-now).
  Invoice rows on Billing link into it. Router: `invoice` route maps to the billing
  segment; hydrate's deep-link re-apply list includes it; stub whitelist too.
- **RENDER-TIME MIXIN GUARD (convention):** computeList/computeDetail/computeBilling
  run for every screen on every render — any method defined in a LATER mixin file
  must be called guarded (`this.method ? this.method(...) : fallback`), else a render
  that fires mid-script-eval shows "Root.renderVals(): … is not a function" (seen
  once on the user-switching return URL).

### Vendored runtime (`../../public/js/v3/`)
`support.js` (DC runtime), `react.production.min.js`, `react-dom.production.min.js`.

**LOCAL PATCH in support.js** (`createPseudoSheet`, marked with a `LOCAL PATCH`
comment): generated `style-hover`/`style-focus` rules get `!important` appended
to every declaration. Without it a plain `.scpN:hover` class rule loses to the
inline `style=""` that sets the same property, which left every
`style-hover="border-color:var(--brand)"` in app.html silently dead (only
properties absent from the inline style, like box-shadow, ever hovered).
Re-apply the patch if support.js is ever re-vendored from upstream.

### Local test recipe
```bash
P=/Users/austin/Cove/Sites/anchor.localhost/public
VAL=$(wp --path=$P eval 'echo wp_generate_auth_cookie( 3, time()+3600, "logged_in" );')
NAME=$(wp --path=$P eval 'echo LOGGED_IN_COOKIE;')
# Playwright: import from file:///Users/austin/node_modules/playwright/index.mjs,
# launch --ignore-certificate-errors, addCookies({name,value,domain:'anchor.localhost'}),
# goto https://anchor.localhost/account/?ui=v3
```
- Live remote-command test site: **austinginder.com** (site_id 135, host austinginder.kinsta.cloud).
- Go daemon runs locally on `:8000` behind Caddy → `wss://captaincore-api.localhost/ws`.
- `node --check <file>.js` each module + `php -l core-v3.php` before testing.

## Done (verified live on austinginder.com)

- **Shell** — nav rail, ⌘K palette (searches real fleet + commands), theme toggle,
  brand color from config, greeting/stats from real data, home launcher/pinned counts.
- **Sites list** — real fleet table, label facets, search, provider/backup/core filters.
  (Design's 3 views + filter chrome present.)
- **Site detail** — Overview (real credentials, env rows, domains, shared-with), env
  switcher gated to real environments, Login to WordPress (magic login), manual Sync,
  push/pull staging, Addons (plugins/themes from env JSON, activate/deactivate jobs),
  Users (real, per-user magic login), Logs (real file list + contents).
- **Version & Recovery** — Versions (quicksaves + update-log events merged; detail
  dialog with real component deltas, changed files, git diffs unified/side-by-side,
  rollback whole-site/component/file, Playground sandbox, new quicksave); Backups
  (restic list, browse tree w/ base64url paths, preview, selected download, back-up-now,
  restore=PITR snapshot); Snapshots (real, tokenized 24h links, filtered create);
  Timeline (process logs CRUD + JSON export).
- **Activity dock / terminal** — real streamed jobs, click any job row to view its
  output, collapsed pill shows dot-only when idle, ⌘⏎ to run, red dot on error.
- **Home screen** — Needs-attention feed real (`/security-threats` count + severity +
  affected sites; `/update-queue` pending count when built; unassigned-site count —
  fixed to match v1's rule, `account_id` `""`/`"0"`, the string `"0"` was truthy and
  hid all 27); "all clear" row (excluded from the badge count) when nothing's open.
  Recent-activity feed real from `/activity-logs`. Security launcher tile shows the
  live open-threat count. Home jobs list = real session-dispatched jobs (see gaps).
- **Stats tab** (verified on a customer site with a live Fathom tracker) — KPI tiles,
  zero-filled pageviews chart, top pages/referrers, grouping (Daily/Monthly/Yearly →
  Fathom day/month/year; no week grouping upstream) + range presets, sharing chips,
  empty state when no tracker. **Includes a backend change**: `captaincore.php` now
  registers `GET /sites/{id}/stats/top-pages|top-referrers` (wires the previously
  dead `Site::top_pages()/top_referrers()`) — functions only, no new class, so no
  composer classmap regen needed on deploy.
- **Idle dock pill** — collapsed dock is a compact circle with a muted dot when no
  jobs run; the pulse pill with count + live tail only shows while jobs stream.
- **Terminal round** (verified live: recipe insert + `wp option get home` streamed
  from austinginder.com) — 780×520 dock; target chip above the input opens the @
  environment picker (fleet-wide multi-select — the terminal no longer requires an
  open site); cookbook popup inserts recipes; multiline auto-growing input; console
  caret only blinks while streaming; input reliably clears after a run.
- **Label facets (Sites list)** — fixed: counter only read each site's first label
  (3 of 6 types were invisible); chips now colored from label metadata (v1 semantics).
- **Accounts / Users / Access** (verified live on a multi-user customer account
  with real plan usage bars) — account detail on real data:
  users with level labels (Owner row protected), pending invites (send/copy-link/
  revoke wired), sites + domains tabs from the bundle, Plan tab with real usage bars
  and plan facts, Activity tab from account-scoped activity logs. List shows real
  invoice-due status. Not wired: transfer ownership (route exists — needs picker UI),
  admin "Access as", level editing, trusted devices (no REST surface), invite
  send/revoke not live-fired (real emails).
- **Billing** (verified live: real invoice w/ working PDF download, payment-methods
  empty state, real WC billing address) — invoices with status chips + Pay-now
  (confirm → default method), payment methods set-primary/remove, address tab.
  Not wired: add card/ACH (needs Stripe elements — buttons hidden), address edit
  (`PUT /billing/update` exists), invoice line-item detail, admin Subscriptions +
  Pending-ACH views (no design markup yet), My-Plan request-changes. Billing module
  gate (`CAPTAINCORE_CUSTOM_DOMAIN` hides billing in v1) not yet honored in v3.
- **Domains / DNS / Email** (verified live: TXT add/save/delete cycle on the real
  austinginder.com Constellix zone; forwarding + sending real on wpfreighter.com) —
  domain detail on real data across all four tabs. DNS staged editor with per-record
  commit, zone import (staged) / BIND export / activate-zone; Registrar shows real
  nameservers, contacts, lock/privacy toggles (wired, not live-toggled — registrar
  writes), auth-code fetch+copy; Email forwarding activate/list/add/delete + status
  badge; Mailgun sending records + verify + setup + live events. Domain create wired
  to `POST /domains`.
- **Label chip icons** — each Sites-list label filter now shows its mdi icon (captured
  during hydration) as an inline SVG, colored per label type.
- **Security & Site Audits** (admin; verified live: 21 critical threats, coverage 90.4%,
  real core-checksum failures, published anchor.host audits) — Vulnerabilities from
  `/security-threats` (severity/patch chips, affected-site links, notes, track/note/
  resolve, open-in-terminal preselects affected envs); Checksums from `/checksum-failures`
  + `/plugin-checksum-failures`; Coverage from `/security-coverage` (fleet %, per-type
  bars). Site Audits list + view (report_url or /html nonce→blob) + publish/cancel/
  request. Not fired live: track/resolve/publish/request (real side effects).
- **Reports** (verified live: real Maintenance-Report HTML for a customer site in the preview
  iframe) — Site/Account preview via `/report[/account-report]/preview`; send; default
  recipient prefill; scheduled-reports list/add/delete. Recipient is singular per contract.
- **Settings** (admin; verified live: all 6 tabs real) — Branding name+swatches
  (`/configurations/`, save via `PUT /configurations/global`), Providers (10 real,
  Verify), Site defaults, SSH keys (real fingerprint, delete), Cookbook (32 recipes,
  Run→terminal), Handbook (146 processes). Not built: provider wizard/import, defaults
  edit, key add flow (private-key mismatch), branding logo upload.
- **Archives** (admin; verified live: 5035 real .zip archives, 6.6 TB on B2) — rclone
  list filtered to .zip, 7-day B2 share link (`/archive/share`), store-from-URL
  (`/archive/store` + `/my-jobs/{token}` poll). No delete (no v1 route); SSE stream
  noted but poll used instead.
- **Profile** (verified live: real name/email/sessions, TFA secret fetched, UA parsing) —
  `PUT /me/profile`; TFA `/me/tfa_*` (secret shown for manual entry — no QR lib vendored);
  app password `/me/application-password[/rotate]`; sessions `GET/DELETE /sessions`.
  `core-v3.php` exposes `tfaEnabled/appPassword/sessions` on CC_BOOT. Not fired live:
  profile save, TFA activate, session revoke (real side effects).

- **UI gap-wiring round** (verified live) — Billing address **Edit** dialog
  (`PUT /billing/update`); **+ Add payment method** → WooCommerce native
  add-payment-method page (Stripe SCA) via `CC_BOOT.addPaymentUrl` (functional on
  prod; the local WC my-account 302-redirects into the portal); **+ New account**
  dialog (`POST /accounts/`); Cookbook **New/Edit recipe** editor
  (`POST|PUT|DELETE /recipes`); Handbook **View** → process HTML in an iframe dialog;
  the header **activity bell** now opens the dock (dot only while jobs run). Hid dead
  no-backend controls on real data: domain **Auto-renew** toggle (no v1 route)
  and account **Cancel plan…** (`POST /billing/cancel-plan` exists, but
  cancellation is deliberately handled out-of-band — correction 2026-08-23,
  the original "no v1 route" reason here was wrong).

- **Production-readiness round** (verified live) —
  - **Deep linking** (`router.js`): URL syncs with navigation, back/forward restores the
    screen, and cold deep links (`/account/billing`, `/account/sites/3`,
    `/account/settings`) render correctly. **Spec §8.2 deep-linking is done.**
  - **Theme/plugin filters** now work (`GET /site-filters` + `POST /filters/sites`;
    Kadence theme → 2926→32 sites).
  - **Toast/snackbar feedback** for actions (magic login "Signing in…"; jobs get a
    loading→result toast).
  - **Mini-mode jobs**: Sync/addons/etc. show the collapsed activity pill, not the full
    dock (only the terminal `run` expands it) — customers aren't dropped into the console.
  - **Command palette autofocuses** on open.
  - **Mock-flash fixes**: the terminal console/job list and the billing page no longer
    flash design sample data before hydration.
  - **Providers add/edit** (`POST|PUT|DELETE /providers`, key/value credential editor).
  - **Site defaults** expanded to recipes multi-select + default-users editor.
  - **Add payment method** via embedded **Stripe Elements** (createSource →
    `POST /billing/payment-methods`) — verified add + remove of a test card.
  - `fmtStorage` renders **TB** above 1 TB.

**All spec §7 area slices are now on real data, and §8.2 deep-linking works.** Remaining
work is cross-cutting depth (below) and the deferred per-slice items noted above.

### Gap-wiring round 2 (verified live)
- **Settings › Branding**: theme-color swatches are now native color inputs bound to
  `configurations.colors`; Save branding persists name + colors.
- **Settings › Site defaults**: email/timezone rows have a working Edit dialog
  (`PUT /defaults/global`).
- **Reports**: scheduled-report Edit dialog (interval + recipient → `PUT
  /scheduled-reports/{id}`).
- **Accounts**: Transfer ownership member-picker dialog (`PUT .../users/{uid}/level`
  `full-billing`, owner excluded, confirm) — shown when caller is owner/admin.

### Round: admin gaps + polish (2026-08-02, verified live)
- **Sidebar collapse animates** (Minn's `width/padding/opacity .25s`). The nav is
  no longer wrapped in `sc-if showRail` — it stays MOUNTED and shrinks to width 0
  (an sc-if unmounts and kills the transition), with `.cc-rail>*{min-width:216px}`
  in the helmet so rows slide out of the clip instead of squishing. `showRail`
  still computes but nothing consumes it.
- **Credentials passwords are masked** (site Overview): any row whose key matches
  /password/i renders `••••`; a Show/Hide control toggles reveal. Clicking
  anywhere on the row copies the real value. Reveal state is keyed
  `siteId|env|key` so switching sites/envs re-masks.
- **Edit plan → Next renewal is a custom HTML date picker** (2026-11-19, replaced
  the native `datetime-local`, which kept the old time down to the second on
  every new day). Trigger shows "Tue, Dec 15, 2026 · 7:00 AM"; the inline panel
  has a month grid, hour chips 5 AM–2 PM, an "Other" `type=time` field, and
  jumps (Today, 1st of next month, +interval from date). A day keeps the time
  (8 AM when empty); seconds are never shown and always stored as `:00`. The API
  stores `YYYY-MM-DD HH:MM:SS`; accounts.js `epRenewalPicker()` builds dates
  from parts (never `Date()` parsing). Clear still empties it (= inactive).
- **Delete account** (operator-only) on account detail — `DELETE /accounts/{id}`
  (v1's deleteAccount; the route also queues the CLI's background `account delete`),
  confirm → toast → drop from ACCOUNTS → route back to the list.
- **Users listing shows accounts per user.** Backend: `Users::list()` now attaches
  `account_ids` from ONE grouped pass over the AccountUser pivot (a per-user
  `accounts()` call is an N+1 across 2k users). Frontend: brand chips per row that
  `openAccount(id)`, names resolved from hydrated ACCOUNTS; also in the ctx menu.
- **Domains — forwarding add-row is gated.** The alias list + "Add forward" row
  only render once a Mailgun forwarding zone exists (`fwdActive`); before that the
  POST just 400s, so the row was a trap.
- **Domains — operator zone teardown.** Each tab gained a delete row (all three
  v1 routes already existed; only the UI was missing): DNS `DELETE /domain/{id}/
  dns-zone`, forwarding `DELETE /domain/{id}/email-forwarding`, sending
  `DELETE /domain/{id}/mailgun`. Each confirms naming the domain and reloads the
  detail. Creation stays each tab's existing Activate button.
- **Mailgun Usage chart has the Stats hover tooltip** (`mg*` mirror of stats.js's
  `chartHoverIdx/X/Y`): bucket label + sent/delivered/failed.
- **Chart tooltips SNAP TO THE COLUMN, not the cursor** (Chart.js behavior, v1
  parity). Shared `barAnchor(e, prefix, idx)` in app.js returns the
  `<prefix>Idx/X/Y` state patch from the hovered bar's own geometry —
  `offsetLeft + offsetWidth/2` and `offsetTop - 8`, relative to the
  position:relative plot area — clamped ±90px so an end bar can't push the
  bubble outside the card. Both the Stats chart and the Mailgun Usage chart use
  it; the old `onMouseMove` cursor-tracking handlers are GONE (only the
  `onMouseLeave` reset remains on the plot container). New bar charts should
  call `barAnchor` from the bar's `onMouseEnter` rather than re-deriving
  coordinates from mouse events.

### Site-detail tabs: 11 → 6 groups (2026-08-02)
Eleven tabs became six GROUPS over the same twelve leaves, driven by
`SITE_TAB_GROUPS` in app.js:

| Tab | Leaves |
|---|---|
| Overview | overview |
| Stats | stats |
| **Inventory** | plugins · themes · registry |
| Users | users |
| **History** | versions · backups · snapshots · captures |
| **Activity** | logs · timeline · scheduled |

- **Users is deliberately TOP-LEVEL, not inside Inventory** (Austin's call after
  a first pass grouped it there). Grouping pays off for tabs you skip past;
  Users is the opposite — "pick a site → Users → Login as" is a spoken
  instruction to customers, so it has to stay one click and one word. Frequency
  beats taxonomy when the two disagree.

- **`state.siteTab` still stores the LEAF**, which is also the URL segment — so
  `/account/sites/135/backups` and every `tab*` flag, lazy-load and KPI-tile jump
  keep working untouched. The tab bar highlights the leaf's GROUP
  (`siteGroupOf`); a second pill row picks the leaf. Single-leaf groups render no
  segment row (Overview/Stats don't grow a blank line).
- **Secondary pills sit on their own line** below the group tabs.
- **`goSiteTab(tab)` is the single entry point** — normalizes via `siteLeaf()`
  (which resolves `SITE_TAB_ALIASES`), syncs `addonKind` for plugins/themes, and
  fires that leaf's lazy load. Router `applyUrl`, the Overview KPI tiles, and
  `goCaptures` all call it; do NOT `setState({ siteTab })` directly or you skip
  all three.
- **Legacy `/addons` links alias to `plugins`** (`SITE_TAB_ALIASES`). The old
  in-tab Plugins/Themes toggle was REMOVED from the addons markup — the segment
  row is now the only control (`setAddP`/`setAddT`/`akp*`/`akt*` bindings still
  compute but nothing consumes them).
- `computeDetail` also derives addonKind defensively from the leaf, so a cold
  deep link to `/themes` renders themes before goSiteTab has synced state.

### v1 Scripts tab: ported (2026-08-02)
The v1 Scripts tab had four sections. Two needed no port — its **Command
Console** bar is just a terminal launcher (v3 reaches the terminal three ways
already) and its **Recipes** grid is the dock's cookbook popup. The other two
shipped: **System Tools** → the Overview Tools card (tools.js) and **Scheduled
Scripts** → Activity → Scheduled + a terminal Schedule button. There is no v3
"Scripts" tab and there should not be one.

Verified live on austinginder.com: all six tools render and every dialog opens;
a real script was scheduled from the terminal (appeared in the tab with author,
avatar and formatted run time), edited (`wp option get home` → `siteurl`,
persisted), then cancelled — the table is empty again and no rows were left in
`captaincore_scripts`. The destructive tools themselves (migrate, launch,
maintenance, deploy-defaults, reset-permissions) were NOT fired against a real
site; only their dialogs and payload construction were exercised.

### Timeline composer + share preview (2026-08-02)
- **Timeline entries are Markdown, so the composer is a TEXTAREA.** Add and edit
  were single-line `<input>`s, which couldn't author or edit the multi-line
  entries the `/captaincore-log` skill posts (headings, lists, links, code).
  Both are now auto-sizing textareas with a "Markdown · ⌘⏎" hint; ⌘⏎ submits
  via `submitTlDraft()`/`submitTlEdit()` (the dock check in the keydown handler
  runs first, so the terminal still owns ⌘⏎ while it's open). The DC runtime
  binds textarea `value` like `defaultValue`, so both are seeded and cleared
  through refs (`tlDraftRef`/`tlEditRef`) — the edit ref re-seeds on `_forUid`
  change so switching rows loads the right text. Rows also list attached files
  (the diffs the CLI logs alongside an entry) instead of ignoring them.
  **Add/edit/delete themselves already worked** — verified end to end against
  real data before touching anything.
- **Share Access lists domain NAMES.** `invite-preview` returns a full
  `domains_list`, which v1 fetches and then prints only the count of — v3
  inherited that. Both sites and domains now render as chip lists capped at 12
  with an explicit "+N more" (never a silent truncation), and the dialog got
  `max-height:82vh` + a scrolling body since the preview can now be tall.

### Edit plan: next renewal can be cleared (2026-08-16)
Empty `next_renewal` is how accounts are deactivated — `Accounts::update_plan()`
already persisted `""`, and the renewal cron / `User::subscriptions()` skip a
blank date. v1's text field could be deleted; v3's `datetime-local` picker
cannot be emptied from the keyboard. A **Clear** link now sits beside the
picker (same treatment as billing user) and remounts the input (DC binds
`value` like `defaultValue`, so a state-only write would leave the old date
on screen). An empty picker shows "none — account inactive". Cancel leaves
the stored date alone; Save writes `""`.

### Edit plan: billing user can be cleared (2026-08-03)
The picker was select-only — once a billing user was set there was no way back
to "none". Clicking the SELECTED row now toggles it off, and a **Clear** link
sits beside the "Billing user" label whenever one is set (with a "none
selected" hint when it isn't). This is a legitimate state, not a hack:
`Accounts::update_plan()` itself normalizes an empty billing user to `""`
(Accounts.php:133), `Account.php:156` reads it back as `0`, and the invoice
path guards on `empty()`. Verified end to end on account 3: pick → toggle off →
re-pick → Clear → save, persisted as the server's canonical `""`.

**Backend fix that came with it:** `Account::calculate_usage()` fataled on any
plan that exists but predates the `usage` key — the old guard only caught a
wholly EMPTY plan, so `$account->plan->usage->storage = …` threw and took the
entire account detail page down (500 on `GET /accounts/{id}`). One account of
4,119 was affected (account 3, the local test account), which is why this went
unnoticed. `usage` is now initialized whenever it's missing or not an object.

### Accounts card: customer/billing contacts + assignment (2026-08-07)
v1's Edit-Site dialog handled account assignment with icon toggles (person =
`customer_id`, $ = `account_id` — account_id MEANS BILLING). v3 decomposes it
into the Overview "Shared with" card, retitled **Accounts** ("access &
contacts"):

- **Role chips per row** — labeled "Customer" (brand-soft) and "Billing"
  (ok-soft) instead of v1's tooltip-only icons; a row can wear both. Sample /
  pending-invite rows keep the old single level chip.
- **Row menu** (right-click or ⋯, operator-only): Set as customer contact ·
  Set as billing contact · Open account · Remove from site. The current
  customer/billing account can't be removed — reassign the role first (v1's
  mandatory-toggle invariant). Remove confirms.
- **Assign… button** (operator, beside Share) → searchable picker dialog
  (`asg*` bindings in site-detail.js `computeAssignAccount`, spread GUARDED in
  computeDetail) listing hydrated ACCOUNTS minus already-assigned.
- **Help & shortcuts dialog** (topbar `?` between terminal and theme; ⌘K "Help &
  shortcuts"; `helpOpen` in closeAllDialogs so Esc peels it): the Minn "About" primer
  adapted — palette, terminal, right-click surfaces, shortcut table, version from
  `CC_BOOT.version` (new boot key, CAPTAINCORE_VERSION). Palette ranking change rode
  along: once a query is typed, matching COMMANDS list before sites/domains — with the
  8-row cap, a fleet holding eight "help…" domains buried the command entirely.
- **Job row context menu + per-line copy** (dock job strip, all roles): right-click a real
  job → `Copy output` (full stream via `jobOutputText()`, `Finished.` sentinel dropped;
  v1's copyJobStream) plus `Cancel job` while running. Console lines carry a hover-revealed
  `⧉` (`.cc-ln-cp`) that copies that one line (v1's per-line copy). Verified live with an
  injected job: menu entries, clipboard contents, Cancel disappears once finished.
- **Immediate commit per action** (DNS-per-record pattern): each action PUTs
  the NEW SCOPED ROUTE `PUT /sites/{id}/accounts` `{customer_id, account_id,
  shared_with}` — `captaincore_site_accounts_update_func` in captaincore.php
  (admin-gated; plain function, no classmap regen). It updates the two Sites
  columns, dedups customer/billing out of the pivot, syncs via
  `Site::assign_accounts` (which logs shared/unshared + recalcs pivot-account
  totals), logs 'updated', and recalcs totals on the previous + new billing
  accounts. **Never reuse `PUT /sites/update` from a scoped UI** — its payload
  round-trips environments and DELETES any environment it doesn't carry
  (Site.php update()), and it chains a full CLI update job.
- Response returns refreshed `site` + `shared_with`; the client patches
  `_detail` in place (no full reload). Toast loading→success per action.

Verified live headless on a customer site with three assigned accounts: chips
render for the baseline (distinct billing + customer + plain-shared rows);
moved customer then billing onto the shared account (dual-chip row); assigned
a fourth account via the picker; removed it (confirm); restored baseline. DB
checked after each phase (Sites columns + AccountSite pivot exactly restored)
and the activity log carries the full shared/unshared/updated trail.
Unauthenticated PUT → 401.

### Archived server logs: phase 1 browser (2026-08-07)
The Logs leaf (Activity → Logs) gained a **Live / Archive** segmented toggle.
Archive view exposes the long-term B2 log retention (the CLI server's daily
`captaincore logs archive` cron) through the two EXISTING site-scoped routes —
no backend changes:

- `GET /site/{id}/{env}/logs-archive` → `[{name, type: access|error, date,
  epoch, size}]` (CLI `logs archive-list` over rclone lsjson, newest first)
- `GET /site/{id}/{env}/logs-archive/download?file=…` → `{link, expires_at,
  expires_in}` signed B2 URL (rclone link, 24h)

UI (`computeLogsArchive` + `loadLogsArchive`/`downloadArchivedLog` in
site-detail.js; mode toggle bindings in app.js computeDetail): range presets
(7/30/90 days/All, default 30) + All/Access/Error pills, rows grouped by
month (weekday-date · type chip · mono filename · size · Download), count
line overrides `logMeta` ("80 files · 12.4 MB") via a spread placed AFTER the
base logMeta. All filtering is client-side over the one list call (~2
files/day). Download = toast → signed link → window.open. List cached per env
on `_detail.la`; env switch reloads when the tab+mode are active; `openSite`
resets to Live. Empty state distinguishes "no archives yet" (a fresh env, or
staging before the 2026-08 cron) from "filters match nothing".

**Local-dev gotcha:** the local CLI config's `rclone_backup` points at the
DEV bucket path, so archive lists are legitimately EMPTY locally — the CLI
appends `/<captainID>` in fleet mode, so the production layout `Sites/1/…` =
system `…/Sites` + captain 1. Verified live by temporarily pointing the local
config at the production path (restored after): 30d/90d counts, Error filter,
month grouping, real signed-link download (HTTP 200 from B2, correct object),
and the staging empty state — no page errors.

**Phase 2 — in-browser viewer (2026-08-07, same day):** clicking a row (or
its View link) swaps the list for an inline viewer — ← Archive back link,
mono filename, line count ("last 1,000 of N lines" when truncated), Download,
and the same line-number + `logSegments` highlighting as the Live view.
**CORS check came back negative** — a signed-link GET returns no
`Access-Control-Allow-Origin`, so the client-side `DecompressionStream` plan
was dropped for the fallback, minus the CLI command: NEW Manager route
`GET /site/{id}/{env}/logs-archive/view?file=…[&lines=N]`
(`captaincore_site_logs_archive_view_func`, plain function — no classmap
regen) resolves the signed link via the existing CLI `archive-get`, then
`wp_remote_get`s and `gzdecode`s it SERVER-SIDE and returns
`{file, total, truncated, content}` capped at the last 1000 lines (max 5000).
Same filename validation + site-scoped permission as the download route; no
bucket or CLI changes. Client: `viewArchivedLog` caches per env+file on
`_detail.la[env].content`; row Download stops propagation (the row itself
opens the viewer); `laView` clears on env switch and `openSite`. Verified
live (same config-flip method, restored after): 382-line error log rendered
highlighted, back-to-list, instant cached reopen, viewer-header download,
no page errors.

### Edit site: identity + environment connection (2026-08-07)
The last two thirds of v1's Edit-Site dialog (the first third — account
assignment — became the Accounts card). Both operator-only, both on scoped
routes, because **v1's `PUT /sites/update` DELETES any environment missing
from its payload** (Site.php update()) — a partial payload from a scoped UI
would destroy environments, so it must never be called from v3.

New routes (plain functions in captaincore.php, admin-gated, no classmap regen):
- `PUT /sites/{id}/identity` `{name, provider, key}` — writes name/provider +
  `details.key` (SSH override; `''` clears to the primary key), ActivityLog,
  returns the refreshed site. Does NOT touch environments or accounts.
- `PUT /sites/{id}/environments/{environment_id}` — **whitelisted partial**
  update (address/home_directory/username/password/protocol/port/database_*).
  Only keys present in the payload are written; passwords bypass
  sanitize_text_field (it mangles legitimate characters), protocol is enum-
  checked, port is digits-only.
- `DELETE /sites/{id}/environments/{environment_id}` — removes ONE environment
  record. **Production is refused (400)**, and both env routes 404 unless the
  environment_id belongs to that site (verified: a cross-site id is rejected).

UI (`computeEditSite`/`computeEnvEdit` in site-detail.js): a pencil button in
the site-detail header opens **Edit site** (domain input, provider segmented
pills, SSH-key pick list lazy-loaded once from `GET /keys/`); the Overview
Credentials card header gained an **Edit** link opening **Edit
&lt;env&gt; connection** (address, home dir, username, password, protocol
pills, port). Saving an environment fires `realSync` afterward so the CLI
validates the new connection (v1 kicked `update` the same way). Staging-only:
**Preload from Production** (v1's preloadStagingEnvironment — kinsta-cloud
address prefix, username suffix vs. kinsta password copy; mutates the draft
then remounts the dialog because the DC runtime binds input value like
defaultValue) and **Delete environment…** (confirm, then reload).

**BINDING COLLISION (bit this round, cost a debug cycle):** tools.js already
returns `esOpen` for the scheduled-script edit dialog. Naming the new dialog's
bindings `es*` mounted BOTH dialogs at once (the later spread won). Renamed to
`eds*`; `ee*` for the environment dialog was clear. Grep every new binding
prefix against the other mixins before using it — see the render-time mixin
guard note above.

Verified live: dialog seeds real values (name/provider chip/SSH key ✓);
renamed a site and renamed it back (header + FLEET row followed both times);
env dialog seeded address/home/user/port, changed a port and confirmed the
write in the DB, then restored it; staging dialog showed both staging-only
controls, Preload copied production's address/user/port into the draft, and
Cancel left the DB untouched. Production dialog correctly hides both. Guards
re-checked as admin: production delete → 400, cross-site env id → 404,
unauthenticated PUT → 401. Activity log carries both new entry types.

### Still-dead controls (need bigger UI or a missing backend)
- **Branding**: logo upload (drop-zone), DNS-copy-labels edit.
- **Site detail**: "Delete site…". (Edit site + per-environment connection
  editing are DONE — see the Edit-site section above.)
- **Domains**: none. ("View all logs →" became the Email log viewer on
  2026-11-11; deploy-to-site and suppressions are DONE, see the Sending-tab
  parity section below.)
- Gated-off-on-real: "Access as" (User Switching plugin — no per-user REST route),
  provider Import wizard, archive Delete (no v1 route).

### Cross-cutting / smaller
- **Sites list gaps** — theme/plugin filter facets and per-site update counts need
  `POST /filters/sites` + `/filters/{name}/versions|statuses` and the update-queue.
  Bulk selection + `/sites/bulk-tools`. The 4 site-create flows (Request, Kinsta
  new/clone, Connect import wizard, Manual). "Select all in filter."
- **Addons** — per-item "update available" badge + per-row Update (needs update-queue);
  whole-site update. (Add dialog is DONE — see addons.js above.)
- **Realtime depth** — the design has a single dock; v1 also has **archive SSE**
  (`/my-jobs/{token}/stream`) and a **fleet process monitor** (`running listen` WS).
  Not yet built. Also: WS **reconnect + reload-resume** (jobs are lost on refresh
  today; v1 also lacks reconnect). (The bulk-progress dashboard is DONE — processes.js.)
- **Deep-linking** — routes are in-memory `state.route`; the design does not yet use the
  History API. Spec §8.2 wants every view/tab/filter URL-addressable with back/forward.
  Current `Router.php` rewrite already supports `/account/<route>` paths.
- **Permissions** — no central `can(action, ctx)` yet (spec §8.1). Role gating is via
  `dcRole` operator/customer only. Customer-role screens largely unexercised.

### v1 API contract gaps (found wiring the home screen)
- **Domain expirations aren't exposed.** `Domains::list()` projects only
  `domain_id, remote_id, provider_id, name, status, price` — no expiry field anywhere
  in the v1 REST surface (the v2 SPA references `domain.expiration_date` but it never
  arrives). The design's "domain expires in N days" attention row needs a backend
  change first.
- **`GET /process-logs` is unpaginated** — returns the whole table (~12 MB locally).
  Unusable for a home jobs backfill; the home jobs list stays session-only until the
  endpoint grows `page`/`per_page` (or the home screen uses `GET /progress/` for live
  fleet jobs — see Realtime depth).
- **Customer-role attention is minimal.** The admin-gated signals 403 for customers,
  so they get real activity plus an "all clear"/site-count row. The design's customer
  mock (invoice due, report ready) belongs to the Billing and Reports slices.
- **Domains slice leftovers.** Not wired: forwarding
  logs pager, domain→account assignment (admin `PUT /domains/{id}/account`),
  update-site-link. Domain detail now links the owning account (v1's
  Shared With cards). Wired but not live-toggled
  (registrar writes on real domains): lock/privacy toggles, contacts save,
  nameservers save. Domains list still can't show account or expiry columns
  (list payload carries neither). Domain delete + per-tab zone teardown
  are DONE — see the domain-delete section below.
- **Stats tab leftovers.** The "Performance monitor" card is design-only (no v1
  endpoint exists — needs a backend before it can be real). Multi-tracker sites
  (v1 shows a tracker autocomplete when `fathom_analytics.length > 1`) always use
  the first tracker in v3. `/sites/{id}/environments` can take ~8s on the local DB —
  the Stats tab defers its first load until envs arrive (hook in `loadSiteDetail`).

### Known nits
- `/sites` list records carry no theme/plugin/update data, so those Sites-list filters
  render empty until wired to `/filters/sites`.
- Terminal: v1's extras not yet ported — save-input-as-recipe and fullscreen mode.
  Fleet envs without a cached `environment_id` (stale sync) don't appear in the @ picker.

### 2026-07-16 evening round
- **Renamed `templates/cove-v3` → `templates/core-v3`** (and the shell to
  `core-v3.php`; Router branch updated). "Cove" was a typo for "Core".
- **Add plugin/theme dialog** (addons.js — see wiring above). Verified live on
  austinginder.com: hello-dolly installed from wp.org search → job streamed →
  chained sync → row appeared in the real addons list → dialog showed
  Installed/Uninstall → uninstalled → row gone. Envato tab lists real purchases;
  Envato install not live-fired (real signed download). `cove-v3.php` gained
  `uploadUrl` on CC_BOOT.
- **Mock-data flash removed globally.** All 34 design sample class fields
  (FLEET, DOMAINS, THREATS, INVOICES, …) initialize EMPTY when `window.CC_BOOT`
  exists (class-field ternary — samples remain for the DC editor preview); the
  inline home mocks (launcher counts, attention, activity, pinned, statsLine,
  palette, state.jobs seed) are gated the same way ('…'/'Loading fleet…' until
  hydration). `computeDetail/computeAccount/computeDomain` grew empty-fleet stub
  fallbacks (the `|| FLEET[0]` mock-fallback pattern now ends in a blank stub);
  `PREVIEWS.default` needed a `|| []` (was the one render crash). Route sweep
  (all 10 routes + cold site deep link) clean.

### 2026-07-16 late round — site-detail gap fixes (verified live)
- **Domains card**: "Configure →" routes to Domains; each listed domain opens its
  domain detail (`/sites/{id}/details` domains carry `domain_id`).
- **Shared with**: now real — rows from the detail bundle's `shared_with`
  (Owner chip = `site.customer_id`); the Share button opens a v1-parity
  **Share Access dialog** (`GET /sites/{id}/invite-preview` → account/sites/
  domains preview box, `POST /sites/{id}/invite`). Fixes the old mock doShare
  that faked a `grant-access` job in the dock. Gotcha found: the dialog's send
  binding was first named `sendInvite`, which the Accounts slice also returns —
  later spread in renderVals silently overrode it (no-op button). Renamed
  `shareSend`. **Watch for binding-name collisions across compute slices.**
- **Open phpMyAdmin**: `GET /sites/{id}/{env}/phpmyadmin` → signed URL popup
  (Kinsta mysqleditor verified live on 2912). Shown only for kinsta/rocketdotnet.
  Note: a site with empty `provider_site_id` in the local DB 400s (`not_kinsta_site`)
  — data staleness, same in v1 (site 135 locally).
- **Deploy confirm dialog**: push/pull staging no longer fires immediately —
  the Actions-card buttons set `deployConfirm: 'up'|'down'` and open a styled
  confirm dialog (`computeDeployConfirm` slice in site-detail.js, markup next
  to the delete-user dialog in app.html). Confirm button is `var(--bad)` red
  whenever a production env would be overwritten; warning text names source and
  target as "env on site". Escape + backdrop + Cancel all close it; `depGo`
  runs the old realPush/runJob path. Verified live headless on a customer site
  (both directions, open/cancel/Escape).
- **Edit plan dialog** (v1 parity, core.php `modifyPlan`/`updatePlan`): the
  account Plan tab gains an operator-only **Edit plan** button (customer keeps
  Request changes). `computeEditPlan` slice in accounts.js, `ep*` bindings;
  draft plan lives on `this._ep` (instance, mutated in place + `setState({})`),
  hosting plans lazy-fetched once from `GET /configurations/` + synthetic
  "Custom" entry (cached on `this._epPlans`). Plan/interval/billing-mode as
  chip rows (STATUS rule: no absolute dropdowns in dialogs), billing user as
  in-flow pick list, autopay/auto-switch toggles, limits row renders one of
  three variants (per_site price-only / Custom editable / fixed read-only),
  editable addons/credits/charges lists (required addons locked + stripped
  from the payload, v1 convention), additional emails. Interval change
  recalculates price from the base plan (base price ÷ base interval × new).
  Save = `PUT /accounts/{id}/plan {plan}` (admin-gated) with auto_pay/
  auto_switch serialized to 'true'/'false' strings (v1 consumers compare
  strings) → toast + account reload. Verified live headless end-to-end on
  account 3 (chips, Custom variant, addon row, save persisted + Plan tab
  updated; test data restored after).
- **Push to another site** (v1 parity, `showPushToOtherDialog`): Actions-card
  "Push to another site…" opens a target-picker dialog (`computePushToOther`
  slice, `pto*` bindings/state). Targets from
  `GET /sites/{id}/environments/{envId}/push-targets` (source = currently
  selected env; provider- and permission-filtered, Kinsta-only; includes the
  source site's own other env). Search filters name+home_url client-side,
  rows capped at 100. Picking a target sets `deployConfirm: 'other'` and
  reuses the same confirm dialog; `depGo` posts the same
  `/sites/environments/push` via new `realPushTo(real, srcEnvId, tgtEnvId,
  label)` (realPush is now a thin wrapper over it) with the usual provider-op
  dock tracking. Sample mode demos targets from FLEET. Gotcha: the target list
  is big (~3.4k envs locally) — first load takes several seconds; the dialog
  shows a loading line until then. Verified live headless: picker → search for
  a target site → confirm (red button, correct from/to sentence) → cancel.
- **Deploy tracking**: push/pull now stays a live dock job. Backend:
  `app/ProviderAction.php` never handled `push_environment` actions (they sat
  "started" forever, v1 included) — added it to `check()`'s Kinsta operations
  poll and gave `run()` a completion handler (done + ActivityLog 'deployed').
  Frontend: `trackProviderOp` polls `/provider-actions/check` every 10s
  (operator-only — role_check gates it), runs "waiting" follow-ups
  (v1 runProviderActions), finishes the job when the action leaves the active
  list, then reloads the site detail. Verified live on 2912: pull
  production→staging tracked ~3.5 min to "Deploy complete".
- `89e4ed8` NEW: initial core-v3 template behind ?ui=v3
- `d954536` IMPROVE: fork into maintainable source (templates/core-v3/)
- `941ff15` NEW: site detail on real data + live terminal streaming
- `914e10d` NEW: Version & Recovery slice on real data
- `f7a8f2a` IMPROVE: activity dock — selectable job history, ⌘⏎, collapsed pill
- `dbc7662` NEW: home screen on real data — attention + activity feeds
- `bb320e9` IMPROVE: idle dock pill — compact dot-only circle
- `14059da` NEW: Stats tab on real Fathom data + top-pages/referrers routes
- `6fdf9fe` NEW: terminal round — multi-target picker, cookbook, multiline input
- `4aa3402` NEW: Domains/DNS/Email slice on real data
- `7113104` FIX: label facets — count all labels, v1 colors
- `622de8a` NEW: Accounts/Users/Access slice on real data
- `630a5ad` NEW: Billing slice on real data
- `8bdf506` IMPROVE: label chips — per-type SVG icons
- `b92fe69` NEW: Security & Site Audits slice on real data
- `df2f0d5` NEW: Reports slice on real data
- `9e52191` NEW: Settings slice on real data
- `23e5938` NEW: Archives slice on real data
- `495355f` NEW: Profile slice on real data
- `19bd60c` IMPROVE: trim table columns (Sites Theme, Domains Expires/Auto-renew)
- `f96279f` NEW: wire up UI gaps — billing edit, payment methods, new account, recipes
- `26a66f4` NEW: Settings — editable brand colors + site-defaults dialog
- `ecb2246` NEW: Reports schedule edit + account transfer ownership

### 2026-07-16 polish round
- **Logs tab**: horizontal chip strip → vertical file list (232px left rail,
  selected row gets brand accent + soft bg; full name in tooltip), log content
  fills the right column.
- **Timeline**: dropped the initials avatar per row (author name column stays).
- **Ghost-dialog fix**: first click on Versions/Backups flashed the quicksave/
  browse dialog — the loading-placeholder rows carry hash/id '' which matched
  the initial `qsDialog: ''` / `bkDialog: ''` state. Dialog gates now require a
  non-empty selection (`s.qsDialog ? find(...) : null`). Pattern to keep:
  never let placeholder rows share the "closed" sentinel value.
- **Logs highlighting + line numbers**: `logSegments()` in site-detail.js — a
  dependency-free tokenizer (one alternation regex: timestamps, access-log
  dates, error/warn/notice severities, quoted strings, IPs, paths) rendered as
  nested sc-for spans; dim right-aligned line-number gutter (placeholder rows
  flagged `ph` and left unnumbered).
- **Timeline markdown**: rows render the server-side Parsedown HTML
  (`description`; same data v1 trusts with v-html) through a `ref`-injected
  innerHTML span (`.cc-md` styles in the head) — the DC runtime has no raw-HTML
  binding, so the ref is the escape hatch. `description_raw` stays the edit
  source; rows without HTML fall back to escaped text.
- **Visual refresh (minimal round)**: new `--canvas` token — the page/app-shell
  background is now a faintly brand-tinted gray (light `oklch(0.972 0.006 245)`,
  dark `oklch(0.165 0.016 240)`) while cards stay `--paper`, giving real
  figure/ground separation ("too white" fix). New `--acc-sites/domains/security/
  billing/terminal/reports` accent tokens (dark variants brightened); home
  launcher tiles color their icon chips per section via `l.acc` →
  `chipBg/chipFg`. Mockup comparison page that drove the decision:
  scratchpad `ui-mockups.html` (Current / Minimal / Full variants — hero band,
  nautical illustrations, and table warmth from "Full" were deliberately NOT
  applied; revisit later if wanted).
- **Polish round (home)**: launcher grid minmax 210→200px so all five tiles fit
  one row at the 1160px content width (no more orphaned Terminal tile);
  skeleton shimmer (`.cc-skel` + `homeSkel` flag) replaces '…'/blank while
  hydrating — greeting stats, tile metas, attention, activity, pinned all get
  placeholder rows; new **Fleet at a glance** card fills the right column
  (client-side from hydrate-time `_fleetTotals`: dominant-core share, provider
  mix, total visits/wk, total storage — no new endpoint);
  `font-variant-numeric:tabular-nums` on body. Hero band idea rejected.
- **Iconography + customer-safe dock**: site-overview KPI tiles (visits/backups/
  versions/timeline) and the Actions card (push/pull/phpMyAdmin/delete) gained
  inline stroke SVGs matching the nav icon style; the idle corner pill is now an
  "Activity" button with a pulse icon (was an ambiguous dot). The dock's console
  prompt/target picker/cookbook/⌃` hint are wrapped in `termShow` (operator
  only) — customers get the same dock as a plain activity feed with friendly
  idle copy, so background jobs stay visible without a scary terminal.
- **Mailgun usage panel (Sending tab)**: new `GET /domain/{id}/mailgun/usage?period=day|month|year`
  (`captaincore_mailgun_usage()` in `captaincore.php`, normalizing Mailgun's
  `v3/{zone}/stats/total`; 10-minute transient). The Sending tab gained a **Usage**
  card above Recent events — Daily/Monthly/Yearly pills, Sent/Delivered/Failed/
  delivery-rate stat tiles, and a token-styled CSS bar strip (no chart library in
  v3). Mailgun resolves to hour/day/month with 24 months of retention, so "yearly"
  is rolled up from monthly buckets server-side; the earliest yearly bucket is a
  partial year. Bar labels render every ~6th bucket with `overflow:visible` so a
  label wider than its 1/30 slot spills into the blank neighbors instead of clipping.
  Parity note: v1 (`core.php`) got the same feature as a "View Usage" dialog with a
  Chart.js bar chart plus a per-bucket table.
- **Sending-tab parity (setup gate, suppressions, deploy-to)**: before a domain has
  a Mailgun zone (`details.mailgun_id` absent), the Sending tab now shows ONLY the
  intro line + "Set up mg.{domain}" banner — the DNS verification / Usage / Recent
  events cards are wrapped in a new `mgActive` `sc-if` (previously they rendered
  empty). Once active, two header buttons replace the old dead "Deploy to site
  (SMTP)" stub: **Suppressions** opens a dialog with Bounces / Unsubscribes /
  Complaints / Allowlist pills over the existing v1 routes
  (`GET|DELETE /domain/{id}/mailgun/suppressions/{type}` — delete passes
  `?address=`, allowlist rows key on `value`/`createdAt` instead of
  `address`/`created_at`); **Deploy to…** opens a two-step dialog — filterable
  `connected_sites` list (from the `/domain/{id}` payload) → send-from-name prompt
  → `POST /domain/{id}/mailgun/deploy` `{site_id, environment, from_name}` (the v1
  handler ignores the `domain` field core.php sends, so v3 omits it). Verified live
  on both states: a no-Mailgun domain collapses to the setup banner; an active zone
  shows the buttons, tab switching, empty-state copy, and the step-2 prompt.
- **Inventory row delete (plugins + themes)**: the addon row context menu gained a
  danger-styled "Delete…" after Copy slug (`realDeleteAddon` in site-detail.js).
  Confirms naming the slug/site/env, then dispatches `wp {plugin|theme} delete
  --skip-themes --skip-plugins` through the same `POST /run/code` job pipeline as
  toggle/install — an active plugin chains `wp plugin deactivate … && …` first, and
  the ACTIVE THEME is refused with a toast (WP-CLI can't delete it). Optimistic row
  removal + `realSync` on finish restores truth if the remote delete failed. Demo
  mode runs the usual simulated job. Verified live: menu entry renders red, the
  confirm carries the real wording, cancel leaves the row (actual deletion not
  exercised against a customer site — same dispatch path as the proven actions).
- **Must-use plugins are no longer toggleable, and the Add dialog delete got
  guards.** fetch-site-data reports mu-plugins/drop-ins with `status:
  "must-use"`/`"dropin"`; the old `active: status === 'active'` collapsed them
  into "inactive", rendering a dead Activate button (wp plugin activate/
  deactivate/delete can't touch them). `realAddonSrc` now carries `mu`/`muLabel`
  (and treats `active-network` as active); mu rows render a dimmed dot + a
  static "Must-use"/"Drop-in" chip instead of the toggle, and their context
  menu is Copy slug only. The Add dialog's wp.org "Uninstall" link (which fired
  with NO confirm) is now "Delete" with the same confirm + guards as the row
  delete: hidden for mu slugs, refused for the active theme, active plugins
  deactivate first. Verified live: 4 mu rows render chips, mu context menu has
  only Copy slug, dialog Delete confirms and cancel is a no-op.
- **File manager (Inventory → Files leaf)**: read-only browser over the
  environment's home directory. New Manager route `GET
  /environment/{id}/files?path=&action=list|view` (permission via env→site
  ownership) dispatches `ssh <target> --script=file-manager` through the CLI
  server's SYNCHRONOUS `/run` (the plugin-diff pattern) — no job dock involved.
  The path travels base64-encoded; the new CLI remote-script (`lib/remote-scripts/
  file-manager`, bash + a PHP payload piped `echo | php` so it can't eat the ssh
  stdin the script itself arrives on) resolves every request through `realpath`
  and refuses anything that lands outside the home dir — traversal AND symlink
  escapes — so the lock is enforced on the site, not in the UI. Output protocol:
  the JSON rides base64-encoded in SHORT WRAPPED LINES between CC_FM_BEGIN /
  CC_FM_END markers (MOTD noise outside the markers is ignored). Short lines
  are load-bearing, not cosmetic: the dispatch server's runCommand reads child
  output with a default bufio.Scanner (64 KB/line cap) — one long JSON line
  (a >64 KB file view, a huge directory) kills the scanner, the pipe stops
  draining, ssh blocks, and the request hangs to the 120 s curl timeout (hit
  live on a 261 KB file view). server.go also got an s.Buffer bump to 8 MB as
  defense-in-depth, but that only takes effect on the next CLI server rebuild.
  Listing sort is numeric-aware (`localeCompare` with `{ numeric: true }`) so
  numbered directories order 1, 2 … 10, 11 instead of lexically.
- **Mobile pass (≤760px)**: the layout is inline-styled, so responsiveness
  lives in one media block in app.html plus a handful of structural classes:
  `cc-page` (page wrappers, tighter padding), `cc-cols` (side-by-side content
  grids stack to one column — home, site overview, captures split, security/
  archives), `cc-tbl` (sites/users/domains/accounts tables scroll sideways
  with a 680px floor instead of crushing columns), `cc-tabs` (pill bars
  scroll instead of clipping), `cc-stack-sm` (attach-form textareas stack),
  `cc-plf-body`/`cc-plf-side` (code-diff dialog stacks its file sidebar).
  The rail becomes a fixed overlay drawer: phones boot with it closed
  (`isMobile()` in app.js), picking a nav destination closes it, a `.cc-
  backdrop` scrim behind it is the tap-to-close affordance (the overlay
  covers the topbar toggle, so the scrim is load-bearing, found via mobile-
  emulation Playwright), a phone toggle doesn't overwrite the desktop
  localStorage preference, and the collapsed rail carries `pointer-events:
  none` — mobile Chromium's compositor still hit-tests the zero-width
  opacity-0 fixed layer and swallowed taps on the topbar toggle without it.
  `cc-shell` upgrades 100vh→100dvh under @supports. Desktop is pixel-
  unchanged (verified 1440px before/after).
- **Activity group defaults to Timeline**: the Activity tab's leaves are
  ordered Timeline → Logs → Scheduled (a group click lands on `leaves[0]`).
  Timeline renders from already-loaded data; Logs needs a slow ssh fetch, so
  defaulting there felt broken.
- **Timeline file-diff chips + code-diff dialog**: attachment chips now show
  `+N −N` stats and open a code-diff dialog (file sidebar with per-file stats,
  hunk rendering with line numbers and red/green rows, stats footer — the
  core.php pld dialog re-done in v3 style). Hunks come from the stored
  process_log_file rows (`/captaincore-log` contract); the timeline REST
  already shipped them.
- **Timeline attach-a-diff form**: the composer and the row editor both carry
  "+ Attach file diff" — path + original + updated content, hunks computed
  client-side (`tlComputeHunks`: LCS on the trimmed middle, 2 context lines,
  whole-block fallback for very large inputs). Attachments are removable in
  the row editor; saves ride the existing process-logs REST (create accepts
  `files`, update replaces the set). Server fix that ships with this:
  `ProcessLog::assign_files` now accepts the read shape's `file_path` as well
  as `path` — before that, ANY edit round-trip (v1's edit dialog included)
  silently wiped the entry's attachments because the GET shape came back
  without `path`.
- **File manager image preview**: viewing an image (png/jpg/gif/webp/svg/ico/
  bmp/avif by extension) renders it inline in the view dialog instead of
  "Binary file — no preview". The remote script returns the WHOLE file for
  images (a truncated image is corrupt) with an `image` mime field, up to a
  hard 8 MB cap — larger falls back to the binary answer and the UI says
  "Image too large to preview". Rendered as `<img src="data:…">` (the backup-
  browser precedent): a data-URI image, SVG included, can't execute scripts,
  so a hostile file on a managed site stays inert. Server keeps `binary: true`
  on image responses so an older cached frontend degrades to no-preview rather
  than dumping bytes as text. Needs the CLI repo's `file-manager` remote
  script pulled on the core server (script-only — no rebuild).
- **File manager stale-while-revalidate cache**: every listing and file view is
  cached for the session (`_fmCache`/`_fmViewCache`, keyed environment_id +
  path). Navigating to a cached path renders instantly with a quiet
  "Refreshing…" note while the ssh roundtrip re-fetches in the background and
  swaps in changes; Refresh forces the same cycle. A background refresh that
  errors from the server (path deleted) REPLACES the stale listing with the
  error; a network-level failure keeps the cached copy silently. Responses that
  land after the user navigated away still update the cache. Measured live:
  cold subdir 3.3 s → warm 0.04 s; warm file reopen 0.04 s.
- **File VIEWS are audit-logged** (`ActivityLog`: action `viewed`, entity_type
  `file`, entity_id = site_id, path + environment in context, account-scoped) —
  the home dir holds wp-config.php/.env/backups, so contents reaching a browser
  gets a row, same precedent as "Retrieved auth code". Logged only on a
  SUCCESSFUL view (permission + parse + no remote error). Listings are
  deliberately unlogged (navigation + SWR background refreshes = noise), and
  duplicate rows from the view cache's background refresh are accepted by
  design — each row is a real server-side read. Renders on the Activity page
  with no UI changes.
- **File manager right-click menu + file delete**: every row now has a context
  menu (`openCtxMenu`, the Minn pattern used across the app) — files get View
  file / Copy path / Delete…, folders get Open folder / Copy path (NO delete).
  Delete is a new remote-script action (`--action=delete`) + Manager route
  (HTTP DELETE on the same `/environment/{id}/files`, `path` required). The
  script deletes the LITERAL path (not realpath — you never want to unlink a
  symlink's target), checks containment on the parent dir, and refuses
  directories AND symlinks; the UI also hides Delete on symlinked files so the
  two agree. `deleteFmFile` confirms, calls DELETE, then optimistically drops
  the row from the live list + `_fmCache` + evicts the `_fmViewCache` entry
  before a truth re-fetch. Deletes are audit-logged (`deleted`/`file`, same
  shape as views). Verified live end-to-end: menu contents differ file vs
  folder, directory delete refused server-side, a scratch file deleted through
  the menu (confirm → row vanished) with an audit row written.
- **Activity rows show actor + type + gravatar**: `ActivityLog::fetch()` now
  adds `avatar_url` (`get_avatar_url` with an `identicon` default so every
  actor renders something; 'System'/user_id 0 rows get ''). `activityRow()` in
  home.js is the shared mapper for both the Home "Recent activity" card and the
  full Activity page — each row carries `user`, a `type` chip label
  (entity_type → DNS/Site/Domain/Account/Deploy/Email/File/Security, else
  title-cased), and an avatar with a 3-way precedence: gravatar img → system
  gear icon (automated/user_id-0 rows) → initials circle. Verified live:
  gravatars + FILE/SITE chips on both surfaces, 24 system-gear rows rendered.
- **Activity page pagination + deep link**: the page was hard-capped at
  per_page=100 with no controls. `loadActivityPage(page)` now pages through the
  server's existing `total`/`pages` (100/page), with a "1–100 of 401" range +
  Newer/Older controls (disabled at the ends / while a page is in flight) and
  the header count switched from the visible-row count to the true total.
  Deep-linking was ALSO broken: `activity` was missing from the router's
  ROUTE_SEG/SEG_ROUTE maps, so `/account/activity` fell through to home and the
  URL never updated when opening the page. Added both map entries (server-side
  is already a `/account/*` catch-all, no rewrite change). Verified live: direct
  load of `/account/activity/` renders the paginated log, "View all →" from
  home now pushes `/account/activity`, and Older advances to "101–200 of 401". UI (`files.js`): breadcrumb + dirs-first listing (name/size/modified,
  symlink chip, `..` row), click a file → viewer dialog (512 KB cap, binary
  detection, TextDecoder for UTF-8). Listing state on `this._fm` keyed by
  environment_id so env switches self-heal via the render-time lazy loader.
  Verified live end-to-end on a Freighter tenant: root listing, subdir
  navigation, file preview; traversal (`../../etc`) refused remotely. NOTE: the
  CLI half ships from the captaincore repo — the remote script must be pulled on
  the core server for prod to work.

### New-site dialog: Kinsta path round (2026-08-11)
- **Default path is `kinsta`, labeled "New", listed FIRST** (was Request /
  "New on Kinsta" second).
- **Datacenter is a searchable autocomplete** over v1's full 26-region list
  (`NS_DATACENTERS` at the top of app.js, copied from core.php `datacenters`;
  default `Ashburn (US East)` = v1's `us-ashburn-1`). State holds the TITLE;
  map back to the region value via NS_DATACENTERS when the create call gets
  wired for real.
- **Dialog dropdowns de-landlocked — third pattern, ANCHORED FIXED OVERLAY**
  (`ddToggleAt(key, e)` in app.js): the panel is `position:fixed` at the
  toggle's `getBoundingClientRect()` (state `ddRect` → `ddRectTop/Left/Width`
  bindings), z-index 80 over the dialog's 70, catcher at 79. Why: absolute
  panels clip against the scrolling dialog body (the users-dialog trap), and
  in-flow panels (first fix attempt) push the form down — Austin wanted the
  dropdown to overlay without shifting content AND overflow the dialog edge.
  Fixed-anchored gives both; top is clamped to viewport-200px. Applied to all
  three ns dropdowns (Datacenter, Clone-from, Request-path Account). New
  dialog dropdowns should use `ddToggleAt` + the shared `ddRect*` bindings.
- **v1 token-refresh flow ported** (`verifyNsProvider`/`connectNsProvider` in
  app.js): opening the dialog as an OPERATOR fires
  `GET /providers/1/verify` (provider 1 = the Kinsta row; v1 hardcodes the
  same id) → "Verifying Kinsta connection…" line; a false/failed verify shows
  the "Kinsta token outdated" panel (token input + Connect →
  `POST /providers/1/connect`), and Create on Kinsta is dimmed + gated until
  verified. Customers never fire the check and never see the prompt
  (`verifyNsProvider(isOp)` short-circuits to 'ok', v1-parity with
  showNewSiteKinsta). Verified live headless: default tab New, autocomplete
  search→pick (Tokyo), clone list fully visible in-flow, real verify came
  back false (~12s — the REST round-trip to Kinsta's API is that slow, same
  as v1) and the outdated prompt rendered with the CTA gated. Connect was NOT
  fired (would overwrite the stored provider token).
  **Superseded 2026-10-30:** the MyKinsta token is gone. `Kinsta::verify()`
  now checks the connection's API key (`GET company/{id}/users`), the
  token input + Connect and `POST /providers/{id}/connect` were removed, and
  a failed verify shows "Kinsta rejected this connection's API key". Every
  Kinsta call is on the public API now (no `graphql-router.kinsta.com`):
  shared MyKinsta access uses `POST company/{id}/users/site-capabilities`
  (adds to a user's capabilities, verified live), and the Missive SSL
  renewal bot uses `Kinsta::provision_hostname_records()`. Verified headless:
  verify 200, no prompt, Create enabled.
- **Create on Kinsta is REAL now** (`createKinstaSite` + `pollProviderActions`
  in app.js; the earlier design-sample runJob is gone — Austin hit that on
  prod: activity showed a fake job, DevTools showed no request). v1's
  newKinstaSite verbatim: `POST /providers/kinsta/new-site { site: { name,
  domain, clone_site_id, provider_id: "1", datacenter: <region value mapped
  from the NS_DATACENTERS title>, shared_with: [{account_id}], account_id:
  billing, customer_id } }`. Client pre-validates name 5–32 (server rules);
  `{errors:[]}` responses render as bad-soft rows in the dialog; success
  toasts, closes, resets. Added the missing **Domain field** (blank → falls
  back to the site name; run() would otherwise mint `<name>.kinsta.cloud`).
  **Clone-from now lists only Kinsta fleet sites with a provider_site_id**
  (data.js keeps `providerSiteId` on FLEET) and sends that Kinsta UUID as
  `clone_site_id` — v1's clone list for the default provider was actually
  EMPTY (Kinsta::list_sites skips provider 1), so fleet-sourced ids are the
  capability upgrade, same backend contract. Datacenter row hides while
  cloning (clone ignores region, v1 parity). Customers opening the dialog
  default their first account as billing (v1's showNewSiteKinsta).
  **THE POLL IS THE ENGINE**: after the POST the BROWSER must drive the
  ProviderAction chain — `GET /provider-actions/check` every 10s (flips a
  finished Kinsta operation to "waiting"), then `GET …/{id}/run` executes
  the next server step (create the CaptainCore Site w/ accounts → disable
  edge caching → image optimization → final `site sync`). No polling = site
  exists on Kinsta but never appears in CaptainCore. v3 polls after create
  AND once on mount (4s, resumes chains orphaned by a reload); the loop
  stops when the active list is empty; an action leaving the list after
  run() toasts "created at Kinsta's <datacenter>" and rehydrates the fleet.
  Verified live headless with ROUTE-INTERCEPTED provider endpoints (no real
  Kinsta calls): client validation blocks short names with zero requests;
  payload captured byte-correct incl. roles + Tokyo region + clone UUID
  (2,685 cloneable fleet sites); server-error rows render; success closes +
  toasts; check→run chain fires and the completion toast lands. NOT tested
  against real Kinsta — the next real create on prod is the live test.
- **Account/customer/billing assignment** (operator-only, v1's admin
  `shared_with` section restyled to the site-detail Accounts-card language):
  an Accounts row with an anchored-overlay account picker (search, excludes
  already-assigned, capped 50); each assigned account renders as a row with
  toggleable "Customer" (brand-soft) / "Billing" (ok-soft) chips — ONE of
  each across rows, click again to clear, exactly v1's v-btn-toggle
  semantics — plus a per-row ✕ that also clears that account's roles. State:
  `nsShared` (account ids) + `nsCustomerId`/`nsBillingId`, reset on create;
  feeds v1's `site.shared_with`/`customer_id`/`account_id` payload when the
  create call gets wired. Customers never see the section (v1 gives them
  billing/customer selects over their own accounts — not built yet, belongs
  to the real-create round). Verified live headless: assign two accounts,
  role chips exclusive + toggle-off, row remove keeps the dialog open and
  drops the removed account's role. NOTE for tests: `{{ x }}` interpolations
  render inside `<span class="sc-interp">` — anchor Playwright locators on
  that, not on bare text()/parent axes.

### Pinned-chip context menu + illustrated thumbnail fallback (2026-08-11)
- **One site context menu, five surfaces.** The six-entry menu (Open site ·
  Login to WordPress · Pin/Unpin · Visit site · Open terminal · Copy domain)
  moved out of computeList's row builder into `siteCtxEntries(x)` on the
  Component class. Sites table rows, cards, list sections, the **pinned-strip
  chips** (new — the ask) and the **home pinned rows** all build from it, so
  the menu can't drift per surface. Home's pinned rows previously had a
  3-entry subset; they now get the full menu including Pin/Unpin, whose label
  flips off `pinnedIds()`. New site-ish rows should call `siteCtxEntries`
  rather than inlining entries.
- **Broken screenshots now fall back to an SVG illustration.** `hasThumb`
  only proves a thumb URL could be BUILT from `screenshot_base`, so sites
  whose capture 404s on the public bucket mounted an `<img>` that the browser
  painted its own broken-image glyph into — on TOP of the monogram
  placeholder (Austin caught this on prod: 3 of 25 visible rows). Fix is two
  halves: (1) `thumbFallbackRef(el)` binds a native error/load listener via
  `ref` (the DC runtime has no onError prop, same constraint as onDrop in
  addons.js) and toggles `visibility` — NOT `display`, so a later successful
  load can un-hide the same node across re-renders; (2) the placeholder under
  it became a browser-window SVG (rounded frame + title bar + two dots) with
  the site initials sitting in the window body. Present at all three sizes
  (48×34 table, 130px card hero, 150×94 list env card), each with its own
  viewBox so stroke weight stays even. Strokes/fills are `var(--ink-dim)` so
  it themes automatically. Verified live: 3 broken table thumbs hidden and
  illustrated, 4 in list view, cards view clean, dark mode correct, and the
  pinned chip menu opened → Unpin removed the chip.

### Performance Monitor (2026-08-12)
v1 parity for the Stats-tab toggle + the fullscreen monitor, on the two
EXISTING site-scoped routes — **no backend changes**:
`POST /sites/{id}/{env}/performance-monitor {enabled}` (CLI activate/
deactivate) and `GET …/performance-monitor?format=raw[&hours=N]` →
`{samples:[{time,db,load,code,resp,workers,max_workers}], max_workers}`.
New mixin **`performance.js`** (registered last in `$v3_scripts`); bindings use
the `pm` prefix; `computePerf` is spread GUARDED into computeDetail.

- **Stats-tab card** replaces the design's fake `perfRows` placeholder: a
  Minn switch + status line + "View performance monitor". The enabled flag
  lives in the environment's `details.performance_monitor_enabled` (parsed
  defensively — object today, could be a JSON string on old rows, same as
  v1). Toggling flips `details` locally first so the switch doesn't lag the
  CLI round-trip, and rolls back if the POST fails. No role gate (the route
  is site-scoped), matching v1.
- **Sampling cadence is 30 SECONDS, not 5 minutes** (Austin caught the wrong
  copy). Confirmed twice: the CLI sizes its tail as `hours * 120 * 2` lines
  (`cmd/performance-monitor.go`), and consecutive sample stamps measure
  exactly 30s apart — a 1H fetch returns exactly 120 samples.
- **Charts are inline SVG — v3 vendors no Chart.js** (v1 uses Chart.js + the
  zoom plugin). The pattern that makes an SVG chart fill a fluid card without
  distorting: fixed `viewBox="0 0 1000 200"` + `preserveAspectRatio="none"`
  so the plot stretches, plus `vector-effect="non-scaling-stroke"` on every
  stroked element so lines stay hairline at any width. Axis text is HTML
  positioned AROUND the plot — text inside a stretched SVG stretches too.
  Reuse this for any future v3 line chart.
- **Downsampling keeps the bucket MAX, not the average** (`pmReduce`, capped
  at 900 points): this dashboard exists to show spikes — a 120/120 worker pin,
  a 10s response — and averaging is exactly what hides them. The KPI tiles are
  computed from the FULL sample array, so Avg/Peak stay exact regardless.
- **Synced crosshair without a chart library**: one mousemove stores a 0–1
  position in `pmHover`, and each chart resolves its own nearest point from
  it — so hovering any chart moves the crosshair + dot + value readout on all
  four, with one shared timestamp above the grid (v1's Chart.js crosshair
  plugin, ~10 lines). Ranges 1H/24H/3D/7D/14D/ALL + refresh.
- **PHP-FPM health probe (2026-11-26):** When samples carry `php_resp` /
  `php_code` (from the CLI's lightweight FastCGI `cgi-fcgi` ping against
  `tmp/cc-php-ping.php`, which bypasses Nginx page cache without booting
  WordPress or touching the DB), `performance.js` automatically appends **Avg
  PHP** / **Peak PHP** KPI tiles and a **PHP Response Time (seconds)** chart,
  and annotates non-200 probe/response hover readouts with the status or
  `timeout`. Older logs without `php_resp` stay on the 4-chart layout. **Dropped v1's
  "reset zoom"** — there is no zoom plugin to reset; drag-to-zoom is the
  obvious future add.
- Verified live on a real monitored environment: card + 30s copy, toggle
  off/on (POST intercepted — a real one dispatches a CLI activate), 524
  samples over 24H, 7 KPI tiles, 2×2 charts with the `16 max` worker ceiling
  line, synced hover readouts across all four, 1H range → 120 samples, close,
  and dark mode. No page errors.
- **Local-dev gotcha:** `GET /sites/{id}/environments` takes ~50s on
  anchor.localhost, so the Stats card (which needs `_detail.envs`) appears
  late — wait on the element in tests, never a fixed sleep. The SVG
  `points`/`y1` console warnings at first paint are the same benign
  pre-hydration parse noise as the existing `{{ n.icon }}` path warnings.

### Site removal: request vs delete (2026-08-12)
v3 had **none** of v1's removal flow, and `data.js` was FILTERING marked sites
out of FLEET — so a marked site vanished entirely: the requester could not
reach it to cancel, and operators had no pending-removal queue. Ported with a
sharper split than v1, per Austin: customers may only REQUEST; operators may
request, cancel, and hard-delete.

- **SECURITY FIX (server-side).** `DELETE /sites/{id}` only ran
  `captaincore_verify_permissions( $site_id )` — a SITE-ACCESS check, not an
  admin check. v1 hid the button behind `role == 'administrator'` in markup
  only, so **any customer owning a site could hard-delete it** (the callback
  dispatches the CLI `site delete` and marks the record inactive).
  `captaincore_site_delete_func` now returns 403 unless
  `( new CaptainCore\User )->is_admin()`, checked BEFORE the ownership test.
  Verified over real HTTP as a non-admin: 403 + "Only administrators can
  delete a site. Request removal instead.", and the row survived. Plain
  function — no classmap regen.
- **Two operations, deliberately different affordances** (site-detail.js):
  *Request* = `POST /sites/{id} { details: { removed: bool } }`, which the
  server merges into details, emails operators
  (`Mailer::send_site_removal_request`) and logs `requested_removal` /
  `cancelled_removal`. Nothing is destroyed. *Delete* = `DELETE /sites/{id}`,
  operator-only, irreversible. Labels differ by role — "Request site
  deletion…" for customers, "Mark for removal…" for operators (an operator is
  queueing their own work, not asking).
- **Hard delete needs a TYPED site name**, not v1's bare `confirm()` — an
  irreversible fleet action deserves more than a stray Return keypress.
  Verified all three paths: wrong name → refused with a toast and zero
  requests; dismissed prompt → nothing; exact name → one DELETE, FLEET row
  dropped, routed back to the list.
- **Marked sites stay in the fleet** (v1 lists them too). They wear a red
  "Removal" chip in the Sites table, and operators get a `removal requested`
  pseudo-label filter chip beside `unassigned` (state `fRemoved`, same shape,
  cleared by Clear filters) — that chip IS the removal queue. Site detail
  shows a bad-soft banner under the meta line with "Cancel removal request",
  plus matching entries in the Overview Tools card. **Note the fleet count
  rises** by however many sites are marked (17 locally) now that they are no
  longer hidden.
- Cancel is available to anyone with site access, matching v1's banner ("If
  that was not your intentions then…") — a customer who mis-clicks should not
  need to email support. Say the word to restrict it to operators.
- Verified live as BOTH roles (real accounts, marking POSTs intercepted so no
  operator emails or ActivityLog rows were written): operator sees mark +
  cancel + permanent delete and the queue chip; customer sees only
  "Request site deletion…", no delete link, no queue chip; banner appears and
  clears on cancel for both. No page errors.

### Stale site identity after Launch (2026-08-12)
Launching a site swaps its `.kinsta.cloud` name for the real domain, but the
site page kept showing the OLD name until a full browser reload. Cause: the
header (`dName`), the Sites row, the ⌘K palette and every ctx menu read the
**FLEET** record, which `hydrate()` builds ONCE — while the tools' `onFinish`
(`_detail = null; loadSiteDetail(id)`) only refreshed `_detail`. Fix is one
shared step, not a per-tool patch: `syncFleetFromDetail(detail)` in
site-detail.js re-points the FLEET row at the authoritative record (name, site
slug, provider, provider_site_id, removed, account, core/visits/storage) plus
`environmentsRaw`/`home_url`/`envs` from the refreshed environment list, and
`loadSiteDetail` calls it from BOTH fetch callbacks. Every refresh path already
funnels through loadSiteDetail, so launch, migrate, rename, terminal sync and
the tools dialogs all inherit it. Verified by renaming the row in the DB and
firing the exact `onFinish` the launch tool runs: header, FLEET row and Sites
list row all followed with no reload (DB restored after).

### Mailgun forwarding verification (2026-08-12)
v3 fetched `GET /domain/{id}/email-forwarding/status` but used only
`has_mx_record` for a row label — it never showed WHICH records were missing,
and had no re-check button, so an unverified domain was a dead end. Ported v1's
panel (domains.js + app.html), no backend changes:

- **Records panel** — "Domain not yet verified" callout, then Sending /
  verification records (TXT/CNAME with Name + Value) and Receiving records (MX
  with priority), each row carrying Mailgun's own `valid` flag as a green ✓ /
  red ✕ and per-field Copy links (`ctxCopy`). Shown only when forwarding is
  active, Mailgun says not-active, and records actually came back.
- **Verify DNS records** → `GET …/status?verify=true`, which asks Mailgun to
  re-check and returns the refreshed record set; toasts verified vs still
  pending.
- **Add records to Anchor DNS** → re-runs `POST …/activate-forward-email`.
  The Constellix injection lives in `Domain::activate_email_forwarding()`, so
  re-running activation is how you (re)push the records — needed when the DNS
  zone was created AFTER forwarding was switched on, or records were edited
  away. Hidden when the domain has no Anchor zone (`noZone`).
- **Payload note:** `state` IS top-level on the status response (also mirrored
  at `mailgun_domain.state`); the records are `sending_dns_records` /
  `receiving_dns_records`. A verified domain (state `active`) correctly renders
  no panel.
- Verified live: real verified domain → no panel (correct); unverified fixture
  → callout + 3 sending + 2 MX rows with mixed ✓/✕, 8 Copy links, both buttons,
  and Verify firing exactly one `?verify=true` call. The DNS-writing inject was
  intercepted and never fired in testing.

### Overview stat tiles: real backup + version counts (2026-08-13)
- **The Backups and Versions tiles sat at an em-dash forever.** Both read
  `real.backups` / `real.qs`, which are lazy — only the History tabs ever
  filled them — so the Overview showed `—` unless you'd already visited the
  tab and come back. `loadOverviewCounts()` (site-detail.js) now prefetches
  both once the environment list resolves, and again on every environment
  switch. Cost is small: `backup list` answers off a cached `list.json` on the
  daemon (**~1.1s for a 2,126-snapshot repo**, measured against prod site 84),
  and quicksaves is a plain DB read.
- **`real.backups ? … : '—'` swallowed a legitimate zero.** New
  `statCount(list)` (data.js) is the shared tile formatter: not-an-array →
  `…` (undefined = never requested, null = in flight), otherwise a
  locale-formatted length. A repo with no snapshots now reads `0`.
- **The tile's subtitle carries the long-term story** — `since Oct 2020`,
  computed from the OLDEST snapshot in the list rather than the newest, which
  is the retention window operators actually want off the Overview. Falls back
  to `nightly + PITR` before the fetch lands. Don't trust list order for this:
  `Site::backups()` usorts with a bool comparator (newest-first only by
  accident), and the times carry mixed offsets (`Z` and `-04:00`), so the min
  is computed with `Date.parse`, not a string compare.
- **Both loaders are now environment-keyed** (`backupsEnv` / `qsEnv`). The old
  `!== undefined` guard alone meant a Production list stayed on screen — and
  in the tile — after switching to Staging. Both also bail if the detail
  changed under them mid-flight.
- Verified live headless on site 84: one intercepted `/backups` call carrying
  a 2,126-row fixture (mixed `Z`/`-04:00` offsets, oldest Oct 2020) rendered
  **Backups 2,126 / since Oct 2020**; the Versions tile rendered `…` while its
  fetch was still open and `584` once it landed.

### Edit site: environments, and three ways to get a staging (2026-08-13)
The Edit site dialog was identity-only (name / provider / SSH key), and the
environment editor was reachable only for whichever environment the header
happened to be showing. A site with no Staging record had **no path at all**
to one from v3 — the Deploy card's "Pull production → staging" silently
`return`s when `realPush` can't find both environments.

- **Environments section in the Edit site dialog.** One row per environment
  (label + `address:port`, red when there are no connection details), each
  opening the existing connection dialog via `openEnvEdit(environment_id)` —
  which now takes a target instead of always editing `currentEnv`. The
  connection dialog renders over the site dialog on DOM order alone (both
  z-index 70, it comes later in app.html), so closing it returns you to the
  site dialog.
- **Pull from <provider>** → `POST /sites/{id}/remote-sync`, the same
  `Site::remote_sync()` the throttled `wp captaincore provider-sync` sweep
  uses. Reconciles address/port/user/password/web-root from the host. The
  route already existed; it now also accepts `dry_run` and echoes back the
  reconciled `environments` so the dialog repaints without a second fetch.
- **Three ways to get a Staging row**, shown only when there isn't one:
  1. **Create staging at <provider>** → `POST /providers/{p}/deploy-to-staging`
     (existing route). Kinsta clones live → staging server-side; the response
     is an operation id, not an environment. `pollProviderActions` now also
     handles `deploy-to-staging`: on completion it toasts and reloads the open
     site detail, because that chain's last server step calls
     `connect_staging()` and the detail in the browser is stale.
  2. **Link existing staging** → **NEW** `POST /sites/{id}/environments/connect`
     → `Site::connect_provider_environment()`. For staging that already exists
     at the host but was never recorded here. Reports `connected` / `none` /
     `exists` / `skipped` rather than erroring, and confirms against the
     environments table instead of trusting `connect_staging()`'s return (it's
     a silent no-op when there's nothing to link).
  3. **Add manually…** → **NEW** `POST /sites/{id}/environments` →
     `Site::create_environment()`. Reuses the connection dialog in create mode
     (a draft with no `environment_id`; save POSTs instead of PUTs, the title
     reads "Add … connection", the delete link is hidden). "Preload from
     Production" works here, which is the whole point of it.
- **Backend guards.** `create_environment()` writes every column explicitly
  (a partial payload leaving NULLs breaks the CLI's rclone/ssh config
  generation), rejects a duplicate environment name with a 409, refreshes the
  sites-table environments cache, and kicks a background `site sync` so the
  CLI has configs for the new connection before anyone deploys against it.
  Passwords are taken raw, matching the PUT handler — `sanitize_text_field`
  mangles legitimate characters.
- **Two bugs found on the way.** The environment DELETE handler never
  refreshed the environments cache, so a deleted environment kept showing in
  the fleet listing. And `Kinsta::connect_staging()` warned and looped over
  null for a stale `provider_site_id` (site deleted or moved between Kinsta
  companies), or with no Production row to copy credentials from — both now
  bail early.
- Verified live headless on site 84 with every writing endpoint intercepted:
  section renders with the Production row + all three staging actions;
  "Add manually…" → preload → save posts
  `{environment:"Staging", address, home_directory, username, password,
  protocol:"sftp", port}`; "Link existing staging" posts
  `{environment:"Staging"}` and a `none` reply renders the info toast;
  "Pull from Kinsta" posts to `remote-sync` and toasts the change count;
  the Production row opens "Edit Production connection" **without** a delete
  link; "Create staging at Kinsta" posts
  `/providers/kinsta/deploy-to-staging {site_id}`. Server-side the create,
  duplicate-409, link, and delete paths were exercised through
  `rest_do_request` against the local DB copy (including a real read-only
  Kinsta lookup that correctly answered `none` for a site with no remote
  staging, and `connected` for one that had an unlinked staging — reverted
  after).

### New site → "Import from provider" is real now (2026-08-13)
The Import tab was still design-sample: three hardcoded fake domains, provider
chips that were four literal strings, a fabricated "+$45/mo" billing preview,
and a CTA that fired `runJob('provider-import', …)` — a fake job, no request.
Both backend routes already existed and are now wired end to end.

- **Provider chips are the real connected providers**, by NAME not by type —
  a fleet can have two Kinsta rows (different companies/API tokens), and the
  hardcoded chips couldn't express that. `Provider::all()` gained a
  **`supports_import`** flag (`method_exists($class, 'fetch_remote_sites')`);
  only Kinsta and GridPane implement it today, so the email/DNS/analytics
  provider rows never show up. The flag is additive on `GET /providers`;
  settings.js ignores it.
- **`GET /providers/{id}/remote-sites`** fills the list (~8s and 716 rows for
  one of the connected Kinsta providers, so: an explicit loading row, a search
  box, and a **60-row render cap** with a "search to narrow" note — the Sites
  list learned the same lesson about thousands of rows janking a re-render).
- **Rows already in the fleet render dimmed with a green check and "Already
  connected"** and refuse selection. `import_sites()` skips them by
  `provider_site_id` anyway; this says so before you click.
- **`POST /providers/{id}/import { sites, account_id }`.** The selected
  **remote-site objects are sent back VERBATIM** — `import_sites()` forwards
  each one to the provider's `enrich_imported_site()`, which reads
  provider-specific fields (GridPane needs `server_ip` + `system_user_id`), so
  a trimmed `{remote_id, name}` payload would silently import sites with no
  SFTP details. Account is required client-side (the server takes
  `intval($request['account_id'])`, so a missing one would quietly import
  everything into account 0).
- **The Import tab is now operator-only** — it assigns sites to accounts and
  bills them. Customers don't see the tab at all.
- **Fetches are kicked from the tab switch and the provider chips
  (`primeImport`), never from `computeNsImport`** — compute\* runs during
  render, and a setState from there is a React no-no. This is the pattern for
  any future lazy dialog data.
- Verified live headless with only the write intercepted (`/providers` and
  `/remote-sites` hit the real backend and the real provider API): both
  provider chips render by name; the loading row shows during the ~4s fetch;
  716 rows with the cap note; search narrows to 19 matches with connected vs
  importable correctly split; selecting two flips the CTA to "Import 2 sites";
  clicking Import with no account picked is refused with a toast and fires
  ZERO requests; after picking an account the POST body carries the two full
  remote-site objects (`remote_id`/`name`/`label`/`slug`/`status`) plus
  `account_id`, and the success message toasts. The route itself was also
  exercised server-side with an empty `sites` array (200,
  `{success, imported:0, skipped:0, message}`) — no real import was run.

### Domain delete (2026-08-16)
v3 could tear down the three *zones* (DNS / forwarding / sending) but not the
domain record itself — leftover from the Domains slice. `DELETE /domains/{id}`
already existed (v1's deleteDomain); it only dropped the Constellix zone and
the local row, and it looked up account links *after* deleting the row so the
activity log never got an account_id.

`Domains::delete_domain()` now cascades, then removes the local record:

| Linked service | When | Remote call |
|---|---|---|
| Mailgun sending | `details.mailgun_id` + `mailgun_zone` | `DELETE v3/domains/{mailgun_zone}` |
| Email forwarding | `details.mailgun_forwarding_id` | `DELETE v3/domains/{apex}` (skipped if sending already used the same zone) |
| DNS zone | `remote_id` | Constellix `DELETE domains/{remote_id}` |
| Account links | any pivot rows | `captaincore_account_domain` |

Remote "already gone" responses are treated as success so a retry doesn't
stick. Other remote errors land in `warnings[]` and the local row is still
removed (the operator's intent is to drop it from CaptainCore). Registrar
registration is **not** cancelled; Hover auto-renew still turns off (v1
behavior), with `renew_off()`'s leftover echo swallowed so it can't corrupt
the REST body.

UI (operator-only, matching account delete + zone teardown): **Delete
domain…** on the domain-detail header, plus a danger entry on the list
context menu. Confirm names whichever linked services the open detail
actually has. Success drops the row from `DOMAINS`, toasts, and routes
back to the list.

v1 customers who already had the button keep working — the route is still
`captaincore_permission_check` + `Domains::verify()`, not admin-only. The
handler now maps `{errors}` to a 403/404 `WP_Error` instead of a 200.

### Overview rows copy on click (2026-08-18)
Credentials and Environment rows on site Overview share the Domains-row
affordance: the whole row is the hit target (`cursor:pointer`, hover
`--panel-2` + `--brand-ink`). Click copies the field value; the existing
Copy mark still flips to `Copied ✓`. Password rows keep a Show/Hide
control (stopPropagation) so reveal is no longer tied to clicking the
masked value.

### Domain detail links its account (2026-08-18)
`GET /domain/{id}` already returns `accounts[]` (v1's Shared With cards).
The names were jammed into the status line as plain text, so there was
no way to open the account. They now render under the title as
clickable brand-ink links (`openAccount`). Status stays DNS + registrar.

### Account names decode WP entities (2026-08-18)
Site Overview → Accounts card (and the Accounts list/detail) showed
`&#038;` literally because WordPress stores `&` as that entity and the
interpolated text then escaped the ampersand. `decodeHtml()` runs at
hydrate / shared-with / account-detail so the name renders as `&`.

### DNS loading affordance (2026-08-23)
While the zone fetch runs, the DNS tab shows a spinner beside the existing
"Loading DNS records…" notice AND five `.cc-skel` shimmer rows inside the
otherwise-empty records card (`dnsSpin` — also on while saving —
`dnsSkelShow`/`dnsSkelRows` in domains.js). Verified with a stalled fetch:
loading state renders mid-stall, everything clears when the rows land.

### DNS sub-record editor + rename trim (2026-08-23)
- **DNS records edit as structured sub-values** (legacy-editor parity).
  `dnsRowFromApi` keeps the joined display string but now also carries
  `subs` — MX priority/server pairs, SRV quads, round-robin `{value}` lists
  for A/AAAA/TXT/NS/… (CNAME/HTTP stay single-input via `DNS_SINGLE_TYPES`).
  Editing a multi-value row renders per-value input rows (✕ per row when >1,
  "+ Add value"; inputs seed via suid-keyed refs so removing a middle row
  can't leave stale text in reused DOM nodes — the defaultValue trap).
  Done drops empty rows and stages `subs`; save sends the structured API
  shape. **This kills a real corruption class**: the old join-then-split-
  on-comma round trip shredded any TXT value containing a comma into
  multiple entries. The add-record bar still takes the string form.
- Verified against the REAL Constellix zone for a test domain — an
  interception glob failed on the first headless pass, so an MX priority and
  a TXT value actually round-tripped through Constellix and back (then were
  restored to the original values): pairs edit cleanly, the comma TXT stayed
  ONE value, PUT payloads carry `[{server,priority:int}]` / `[{value}]`.
- **Account rename editor trims** the stored leading/trailing whitespace on
  seed (accounts with names like " \tsquarepegengr.com" showed a gulf of
  space before the text); accName display trims too.

### Account detail: inline rename (2026-08-23)
Pencil beside the account name (shown to operators and the account owner,
matching the route's `verify_account_owner` gate) swaps the h1 for an inline
editor — Enter/Save commits, Esc/Cancel backs out (`accRename` is in
closeAllDialogs; openAccount resets it). Save PUTs the EXISTING
`/accounts/{id}` route, which was **hardened to partial-safe writes**: it
used to write `billing_user_id` unconditionally, so a name-only payload
would have nulled the billing user (v1 always sent both — v3 still sends it
when set, for parity). Renames trim, the header + hydrated ACCOUNTS row
patch immediately, then the detail reloads. Data quirk hit while testing:
account 3900's stored name began with whitespace (" \tsquarepegengr.com")
— renames normalize that now. Verified live: pencil → seeded/focused/
selected editor → Esc cancel → Enter rename persisted to header, list row
and DB → restored.

### Profile: first/last name fields (2026-08-23)
The profile card gained a "Name" row (First + Last inputs sharing the row,
above Display name), seeded from `CC_BOOT.profFirst/profLast` (raw user meta
— `userFirstName` stays the greeting fallback). `PUT /me/profile` now writes
`first_name`/`last_name`, but ONLY when the payload carries the keys, so
older clients (legacy's profile save) can't blank stored names. Verified
live: fields seed from stored meta, an edited last name persisted to user
meta via the UI save (restored after).

### Profile: managed application-password listing (2026-08-23)
The single fixed-name "Application password · Generate/Rotate" card became a
full management listing (Minn Admin's AI-Access card): every WP application
password with name + "created <date> · last used <date>/never used"
(`fmtApDate` — year only when not current), per-row **Revoke** (confirm),
and a name input + **+ New password** footer. Create reveals the plaintext
ONCE in a brand-soft row (name + mono password + Copy + shown-once warning);
it never comes back. Backend: `User::list_application_passwords/
create_named_application_password/revoke_application_password` (existing
class — no classmap regen) behind new self-scoped plural routes
`GET|POST /me/application-passwords` + `DELETE …/{uuid}`; the singular
fixed-name routes stay for the legacy dashboard. Verified live end-to-end:
6 real rows listed, created a named password, its plaintext authenticated
via HTTP Basic (200 on /wp/v2/users/me), row showed "never used", revoke
removed it and the credential stopped authenticating (401); no leftovers.

### Per-user legacy-dashboard preference (2026-08-23)
Users can opt back into the old interface per user, from either side:

- **User meta `captaincore_legacy_ui`** via new `POST /me/legacy-ui
  {enabled}` (self-scoped). `Router::load_template` serves core-legacy.php
  for logged-in users with the meta; **`?ui=v3` overrides the stored
  preference per request** (and `?ui=legacy` still forces the other way),
  so neither side can strand you. Login/welcome/connect routing unchanged.
- **New UI**: Profile → "Legacy dashboard" card (Minn switch, above Active
  sessions; `CC_BOOT.legacyUi` seeds it — normally false, true only when the
  page was forced via ?ui=v3). Turning it ON saves then reloads into the old
  interface.
- **Legacy UI**: Profile → "Interface" section (v-switch, `legacy_ui` data
  prop seeded from user meta by PHP, `toggleLegacyUi()` beside
  updateAccount). Turning it OFF redirects into the new dashboard.
- Verified live round-trip as a real customer: v3 toggle → legacy served →
  ?ui=v3 override (CC_BOOT.legacyUi true) → legacy Profile switch shows ON →
  toggle off → lands hydrated in the new UI; meta empty at the end.

### Sites view: right-click default (2026-08-23)
Right-clicking the Table/Cards/List toggle opens a ctx menu (theme-toggle
pattern: `openSitesViewMenu`, ✓ on the current pick) — "Default: Table /
Cards / List". Picking stores `cc-sites-view` and switches immediately;
`state.view` boots from the stored value. Verified live: pick → applied +
stored, reload boots into Cards, check mark follows, restored to Table.

### Type scale tokenized + bumped (2026-08-23)
"Font size overall still feels too small" — the structural answer, not
another spot-bump: font sizes were the one thing the token system never
covered (1,400+ inline `font:` declarations with literal px). All sizes in
the 11–15.5px band now reference **`--fs-*` tokens** in the helmet `:root`
(mechanical sweep: `font:<w> 12.5px …` → `font:<w> var(--fs-125) …`).
**Token names carry the ORIGINAL design px size; values carry the current
scale** — so resizing the whole app is a token edit, exactly like the color
rule. Current values: the 12–15px reading band sits one step higher
(12→13, 12.5→13.5, 13→14, 14→15…); ≤11.5px micro-labels/chips and ≥16px
headings are unchanged to preserve hierarchy. New markup must use the
tokens, never literal px in that band. Verified live: tokens resolve
(row titles 15px, nav 15.5px), table/nav/dock/dialogs render clean in both
themes, no page errors. The standalone login page keeps its own (already
larger) scale.

### Billing fixes + Settings hardening for customers (2026-08-23)
Three fixes from a switched-session review:

- **Invoice view/PDF 403'd rightful owners.** Both `/invoices/{id}` and
  `…/pdf` authorized non-admins ONLY via the order's `captaincore_account_id`
  meta — which most orders never received, so owners saw "Could not load
  invoice". The check now leads with WooCommerce ownership
  (`$order->get_customer_id() === get_current_user_id()`), meta as fallback.
  Verified: owner 200 (detail + real PDF), a DIFFERENT customer still 403.
- **Billing-address dialog type bumped** to the standard dialog scale
  (labels 13px, inputs 14px/36px — were 12/12.5px/32px).
- **Settings hardening.** Customers now get exactly two tabs — Providers
  (self-scoped) + Cookbook — with a forced fall-through for any other tab id.
  Site defaults, SSH keys (the fleet management key + rotate control) and
  Handbook are operator surfaces. Server-side to match: `GET /defaults/`
  (fleet default users incl. usernames), `GET /keys/` (fleet key list — the
  callback already returned `[]` but the route now 403s outright) and
  `GET /processes/` (the ENTIRE internal ops handbook, previously readable by
  any logged-in customer via REST) are all `captaincore_admin_permission_check`
  now. loadSettings skips those three fetches for customers. Legacy's
  admin-only screens are unaffected; a legacy customer fetch just 403s into
  an axios catch. NOTE for tests: `rest_do_request` 404s trailing-slash
  paths — probe `/captaincore/v1/keys`, not `/keys/`.

### Cookbook: Mine / System scope tabs (2026-08-23)
The Settings Cookbook list gained a segmented **Mine / System** toggle (counts
in the labels, `cookScope` state). Split is on the `public` flag — which
doubles as the ownership split, since non-admins can never own a public
recipe. **Defaults differ by role, deliberately**: customers land on Mine
(their scripts are what they manage; empty state carries a "+ New recipe"
CTA), operators land on System (the fleet library is their working set).
Saving a recipe lands you on the tab it lives in. Verified live as both
roles: customer Mine (0) with CTA → create → lands on Mine with the row →
System tab shows 21 public rows with zero Edit links; admin defaults to
System (21, all editable) with Mine (11) all private.

### Settings mock flash + Intercom/dock corner conflict (2026-08-23)
- **Settings no longer flashes design samples.** computeSettings was the one
  screen the global mock-flash rule missed — fake providers (Kinsta/WP
  Engine/…), recipes, handbook rows, defaults, key rows and swatches all
  rendered until `realSettingsVals` hydrated. Every sample block now gates on
  `booted` (empty until real data), and `state.brandName` seeds from
  `CC_BOOT.name` instead of the literal sample. Verified by stalling all six
  settings endpoints 4s: zero sample rows/names mid-stall, real data after.
- **Intercom launcher yields the corner to the dock.** Customer sessions load
  the Intercom bubble bottom-right — exactly where the activity dock opens.
  componentDidUpdate now sends `Intercom('update', { hide_default_launcher })`
  on dockOpen transitions ONLY (no churn on ordinary re-renders): launcher
  hides while the dock is open, returns on close; an already-open messenger
  window is untouched. Chosen over moving the bubble left (collides with the
  sidebar user card + switch-back pill) or permanently offsetting the dock
  (wastes the corner for sessions that never open chat).

### Cookbook: customers manage only their own recipes (2026-08-23)
Customers could open Edit on public SYSTEM recipes (screenshot from a
switched session) — the UI showed the code, and worse, `Recipes::list()`
shipped public recipe CONTENT to every customer's browser. Both halves fixed:

- **Server** (`Recipes::list()`): non-admins now get their own recipes plus
  public rows with **content stripped**; other users' PRIVATE recipes are
  omitted entirely (their titles previously leaked as inert "system" rows).
  Write paths were already safe (create/update force `public=0` for
  non-admins; update/delete verify ownership) — verified 403s live.
- **Server** (`/run/code`): accepts **`recipe_id`** and resolves the STORED
  content after an access check (public / own / admin) — so customers can run
  system recipes whose code they can no longer read. Foreign private id → 403.
- **Client**: `runRecipeNow` dispatches `{environments, recipe_id}` (never
  code) for everyone; Settings › Cookbook rows carry `canEdit`
  (`isOp || user_id !== 'system'`) — no Edit link on system rows for
  customers, and Run… routes public recipes through the confirm-run dialog
  instead of inserting code into the terminal. The New-recipe dialog hides
  the Public toggle for customers (dead control — server forces 0).
- Verified live as a REAL customer (11 checks): 21 content-free system rows,
  zero Edit links, no foreign private titles, hidden toggle, own recipe
  create→edit→delete round-trip, confirm-run dispatching by id with no code
  key; admin regression: all rows editable, toggle shown, content intact,
  admin runs also dispatch by id.
- **Legacy caveat**: core-legacy.php inserts `recipe.content` client-side, so
  a customer on `?ui=legacy` now gets an EMPTY insert for public recipes.
  Accepted — legacy is the escape hatch, and the alternative was leaving the
  content leak open.

### List pagination round (2026-08-23)
The three paginated lists (Sites / Domains / Accounts) moved onto ONE shared
footer builder — `pagerVals(prefix, stateKey, …)` + `pageSize()`/
`setPageSize()` in app.js — so they can't drift:

- **Per page 25 / 50 / 100 / 250** segmented pill in the footer (default 25 —
  briefly shipped as 100, walked back same day per Austin). One preference for
  all three lists, persisted in localStorage `cc-page-size`; changing it
  resets every list to page 1.
- **Range label**: `1–100 of 2,941 sites · page 1 of 30` (locale-formatted)
  instead of "Page 1 of 118".
- **Page changes scroll the main pane back to the top** (`mainRef` →
  `this._mainEl` on the `<main>` scroller) — clicking Next at the list bottom
  used to strand you there.
- **« First / Last »** jump buttons, shown only when there are 3+ pages.
- Footer now shows whenever rows exceed the SMALLEST size (25), not only at
  2+ pages — otherwise the per-page control is unreachable right when you'd
  want to shrink it. Under 25 rows it hides entirely.
- Deliberately skipped: ←/→ keyboard paging (the toolbar search autofocuses on
  every list, so arrow keys belong to the input).
- Verified live headless (11 checks): default 100, pill → 25 + stored, Domains
  inheriting the size, reload persistence, Next scrolling 2000→0, Last/First
  jumps, small-filter footer hide, Accounts on the shared builder.

### Profile → API documentation viewer (2026-08-23)
Legacy-parity port of the API Access docs row. New card on Profile (between
Application password and Active sessions): "API documentation · Markdown
reference for use with coding agents" with **View** and **Download**. Existing
backend only — `GET /me/api-docs?format=html` → `{html}` (server Parsedown,
`{your-site}` pre-substituted) and the bare route streams the raw markdown
with attachment headers. Viewer dialog (`ad*` bindings in profile.js
`apiDocsVals`, spread into BOTH realProfileVals returns): 1000×88vh, 250px TOC
rail built client-side from the rendered h2/h3s (v1's exact slugging,
duplicates suffixed), content injected via ref (`.cc-md .cc-apidoc` — no
innerHTML binding in the DC runtime; `.cc-apidoc` adds document-scale type
over the timeline-scale `.cc-md` base, incl. table + scroll-margin rules).
TOC click scrolls the content container; HTML is cached on `_adHtml` so
reopen is instant; Download builds a blob link (`captaincore-api-docs.md`);
Escape closes via closeAllDialogs (`adOpen`). Mobile: the rail stacks via the
existing `cc-plf-body`/`cc-plf-side` classes. Verified live headless
(10 checks): 202-entry TOC, rendered body with the substituted host, TOC
scroll jump, ESC, cached reopen firing zero refetches, and a real download
whose file starts `# CaptainCore REST API`.

### Updates + bulk actions wired (2026-08-23)
Three parity blockers in one slice. (1) Per-addon updates: `realAddonSrc`
resolves `latest` from the fleet update-queue cache (`loadUpdateQueue` /
`uqUpdateTarget` in site-detail.js — operator-only fetch, newer-only so a
site ahead of the fleet is never offered a downgrade); the ctx "Update to X"
runs `wp plugin|theme update <slug> --skip-themes --skip-plugins` via
`/run/code` with realSync after. (2) "Update all (N)" counts pending updates
across both kinds and dispatches the managed CLI `update` for the site via
`/sites/bulk-tools` (new `update` case in captaincore.php — quicksaves +
update log, v1's manual-update parity). (3) Sites-list bulk actions
(sync-data / update / backup / apply-https / scan-errors) resolve each
selected site's Production environment_id from FLEET.environmentsRaw and POST
`/sites/bulk-tools` after a confirm. All verified live with stubbed dispatch
routes (no fleet commands ran); payloads observed correct.

### Remaining parity blockers closed (2026-08-23)
Manual Add Site (`submitManualSite` → POST /sites, v1 dialog_new_site
contract, offload/env-vars post-connect), managed-update settings editor
("Update settings…" on the overview → PUT /sites/{id}/settings, toggle +
excluded plugin/theme chips), and environment **Domains** mappings (new
Inventory leaf; Kinsta/Rocket.net GET/POST/DELETE + PUT …/primary with the
v1 refetch-after-5s ritual; primary/system domains protected). All verified
live with stubbed dispatch/provider routes. With these + site requests +
updates/bulk, all 9 Phase-1 GAP-BLOCKERs are closed.

### Site requests: real submission + operator queue (2026-08-23)
New `site-requests.js` mixin (registered in core.php's $v3_scripts). The New
site › Request tab now really POSTs `/site-requests` when hydrated (mock kept
for design mode); the Sites screen shows each request as a card (name, account,
step pills Requested/Preparing/Ready with dates, notes, step-3 URL link).
Operators: Continue/Back (`/site-requests/continue|back`), Modify dialog
(URL/name/notes → PUT `/site-requests/update`), Finish/Cancel (delete).
Customers see their own requests and can cancel. Backend: added GET
`/site-requests` (list; v1 embedded it server-side at boot — same
`captaincore_permission_check`, admins see all users' requests). Verified live
end-to-end as operator with all five writes observed on the network.

### Checksum rows: home_url + environment chip (2026-08-23)
Core/plugin checksum failure rows titled by `site_name` repeated identically
for production + staging. Rows now title by the environment's `home_url`
(protocol stripped, site_name fallback) with an environment chip — both fields
were already in the REST payloads (`/checksum-failures`,
`/plugin-checksum-failures`); frontend-only fix (`envRow()` in security.js).
Verified with fixture REST responses: prod row shows the bare domain,
staging row shows the kinsta.cloud staging URL, chips on both.

### Sites listing: hydration skeleton + grid page sizes (2026-08-23)
Pre-hydration the sites screen showed an empty table and "0 sites · 0
environments". Now `sitesSkel` (same `booted && !_hydrated` gate as homeSkel)
drives 6 shimmer rows per view via `sitesSkelRows` (empty array once hydrated,
so the markup self-hides) and the count chip reads "Loading fleet…". All three
views (table / cards / list) have matching skeleton markup. Same treatment on
Domains and Accounts (`domSkelRows` / `accSkelRows`, "Loading domains…" /
"Loading accounts…" chips, verified live the same way), plus Billing invoices
(`billSkelRows`), Security vulnerabilities (`secSkelRows`) and Users
(`usersSkelRows`, upgraded from the old 2-bar shimmer to 6 grid-aligned rows).
Billing and Security skeletons stay up through BOTH gates — pre-hydration
(base vals) and each screen's own lazy fetch (`realBillingVals` /
`realSecurityVals` !loaded branches override; the loaded branch omits the key
so the base's hydrated [] clears it). The Security threats endpoint takes
5–10s across the fleet, so its skeleton earns its keep. PAGE_SIZES moved
25/50/100/250 → 24/48/96/240 (divisible by 12 so the auto-fill card grid fills
its rows at 2/3/4/6 columns; a stored legacy size falls back to 24). Verified
live headless with REST responses held 8s: skeletons + chip in all three
views, then a clean flip to `1–24 of 2,941 sites · page 1 of 123` with zero
skeleton cells left.

### Sidebar lockup: split links (2026-08-23)
The brand lockup was one `goHome` click target. Now the anchor glyph is a real
`<a href="{{ homeLink }}">` (CC_BOOT.homeLink = `home_url()`, exposed as
`homeLink` state in app.js) to the site homepage, while the "Anchor Hosting"
wordmark keeps the SPA `goHome` route. Verified live headless: glyph href
resolves to the site root, wordmark click routes /account/sites → /account/
with no page load.

### User API docs expansion (2026-08-23)
`api-docs.md` was a path listing (many endpoints as a method+path stub,
admin routes mixed in). Audited every `register_rest_route` in
`captaincore.php` and rewrote it as a **user** reference — logged-in
account members with an application password, not operators.

Dropped administrator-only surface (users directory, fleet configurations,
archives, security ops, provider credentials, hard site delete, `/jobs/{id}`,
SSH key mutations, account plan/delete, GET `/users` which returns `[]` for
non-admins). Expanded the rest with request fields, curl, response shapes,
and the gotchas a coding agent actually hits: environment casing
(`Production` vs `production`), `/site` vs `/sites` prefixes, API-vs-UI
sync/async (`X-WP-Nonce` absent = wait 5 min unless `"async": true`),
`POST /me/pins` body is the array itself, CLI command table, bulk-tools
taking environment IDs, DNS bulk using Constellix `remote_id`.

New user-facing sections that were missing entirely: Conventions, Sessions,
Files, Performance, logs-archive, sandbox-token / Playground, Site Audits
(request/cancel/coverage — not findings CRUD), Mailgun usage, site-filters,
scheduled reports, activity-log query params, process-log timeline notes.

38 H2 / 157 H3 (195 TOC entries, 83 tables). Viewer unchanged — still
Parsedown + client TOC from h2/h3. Verified live headless desktop +
mobile: host substituted, no leftover `{your-site}`, no admin TOC
sections, Files / Site Audits TOC jumps land on the heading.

### Leading-input autofocus + Archives filter (2026-08-23)
- **`leadFocusRef`** (app.js, beside `ddClose`): the one focus-on-mount ref for
  a screen's LEADING search/filter input. Flag lives on the DOM node so
  re-renders can't steal focus mid-typing; an sc-if remount (entering the
  route/tab) focuses again. **Skipped on phones** (keyboard pop). Wired on:
  Users / Sites / Domains / Accounts / Archives toolbars, terminal target
  picker + cookbook popovers (cookQRef retired into it), push-to-other and
  assign-account dialogs, Add plugin/theme wp.org + Envato tab searches, and
  the New-site Import tab filter. The two dialogs' dead raw `autofocus`
  attributes were dropped (that attribute only fires on document load — the
  reason the palette needed its componentDidUpdate focus, which still handles
  the `ddOpen` popovers). New list screens put this ref on their toolbar input.
- **Archives page gained the standard toolbar filter** ("Filter archives…",
  matches name or yyyy-mm-dd date, "N of total" count line, no-match empty
  state naming the query) **plus a 500-row render cap** — the store is 5,000+
  rows and rendering all of them janks every re-render (the remote-sites
  lesson); the cap is announced in the count line, never silent.
- Verified live headless (12 checks) incl. focus surviving typed re-renders
  and mobile emulation skipping autofocus.

### v3 is the default + standalone login page (2026-08-22)
The rename Austin asked for: `templates/core.php` (old Vue app) →
`templates/core-legacy.php`, `templates/core-v3.php` → `templates/core.php`
(git mv, history preserved). `Router::load_template` now picks:

| Condition | Template |
|---|---|
| `?ui=legacy` or `?ui=v1` | `core-legacy.php` (escape hatch) |
| route `welcome` / `connect` | `core-legacy.php` — logged-out invite/connect flows not rebuilt yet |
| route `login` | **`core-login.php`** (new) |
| everything else (incl. old `?ui=v3` bookmarks) | `core.php` (this UI) |

**`templates/core-login.php`** — standalone login page, no React/DC runtime:
Minn tokens + bundled fonts + the same theme pre-paint and `captaincore-theme`
localStorage key (a theme toggle on the page carries the choice into the app),
brand color/name from Configurations. Drives the existing open
`POST /captaincore/v1/login/` endpoint with full v1 parity: signIn (redirect on
success), TFA field revealed on "Enter one time password." / invalid-OTP,
untrusted-location verification-email info state, and a reset-password mode.
**Reset responses are read as text, never parsed** — the endpoint answers
`true` for a real account and an EMPTY body for an unknown one, and both must
render the same non-enumerating copy. Logged-in visits to `/login` redirect to
the app (that template-level redirect is also what breaks the old
shell→login→shell loop risk). Verified live headless (17 checks): logged-out
redirect → login, both themes, bad-password error, TFA reveal+focus, reset
round-trip, a REAL sign-in with a throwaway subscriber landing hydrated in the
new UI (user deleted after), logged-in `/login` redirect, `?ui=legacy` and
`/account/welcome` still serving the Vue app, and `?ui=v3` bookmarks cleaning
themselves on first navigation. Follow-ups: `welcome`/`connect` rebuilds, and
the login page shows no logo image yet (branding logo upload is still dead).

### UX round: dialogs, cookbook, defaults, handbook, new-site progress (2026-08-22)
Seven fixes from a screenshot review, all verified live headless (28 checks):

- **Branding is operator-only.** `computeSettings` derives isOp and drops the
  Branding tab + pane for customers (a customer sitting on the default
  'branding' state falls through to Providers). The save route was already
  admin-gated server-side; this closes the UI side.
- **Escape cancels every dialog.** New `closeAllDialogs()` on the Component
  class holds the one canonical patch — every modal's open flag or the state
  key its flag DERIVES from (qsDialog, bpPid, esId, plfUid, deployConfirm,
  rgHash, toolDlg…). **A new dialog must add its key there** or Escape won't
  cancel it. Escape peels one layer at a time: rollback sub-dialog → open
  `ddOpen` dropdown → context menu → all dialogs, so Esc inside a dialog's
  dropdown closes just the dropdown (verified).
- **Cookbook popup autofocuses its search** (`cookQRef`, focus flag on the DOM
  node so re-renders can't steal focus mid-typing — the termRef trick).
- **Public recipes never reveal their code.** Picking a public recipe in the
  terminal cookbook opens a Run-recipe confirm (recipe + target set named)
  instead of inserting; Run dispatches the stored content through the normal
  session job path and the scrollback echoes `$ [recipe] <title>`, not the
  code (v1 ran public recipes behind a confirm; private recipes still insert
  for review). The admin Settings › Cookbook tab is unchanged — editors see
  code there anyway.
- **Site defaults default-users editor**: added the missing Last-name input,
  and Role became a pick list (v1's roles vocabulary — lowercase value,
  capitalized label, `WP_ROLES` in settings.js) using the anchored-fixed
  `ddToggleAt` dropdown pattern, one `defRole{i}` key per row.
- **New-site provisioning streams progress into the console.** Create on
  Kinsta starts a manual dock job (expand) and `pollProviderActions` pushes
  one line per provider-action state change (`nsProgress`, deduped via a
  status|step|operation key on the job): building WP install (operation id) →
  site record created / disabling edge caching → image optimization →
  `✓ provisioned at <datacenter>` + finishJob. A chain resumed after a reload
  recreates its row mini-mode ("Resumed tracking…"); a chain that leaves the
  queue without this browser running its final step ends with an honest
  wrap-up line (`nsProgressGone`) instead of spinning forever. Jobs keyed by
  site name on `this._nsJobs`.
- **Deploys sync the environment they overwrite.** Push to production,
  pull to staging and push to another site end in `trackProviderOp`; when the
  op leaves the active list it now calls `syncDeployedEnv(siteId, env, name)`
  (app.js), a `sync-data` dock job on `/sites/{id}/{env}/sync/data` that
  reloads the open detail on finish. The deploy-to-staging chain in
  `pollProviderActions` uses the same helper. A push finished after a reload
  (or a customer's fire-and-forget push) completes in `pollProviderActions`,
  which reads `target_site_id` / `target_environment` / `target_name` from the
  `push_environment` action JSON; ops this tab tracks are claimed in
  `this._trackedOps` so they sync once. Verified with mocked provider routes
  (tracked pull, resumed push, claimed push skipped, deploy-to-staging).
- **Pull to staging creates staging when there is none.** `realPush` used to
  `return` silently when the site had no Staging row, so the confirm dialog
  closed and nothing was sent (no job, no provider action). A pull now goes
  through `realPullToNewStaging` → `POST /providers/{p}/deploy-to-staging`
  (Kinsta clones live, or backup+restores into an unlinked staging), then
  `pollProviderActions` links, toasts and syncs it. The dialog says "Create
  staging" with a no-staging-yet warning; "Push staging → production" hides
  behind `hasStaging`. `Kinsta::deploy_to_staging` / `create_staging_and_deploy`
  return a WP_Error carrying Kinsta's message instead of null/false, and a
  refused clone no longer records a keyless action. Verified with faked
  Kinsta HTTP (refused + accepted) and a clicked-through UI with mocked routes.
- **Staging builds stream progress.** The deploy job used to finish the
  moment Kinsta accepted the clone, so the dock showed nothing for the several
  minutes the build ran. `trackStagingBuild` now registers the job on
  `this._stgJobs[site_id]` and `pollProviderActions` feeds it through
  `stgProgress` (one line per status|step|operation, bar creeps each poll),
  `stgProgressDone` when run() links the environment, and `stgProgressGone`
  when the chain leaves the queue some other way. Create staging (Edit site)
  uses the same job instead of a toast. A build resumed after a reload gets a
  "Resumed tracking" row. Note: `check()` persists nothing on a 202 poll, so
  an action row showing `attempts: 1` + a 404 response is normal mid-build.
- **New sites get their customer account at request time.** With no
  customer picked, `Kinsta::new_site` creates the account (named after the
  domain) as soon as Kinsta accepts the create (or rate-limits it for a
  retry), stores `customer_id` in the new-site action, and returns
  `{ operation_id, customer_id, customer_name }`. `run()` hands that id to
  `Site::create`, which skips making its own. The account shape lives in
  `Site::create_customer_account()` (first hosting plan, sites metric 1).
  `createKinstaSite` logs "Created account …" in the dock job and calls
  `reloadAccounts()`, so DNS and share pickers list it before the site
  finishes. A refused create makes no account; a chain that fails later
  keeps it (it may already hold a DNS zone). Verified with faked Kinsta HTTP
  (accepted / refused / customer picked / Site::create hand-off) and a mocked
  dialog run.
- **Fix: customer-initiated creates orphaned by the up-front account.** A
  non-admin's new-site chain handed the server-made account to
  `Site::create` as `customer_id`, which the non-admin check rejects (the
  user does not belong to it) — "Invalid customer account", 5 link
  attempts, failed; the site existed at Kinsta but never reached the
  dashboard. `new_site` now flags the id `customer_created` (stripped from
  input), and `run()` passes it as `Site::create`'s PHP-only second
  argument, which places the site in it instead of a fresh account.
  Verified as a non-admin via wp eval (old path errors, new path does not).
- **Handbook rows are fully clickable and editable.** Row click opens the
  viewer (hover affordance); a per-row Edit link (stopPropagation) opens the
  new Edit-process dialog — v1's exact contract: `GET /processes/{id}/raw`
  seeds name / time estimate / repeat (fixed `PROC_REPEAT` vocabulary) /
  quantity / markdown description (textarea seeded via ref keyed by
  process_id), and Save PUTs the raw object back with edits applied, so
  role/created_at/user_id ride through untouched. **Roles have no picker yet**
  — the `captaincore_process_roles` vocabulary has no REST surface.

### Theme: System / Light / Dark (2026-08-18)
Topbar theme button matches Minn Admin. Preference is `light` | `dark` |
`system` in `captaincore-theme`. Click still flips light ↔ dark (from
System it locks the opposite of the current OS paint). Right-click opens
the existing ctx menu: System, Light, Dark, with a check + brand-ink on
the current pick. System follows `prefers-color-scheme` live. First visit
(no stored key) persists System; existing light/dark locks are left
alone. Icon shows the preference (half-circle / sun / moon), not the
next-toggle glyph. A head pre-paint script in `core.php` applies the
resolved surface before first paint. Shared with the marketing theme
(anchor-theme) on the same origin: both read/write this key, so a Dark
pick here is Dark on the public site. A leftover `ah-theme` value is
copied in once, then dropped. A `storage` listener keeps an open
dashboard tab in sync if the marketing toggle changes the key.

### Customer role-gating: Providers + Connect manually (2026-08-24)
Customers no longer see the Settings › Providers tab (Cookbook is now their
only Settings tab; hidden tab ids fall through to Cookbook and the
`/providers` fetch is skipped for them). In the New site dialog, Connect
manually joins Import from provider as operator-only, and its backing
route (`POST /sites`) now uses `captaincore_admin_permission_check` —
customers create sites via the request flow. Verified live with Playwright
as a customer (Cookbook-only Settings, New/Request-only dialog) and as an
operator (all six tabs + all four paths intact). Also swapped the
transactional-email / login logo to the brand app icon
(`uploads/brand/anchor-icon-tile-512.png`) — that's the `logo` field in
the `captaincore_configurations` site option (data, not code), updated
locally and on production.

### Account Plan tab is owner-only (2026-08-24)
The account-detail Plan tab now shows only for the account owner
(`full-billing`) and operators — full-access users no longer see it. This
is enforced in data, not just chrome: `Account::fetch()` now honors the
existing `tier_permissions` `plan` flag (previously unused) and strips
the plan payload down to its name (kept for the account header) for
anyone below full-billing, so addons, charges, credits and the billing
contact never leave the server. UI side (`realAccountVals`): the tab is
filtered from `accTabs` and `accTabPlan` is force-false without the
permission. Verified live with Playwright on a real account: full-access
customer sees four tabs, operator sees five; `fetch()` as the full-access
user returns `plan: {name}` only while the owner still gets the full
15-field plan + invoices.

### Live-chat banner on Accounts (2026-08-24)
A clickable banner under the accounts list ("Need a hand with an
account?" / "Chat with us") completes Home's "Get help" card flow, which
routes customers to Accounts. Clicking calls `window.Intercom('show')` —
the same command the launcher bubble uses; the boot snippet's loader stub
queues the call if the widget hasn't finished loading. Customer-only by
construction: it renders only when `window.Intercom` exists, and core.php
ships Intercom solely on customer sessions, so operators never see it.
Verified live with Playwright: banner renders for a customer and is
absent for an operator, and the click issues the `show` command (checked
via a recording stub — Intercom's real widget refuses to boot in headless
browsers, but boots normally in real ones, launcher bubble present).

### New account is operator-only (2026-08-24)
The "+ New account" header button on Accounts now renders only for
operators (`accNewShow`), and its route (`POST /accounts/`) moved from
logged-in to `captaincore_admin_permission_check` — previously any
customer could create accounts via the API (the callback attached the
creator). Customers join accounts via invites; new-customer accounts ride
the site-request flow. The legacy v1 app only ever GETs /accounts, so
nothing breaks there. Verified live: customer sees no button and the API
returns rest_forbidden 403; operator keeps the button and a live POST
succeeded (test account deleted after).

### Email forwarding column on Domains (2026-08-24)
The Domains list gained a sortable "Email forwarding" column (Active /
—), matching the DNS column's treatment. `Domains::list()` now emits a
`forwarding` boolean — true when the domain's details JSON carries a
`mailgun_forwarding_id` (the apex Mailgun forwarding zone) — and the
hydrate mapping (data.js + the post-create refetch) carries it through.
Verified live as operator: a domain with a forwarding zone shows green
Active, its sibling without one shows the dash.

### Registrar labels + Site notifications column (2026-08-24)
Registrar column now reads "External" for domains not registered through
us; registered domains show the actual registrar provider (Hover.com /
Spaceship, from a new `provider` name in the /domains/ list payload) for
operators and the configured business name (Branding settings via
CC_BOOT.name — not hardcoded) for customers. "Active" was rejected — it
would sit beside the DNS column's Active and read as a status. Also added
a "Site notifications" column: Active when the domain's bundled Mailgun
sending zone exists (`details.mailgun_id` — the mg.* zone WP
transactional email rides on), mapped through Domains::list() →
hydrate → DOM_COLS like the forwarding column. Provider-name lookups are
memoized per provider_id (3k-row list, two providers). Verified live:
operator sees Spaceship / External and a sending-zone domain shows
Site notifications Active; customer sees the business name / External.

### Registrar tab cleanup: external domains + real nameserver seeds (2026-08-24)
Externally registered domains (no registrar provider) now get a clean
Registrar tab: the Registration card says "External" with a one-line
explainer, and the registrar-only rows (Expires, Transfer lock, WHOIS
privacy, Auth code), the Contacts card, and the nameserver Edit link all
collapse (POST /nameservers and /contacts need a connected registrar).
The nameserver LIST stays — it reads from the DNS zone. Header status
line reads "Registered externally" instead of "No registrar connected".
Also fixed: the Edit-nameservers dialog seeded the design mock
(ns11.constellix.com …) into real sessions because the real layer never
overrode openNsvDlg — it now seeds the domain's current nameservers.
Verified live: external domain (customer) shows the trimmed card;
registered domain (operator) keeps every row and the dialog seeds
ns1–4.anchor.host.

### Expires row removed from Registrar tab (2026-08-24)
Domain expiry isn't wired into the platform (the /domains contract has no
expiry data — the row always rendered "—"), so the Expires row and its
renew-now affordance are gone from the Registration card, along with the
now-unused regExpires/regWarn/renewNow bindings in both layers.

### Billing column is operator-only (2026-08-24)
The accounts-list Billing column (Invoice due / Current) leaked invoice
status to account members who are not the owner. Now enforced at both
layers: `Accounts::list()` strips `metrics.outstanding_invoices` for
members who are not the account's billing user (admins keep it
fleet-wide), and the v3 list drops the whole column for customers (grid
narrows to five columns via `accGrid`/`accShowBill`). A customer's own
invoices remain on their Billing screen, which is self-scoped
(wc_get_orders by customer). Verified live: customer list has no Billing
column and the API rows carry no outstanding_invoices; operator list is
unchanged.

### Bulk-target an account's sites in the terminal (2026-08-24)
The legacy console's bulk-selection shortcut, rebuilt for v3. Two entry
points: "Open sites in terminal" in the accounts-list right-click menu,
and an "Open all in terminal" button on the account detail's Sites tab.
Both call openAccountTerminal(), which preselects EVERY environment
(production + staging) of every fleet site belonging to the account (FLEET rows now
carry accountId from hydrate; name-match fallback covers design mode) as
the terminal target set (termSel), opens the dock, and toasts the count —
the @ picker shows "N environments selected" and can refine before
running. No targets → info toast instead of an empty dock. Verified live
as a customer: a 24-site account targets 40 environments (24 prod +
16 staging), toast reads "N environments across M sites".

### Cancel a running job (2026-08-24)
Right-clicking a RUNNING row in the Activity dock's job strip now offers
"Cancel job" (finished rows keep the browser menu). cancelJob() is v1's
killCommand rebuilt: send { token, action: "kill" } over the job's own
WebSocket (the daemon's wsHandler kills the process server-side), append
"➜ Process terminated by user." to the stream, and resolve the row as
error — the daemon's socket close re-runs finishJob idempotently.
Verified live end-to-end: dispatched sleep 45 against 2 environments,
right-click → Cancel job → daemon streamed "Error: signal: killed", row
flipped to error, "Job cancelled." toast, 0 running. Gotcha caught in
verification: the ctx guard must read j.state === 'running' from the
SOURCE job entry — the mapped `running` flag lives only on the row object.

### Site invites open to shared-access senders (2026-08-24)
An agency managing a customer site could not use Share Access — the
invite handler resolved the target to the CUSTOMER account (customer_id
wins over account_id, deliberately: inviting into the agency account
would hand the new person the agency's own sites) but then required the
SENDER to be a member of that same customer account, which agency staff
never are. Sender authorization now accepts full / full-billing on ANY
account that grants the site (owning, customer, or shared via the
AccountSite pivot) while the invite still always lands in the customer
account. Two adjacent fixes rode along: the Account object is now
constructed pre-authorized (the plain constructor silently drops the
account id when the sender is not a member, which would have created a
broken invite), and the Share dialog names the real reason on 403
instead of the generic "Error sending invite." (api() throws before the
body is readable). Verified locally with captured mail on a customer
site with an agency owner: agency full member sends and the invite row
lands on the customer account; sites-only tier and unrelated users stay
denied; admin unchanged.

### DNS records restored after Constellix endpoint guard (2026-08-25)
Every DNS read came back empty ({records: [], nameservers: [...]}) after
the security-hardening pass added endpoint_is_safe() to the Constellix
wrapper — it rejects any endpoint containing "?" (path/query smuggling
guard), and six call sites passed their query string INSIDE the endpoint
("records?perPage=100" → get() returned null, which read as "no records"
with no error). Nameservers survived because that call has no query.
Fixed by moving the query args to the wrapper's $parameters array (its
sanctioned path — it appends http_build_query itself) in
captaincore_dns_func, DnsCLI::fetch_records and Domain::zone. Mailgun
builds its own query internally and Kinsta/Spaceship have the guard but
no query-carrying callers, so Constellix was the only breakage. Verified
live: /dns/{id} returns 17 records + 4 nameservers for a real zone, the
BIND export renders 45 lines, and `wp captaincore dns list` prints the
record table again.

### Domain account assignment (2026-08-25)
The legacy Edit Domain dialog's account assignment, rebuilt for v3. On
the domain detail header, operators see a ✕ on each account chip
(unassign, with confirm) and a "+ Assign…" affordance opening a
searchable account picker (mirrors the site assign dialog; separate
dma* state keys). Both paths PUT the FULL desired list to
/domains/{id}/account — assign_accounts() diffs against the
AccountDomain pivot — with the domain's current provider_id riding
along, because the endpoint writes provider_id unconditionally and
omitting it would clear the registrar link (DOMAINS hydrate rows now
carry providerId for this). The account row also renders for operators
when EMPTY so an unassigned domain can be assigned. Customers see the
plain chips, no controls. Verified live: assigned a second account to a
real domain (pivot row created, chip + toast), unassigned it (pivot
restored), customer view clean.

### Per-account Site defaults tab (2026-08-25)
The account detail gained a "Site defaults" tab (between Domains and
Plan) for admins AND full-access members — sites-only/domains-only tiers
see neither the tab nor a working route (PUT /accounts/{id}/defaults now
tier-gates full/full-billing; previously ANY member could write). The
tab shows the summary rows (default email / timezone / recipes / users)
and Edit reuses the SHARED fleet Site defaults dialog from settings.js:
state.defTarget (set by openAccDefaults) routes saveDefaultsReal() to
the account endpoint with the { defaults: {...} } body shape, seeded
from the account's own defaults (this._accDefSeed) rather than the
fleet set, and reloads the account bundle on save. openAccDefaults
calls loadSettings() so the recipe chips populate. Verified live: a
full-access customer edited the timezone through the dialog (users
array preserved through the merge), the DB row updated and the tab
re-rendered; sites-only PUT denied server-side; admin sees the tab.
Test data restored after.

### Invoice payment section (2026-08-25)
Payable invoices (pending/failed/on-hold) now end with a Payment card:
the customer's saved methods as selectable radio rows (default
preselected, "Default" chip, unverified ACH excluded), a "Pay $X"
button that pays with the SELECTED method (pay-invoice's payment_id
branch, which also sets it primary — richer than the v3 comment
claimed), and "+ Pay with a new card" which reuses the Stripe add-card
dialog in pay mode: submit hits pay-invoice's source_id branch (adds the
card, pays, sets primary in one step). The dialog title/button flip to
"Pay with a new card" / "Add card & pay" via cardPayInvoice (consumed
from an instance var so the Billing screen's plain add-card is
unaffected). /billing/ lazy-loads the first time a payable invoice
renders. No saved methods → an inline prompt plus the add-card path.
LOCAL VERIFICATION GOTCHA: WC Stripe's
woocommerce_get_customer_payment_tokens filter re-validates tokens
against the Stripe API and strips ALL saved cards in this offline env
(the Billing screen's methods tab is equally empty locally) — verified
by bypassing that filter with a temp mu-plugin + seeded token: section
renders card row/chip/Pay button correctly; no-methods and pay-mode
dialog (Stripe element mounted) verified without the bypass. Seeded
token and mu-plugin removed after. Payment itself NOT test-fired
locally (no live Stripe) — smoke the pay path on prod after deploy.

### Invoice pay flow: single bottom surface + inline confirm (2026-08-25)
The header "Pay now" button is gone — it fired the old browser confirm
promising "your default payment method", which reads as broken for a
customer with NO saved method. The Payment card at the bottom is now the
only pay surface. Its Pay button no longer uses confirm(): it swaps the
footer into an in-UI confirm row naming the exact method ("Pay $X with
Visa ··NNNN?" · Cancel / Confirm payment). Selection + confirm state
reset when opening an invoice. The billing-list row "Pay" buttons (same
blind default-method confirm) now just open the invoice. Verified live
with the token-filter bypass: no native dialog fires, confirm row names
the card, Cancel restores the footer; a no-method customer sees neither
header button nor Pay — only the add-card path. Fixtures removed after.

### Customer domain-add fixed + clone-source check across duplicates (2026-08-25)
A customer agency reported domains "not there" after adding and missing
clone templates. Three findings. (1) v3's New-domain dialog was broken
for customers: POST /domains REQUIRES site_id for non-admins (the domain
pivots to that site's customer account) but the dialog only ever sent
account_id, and ndCreate swallowed every server rejection with
console.warn — adds silently failed. The dialog now shows a Website
picker for customers (Account stays operator-only), sends site_id, keeps
the dialog open until success, and surfaces every failure as an error
toast. Verified live: customer add round-trips ("<domain> added", zone
created), missing-site guard toasts, operator dialog unchanged; test
domain + zone deleted after. (2) The kinsta new-site clone-source check
resolved provider_site_id to the FIRST matching row only — it now passes
if ANY row with that provider_site_id is reachable by the caller.
(3) DATA root cause for the customer: 13 of their template sites had
NULL provider_site_id, so v3's clone list filtered them out and legacy's
hardened clone check rejected their UUIDs as unknown ("Permission denied
for the clone source"). Backfilled 12 on prod by matching Kinsta display
names (provider-sync auto-resolve was ambiguous for all of them — its
first-label needle is too loose); one site has no Kinsta match at all
(likely moved) and stays unmapped. Clone check simulated as the
customer's owner: PASSES.

### Kinsta provider picker in New site (2026-08-25)
v1's Hosting Provider select, rebuilt: the New-site Kinsta path now
offers a Provider row when the caller can use more than one Kinsta
connection — the house connection (labeled with the configured business
name) plus any kinsta provider rows /providers returns (self-scoped:
an agency with its own Kinsta company sees theirs; admins see all).
Selecting a connection re-verifies THAT provider's token, resets the
clone source, and filters Clone-from to sites on the SAME connection
(FLEET rows now carry providerConnId from /sites/) — Kinsta cannot
clone across companies, which is why an agency's templates never
appeared under the house connection. The create payload sends the
chosen provider_id (server already enforces ownership for non-admins:
provider row user_id must match). Single-connection users see no new
UI. Verified live: admin house connection lists 1,992 clone sources
with zero agency-template sites, switching to the agency connection
lists 707 including their templates; the agency's provider-owner user
sees both options; a plain customer sees no Provider row.

### Remove is always offered on payment methods (2026-08-25)
The Payment methods row nested BOTH row actions inside the canPrimary
gate, so the primary method — always the case for a customer's only
method — showed neither Set primary nor Remove, leaving no way to take
a card off file. Remove now renders on every row; Set primary stays
non-primary-only. The server never had the restriction
(delete_payment_method removes the default fine and promotes another
token when one exists). Verified live with the token-filter bypass: a
sole primary card shows the Primary chip + Remove (no Set primary),
Remove deletes it (confirm → row gone, "No payment methods on file.",
0 WC tokens). Fixture removed after.

### Domain mappings: tools entry + verification records (2026-08-25)
The legacy "domain mapping" feature already landed in v3 as the site's
Inventory › Domains tab (provider-backed list/add/delete/make-primary
for Kinsta + Rocket.net, per-domain verification-record fetches on the
server). Two additions finish it: (1) a "Configure domain mappings"
tile in the site's Actions/tools grid (Kinsta/Rocket.net sites only)
that jumps to that tab and triggers the load — one surface, no
duplicate popup UI; (2) Pending DNS rows now SHOW the verification
records Kinsta wants (type chip · name → value · copy button) — the
server has always fetched and returned them (and auto-provisions them
into Constellix when we host the zone), but the UI dropped them,
leaving "Pending DNS" unactionable. Checked our calls against Kinsta's
OpenAPI: add ({domain_name}, defaults quick/wildcardless), delete
({domain_ids:[…]}), change-primary ({domain_id,
run_search_and_replace}) and the verification-records endpoint all
match the spec. Verified live on a real Kinsta site: tool tile present,
click lands on Domains with live mappings (Primary/System/Active chips,
Make primary + Delete); tile absent on a non-provider site.

### Verify button re-injects DNS on pending mappings (2026-08-25)
Pending rows on the site Domains tab now carry a Verify action: POST
/sites/{id}/{env}/domains/verify { domain_id } → the new
Kinsta::verify_domain() re-fetches the domain's verification records
(empty = verified now → success toast + immediate reload) and FORCE
re-runs auto_provision_dns, bypassing its 1-day transient cache — the
reason a failed or premature first pass could not be retried.
auto_provision_dns now returns a status (no_creds / cached / not_ours /
no_zone / provisioned / exists) and the toast tells the user what
happened, including "DNS is not hosted here — add the records shown"
when we do not run the zone. Env resolution extracted into
resolve_env_id() shared with get_domains. Dispatch rides the standard
Provider::call_static_method path so non-Kinsta providers return a
clean not_supported. Verified live: verify_domain + the REST callback
against a real ACTIVE Kinsta domain return {active:true}; the pending
case was exercised manually on production for the customer site that
prompted this — its hosted zone existed but was EMPTY, both
verification records were injected via the exact same Constellix calls,
zone now serves them. UI note: the button renders only for pending rows
(none exist locally to screenshot).

### DNS injection trailing dot + make-primary on pending (2026-08-25)
Two follow-ups from the first live use of the Verify flow. (1) The
records injected into Constellix posted Kinsta's CNAME target verbatim
("…kinstavalidation.app") — Constellix treats a dotless host target as
relative to the zone and appended the origin, breaking resolution (a
second session caught and fixed the live record). auto_provision_dns
now appends the trailing dot to CNAME/ANAME values; TXT stays verbatim.
(2) "Make primary" was gated on is_active, so a pending domain offered
no primary action — Kinsta's change-primary accepts any mapped domain,
so the gate is now just non-system/non-primary, with the confirm
carrying an extra unreachable-until-DNS warning when the domain has not
verified.

### New-site chain: orphaned Kinsta creates diagnosed + fixed (2026-08-25)
A customer's new site was created at Kinsta but never linked into
CaptainCore (manual link needed). Root cause chain, confirmed in prod
nginx error logs ("Undefined array key site_id" during
/provider-actions/{id}/run, twice in one day): Site::create's hardened
provider_id ownership check required verify_ownership(), which
hard-rejects the HOUSE connection (user_id 0) for non-admins — so every
customer-initiated Kinsta create failed validation with "Invalid
provider", ProviderAction::run() read $response["site_id"] blind, and
the chain marched on to "done" with the error discarded. Three fixes:
(1) Site::create now applies the same policy as the new-site route —
the house connection (user_id 0) is the shared default anyone may
provision on; ownership is required only for other connections
(validation matrix verified: customer+house passes, customer+foreign
rejected, admin unrestricted). (2) ProviderAction::run() no longer
reads create's result blind: no site_id → retry_or_fail_link() logs the
error, stores it on the action (link_error), returns the chain to
"waiting" so the next poll retries (heals transient gaps like SSH
details not provisioned yet), and fails LOUDLY after 5 attempts.
(3) check()'s 404/500 tolerance raised from 10 to 30 attempts (~5 min of
polling) — Kinsta operations can 404 while queued, and a second create
that day was marked failed at attempt 10 while Kinsta completed it.

### Remove payment method from the invoice payment section (2026-08-25)
Each saved-method row in the invoice Payment card now has a Remove
action (stopPropagation so it does not toggle the radio selection):
confirm → DELETE /billing/payment-methods/{token} → toast, clear the
selection if it pointed at the removed method, reload /billing/ so the
section re-renders. Verified live with the token-filter bypass: a sole
default card shows Remove beside the Default chip; removing it empties
the WC tokens, the section falls back to the no-methods prompt and the
Pay button disappears (only add-card-and-pay remains). Fixtures removed.

### Filter-to-console on the Sites list (2026-08-27)
The legacy "filter sites, then target them in the console" flow, rebuilt
for v3 with two entry points on the Sites list. (1) A "Console · N" chip
appears beside Clear whenever any filter narrows the fleet (search,
facets, or label chips) — clicking hands the WHOLE filtered set (every
page, not just the visible one) to the dock terminal. (2) "Open in
console" joins the bulk-selection bar's actions for a hand-checked
subset (selection is kept for refining). Both call openSitesTerminal(),
the sites-list counterpart to openAccountTerminal(): each site row
resolves to its Production environment (first-environment fallback,
matching the bulk-tools convention), termSel is preselected, the dock
opens, and a toast names the count — the @ picker shows the selection
and can refine it before running. The chip is deliberately absent with
no filters active so a stray click can't target thousands of sites.
Verified live via Playwright on anchor.localhost: search "anchor" →
"Console · 14" chip → dock opens with "@ 14 environments selected",
toast "Terminal targeting 14 production environments · filtered sites";
checking 2 rows → bulk bar shows Open in console → "@ 2 environments
selected" with the selected-sites toast.

### Fixture account default scrubbed from New domain / New site (2026-08-27)
The design-mode dataset's fictional account survived hydration as the
SELECTED value of two pickers ("Bloom & Branch Floral"): New domain's
Account and New site's Request-tab account. The options list was always
real (accounts are named after their primary domain, so they read like
domains); only the preselected value was fake, and submitting untouched
posted account_id:"" — server-guarded ("Account can't be empty." /
"Pick an account" toast), so no mis-assigned records, just a dead end.
Both dialog openers now reseed on open when hydrated: an unmatched value
drops to "Select an account…" (a sole account preselects itself), and
ndCreate gained the operator-side guard toast naming the fix before the
round-trip. Verified live: New domain opens showing the placeholder.

### Users page: deep link + Gravatar thumbnails (2026-08-27)
Users joins the router maps (ROUTE_SEG/SEG_ROUTE), so /account/users is
a real address — deep-linkable, back/forward-safe, synced when the
sidebar navigates (Router.php already served the SPA for any /account/*
path; the segment just wasn't mapped, so the URL sat at /account/). List
monograms now try Gravatar first: emails hash with crypto.subtle SHA-256
into a batched cache (one setState per batch), the <img> overlays the
initials circle with ?d=404 + thumbFallbackRef, so a missing gravatar
404s the img, hides it, and the monogram stays. Verified live via
Playwright: direct load of /account/users lands on the page, sidebar
round-trip keeps the URL in sync, and the first screen showed 10 real
avatars with the rest falling back to initials.

### Nearest-datacenter picker in New site (2026-08-27)
A customer-suggested flow: pick the datacenter from the CUSTOMER's
location (which can be anywhere — browser geolocation is deliberately
not used). A map-pin button beside the Datacenter dropdown opens an
inline panel: type the customer's city or address, Search (Enter works;
fires only on demand) geocodes it through Photon (komoot's keyless
CORS-friendly OSM geocoder — Nominatim itself answers browser/curl
traffic with "Access denied", found the hard way), pick the right match
from the suggestions, and every datacenter renders ranked by
great-circle distance with miles per row. The nearest auto-selects into
nsDc immediately; clicking any ranked row overrides. NS_DATACENTERS
entries now carry city-center lat/lng. Distance is a latency proxy, not
a measurement — plenty for choosing between regions. Verified live via
Playwright: "Lancaster, Pennsylvania" → Ashburn (US East) 93 mi
auto-selected (Toronto 295, Montreal 402, Chicago 604 behind it);
"Berlin, Germany" → Frankfurt (DE) 263 mi (Amsterdam 358, Zurich 415).

### Kinsta site name limits enforced in the input (2026-08-27)
The New site (Kinsta path) name field previously accepted any length and
only errored on submit. It now matches what Kinsta actually enforces:
maxlength=32 on the input (MyKinsta hard-caps the display name at 32;
the API docs publish no constraint, but MyKinsta's own form and its
"use at least 5 characters" floor are the live rules) plus a character
counter beside the field (n/32, --bad red while the trimmed name is
under 5 or over 32, ink-dim otherwise). The existing createKinstaSite
5–32 submit validation is unchanged and stays the backstop for a long
name carried over from another tab. Verified live via Playwright:
typing 40 chars stops at 32 with a dim 32/32 counter; "abc" renders a
red 3/32.

### Account Invoices tab + Setup plan state (2026-08-31)
The account page gains an Invoices tab, v1 parity with the legacy account
dialog's invoice data table (Order / Date / Name / Total / Status, plus
View and PDF per row). The rows were already in the bundle — Account::
fetch attaches `invoices` only for an admin or a full-billing member — so
the tab carries the same owner/administrator gate as Plan and needs no
new route. View routes into the shared invoice page; openInvoice now
takes a `from` origin so the back link reads "← <account name>" and
returns to the account's Invoices tab instead of dumping an operator into
their OWN Billing screen. Verified live via Playwright: operator sees the
tab on an account with 321 orders, an account owner (customer role) sees
it with real rows, a full-access non-owner sees neither Invoices nor
Plan, an account with no orders shows "No invoices yet.", and the round
trip account → invoice → back lands on the Invoices tab.

The Plan card also learns the inactive state. An account with no
next_renewal is deactivated (Accounts::update_plan and the renewal cron
both read an empty renewal as inactive, and the estimate section already
hid itself), so the card now shows a "Hosting plan not active" notice and
the primary button reads "Setup plan" instead of "Edit plan" — the same
place v1 showed its "Hosting plan not active" alert. Operators get the
longer prompt naming the fix (set a next renewal date); owners get the
bare sentence, since the Edit plan button stays operator-only and their
path is Request changes. The em-dash placeholder rows drop out while
inactive too (Next renewal, Addons, Credits), so the card shrinks to what
is actually configured instead of stacking blanks above the setup prompt;
an active plan keeps the full grid, where a missing addon or credit line
is information. Verified live in both roles.

The Sending tab's DNS verification table now lists the **MX records** too.
Mailgun splits its requirements into `sending_dns_records` (SPF, DKIM, the
tracking CNAME) and `receiving_dns_records` (the two MX rows), and the table
was only rendering the first set, so a domain could show every row Verified
while the MX pair it also needs was nowhere on screen. Both lists render in
one table now, with an MX row's priority riding in front of its value the way
a zone file writes it (`10 mxa.mailgun.org`). The card header also gained a
**Copy DNS records** button, the v1 `copyMailgunRecordsToClipboard()` parity
piece — same plain-text block (Type / Name / [Priority] / Value per record,
under a "Mailgun DNS Records for <domain>:" heading) so it can be pasted
straight into a ticket or handed to a customer's DNS provider. Verified live
via Playwright on a customer domain: five rows (TXT, TXT, CNAME, MX, MX) and
the clipboard round trip matching the legacy format.

The Registry tab learns the second axis of risk: **whether the code runs**.
Severity is a property of the component, and the tab was sorting by it alone,
so a deactivated plugin with a long scary key_issue could sit second on the
page above every vulnerability that can actually fire. WP already reports each
component's activation state in `$environment->plugins` / `->themes`, and
`SiteAuditCoverage::extract_components()` was dropping it on the floor; it now
carries `state` through to each coverage row (`active`, `inactive`, `must-use`,
`dropin`, `active-network`, and a theme's `parent`).

The tab reads that as loaded / not loaded. Everything but `inactive` loads,
including a parent theme of the active child. A pill is spent only where it
changes how the row reads: `inactive` says the code does not run, `must-use`
and `dropin` say it runs and cannot be switched off, so neither has the usual
deactivate mitigation. A parent theme loads exactly like any active component
and takes no pill, since a badge in that slot reads as a caveat. Within each
kind group, code that runs sorts above code that does not
(the server's severity order is preserved inside each half), the deactivated
tail is dimmed behind a "Deactivated" divider, and a `not loaded` filter chip
isolates them. Above the coverage bar a headline states the thing the chip row
cannot: "1 critical, 9 high on code that loads · 5 flagged components
deactivated", counted off `components` rather than the possibly-cached summary
so the sentence and the rows can never disagree.

Deactivated is deliberately NOT relabelled to a lower severity. A plugin's
standalone PHP files stay reachable over HTTP while it is deactivated, so a
missing-ABSPATH direct-request bug is unaffected by activation state; the
divider says so in as many words, and the demotion is order and weight only.
Doing this precisely would need a per-finding reachability flag from the
registry (does this path require the plugin active?) — `vuln_type` is already
on the per-hash detail, so that is the natural follow-on.

A deactivated vulnerable plugin is attack surface with no upside, so its
right-click menu gains "Delete plugin…" (themes too), reusing the Plugins
tab's own confirm + job + resync path rather than a second delete flow.
Verified live on a customer site: 7 not-loaded components split out of 92
plugins, three highs moved below the fold, the pills render for `inactive`,
`must-use` and `parent theme`, the chip filters to exactly the deactivated
set, and the delete item appears only on not-loaded rows.

Cleared the four PHP 8.x deprecation notices the whole tree emitted under
`php -l`. Three were optional parameters declared before required ones
(`Quicksave::filediff`, `Quicksave::rollback`, `ProcessLog::insert`) — PHP
already treated those defaults as required, so no caller could ever omit them
and every call site passes all arguments; dropping the dead defaults is a
runtime no-op that just stops the notice. The fourth was `${var}` string
interpolation in the logged-in `wpApiSettings` inline script, now `{$var}`.
Deprecated since 8.0 and 8.2 respectively, both slated for removal, so this
is also PHP 9 groundwork. `php -l` across every non-vendor file is now silent.

Schema migrations now run automatically from every context that matters, not
just wp-admin. `captaincore_maybe_upgrade_db()` was hooked to `admin_init`
alone, and almost nothing here is a wp-admin request: operators work in the
/account SPA (a front-end rewrite), the CLI posts to the REST ingest, and the
fleet cron shells out to `wp captaincore ...`. None of those reach admin_init,
so a schema release could sit un-migrated until somebody happened to open
wp-admin — and a WP-CLI command would meanwhile run against the old tables.
The guard now also hooks `init`, which covers all four, with WP-CLI allowed
through the capability gate (no user context, already root-equivalent) and
everything else still required to be an authenticated network administrator,
because init and admin_init both run BEFORE the authentication check in
admin-ajax, admin-post and the REST API. The gates are ordered cheapest-first
so anonymous front-end traffic never reaches the option read.

`DB::upgrade()` returns its result instead of echoing it. The echo was being
swallowed by an output buffer at one call site and not at the other: the
activation hook called it bare, so activating the plugin printed migration
text into WP's "the plugin generated N characters of unexpected output"
check. `wp eval 'echo CaptainCore\DB::upgrade();'` still prints, because it
echoes the return value itself, and it now reports the already-current case
too. The automatic path decides success by re-reading the schema version
rather than parsing the message, wraps the pass in catch(Throwable) so a
failed migration cannot white-screen the page it fired on, and moves
ob_end_clean into the finally so a throw cannot leak a half-open buffer.

Verified live by rolling captaincore_db_version back to 50 and watching each
context: a plain `wp` command migrates to 52 with no stray stdout, /account as
a network admin migrates with nothing leaked into the HTML, and an anonymous
front-end hit and an unauthenticated REST ingest both correctly leave it at 50.
(Reading the option needs `wp --skip-plugins`, or the read triggers the
migration it is measuring.)

### Email forwards: inline edit + delete confirm (2026-09-18)
The Email forwarding tab could add and delete an alias but not change one,
which the legacy dialog did through `PUT /domain/{id}/email-forwards/{route}`
(the route and `Domain::update_email_forward()` were already there; only the
row was missing the affordance). Each forward row now has an Edit link that
swaps the row for the same two-field form as the add row, pre-filled with the
alias and its comma-joined recipient list, with Save / Cancel. Save PUTs
`{ name, recipients[] }`, toasts a WP_Error body (api() resolves 4xx JSON
rather than rejecting), and reloads the list; the design layer in app.js
carries the same keys so the preview keeps rendering the rows. Delete gained
the confirm the legacy UI had, since one click used to drop a live alias.
Verified via Playwright on a local domain with the forwards routes mocked
(no Mailgun key locally): Edit opens with the current values, Save sends the
PUT with the edited alias and split recipients, the row re-renders from the
reloaded list, Cancel restores the row, no console errors.

### Security → Coverage: fleet coverage map (2026-09-21)
The Coverage tab gained the WP Registry / WP Manifest style map: one cell per
plugin (or theme, via a toggle) across active production sites, laid out in
install order, colored by the worst audited build present on the fleet.
`GET /security-coverage/map?type=plugin|theme` (manage_options) aggregates every
production environment's components by slug, resolves each content hash
against the four registry manifests in the ADMIN projection (embargoed
findings count here, unlike the customer Registry tab), and returns positional
rows plus a summary (install-weighted coverage, audited/gap counts, tier
counts). The result sits in a 10-minute transient; `refresh=1` (the card's
Refresh link) bypasses it. `GET /security-coverage/hash/{hash}` returns the
admin-projection findings for a cell's primary build, through
`SiteAuditCoverage::findings_by_hash( $hash, false )` (new `$public` arg,
default true, so every existing caller stays public).

The grid is built outside React: ~6k cells with a hover tooltip would crawl
through setState, so the board's `ref` writes the cells once per payload and a
delegated listener drives the tooltip, keyboard focus, and click. Clicking a
cell opens the same findings dialog as the site Registry tab; the dialog
builder moved out of `computeRegistry` into `regDialogVals(s)` so both routes
render it, and it gained an optional fleet-context line ("Installed on N sites
· x of y builds audited · showing the worst build, on N sites") and an
unaudited-specific empty text. Legend chips toggle tiers dim; the tier colors
are the Minn tokens (ok / warn / bad and two color-mix steps).

Verified via Playwright as a local administrator: 5,990 plugin cells in 1.9 s
from the transient (12.7 s cold, mostly the four manifest fetches), tooltip
text and position, click → dialog with 19 findings for the worst build,
legend chip dims a tier, Themes toggle loads 1,778 cells, light mode, no
console errors.

**Follow-up (2026-09-21): flagged builds no longer set the verdict.** A
nulled Smush Pro copy on one site was coloring the whole slug MALWARE on the
production map. A nulled or malware-flagged build says something about the
site carrying it, not about the plugin, so the map now mirrors the registry's
own public rollup: those hashes are excluded from the worst-build pick and
tracked separately (sites on a flagged build, flagged build count, the
most-installed flagged hash; row columns 11, 16, 17; transient key bumped to
v2 so a cached old shape is never served). The cell wears a red ring, the
tooltip gets a red "N sites run a nulled or malware-flagged build" line, the
legend gains a "flagged" highlight chip (dims every unflagged cell), and the
dialog opens the worst legitimate build with an "Open the flagged build →"
link, whose own dialog links back. Verified via Playwright locally on the two
flagged slugs: tooltip, both dialogs, the back link, the chip, no console
errors.

### Settings → SSH keys: add a key, set the primary (2026-10-05)

The SSH keys tab could only list and delete. Adding a key or choosing the
primary one meant the legacy UI, and the card still carried the design
sample's inline "Add key" input (one line, asking for a public key), which
did nothing on a real install. Keys here are the private keys the CLI uses
to reach sites, so the card is now titled SSH keys and says so.

- **+ Add key** opens a dialog (name, private key textarea, "Use as the
  primary key" toggle, on by default only when no key is primary).
  `POST /keys` has the CLI install the key with `captaincore key add` and
  keeps the record only when that returns a fingerprint; a refused key
  answers 400 with the CLI's reason, shown in the dialog, which stays open
  with the key still pasted. A public key is caught in the browser first.
  The pasted key is cleared from state when the dialog closes.
- **Make primary** on every other row (confirm) calls `PUT /keys/{id}/primary`,
  which stores `default_key` and syncs the configuration to the CLI.
- The Primary badge now follows `primary` from `GET /keys/` (the key id in
  `default_key`, what the CLI actually falls back to) instead of the per-user
  `main` column, which can disagree with it.
- Deleting the primary key warns that sites without their own override
  will stop connecting.
- Full MD5 fingerprint per row (ellipsis on narrow screens).

Verified via Playwright as a local administrator with every keys route
mocked (nothing reached the CLI): card, typing in the dialog keeps every
keystroke, public key refused without a request, CLI refusal keeps the
dialog and the key, add + primary sends `POST /keys` then
`PUT /keys/9/primary`, Make primary via the confirm, cancelled primary
delete sends nothing, 390px width without horizontal scroll, dark mode.


Container cards on the server page (2026-11-15): the Containers card on `/account/servers/<id>` is now a grid of cards by default (`serverCtVals` in servers.js, styles `.cc-ct-*` in app.html). The whole card opens the container page (Enter too); the site line opens the site at that environment (stopPropagation), with the environment as a small badge. Each card: container drawing, name, Running/Stopped pill, a colored top edge (brand when running, warn when stopped, grey for leftovers), memory and disk meters against the container's limit and volume quota (`disk_quota` from `node stats`), and CPU, IP and SSH port. Order: site containers by site and environment, then unlinked ones, then leftovers (removed sites, replaced roots, image builds) dimmed. Grid / List in the card header switches to the previous table; the choice is kept per browser (`cc.servers.ctView`). Verified light, dark and 390 px (no sideways scroll), card → container page, site line → site, List survives a reload.

Site page header and health cards (2026-11-15): the environment tabs are one colored pill, "Production · Kinsta ▾" (site-overview.js `siteHeadVals`; dot green for Production, orange for Staging, brand for the rest), that opens a menu of every environment with where it runs (the environment's `host`: Kinsta, our servers under the brand name, …), its WordPress, PHP and storage, a check on the current one, and + Add an environment when allowed (`envAddShow`). Uses `ddOpen = 'env'` with the shared backdrop, so Escape and outside clicks close it. The site's screenshot sits beside the name once it has loaded (`thumbReady` preloads it; a missing file shows nothing). The line under the name is the account; versions, visits and storage moved into the cards. Section tabs are underlined (`.cc-site-tabs`, a fade on phones shows they scroll). The Overview opens with five health cards (`healthCardVals`) instead of Visits/Backups/Versions/Timeline tiles: Uptime (the environment's new `uptime` {monitored, down, since, code} from open `monitor_incidents`, added by `Site::environments`), Last backup (newest restic snapshot from the prefetched list, amber after 48 h; the recorded `backup_count` when the list comes back empty; "Daily, on the server" for an environment on our servers with no restic backups; the backup check's issue when `backup_health` is not ok), Updates (off, or the newest update-logs run kept by loadQuicksaves as `real.lastUpdate`, amber when it failed or is over 14 days old), WordPress (version, PHP, storage) and Visits (weekly, with the 14-day bars on production only). Each opens its tab. Nothing records pending plugin updates, so the Updates card reports runs, not a count. Cards show an ellipsis until the environments load. Verified as operator and customer, light and dark, 390 px.

Sites list status (2026-11-15): `Sites::list()` gives each site `health` {state, label, since?, detail?} from two queries for the whole list (`list_health`): removed → "Removal requested"; an open uptime outage → down ("Down for 4 minutes"); the production backup check failed (`backup_health`, written by `captaincore backup verify` after each backup) → attention, "Backups behind" when the issue is a stale snapshot (over 36 h), else "Backups failing"; operators only, the last sync could not connect (`connection_errors`) → "Can't connect"; otherwise "No issues". sites-status.js renders it: a Status column after Site (sortable; down, attention, removed, then the rest), Status: Down / Needs attention filter chips with counts (`fStatus`, shown only when there is something to show), the card and list views, and every health dot (`siteHealthOf`; the old dot read update and vulnerability counts that real sites never carry, so it always said Healthy). The Provider column is operators' only and the account line under a site's name shows only for operators or someone with more than one account. Environment chips are Production, Staging, then the rest, two chips plus "+N" (`siteEnvChips`). Under 700 px the Table view shows as cards unless Table is picked there (`sitesViewVals`, `viewForced`). Not here: a last-backup time per site (the backup check stores only ok/failed) or pending update counts (nothing records them).

Site Overview layout (2026-11-15): left column Connect, Domains, Visual captures; right column Deploy, Tools, Settings, Accounts. Connect (site-overview.js `connectVals`) keeps the Credentials rows and their copy/reveal/open handlers: Site URL and WP admin on top, then SFTP / SSH / Database tabs (`connTab`), Copy all on SFTP (the old Copy SFTP info), Open phpMyAdmin on Database, a one-line note per tab. Domains shows five, then Show all (`overviewDomainVals`, `domAll`). The Environment card is now Settings with only what the health cards do not show (operators: managed updates, the uptime monitor switch, Update settings; customers see it only for a multisite's subsite count). Deploy leads with Deploy between environments when it applies, then the staging/production shortcuts. Tools shows Run managed update, Maintenance mode and Configure domain mappings with a line each (`primary` in tools.js); More tools (`toolsMore`) lists the rest, every tool with a plain description; removal links stay at the bottom. Verified operator and customer, light, dark and 390 px.

Add environment on a Kinsta site with only production (2026-11-15): the dialog opens with a Where choice, Staging at Kinsta (selected) or On our servers (`eaWhere`, `envCanKinstaStaging`: provider kinsta, linked, has Production, no environment named Staging). Staging at Kinsta hides the our-servers form and Create staging runs `realPullToNewStaging`, the same Kinsta staging build as Deploy → Pull production → staging (Kinsta copies between its own environments faster than a restore onto our servers). Any other site goes straight to the our-servers form as before.

Site address in the header (2026-11-15): Site URL and WP admin left the Connect card for the header line beside the environment switcher (`headLinkVals` in site-overview.js): Visit site with a globe (a fixed label so a long address never pushes the header buttons onto a second line; the address is its tooltip), opening the environment's address in a new tab (`safeOpen`), a copy button, and WP admin ↗ (hidden for plain sites). They follow the environment switcher. Connect now starts at its SFTP / SSH / Database tabs. Address hover card (2026-11-17): hovering Visit site shows a small card under it with the full address (mono, select-all) and a Copy button, in place of the browser tooltip (`.cc-url-hover` / `.cc-url-pop` CSS in app.html, no JS: :hover/:focus-within, a short show delay, an invisible bridge so the pointer can cross into the card). On pointer devices the separate copy icon hides; on touch the card is off and the icon stays.
The account in the header is now a building icon after WP admin (`dAcctIcon`, tooltip and label "Account: <name>", opens the account), so a long account name never crowds the line. "Plain site" shows as text only for plain sites (`dHasMetaPost`).

Site settings for every host (2026-11-15): the Overview's Settings card now starts with PHP, Cache and Redirects for anyone who can see the site, customers included, whenever the environment runs on our servers or at Kinsta (site-settings.js `siteSettingsVals`, keys prefixed `sset` because tools.js already owns `ssRows`). One control per setting, whichever host: `GET/POST /sites/{id}/{env}/host-settings` and `POST /sites/{id}/{env}/cache/clear` (captaincore.php, gated by `captaincore_verify_permissions`, not admin). Our servers: a hosting revision built on the settings the site actually runs (`captaincore_site_settings_base`: when the newest revision failed to apply, the newest applied one, so a failed change is not retried), then `host apply`; cache clear is `host cache clear`. Kinsta: `Providers\Kinsta::php_version` (live `container_info.php_engine_version`), `set_php_version` (`PUT sites/tools/modify-php-version`, versions 8.2 to 8.5) and `clear_cache` (`POST sites/tools/clear-cache`). Redirects exist on our servers only (Kinsta's API has none) and go through the same `HostConfigs::sanitize` checks as the Hosting tab, so nothing a customer types can reach the edge's config beyond a path or URL. PHP and Redirects open dialogs (Escape closes both); the card shows "Applying a change…" while a revision is pending and the reason when the last one failed. Every action leaves a timeline entry. Verified on 2912: Kinsta cache clear on production; on Development (our servers) a redirect (301 at the edge), cache clear, PHP 8.4 → 8.3 → 8.4 (8.3.36 in the container); a customer sees the card on their Kinsta site and gets 403 on a site they cannot access. Found on the way: the node tool's PHP switch was failing (CLI fix 99d3e48).

Restart PHP, SSH keys and the database on our servers (2026-11-15): the Settings card's PHP row has Restart beside Change… (`POST /sites/{id}/{env}/restart-php`: Kinsta's restart-php API, or `node restart <server> <container> php` on our servers, which answers with the site's health). Our servers take SSH keys only, so environments there get SSH keys in Connect (SFTP and SSH tabs: "SSH keys · Manage…", dialog in site-settings.js `siteKeysVals`, keys `sset*`): a hosting setting `ssh_keys` [{title, key, fingerprint}], parsed by `PublicKeys::parse` (one public key, no options, RSA 2048+), at most 20, saved through host-settings like redirects; CLI 7cb7a52 writes them as a "CaptainCore site keys" block in the site user's authorized_keys beside the team block. The Database tab on our servers explains the SSH tunnel (127.0.0.1:3306) instead of phpMyAdmin (`showPma` now looks at the environment's host); `host apply` keeps a user@127.0.0.1 twin of each site database user so tunnelled logins work (MariaDB runs with skip_name_resolve). Copy all says there is no SFTP password on our servers. Verified on 2912 Development: added a throwaway key in the dialog, signed in over SSH with it, logged in to MariaDB through the tunnel (forwards anywhere else get nothing), restarted PHP (site answered 200), removed the key and the login was refused; the team block was untouched throughout. Kinsta environments keep phpMyAdmin and their passwords. The other WordPress containers on cc-vin1 get the tunnel user on their next apply.

Storage on our servers (2026-11-15): `node health` reports each container's files and database volume use and cap (`usage`, CLI), and `HostingHealth::record_usage` writes files + database bytes into the environment's `storage` (the field Kinsta's usage sync fills) and the per-volume figures into details `usage`, only when the total moved 1% or a cap changed. The WordPress health card, the environment menu and anything else that shows storage now shows it for environments on our servers. Fills every five minutes once the `node health --all` cron runs on core.

Scheduled tasks (2026-11-15, operators): a Scheduled tasks card on the Hosting tab (hosting.js `hostTaskVals`, icon `hostIcoTasks`) edits hosting setting `cron_jobs` [{name, schedule, at, command, enabled}]. `HostConfigs::sanitize` checks them (name a-z0-9-, presets `CRON_SCHEDULES` every-5-minutes/every-15-minutes/hourly/daily/weekly, HH:MM UTC for daily and weekly, one-line command up to 500 characters, at most 10). CLI 1st commit after fb7fa2a makes a systemd timer + oneshot service per task in the container (`cc-cron-<name>`), run as the site user in ~/public, an hour at most, memory capped, and only while the site's cron switch is on (the card warns when it is off). Each apply reports the tasks' last runs, shown on the card ("Ran …" or "Failed (exit n) …"). Verified on austingindercc: a 5-minute task ran at 15:20 UTC as the site user (WP-CLI worked), the card showed the run, removing it removed its units and script. Not for customers yet; when it is, it can move to the site page through host-settings like redirects.

Personal SSH keys follow access (2026-11-15, DB v81): replaces the per-environment SSH keys list from earlier the same day (hosting setting `ssh_keys` and its dialog are gone). Everyone keeps their own public keys in Profile → SSH keys (my-ssh-keys.js, `GET/POST /me/ssh-keys`, `DELETE /me/ssh-keys/{id}`, at most 10). `captaincore_public_keys` has `kind` team | personal; `PublicKeys::lines_for($env)` = team keys + the personal keys of every user who can access the site (worked out by `Sites` as that user, so account levels and domains-only members follow the Manager's own rules; administrators reach every environment), labelled `cc:<id>:<login>-<title>`. `deploy_status()` hashes each environment's own lines, `stale_targets()` lists the ones that differ, and `ssh-keys deploy --stale` (CLI) fixes only those: the Manager starts it after a personal key is added or removed, and core's cron runs it every 10 minutes so sharing or unsharing a site, or adding someone to an account, reaches the servers too. Servers → Team SSH keys lists team keys only; operators cannot delete someone's personal key there. Connect on our servers shows how many keys you have with a link to Profile. Kinsta environments are not touched: Kinsta's API has no SSH key endpoints, keys there belong to MyKinsta logins (/etc/client_auth_keys), and the Profile card points customers at each Kinsta site's SFTP password. Verified: a customer's key reached both environments of a site once it was shared with their account and was refused elsewhere; unsharing removed it on the next --stale run; an operator's key added in Profile reached all 7 environments within a minute with no command run, and removing it took it off everywhere.

SSH keys checked on the box (2026-11-15): the daily sync (fetch-site-data `ssh_keys_live`) reports the hash of the managed block each environment actually holds; `deploy_status()` compares that (else the last deploy's record) with what the environment should hold, and `record_deploy` updates it, so a key deleted or edited on the server shows as stale and `ssh-keys deploy --stale` puts it back. Verified on austingindercc: removed the team key from the block by hand, the next sync marked it stale, --stale restored it, and a fresh sync agreed.

Kinsta SSH keys, behind a switch (2026-11-15): site option `captaincore_ssh_keys_kinsta` is off by default, a list of user ids while testing, or `all`. In scope, personal keys (never team keys) go into the same managed block of `~/.ssh/authorized_keys` on Kinsta environments, which Kinsta's sshd reads beside its own /etc/client_auth_keys. `PublicKeys::kinsta_endpoints()` groups environments by SSH endpoint (user@address:port): a WP Freighter host and its tenants share one home folder, so a key goes there only when its owner can access every site on the endpoint, inactive ones included (the dev host's 20 sites keep it out for a customer with 7), and the block is written and recorded on the endpoint's first active environment. Endpoints with nothing to hold and no block are left alone, so turning it on does not touch the fleet. `authorized-keys` returns `host` (captaincore | kinsta) and the CLI leaves its management key out of Kinsta blocks (Kinsta lets that key in already). Every sync that finds a block other than the last deploy wrote adds to `ssh_keys_drift` (last 10, `PublicKeys::note_live`), so a host that wipes the file shows up even after `--stale` repairs it. Profile counts Kinsta environments (`reach_kinsta`). To turn it off, empty the list first and let one `--stale` run clear the blocks. Test started 2026-11-15 for one test login: 6 Kinsta environments took the key, it signed in on all six, lines already in the files were unchanged, and the shared dev host refused it.

New site on our servers (2026-11-15, DB v82): operators get "Hosted by" (Kinsta | Our servers) in the New site dialog when at least one server location exists. Our servers turns the datacenter cards, region tabs, globe and closest-location finder into our server locations (`GET /servers/locations` → `Servers::placement()`: servers grouped by location, each with `ok`/`why` and a room score, `best` per location), the starting point into Fresh WordPress | Plain site, the preview address into `<name>-xxxx.<temporary zone>`, and adds a Server row to the summary (plus server chips when a location has more than one). Servers have `latitude`, `longitude`, `country`, filled from the location text through Photon on save (and once for older rows, `ensure_geo`). Placement: status active, role node or spike (standby never), an address, checked in within a day, disk (pool_cap) under 85% and a free site slot; score = the smaller of free slots and free disk; the best one wins unless the operator picks another. `POST /servers/sites` {location, server_id?, name, domain, start, account_id, customer_id, shared_with, notes} picks the server (`Servers::pick`), creates the site through `HostConfigs::create_site` (now takes the real domain as the site name and the customer/shared accounts; no customer makes an account named after the site, as for Kinsta), sends the notes email and returns the `host site create` job, which the dock streams. Verified: created a throwaway site from the dialog; it went to cc-vin1 automatically, got its account and temporary domain, and its container built and answered; then removed.

Empty Kinsta sites (2026-11-15): the New site dialog's starting point has Empty site beside Fresh WordPress (and Copy an existing site when there are sources), for operators and customers. The dialog sends `start: "empty"`; `captaincore_provider_new_site_func` keeps it in the action (and drops any clone source), and `Kinsta::create_site_request` posts Kinsta's `sites/plain` {company, display_name, region} instead of `sites`, so the rate-limit re-post and the one-shot retry make the same request. The rest of the chain (link the site, edge caching off, image optimization, sync) is unchanged. The team notes email says "Empty site (no WordPress)". Checked with Kinsta's API answered by a stub (no site created): empty posts `sites/plain` with only company, name and region; WordPress still posts the full install.

Copy an existing site on our servers (2026-11-15): with Hosted by → Our servers, the starting point also offers Copy an existing site, listing any site in the fleet (the dropdown builds only while open and shows 50 matches). `POST /servers/sites` takes `copy_site_id` and calls `HostConfigs::restore_to_new_site( …, 'Production', 'latest', … )`, which now accepts `latest` plus the billing account and owners (domain, customer, shared). The `host site create` job resolves latest to the newest snapshot, the same restore adding an environment from a backup uses. A Kinsta copy stays Kinsta's clone in the original's datacenter (no location picker), and only Kinsta sites on the selected connection are listed. Switching Hosted by clears the picked source. Chat's header has the light/dark button (same toggle and right-click menu as the main header).

Visual captures card (2026-11-15): the Overview teaser is a card now: the latest capture's homepage (the environment's `screenshots.large`, the 800px thumbnail each capture makes, shown once it loads via `thumbReady`, click opens the Captures tab), "Last captured <date> · <ago>" from `screenshot_base`, the count and View history. No extra request; an environment with captures but no thumbnail shows just the line.

Container menu on the server page (2026-11-15): right-click a container (grid or list) for Open container, Open site, Restart container, Copy name, Copy IP, and one destructive action that fits what it is: a site's container → Remove from this server… (the Hosting tab's `host site remove` job, confirmed in a dialog instead of typing the name); a removed site or an old root → Delete now… (instead of after 7 days); a container no site uses → Delete container… (parked, then deleted). Deletes go through `POST /servers/{id}/containers/{ct}/purge` (body `confirm` = the container name), which refuses a container a site environment still runs in (409 in_use) and image builds, and runs the CLI's `node purge <server> <ct> [--park] --json` (node `site-park` then `site-purge`). Activity log row per delete. Verified: an old root and a scratch container deleted from the menu (volumes, firewall rule and web server file gone on the node), the in-use and missing-confirm refusals.

SSH per site (2026-11-15): containers on our servers no longer all log in as `site`. host-config sends `ssh_user` = `HostConfigs::login_name(<site slug>)` (lowercase letters, digits, dashes, starts with a letter, 32 max; system names get `-site`); `host apply` renames the container's uid-1000 account to it and reports `ssh_user` back, and host-config-applied sets the environment's username from that report (a process log line, public, says the new login), so the Manager never holds a name the container does not have. New containers and new staging rows start as `site` until their first apply. Container page SSH line shows the real login (`site.ssh_user`). The CLI side (6552378 →) also: site SSH ports are Incus proxies in NAT mode on the server's public address (sshd now sees visitors' real addresses), sshd adds LoginGraceTime 30 and MaxStartups 10:30:60, the container journal lives on the server (`/var/lib/captaincore/journal/<ct>`) and a fail2ban jail per container (`cc-ssh-<ct>`, 6 failures in 10 min, an hour doubling to a week) blocks that address from every site's SSH on the server.

Plain environments cleaned up (2026-11-15): a plain environment (HTML files on our servers, `details.start = plain`; `envIsPlain()` in site-overview.js) shows no WordPress: the health cards are Uptime, Backups, Site (Plain HTML), Storage (files usage the server reports, `details.usage.files`) and Visits; no Inventory or Users tabs; no Managed updates row or Update settings; Tools hold only Hosting settings (operators); the Deploy card drops the provider quick pushes (and goes for customers). Deploy between environments refuses a plain environment on either side (`captaincore_environment_deploy_plan` returns `plain`, the route answers 400; the dialog explains and disables the button), since a copy onto one would replace its pages with WordPress. Sync site data was already hidden there.

### Chat reply boxes don't re-render per keystroke (2026-11-15)
A setState re-renders the whole app, and the inbox composer and the Triage reply box called it on every keystroke, so typing lagged on a busy machine. Typing now keeps the text without a render (chat.js `chatBodyInput`, chat-triage.js `onCctReply`) and renders only when the box flips between empty and not (the Send button reads that). The textareas lost their `value="{{ }}"` binding: in the DC runtime a bound value is a controlled React field, which puts the last rendered text back after any keystroke that doesn't render. Their refs run on every render and write text set in code (clear after send, draft fill, quote). Measured locally: 37 characters typed = 2 renders (was 37).

### Chat: Customers tab (2026-11-15)
A third tab beside Inbox and Triage (/account/chat/customers, chat-people.js): a buddy list of customers signed in to the dashboard. Online (green) and Away (amber, dashboard tab in the background or idle 10 minutes) come live from the chat relay (captaincore-chat 28edca1): an operator's `ready` frame carries `customers` (connected now, with `since`), and `customer.presence` frames follow each change. A reload within 20 seconds keeps the visit and its connect time. Customers send `focus` frames now (chatFocusTick). "Signed in, not on the dashboard" (grey) is everyone with an unexpired WordPress session or seen in 7 days, from `GET /chat/customers` (operators, Chat::signed_in_customers); "last seen" is stamped by ChatRelay::token (user meta captaincore_last_seen, once a minute at most). Each row opens the customer's open chat, or starts a new message to them. Without the relay update the view says presence isn't reported and shows everyone as signed in.

### Chat: repeat guard (2026-11-16)
A customer with two dashboard windows sent the same message twice: typed in one, sent from the other, then pressed Enter in the first on the text still in its box. Two guards: `Chat::post_message` answers an identical message (same person, conversation, kind and body, no files or logs) with the first one: within 60 seconds, or for a short message (under 20 characters) within 10 seconds and only when nothing else was said in between, so "yes" twice to two questions goes through (`repeat: true`, nothing inserted, nothing emitted), and `chatOnMessage` clears a box that holds exactly the text of a message the same user just sent from another window or device.

### Chat: message buttons on touch screens (2026-11-16)
On a phone the edit and react buttons (absolute, top right) were always shown at .55 and sat on the text of follow-up messages. On `(hover:none)` they are now hidden until the message is tapped (chatThreadRef click toggles `data-acts` on the `.ccc-msg`/`.ccc-note`; another tap or a tap on another message hides them). The hover rule is scoped to `(hover:hover)` so iOS sticky hover doesn't keep them up. Customer bubbles (`.ccc-bub`, inline button) are unchanged.

### Chat: every draft is kept (2026-11-16)
Text typed in the reply box used to be saved only when the conversation already had a draft (an agent's), so a switch or reload lost it. Now `chatDraftEdited` saves any operator text as the conversation's draft (PUT /draft, 1.2s after typing stops, at once on a switch via `chatDraftFlush`, and with `keepalive` on `pagehide`). Emptying the box deletes your own draft; an agent's or another operator's stays until Discard. Your own saves echo back as draft.updated, so `c.dftMine` keeps the last bodies sent and `chatDraftSync` ignores an echo while you are typing. The strip reads "Your draft · saved …" for your own. Customers, and an operator's new conversation, keep the box in localStorage (`ccChatDraft:<user>:<conversation|new>`, restored by `chatOpen`, dropped on send or cancel).

### Chat: one Active tab (2026-11-16)
The operator inbox had Waiting and Open tabs, and Waiting was only a slice of Open, so Austin kept switching between them. They are one **Active** tab now (filter `open`, the default), newest activity first, counting every open conversation. Rows waiting on us keep their "Waiting 5d" chip; the plain "Open" chip is hidden in Active since every row there is open. The server still takes `status=waiting` (counts.waiting drives the app badge and push badge).

### Chat: sent text no longer comes back as a draft (2026-11-16)
The reply box saves its draft 1.2s after typing stops, so pressing Enter right then sent the message while that save was on its way. When the save reached the server after the message, it recreated the draft `post_message` had just cleared, and the sent text sat in the box as "Your draft". Now `chatSend` cancels a waiting save and bumps `c.dftGen`, so an in-flight save's answer is ignored, and `Chat::save_draft` refuses (returns `sent: true`) a save whose text matches the operator's own latest message from the last 10 minutes, which also covers a second tab or device. Reproduced with a held PUT before the fix, clean after.

### AI Relay cards: only builds that need us (2026-11-16)
Operators saw a dashed card on the Sites page for every open AI Relay build, including ones waiting on the customer. The operator payload now carries `last_author` (the latest `customer` or `staff` message; internal notes left out), and `ai-relay.js` gives a card only to builds where the customer spoke last or nobody has. Builds where staff spoke last shrink to one line, "AI Relay, waiting on the customer: Name, Name", each name opening its project. `needs_review` is not used for this: replying doesn't move `reviewed_message_id`, so a thread we answered can still count as unreviewed. Customers see their cards as before.

### Visits card: real monthly bars (2026-11-16)
`captaincore stats --monthly` prints `{"total", "months": [{"m": "2026-01", "v"}]}` from the same Fathom request (month grouping, already made; the WordPress.com fallback gives its months too), and `usage-update` (run after each backup) sends `visits_monthly` beside `visits`. The `usage-update` ingest keeps up to 13 valid months in the environment's `details.visits_monthly` with one `JSON_SET(..., JSON_EXTRACT(%s, '$'))` (MariaDB has no CAST AS JSON), so the rest of details is untouched. The Overview card draws the last 12 as bars (`hc.bars`, a tooltip per month, the current partial month dark); no months = no bars. Deploy the Manager before the CLI: an older Manager would try to write `visits_monthly` as a column. CLI 822f6a8.

### Visits read per year (2026-11-16)
An environment's `visits` is the CLI's `usage-update` figure: `captaincore stats` sums Fathom pageviews over the last 12 months (the WordPress.com fallback annualizes a monthly average). Every label said "/ wk", so a site with ~500k pageviews a year showed "506,006 / wk". The Overview card now reads "/ yr · Last 12 months", and the site list, environment rows, fleet Traffic total and the sort menu say per year. The card's 14 bars were a hard-coded placeholder (app.js `visitBars`), so real sites no longer show them; the Stats tab has the real series.

### Email delivery: route, filter and signals (2026-11-16)
sync-data now carries an `email` probe (CLI fetch-site-data, `email` in jsonDetailKeys): every common mail plugin's settings with secrets redacted (Gravity SMTP primary connector + GRAVITYSMTP_* constants, Mailgun API/SMTP, WP Mail SMTP/Pro, Easy WP SMTP 1.x/2.x, Post SMTP, FluentSMTP, Postmark, SendGrid, Site Mailer, Brevo, SES, generic SMTP plugins), the effective mailer (active_plugins order: first wp_mail replacement wins, else the last PHPMailer hook), must-use plugins that touch wp_mail, `blockers` (Disable Emails / Stop Emails active, WP Staging optimizer on a site flagged as a staging copy) and Gravity SMTP's 7-day send log. A Mailgun secret leaves only as a 16-hex sha256.
`app/EmailRoute.php` classifies it on ingest into `details.email_route` (status anchor | mailgun | other | php_mail | unconfigured, label, plugin, domain, password current/stale/unknown, issues) and keeps `details.email_route_changes` (last 10). Ours = a sending domain in our Mailgun account (`zones()`, site option `captaincore_mailgun_domains`, refreshed daily); the password check compares with the zone's stored `mailgun_smtp_password`. Issues: stale-password (only when the last send failed: Mailgun can still accept an older one), failing, test-mode, mail-blocked, zone-unverified, zone-unused (our zone for the site's domain exists, not used).
Signals (production): `email` source, `email-left-anchor` (high, priority: the agent's attention list) when a site that sent through us no longer does, resolved automatically when it comes back; `email-changed` (medium) for other changes; joining our Mailgun is logged only. `email-state` source syncs the issues (stale-password, test-mode, mail-blocked are priority).
UI (operators, and customers for their own sites): Sites list facet "Email" (groups + Not Anchor Mailgun + Needs attention; Sites::list `email`), site Overview Email card that opens a panel with the route, issues, changes and each plugin's redacted settings. On first sync, fleet numbers from a 2026-11-16 probe: ~1,290 anchor, ~1,090 PHP mail, ~240 mailer not set up, ~150 other providers, ~45 another Mailgun; 31 stale-password, ~40 failing, ~60 zone-unused.

### New site: customers pick their own Kinsta account (2026-11-16)
The Provider dropdown in the New site dialog sat inside Operator settings, so a
customer with their own linked Kinsta company never saw it and every site they
made landed in the house Kinsta account. Customers with more than one usable
Kinsta connection (loadNsProviders: the house row plus /providers rows they
own) now get a "Which Kinsta account?" section with one card per connection.
Picking theirs sends its provider_id (the new-site route already refuses a row
that is not theirs), resets the copy source (copies stay within one Kinsta
company) and the lede names their account. Customers without a connection and
operators see no change.

### APM for sites on our servers (2026-11-16)
Site → Hosting → APM (operators, environments on our servers). Two layers,
both read from the node's hourly files through `captaincore host apm --json`
(GET /sites/{id}/hosting/apm?environment=&range=1h|24h|7d):
- **Requests, always on.** The container's access log now tags what answered
  each request (`cache`: `hit` for a saved page, `static` for a file on disk,
  untagged = PHP; host apply's Caddyfile `vars` + `log_append`). The node's
  cc-metrics timer (cc-backups `apm-collect`, every minute) reads new lines and
  sums them per site per hour in /var/lib/captaincore/apm/<ct>/<YYYYmmddHH>.json
  (14 days): requests by kind, 4xx/5xx, PHP time histogram, and PHP time by
  page (admin-ajax by action, REST by route, numbers folded).
- **WordPress detail, on a switch.** POST /sites/{id}/hosting/apm { hours:
  1|4|24|72, 0 = off } saves a hosting revision (`apm {enabled, until,
  slow_ms, detail_pct}`) and applies it: /etc/captaincore/apm.php joins the
  prepend (no plugin). It times each page PHP builds and writes one line per
  request to /var/lib/captaincore/apm/<minute>.jsonl in the container, which
  the collector reads and deletes: transaction (template, REST route,
  admin-ajax action, admin screen), total, memory, database time, outside
  calls, per plugin/theme load + db + http (by backtrace), top queries with
  values replaced by ?, calls as host + path, and for slow requests (≥ 1 s)
  and a 5% sample the phases of the page load. It stops by itself at `until`.
  Measured on a local lab site: 1–5 ms on a 100 ms page with full detail.
  Plain sites get the requests layer only. Turning it on or off restarts PHP
  (prepend change), the edge holds requests meanwhile.

### Deploy card: "Work on it locally with Cove…" (2026-11-16)
A link under the push/pull links on every WordPress environment with SSH
details (customers and operators; not plain sites or WP Freighter hosts) opens
a dialog that shows the site coming down to your own computer with Cove
(cove-local.js): install line, the exact `cove pull --ssh "user@host -p port"
--site <slug>` for the environment in view (plus `--path` when WordPress is
not in ~/public, `--tenant` for a Freighter tenant, `--proxy-uploads` as a
checkbox, on by default past 2 GB), `cove login <slug>`, and `cove push` to
staging when there is one. Our servers sign in with the person's SSH key
(links to Profile when they have none); other hosts get a Copy SFTP password
link. Nothing runs from the Manager; it shows and copies commands. Local names
are the site slug, with the environment appended for anything but Production.

### Overview: mapped domains (WP Landing Kit) (2026-11-16)
The network card on the site Overview (network.js) has a third kind beside
multisite and WP Freighter: a domain mapping plugin on a single site. The
CLI's network probe in fetch-site-data now also sends `domain_mappings`
(stored in environment details like `freighter`, null clears it): for WP
Landing Kit, every `mapped-domain` post (title = domain, published = on) with
what its first mapping shows (page, post, product, term or post type archive,
or a redirect), the enforced protocol and how many extra URLs it maps. The
card lists the site itself, then each domain with what it shows ("Page ·
/path/" when the page is titled after the domain), off and target-missing
badges, and open / edit (the domain's WP Landing Kit screen) links. On a
multisite, WordPress MU Domain Mapping's domains now show on each subsite's
line ("mapped: …"). First data arrives with the next daily sync after the
CLI deploy.

### Deploy card in the Tools style (2026-11-16)
The Deploy card's links are now rows like the Tools card (`.cc-tool`: icon
tile, title, one-line description): push staging → production, swap, pull
production → staging (worded "Create a staging copy…" when there is no staging
yet, `noStaging`), push to another site, and Work on it locally (Cove). The
old `.cc-deploy-quick` link styles are gone.

Kinsta account in Edit site (2026-11-17): for a Kinsta site, Edit site lists every Kinsta connection (provider row) under "Kinsta account", each checked live for the site (`GET /sites/{id}/kinsta-accounts`, operators only, one `sites/{provider_site_id}` read per row) with "Has this site" / "Not found", the current one marked, and a hint when the site turned up in another account ("Kinsta finds this site in Anchor Hosting, not Launch Kits. Pick it and save."). Saving sends `provider_id` with the identity PUT; the route refuses an account that can't see the site, else switches the row, logs "Moved … to the X Kinsta account from Y" and pushes the site to the CLI. For a site moved between Kinsta companies: Kinsta keeps the site id through a transfer, so the row is all that changes (`site-detail.js computeEditSiteAccounts`).

Sites table size column (2026-11-17): the last column of the Sites table switches between Visits / yr and Size from a ▾ menu in its header (no extra column). Picking one sorts by it, largest first; clicking the header still flips the order. The pick is saved per browser (`cc-sites-metric`); the sort itself still resets on reload like every other column. Size is the site's `storage` from Sites::list, kept raw on the FLEET row as `storageBytes` (data.js). Code: sites-status.js (`siteMetric*`, `pickSiteMetric`), hooks in app.js computeList (`SITE_COLS`, `metricVal`, `siteCols`).

Kinsta errors reach the browser (2026-11-17): a new site Kinsta refuses outright now comes back as a WP_Error with Kinsta's own words (`Kinsta::error_message()` reads {message}, {data.message}, {errors}) instead of `operation_id: null` plus a job that never moved; the New site dialog stays open and shows it. A job Kinsta fails in the background (check() stores `action.error`, e.g. "Site creation is temporarily down. Please try again later.") used to end as "done … left the queue"; nsProgress/stgProgress now keep the provider action id and `paGone()` looks the row up, so a failed one ends the dock job as an error with the reason plus an error toast (swap already did this). A chain that gives up after 30 polls now records why. Found on 2026-11-17 during a Kinsta incident (SSH access and site creation down).

Kinsta operations wait for their outcome (2026-11-19): a customer switched PHP on a Kinsta site, the card kept showing the old version (Kinsta takes minutes; we re-read once at 45 s) and every 202 was reported as done, so they retried six times (switch, restart, cache clears); Kinsta failed all of those while the first switch had succeeded. Now a Kinsta PHP switch, PHP restart or cache clear stores its operation per environment (site transient `captaincore_kinsta_op_<environment_id>`, 30 min, captaincore.php `captaincore_kinsta_op_*`), every host-settings read asks Kinsta for it (`Providers\Kinsta::operation()`), and while it runs the response carries `applying` + `pending` {kind, label, version} and new switch/restart/cache requests get 409 `kinsta_busy`. The timeline entry is written when Kinsta finishes, as the person who asked (`ProcessLog::insert` takes a user id); a failure leaves `_failed` for 10 minutes with Kinsta's `data.message` (the top-level message only says "refer to data"). The uptime monitor's automatic Kinsta restart registers too (`log => false`, it keeps its own entry). Card: "8.3 → 8.4", controls dimmed and inert, a spinner line, polled every 8 s; the toast stays a spinner and ends with "Production is now on PHP 8.4" or Kinsta's error (`trackKinstaOp`/`finishKinstaOp`; leaving the environment lets go of it). `updateToast(…, {kind:'loading'})` no longer auto-dismisses. Tested against Kinsta 2026-11-19: overlapping operations on one environment all succeeded within 10 s, a same-version switch took 6 s, and a staging 8.4 → 8.3 switch failed after 5 minutes with "Unexpected server-side errors", so Kinsta failures are real and happen after the 202. Verified locally with a pre_http_request shim (no Kinsta writes): pending, 409s, completion, failure, toasts.

Email log on the site page (2026-11-20): the site Overview Email panel shows the newest Mailgun events for the environment's sending zone, with "View all logs →" opening the same log dialog the domain Sending tab uses (filters, search, older pages, per-message history, stored message). Routes `GET /sites/{id}/{env}/email-logs` (source: zone + domain), `…/email-logs/events` (limit, event, message-id, recipient, page_url) and `…/email-logs/message?url=`. `captaincore_site_email_log_source()` gates all three: site access, the environment's `email_route` must be status `anchor`, and the person must pass `Domains::verify()` on a domain row whose `details.mailgun_zone` is that zone (site access alone is not enough, since the log covers everything the zone sends, staging included). A refusal does not name the other domain row. Paging reuses `Remote\Mailgun::page()`'s zone check; stored messages reuse `stored_message()`'s; `captaincore_mailgun_message_payload()` is shared with the domain route. Front end: the dialog reads from `this._mgLog`, a holder set by `mgLogStart()` (domain: `mgLogStartDomain`, site: `emLogHolder` in site-overview.js); `mgLogHelpers()` / `mgLogVals()` in domains.js are shared, and the modal header shows `mgLogHost`. The Domains mock defaults no longer set `mgLogOpen`, which had hidden the dialog on other pages.

Invoice refund controls for administrators (2026-11-23): operators viewing a refundable invoice (`/account/billing/{id}`) now get a "Refund…" button beside Download PDF that opens a refund dialog matching Minn Admin's options — per-line quantity steppers (auto-computing the amount from remaining item quantities while keeping the amount hand-editable for arbitrary partial refunds), optional reason, "Restock refunded items" toggle, and an automatic "Also refund via {gateway}" toggle shown only when the order's gateway supports refunds (`can_refund_order` / `supports('refunds')`; otherwise a manual-record explanation). Both issuing a refund and deleting an existing refund record (`×` on refund rows, administrators only) go through an in-app confirmation modal. Backend: `GET /invoices/{id}` includes admin-only `refund_state` and per-refund metadata (`refund_id`, `refund_by`, `refund_date`, `refund_reason`); new admin-gated routes `POST /invoices/{id}/refunds` (`wc_create_refund` with gateway/restock/line-item support and ActivityLog entry) and `DELETE /invoices/{id}/refunds/{refund_id}` (invalidating WooCommerce's order cache so remaining totals update immediately). Also fixed the duplicate "Paid on Paid on …" label in the invoice footer. Verified locally with a synthetic order create/partial-refund/delete test and Playwright on light + dark views.

AI Relay menu on the Sites page (2026-11-24): operators right-click an AI Relay card or a name in the "waiting on the customer" line for Open project, Open preview, Open site, Copy project link, Copy customer email and Hide until next post. Hiding stores `hidden_message_id` (DB v85) on the project, the last customer or staff post on screen at the time: `PUT /ai-relay/projects/<id>` `{hidden_message_id}`, 0 shows it again, and an internal note's id is refused. The operator payload carries `last_post_id` and `hidden` (`hidden_message_id >= last_post_id`), so a newer customer or staff post brings the project back by itself and an internal note does not; a post that lands while the menu is open is newer than the stored id, so it is never swallowed. Hidden projects sit behind an "N hidden" link after the waiting line (it opens to their names, with Show again in the menu). Customers get neither field and no menu. Email and `needs_review` are unchanged.

Send welcome email + auto-promote email subscribers (2026-11-24): newsletter-only users carry only the `email_subscriber` role, which fails `User::has_known_role()` (leaving Sites/Domains/Accounts empty) and blocked creating a user via `+ Add user` with no way to resend the password-setup welcome email. `User::ensure_known_role()` now adds the `subscriber` role (preserving `email_subscriber`) whenever a user is assigned to any account (`assign_accounts`/`insert_accounts`). Added admin-only `POST /users/{id}/welcome` (`captaincore_users_welcome_func`), which ensures a known role and sends `Mailer::notify_new_user($id)` (now returning `true|false|WP_Error`). `+ Add user` gives a clear hint when the address belongs to an existing email subscriber. Users UI (`users.js`, `app.html`): "Send welcome email" in the row context menu and Edit user dialog footer, and the Role column prefers the primary app role over `email_subscriber` when both are present. Verified locally via `wp eval` REST dispatch with `pre_wp_mail` capture (promotion, welcome email link, create hint, account-assignment promotion).

### AI Relay moves onto Chat (2026-12-04, DB v87)
AI Relay becomes its own top-level section powered by CaptainCore Chat instead of projects. Chat is help and fixes with a reply right away; AI Relay is "build or change something" with a reply within a day, so it is a separate queue on the same engine. `chat_conversations.kind` is `chat` (default) or `relay`. Relay conversations stay out of the Chat inbox list (`Chat::conversations` filters `kind`, default chat), `Chat::counts()`, `unattended()` (Grok Bot), the Triage board and `triage_pending()`, and the Customers tab's open conversation. Relay state is derived (`present_conversation` → `relay_state`): open (waiting on staff), working (`working_at`, set by `PUT {working:true}` or a reply sent with `working=1`; any comment clears it), answered, closed. List filters for `kind=relay`: open, working, answered, closed, active (not closed or pinned), inactive, all. `pinned` (customers and operators, relay only) keeps a closed request in the customer's Active list. Customers may patch `status` (open/closed) and `pinned`. A staff reply on relay is emailed at once (`ChatNotify::schedule(..., 0)`; `email=0` on the post skips it) and the email links `/account/ai-relay/<id>` with "Open request". A customer's relay request or reply emails staff (`Mailer::send_relay_staff_notice`) and sends no phone push. An `@example.com` naming a site the customer reaches links it when the request has no site yet (`Chat::mentioned_site`). `GET /chat/conversations` takes `kind` and always returns `relay_counts` (operators: per filter; customers: active + unread) for the nav badge. `ai_relay_projects.chat_conversation_id` ties a new-site build to its conversation (next slices: the screen, @site picker, builds and the migration of existing projects).
AI Relay screen (2026-12-04): nav item "AI Relay" (sparkle icon) for operators and customers whenever chat is on, third in Workspace; badge = operators' open count, customers' unread replies (`relay_counts`). Route `relay` at `/ai-relay[/<conversation id>]` runs chat.js in relay mode: `c.kind` follows the route (`chatSetKind`, switched from `chatVals` and by `openRelay`), the list loads with `kind=relay`, and events for the other kind leave the list alone (a Chat customer message still chimes; a relay event only refreshes the badge after 1.5 s). Operators get the full-screen inbox with title AI Relay, no Inbox/Triage/Customers tabs and no push button, filters Open / Working / Answered / Closed / All, row chips (state, 📌 Pinned, site name), header actions Mark working on it / Stop working and Close / Reopen (no snooze), and two reply toggles under the composer: Keep it marked working (`working=1`) and Don't email (`email=0`). Customers get the Support page markup with relay wording (`sup*` values: Your requests, New request with an optional Title, Which site, Active / Closed / All, Pin / Unpin, Close, a "How AI Relay works" side panel). In relay mode Enter adds a new line and ⌘/Ctrl+Enter sends. The chat widget hides on the relay route. The older project page for new-site builds moved to route `relayProject` at `/ai-relay/projects/<id>` (`openRelayProject`); its Sites-page cards stay until those projects move onto conversations.
AI Relay @site (2026-12-04): in relay mode the composer's "@" list puts sites ahead of people (`chatMentionSites`): a customer's own sites (FLEET), or for operators the sites the thread's customer can reach (`c.access`). A pick types `@example.com `; on a new customer request with no site chosen it also fills the site picker. Rendered relay messages show `@example.com` as a mention chip (`chatSiteMentions`, outside code and links), and a site the viewer has in FLEET opens on click (`data-site-open`). The server links the request to the first mentioned site the customer reaches (`Chat::mentioned_site`).
AI Relay projects on Chat (2026-12-04, `app/AiRelayChat.php`): `bridge($project)` copies a project's thread into a relay conversation once (customer and staff posts as comments, internal notes as notes, original times, `external_id` `ai-relay:<message id>`, files copied into chat storage through `ChatNotify::store_file`, the customer's read mark set to the end) and stores `ai_relay_projects.chat_conversation_id`. State: the customer spoke last → open and waiting on us; a launched or cancelled build we answered last → closed; anything still open is pinned (the old "active project"). The public page's `AiRelay::submit()` bridges right after it saves the first message and emails staff with `send_relay_staff_notice`; a bridged project refuses project-page posts (409 `moved`, with `conversation_id`). `wp captaincore ai-relay migrate-to-chat [--dry-run]` bridges every project not yet linked (safe to re-run). Relay conversations of a new-site build carry `build` (`AiRelayChat::build`: project_id, status, status_label, preview_url, price via `AiRelay::price_for`, site_id once launched or for operators; null for an existing site's project), shown as a card above the thread (Open preview, Launch for the customer at status preview through `POST /ai-relay/projects/<id>/launch`, Manage site once launched, Build details for operators) and a "New site · <status>" row chip. Customers opening a bridged project page go to its conversation; operators keep the page for status, preview link and site, with a banner to the conversation and "← AI Relay". Legacy `/ai-relay/<project id>` links: the relay screen falls back to `relayLegacy` when the id is not a relay conversation (not found, or another kind). Sites-page cards only list projects not on Chat, so they empty out once migrated.

### Chat draft attachments (2026-12-08)
Operator drafts can now hold files (screenshots, PDFs, etc.) directly so AI agents and staff can stage attachments alongside a drafted reply instead of attaching them manually at send time. No DB migration needed: draft attachments reuse `captaincore_chat_attachments` with `chat_message_id = 0` (`Chat::draft_attachments()`), stored in the same content-addressed private chat directory. Operators can upload files via multipart `POST /chat/conversations/<id>/draft` (`files[]`, appended unless `replace_files=1`, exact sha256+name duplicates skipped; JSON PUT edits keep existing draft files intact), add files via `POST /chat/conversations/<id>/draft/attachments`, or remove individual files via `DELETE /chat/conversations/<id>/draft/attachments/<attachment_id>` (or `DELETE /chat/attachments/<id>`). `Chat::send_attachment()` serves `chat_message_id = 0` files to operators only (customers get 404; signed email thumbs refuse them). When an operator sends a message matching the draft's `kind` (`comment` → `comment`, `note` → `note`), `Chat::post_message()` promotes those rows to the new message ID before `clear_draft()` and `emit()` / `ChatNotify::schedule()`, so they appear on the message and in reply emails; a kind mismatch never leaks note draft files onto a public reply, and discarding or clearing a draft deletes any remaining `chat_message_id = 0` rows and unlinks unreferenced files. In `chat.js`, `chat-triage.js` and `app.html`, draft attachments render in the composer and Triage reply box with thumbnail previews (clicking opens `chatLightbox`) and one-click removal. Verified locally via `wp eval` (11 backend tests including isolation/security/cleanup) and headless Playwright (multipart upload, thumbnail load, lightbox preview, chip removal, and send promotion).

### Chat close moves on + undo (2026-12-09)
Operator inbox: a status change from `chatPatch` that takes the conversation out of the current filter (Close or Snooze from Active, Reopen from Closed, Close from the relay queue; judged by `chatMatchesFilter(conv, true)`, which ignores the search box because the server applies the status filter to searches too) drops the row at once and, when it was the open thread, opens its neighbour in `c.list` (the next row down, else the one above; `chatOpen(0)` when it was the last row). A conversation opened from outside the list (customer history) stays open. `chatUndoSet` keeps `c.undo` for 10 s with a toast whose Undo button (new `toast(text, { action: { label, go } })`, rendered in app.html's toast stack) calls `chatUndo`: it PATCHes the previous status back (an unexpired snooze returns with its `snoozed_until`) and reopens the thread if it was on screen. Cmd/Ctrl+Z outside a text field on the chat or relay route runs it (`chatUndoKeysInit`), and in Triage runs `cctUndo`. Verified with headless Playwright against the local inbox with the PATCH and list mocked (no data changed): close of row 2 opened row 3, Cmd+Z reopened it and returned to it, closing the last loaded row opened its neighbour, and the toast's Undo restored it.

### Customer Kinsta staging via Add an environment (2026-12-12)
Customers can now create Kinsta's standard Staging environment from the environment switcher's `+ Add an environment` button (`environments.js` `envAddVals`/`openAddEnv`/`submitAddEnv`, `app.html` dialog). `envAddShow` shows to customers only when `envCanKinstaStaging(real)` is true (linked Kinsta site with Production at Kinsta and no Staging environment yet); it stays hidden once Staging exists and on sites hosted elsewhere (including our own servers). For customers, `openAddEnv()` skips `loadServers()` and closes `ddOpen`, the dialog omits the Where picker, the our-servers form, and Kinsta remote-sync, showing only the Kinsta staging confirmation (`eaKinstaSolo` heading + note) and `Create staging` → `realPullToNewStaging` (`POST /providers/kinsta/deploy-to-staging`, already permitted for customers via `captaincore_verify_permissions`). Operators keep both options unchanged. Verified with headless Playwright in light and dark mode for both customer and operator roles on local customer sites (POST mocked so Kinsta was not touched).

### Export a conversation (2026-12-16)
Anyone who can see a conversation can save a copy: `GET /chat/conversations/<id>/export?format=html|md&tz=<IANA zone>` (`app/ChatExport.php`, gated by `Chat::viewable`, so anything else is the usual 404). `html` is one self-contained page (pictures embedded as data URIs up to 40 MB in total, no scripts, a CSP meta tag) that opens without a login and prints cleanly; `md` is Markdown for another system. It holds every comment, public linked logs and attachment names. Internal notes, events, earlier versions and email addresses never go in, staff exports included, so a copy is safe to pass on. UI: Export in the header (Support, AI Relay, the corner panel, the staff inbox; the staff header hides it on phones) and two entries in the conversation's right-click menu (`chatExportMenu` / `chatExportEntries` / `chatExport` in chat.js). Verified with Playwright as staff and customer, desktop and phone, both formats.
