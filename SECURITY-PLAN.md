# TradeX Security Hardening Plan

**Prepared:** 2026-12-11
**Phase 1 completed:** 2026-12-11 on branch `security-phase1`
**Codebase:** `/home/gordon/TradeX`
**Scope:** Security review of the PHP 8 port (flat-file storage, no database) as of commit `f9e4bca`
**Companions:** `TGPX-Phoenix/SECURITY-PLAN.md` and `LinkX/SECURITY-PLAN.md`. TradeX shares the JMB template compiler and control-panel style, but stores everything in files under `data/`, so many issues differ.

---

## Severity Legend

| Level | Meaning |
|---|---|
| **CRITICAL** | An unauthenticated attacker can run code or take over the control panel |
| **HIGH** | An attacker can make an admin act for them, read secrets, or forge tracking sessions |
| **MEDIUM** | Information leaks, open redirects, server-side requests made for attackers, abuse of trade sign-up |
| **LOW** | Robustness and repository hygiene |

## What the port already does well

- `cp_exec()` only calls functions named `_x…`, so the dispatcher cannot reach arbitrary PHP functions.
- Public templates escape variables by default (the compiler adds `htmlspecialchars` unless `rawhtml` is given). Dialogs built through `_xIncludeCapture()` escape `$item`.
- `out.php` sanitises `t` and `ss`, and runs the click-again trade name through `basename()`. `in.php` only accepts referrer hosts that match a strict hostname pattern before using them in file paths.
- Control-panel sessions are bound to the browser's User-Agent and IP address.
- The mailer passes the sendmail sender through `escapeshellarg()`.
- A Content-Security-Policy header is sent. It allows `'unsafe-inline'`, so it does **not** stop the XSS in Issue 2.

---

## Issue Summary

| # | Severity | Phase | Status | Category | Affected Files |
|---|---|---|---|---|---|
| 1 | CRITICAL | 1 | ✅ | `toplist.php` compiles template source taken from the URL, so anyone can run PHP | `toplist.php` |
| 2 | CRITICAL | 1 | ✅ | Stored XSS in the control panel from any visitor or trade sign-up leads to admin takeover and RCE | `in.php`, `cp/includes/stats-*.php`, `cp/includes/trades-*.php`, `lib/validator.php` |
| 3 | HIGH | 1 | ✅ | Shipped default passphrase, `unserialize()` of visitor cookies, and forged sessions reaching file paths | `in.php`, `out.php`, `image.php`, `cp/includes/functions.php` |
| 4 | HIGH | 1 | ✅ | Control-panel login: unsalted SHA-1, no rate limit, weak session IDs, cookie flags missing, 90-day sessions | `cp/includes/functions.php`, `cp/xhr.php`, `utilities/reset-access.php` |
| 5 | HIGH | 1 | ✅ | Secrets in `data/` and `logs/` protected only by Apache 2.2 `.htaccess`; open on nginx | `data/`, `logs/`, `README.md` |
| 6 | HIGH | 2 | ⬜ | No CSRF protection; every handler accepts GET; `write_config()` writes PHP code from request data; shell and file-path sinks in the control panel | `cp/xhr.php`, `cp/index.php`, `cp/includes/functions.php`, `lib/utility.php` |
| 7 | MEDIUM | 2 | ⬜ | `register.php`: SSRF with an error oracle, and mass assignment of trade fields | `register.php`, `lib/http.php`, `lib/utility.php` |
| 8 | MEDIUM | 2 | ⬜ | Path traversal through flat-file record IDs (`savedlinks.php?links=../cp_user` works) | `lib/dirdb.php`, `savedlinks.php`, `trade-stats.php`, `cp/xhr.php` |
| 9 | MEDIUM | 2 | ⬜ | Network sync: peer admin passwords stored in plain text, `unserialize()` of peer responses, client broken on PHP 8 | `lib/network-util.php`, `cp/network.php`, `cp/xhr.php`, `lib/utility.php` |
| 10 | MEDIUM | 2 | ⬜ | Auto-update downloads over plain HTTP from `jmbsoft.com` and unpacks files anywhere | `cp/xhr.php`, `lib/utility.php` |
| 11 | MEDIUM | 2 | ⬜ | Open redirect through `out.php?u=` | `out.php` |
| 12 | MEDIUM | 3 | ⬜ | Unauthenticated `cp/index.php?r=btl` rebuilds every toplist | `cp/index.php` |
| 13 | LOW | 3 | ⬜ | Error output and logging: `display_errors` on, paths shown in the control panel, `out.php` writes a debug log of every click | `lib/global.php`, `out.php` |
| 14 | LOW | 3 | ⬜ | Deployment hygiene: self-modifying `in.php`/`out.php`/`image.php` (mode 666), live data tracked in git, utilities in the web root, `test-*.php` files | repo root, `utilities/`, `.gitignore` |
| 15 | LOW | 3 | ⬜ | Smaller items: weak trade reset tokens, no trade login rate limit, `/e` regex modifier, stray `return` block in `utility.php`, other PHP 8 breakage | several |

---

## Issue 1 — CRITICAL: Remote Code Execution through `toplist.php`

`toplist.php` takes `d`, base64-decodes it, parses it as JSON, and does this:

```php
$template = isset($toplist_data['template']) ? $toplist_data['template'] : 'toplist-random-36-custom-thumbs.tpl';
$compiled = $compiler->Compile($template);
echo $t->Parse($compiled);          // Template::Parse() is eval('?>' . $compiled)
```

`Compiler::Compile()` takes template **source**, not a file name, and `{php}…{/php}` and raw `<?php … ?>` are allowed.
So any visitor can run PHP with one GET request:

```
toplist.php?d=base64({"trades":[{"domain":"x"}],"template":"{php}system('id');{/php}"})
```

Tested on a scratch copy: `{php}echo 6*7;{/php}` printed `42`, and `<?php echo 1000+337; ?>` printed `1337`.

Even the default path is broken: compiling the string `toplist-random-36-custom-thumbs.tpl` just prints that file
name. Nothing in the code, templates or docs links to `toplist.php`; it was added in `0b1f6ef` with the saved-links
feature, and `savedlinks.php` replaced it.

### Fix

Delete `toplist.php`. If a URL-driven toplist is ever needed again, it must use `CompileFile()` with a fixed allowlist
of template names, and must never take template text or trade data from the request.

**Done:** `toplist.php` deleted. Over HTTP the same request no longer reaches any PHP code.

---

## Issue 2 — CRITICAL: Stored XSS in the Control Panel from Any Visitor

Several control-panel stats pages print traffic data without escaping. Anyone can write that data, either by sending a
hit to `in.php` or by signing up a trade. The CSP allows `'unsafe-inline'`, so inline event handlers run. jQuery is
loaded in the control panel, and PHP function names are case-insensitive, so a payload can call
`$.post('xhr.php',{r:'_xsitetemplatessave',…})` to save a `{php}` template. That is remote code execution as soon as
an admin opens the page.

| Source (attacker-controlled) | Where it is printed raw |
|---|---|
| `Accept-Language` header on any hit to `in.php` (`[^,;]+`, lower-cased) | `stats-languages.php:41`, `trades-languages.php` |
| `REQUEST_URI` of the `in.php` hit (the landing page) | `trades-landings.php` (inside `href` and as text) |
| `return_url` from `register.php`: `VT_VALID_HTTP_URL` allows `"`, and `strip_tags()` does not remove it | `stats-overall.php:269` (`href="…"`): `http://a.example/"onmouseover=…` |
| `$_REQUEST['log']` (reflected) | `stats-languages.php:10,25`, `stats-links.php:10`, `stats-pages.php:10` |

Tested on a scratch copy. One hit with `Accept-Language: <img src=x onerror=alert(1)>` put the payload into
`data/system_stats/non-trade-in`. The admin's Language Stats page then printed `<td><img src=x onerror=alert(1)>`.
`?r=_xStatsLanguagesShow&log=<svg onload=alert(1)>` was reflected twice.

### Fix

- Escape every value at output in `cp/includes/*.php`: run `htmlspecialchars()` on `$lang`, `$url`, `$_REQUEST['log']`, `$so->trade['return_url']` and `$domain`, then sweep every other `echo $…` in `cp/includes/` (68 files already escape some values; make it all of them).
- Allow `$_REQUEST['log']` only from `In|Out|Clicks`.
- In `in.php`, store the language only if it matches `^[a-z]{1,8}(-[a-z0-9]{1,8})*$`; otherwise store nothing.
- Make `VT_VALID_HTTP_URL` reject `"`, `'`, `<`, `>`, backticks and whitespace, or validate with `filter_var(…, FILTER_VALIDATE_URL)` and an `http(s)` scheme check.
- Remove `'unsafe-inline'` from the CSP later (Phase 3 at the earliest); the control panel uses inline scripts today.

**Done:**
- New `h()` helper (`htmlspecialchars`, `ENT_QUOTES`, UTF-8) in `lib/utility.php`.
- Escaped output in 22 control-panel views: languages, landing and referrer URLs, links, IPs and proxies, trade return URLs, colours and statuses, network-site and sync fields, outlist entries, request values echoed into hidden inputs, and all 61 Global Settings fields. Values that a view already escaped at assignment were left alone, so nothing is escaped twice.
- `log` accepts only `In`/`Out`/`Clicks`, depending on the page.
- `in.php` keeps the language only if it matches `^[a-z]{1,8}(-[a-z0-9]{1,8})*$`.
- `VT_VALID_HTTP_URL` rejects quotes, `<`, `>`, backticks and backslashes.
- `register.php` requires the trade domain to be a plain host name. `parse_url()` accepted hosts such as `x.y<svg>`, and the domain is both printed and used as a file name.

Tested over HTTP: the `Accept-Language` payload is stored as an empty language, and the page shows nothing; `de-DE` is stored as `de-de`. The reflected `log` payload is replaced by `In`. Quote, angle-bracket and `javascript:` URLs fail validation. The other stats pages and dialogs still load.

---

## Issue 3 — HIGH: Default Passphrase, Cookie `unserialize()` and Forged Sessions

`in.php`, `out.php` and `image.php` keep their settings in a `/*#<CONFIG>*/` block in their own source. As committed
(and as upstream ships them), the passphrase used to sign the `tdxsess` cookie is
`d06c8abb142c4eda4d60df1aed2dde25`, and the cookie domain is `soft.jmb-soft.com`. Until an admin saves Global
Settings, every install uses this public key.

The scripts do three things wrong with the cookie:

1. **`unserialize()` before checking the signature.** `in.php:92` and `image.php:36` unserialize the raw cookie first; `out.php:102` does the same, and keeps the attacker's array even when the signature is bad (it only resets `t` and `sys`). That is PHP object injection on every hit. These scripts load no app classes, so there is no known gadget chain, but nested arrays and objects are still an easy DoS, and the bug class should go.
2. **Loose `!=` on the signature, and plain `sha1(key . data)`** instead of an HMAC.
3. **Forged session values reach file paths and logs.** With the default key, or when the cookie matches the session file that `out.php` itself wrote from the attacker's array, `$g_session['t']` and `['d']` reach `file_get_contents("data/system/{t}")`, `fopen("data/system_stats/{t}", 'r+')` (binary writes at fixed offsets), and the `-clicks` and `-out` log paths. `p`, `c`, `l`, `ei` and `v` go into pipe-separated logs unchecked; `|` or newlines corrupt the stats files, and the stats pages display them.

### Fix

- Replace the cookie format: `json_encode()` the session, sign it with `hash_hmac('sha256', …, keyphrase)`, verify it with `hash_equals()` **before** `json_decode()`, and then validate every field: `t` from the fixed list of system types, `d` against the hostname pattern plus `is_file("data/trades/$d")`, `c` and `cq` as integers, `p` as bool, `l` against the language pattern, `v` and `ei` as arrays of short strings. Apply the same validation to sessions read from `data/sessions/`.
- Do the same in `image.php`, and give it `allowed_classes => false` on anything it still unserializes.
- Generate a random 32-character passphrase (`bin2hex(random_bytes(16))`) on first control-panel access when the default is still present, and refuse to serve `in.php`/`out.php` with the default key.
- Strip `|`, CR and LF from every logged field (`$_GET['l']`, `REQUEST_URI`, language).

**Done:**
- New `lib/tracker.php`, shared by `in.php`, `out.php` and `image.php`:
  - The cookie is base64 JSON signed with HMAC-SHA256.
  - The signature is compared with `hash_equals()` before anything is decoded.
  - `tdx_session_clean()` checks every field. `t` must come from the fixed list of types, and a trade session must name a valid host. `l`, `se`, `ca`, `v` and `ei` must match their patterns, and the numbers are clamped.
  - Session files hold the same JSON. Old serialized cookies and files are ignored, so returning visitors count as new once after the upgrade.
- Cookies are neither issued nor trusted while the passphrase is missing, shorter than 16 characters, or the shipped default. Traffic is still counted and redirected.
- `out.php` drops a trade session whose trade file is missing, and strips `|`, CR and LF from the logged `l`. `in.php` does the same for `REQUEST_URI` and search terms.
- New installs get `bin2hex(random_bytes(16))` as the passphrase.
  - The settings dialog replaces an unusable passphrase, and saving rejects one.
  - The control panel shows a warning and opens Global Settings while `lib/config.php` or any tracker script lacks a usable passphrase, for example after a `git pull` restores the default.

Tests, all passing:
- 26 unit checks on `lib/tracker.php`.
- 20 HTTP checks with saved settings:
  - cookie format and HMAC
  - the session file equals the cookie
  - non-trade and trade sessions through `in.php` → `out.php`
  - click count carried across requests
  - serialized-object and traversal cookies ignored
  - old SHA-1 signatures not trusted
  - `image.php` clears `ni`
  - `l` cleaned in the log
- 12 HTTP checks with the default passphrase: no cookies; a cookie signed with the default key is ignored; the warning appears; the dialog offers a random key; default and short keys are rejected; after a save the key is in all three scripts and cookies are issued again.

---

## Issue 4 — HIGH: Control-Panel Login and Sessions

`cp/includes/functions.php`:

- The admin password is stored as unsalted `sha1()` in `data/cp_user` and compared with `==` (line 75). Trade passwords are also unsalted SHA-1. Combined with Issue 5, a leaked hash is cracked in seconds.
- Nothing limits login attempts: not `cp/index.php`, not `cp/network.php` (which logs in with `cp_username`/`cp_password` on every request), and not `trade-stats.php`.
- Session IDs are `sha1(uniqid(rand(), true))`, which is not a CSPRNG.
- `setcookie()` is called without HttpOnly, Secure or SameSite, and the cookie domain comes straight from the `Host` header.
- Sessions last 90 days (`CP_SESSION_DURATION`) from creation, with no idle timeout.
- `get_random_password()` (used for the admin reset and for trade passwords) builds 10 characters with `shuffle()`, which uses the non-cryptographic Mt19937 generator, in a fixed pattern of 1 symbol, 2 digits, 3 upper and 4 lower case.

### Fix

- Use `password_hash()`/`password_verify()` for the admin and for trades, and upgrade SHA-1 hashes on the next successful login (as LinkX does).
- Add a small file-based failed-login counter per IP (for example 10 failures per 15 minutes) for the control panel, `network.php` and `trade-stats.php`.
- Use `bin2hex(random_bytes(32))` for session IDs, and rewrite `get_random_password()` with `random_int()` and at least 14 characters.
- Add a `cp_set_cookie()` helper with HttpOnly, SameSite=Lax and Secure on HTTPS, and stop deriving the cookie domain from `Host`.
- Add a sliding idle timeout (4 h) and a hard maximum (for example 7 days); store the last-seen time in the session file.
- Compare usernames and hashes with `hash_equals()`.

**Done:**
- Passwords:
  - `tx_password_hash()`/`tx_password_verify()` use `password_hash()`.
  - Legacy SHA-1 hashes still verify (with `hash_equals`) and are rehashed on the next successful login, for both the admin (`data/cp_user`) and trades.
  - `trade_prepare_data()`, the trade confirmation and password reset, `_xChangeLogin` and `utilities/reset-access.php` all write bcrypt.
- Failed logins: at most 10 per IP address in 15 minutes, counted separately for the control panel (including `network.php`) and for `trade-stats.php`. Counters live in `data/login_failures/`, which is git-ignored.
- Sessions:
  - IDs are `bin2hex(random_bytes(32))`, and cookies are parsed strictly (40 or 64 hex characters).
  - A new `cp_set_cookie()` makes a host-only cookie with HttpOnly, SameSite=Lax, and Secure over HTTPS. `CP_COOKIE_DOMAIN` is gone.
  - Sessions end 4 h after the last request (`CP_SESSION_IDLE_TIMEOUT`; the session file's mtime is the last-seen time) and 7 days after login (`CP_SESSION_DURATION`, was 90 days).
  - Logout no longer warns when the cookie is missing, and cleanup leaves `.Empty_Directory.txt` alone.
- `get_random_password()` uses `random_int()` and makes 14 characters.
- Also fixed: `trade-stats.php` checked `$t->_variables`, which does not exist, so login errors (including "Invalid password") were never shown.

Tested with 33 HTTP checks, all passing:
- legacy login and upgrade, then bcrypt login
- cookie flags and the 64-hex ID
- another User-Agent, a traversal ID, a missing ID and an array cookie are all rejected
- idle and too-old sessions expire, and activity refreshes the last-seen time
- logout deletes the session file
- change login with a wrong and with the right old password
- the 11th attempt is throttled, including through `network.php`; a successful login clears the counter
- trade legacy login, upgrade, wrong-password message and throttling
- 200 generated passwords have the right length and character classes

---

## Issue 5 — HIGH: `data/` and `logs/` Exposed Unless Apache Reads `.htaccess`

Every secret is a plain file under the web root:

| File | Contains |
|---|---|
| `data/cp_user` | Admin username and unsalted SHA-1 password hash |
| `data/cp_sessions/<id>` | One file per admin session, **named after the session ID** |
| `data/trades/<domain>` | Each trade's e-mail address and SHA-1 password hash |
| `data/network_sites` | Usernames and **plain-text passwords** of other TradeX control panels (Issue 9) |
| `data/sessions/…/<ip>` | Visitor sessions, by IP |
| `logs/debug.log`, `logs/error.log` | Every click with IP and URL; error paths |

The only protection is `deny from all` in `.htaccess` files. That is Apache 2.2 syntax: on Apache 2.4 it works only if
`mod_access_compat` is loaded, and on nginx (or with `AllowOverride None`) it does nothing. On nginx with
`autoindex on`, listing `data/cp_sessions/` hands out admin sessions. `data/toplist_saved_links/.htaccess` has only
`Options -Indexes`.

### Fix

- Write each `.htaccess` with both forms (`<IfModule mod_authz_core.c> Require all denied </IfModule>` plus the 2.2 fallback), as LinkX now does.
- Document an nginx block in `README.md` that denies `/data/`, `/logs/`, `/lib/`, `/assets/`, `/utilities/`, `/cp/includes/` and `/templates/_compiled/`.
- Add a control-panel warning that fetches `data/cp_user` over HTTP and warns the admin if it is readable.
- Longer term, support a `DIR_DATA` outside the web root.

**Done:**
- Every deny `.htaccess` has `Require all denied` inside `<IfModule mod_authz_core.c>`, with `Order allow,deny` / `Deny from all` as the 2.2 fallback.
- New deny files in `utilities/` and `templates/_compiled/`. `data/toplist_saved_links/` now denies access instead of only disabling listings.
- `README.md` documents what is in `data/`, the `AllowOverride` needed and an nginx block, plus the passphrase-after-`git pull` step and the Phase 1 upgrade notes.
- The control panel asks the browser to fetch `../data/cp_user` on every page and shows a warning on HTTP 200. This needs no server-side request.

Tested with private server instances:
- Apache 2.4: 13 private paths return 403, and public CSS/JS returns 200.
- nginx, using the README block verbatim: private paths return 404, `.php` still reaches PHP, and static files are served.
- The warning script, run in Node with stubbed XHR: shown on 200, hidden on 403 and 404.

---

## Issue 6 — HIGH: No CSRF Protection; One Click Becomes RCE

`prepare_request()` merges `$_GET` and `$_POST`, and no handler checks a token, so any page an admin visits can make
their browser call `cp/xhr.php?r=…` (cookies are sent because there is no SameSite attribute). Several handlers turn
that into code execution or file writes:

- **`write_config()`** writes every request key into `lib/config.php` as `$C['$key'] = '$val';` without escaping the key (`x'];system($_GET[0]);//`). It also writes `cookie_domain`, `trades_satisfied_url`, `distrib_*`, `count_clicks` and `fast_click` into the PHP source of `in.php`, `out.php` and `image.php` without escaping (only `keyphrase` is checked). `_xGlobalSettingsSave` passes the whole `$_REQUEST`.
- **`check_image_resizer()`** runs `shell_exec($C['magick_mogrify_path'] . …)`; `_xMogrifyTest` sets the path from the request, and `resize_thumb()` also uses `magick_mogrify_options` unescaped.
- **Template saving** (`_xSiteTemplatesSave`, `_xEmailTemplatesSave`, `_xEmailSignatureSave`) accepts `{php}`.
- **Toplist `outfile`** (`_xToplistsAdd/Edit`, `_xSavedLinkToplistsAdd/Edit`) can be any path, so a toplist can write a `.php` file anywhere the web server can write.
- **`_xSkimSchemesAdd`** (`cp/xhr.php:1699`) and the DirDB IDs (Issue 8) build file paths from request values.
- **`_xChangeLogin`** needs the old password, but `_xUpdateExtractInstaller` and `_xPatch` need nothing.

### Fix

- Port the LinkX CSRF design: a token from `hash_hmac('sha256', session_id, 'tradex-csrf')` in a `<meta>` tag, a `csrf.js` that adds it to jQuery AJAX, forms and `window.open`, and a check in `cp/xhr.php`, `cp/index.php` (all non-`Show` actions) and `cp/network.php` (which uses its own login).
- Require POST for every action that changes state.
- Rewrite `write_config()`: keys must match `^[a-z0-9_]+$`, values are written with `var_export()`, writes are atomic and locked; drop `r`, `cp_*` and unknown keys. Write the `in.php`/`out.php`/`image.php` blocks with `var_export()` too (or move them to a separate generated `data`-side include, see Issue 14).
- Validate `magick_mogrify_path` as an existing executable file named `mogrify` or `magick`, and pass it through `escapeshellcmd()`; whitelist `magick_mogrify_options` characters.
- Restrict toplist `outfile` to a configured output directory and to `.html`, `.htm`, `.txt`, `.js` or `.shtml`.

---

## Issue 7 — MEDIUM: `register.php` SSRF and Mass Assignment

**SSRF.** On sign-up the server fetches `return_url` (and `banner`) with `lib/http.php`. Any host, port and IP is
allowed, redirects are followed (`GET(…, null, true)`), and the error text is shown to the visitor (`"…does not seem to
be working: " . $http->error`). That works as an anonymous port scanner for `127.0.0.1`, the LAN and cloud metadata
addresses. `grab_thumbs()` (cron and control panel) fetches trade-supplied `grabber_url` the same way.

**Mass assignment.** After validation, `register.php` does
`$_REQUEST = array_merge($_REQUEST, new_trade_defaults); trade_add($_REQUEST, true)`. Defaults override only the
fields they list, so a visitor can set any other trade field: `grabber_url`, `trigger_strings`, `custom_thumbs`,
`excludes`, `groups`, `notes`, `force_instant_owed`, `force_hourly_owed`, `thumbnails`, `banner` and `nickname`
without validation.

### Fix

- Add `HTTP::CheckTarget()` as in LinkX: only `http`/`https`, only ports 80 and 443 (or a configured list), resolve once, reject non-public IPs (`FILTER_FLAG_GLOBAL_RANGE`), pin the resolved IP, and re-check every redirect. Show a generic "could not be reached" message.
- Build the trade record in `register.php` from an explicit allowlist (`return_url`, `email`, `site_name`, `site_description`, `category`, `icq`, `nickname`, `banner`) plus the defaults.

---

## Issue 8 — MEDIUM: Path Traversal through Flat-File IDs

`DirDB::Retrieve/Exists/Update/Delete` build `$this->directory . '/' . $item_id` with no checks. Public entry points pass
request values straight in:

- `savedlinks.php?links=../cp_user` reads `data/cp_user` as a saved link; tested: the page prints `administrator`. Any file under `data/` (and beyond) can be parsed this way, and fields go into the page and into `out.php` URLs.
- `trade-stats.php` passes `domain` to `TradeDB::Retrieve()` for login and for the forgotten-password e-mail check.
- In the control panel, IDs for trades, saved links, toplists and skim schemes reach `Delete()`, `Update()` and `file_write()` (with CSRF, Issue 6, this is reachable from outside).

### Fix

Validate IDs in `DirDB` itself: reject anything that is not `^[A-Za-z0-9._-]{1,255}$` or that starts with a dot, and
apply the same rule in `TextDB` and in the skim-scheme handlers. `savedlinks.php` should also cap the number of IDs.

---

## Issue 9 — MEDIUM: Network Sync

- `data/network_sites` stores the control-panel username and **plain-text password** of every peer site, and `NetworkRequest` posts them to `<peer>/cp/network.php`, over plain HTTP if the peer URL is `http://`.
- Peer responses are passed to `unserialize()` (`lib/utility.php:1385`, `cp/xhr.php:811`) with every app class loaded, and `cp/network.php` unserializes `$_REQUEST['sync']`. A malicious or compromised peer can inject objects, and `_xSync` overwrites trades, blacklists and skim schemes with whatever it sends.
- On PHP 8, `function NetworkRequest(...)` is no longer a constructor, so `$url` and `$post_data` are never set and the feature cannot work as it stands.

### Fix

- Rename the constructor to `__construct()`.
- Replace `serialize()`/`unserialize()` on the wire with JSON.
- Require `https://` peer URLs.
- Use a per-peer random API key instead of the peer's admin password; store only that key.
- Validate synced file names with the Issue 8 rule.

---

## Issue 10 — MEDIUM: Insecure Auto-Update

`_xUpdateGetInstaller` POSTs to `http://www.jmbsoft.com/download-tradex.php` (plain HTTP), saves the body as
`data/install.dat`, and checks it only against a SHA-1 sent **in the same response**. `_xUpdateExtractInstaller` then
writes every listed file, with any path, permissions included. Whoever controls that domain (JMB Software is defunct)
or the network path can push code. The `' + $http->error` on line 153 is also a type error in PHP 8.

### Fix

Remove the update functions, `cp/includes/update.php` and the menu entry. This fork is updated with `git pull`.

---

## Issue 11 — MEDIUM: Open Redirect through `out.php?u=`

`out.php` redirects to any `http(s)` URL in `u` (plain or base64). Tested: `out.php?u=https://attacker.example/` returned `301` to that URL. Gallery and content links need this by design, but it lets phishing links borrow the site's domain.

### Fix

Add an optional setting, off by default: when on, `u` must be signed (`&us=` HMAC of the URL with the passphrase; the link generator and saved links add it) or its host must be in an allowlist. Also stop rewriting `http://` to `https://` anywhere in the string (it changes query strings too), and only upgrade the scheme.

---

## Issue 12 — MEDIUM: Unauthenticated Toplist Rebuild

`cp/index.php` checks `r=btl` **before** authentication and calls `build_all_toplists()`. Anyone can make the server
rebuild every toplist on each request, which is a cheap DoS and lets them choose when toplists change. The cron script
already has `--build-toplists`.

### Fix

Remove the `btl` branch, or require a secret token from the config (`hash_equals`) for HTTP-triggered builds, and
document the cron command instead.

---

## Issue 13 — LOW: Error Output and Debug Logging

- `lib/global.php` forces `display_errors` on. The control-panel error handler prints `$errstr in $errfile on $errline`; uncaught exceptions and `TypeError`s on public pages print full paths.
- `out.php` appends a line per click to `logs/debug.log` (IP, URLs), with no rotation: a privacy issue and unbounded disk growth.
- `lib/global.php` calls `error_log()` on every request to say which CSP it set.

### Fix

Turn `display_errors` off, log details only, and escape what is shown. Remove the `out.php` debug log and the CSP `error_log()` lines, or put them behind a `DEBUG` constant that defaults to off.

---

## Issue 14 — LOW: Deployment Hygiene

- **Self-modifying scripts.** `in.php`, `out.php` and `image.php` must be mode 666 so the control panel can rewrite their config blocks. Any code running as the web user can backdoor the tracking scripts, and every settings save makes the git working tree dirty. Move their settings to a generated `data/tracker-config.php` (written with `var_export()`), loaded with a fixed path.
- **Live data in git.** `data/cp_user`, `data/trades/`, `data/new_trade_defaults`, `data/countries` and the stats files are tracked, so `git pull` on a live site conflicts with, or overwrites, real data. Ship them as `*.dist` templates that an install step copies, and ignore `data/` (with exceptions for `.htaccess`).
- **Utilities in the web root.** `utilities/reset-access.php` gives anyone a new admin password if it is copied into `cp/` as the docs describe; `cp/index.php` refuses to run while it exists there, which helps but only after the fact. `utilities/history-fixer.php` uses the undefined `DIR_SYSTEM`. Make both CLI-only (`PHP_SAPI !== 'cli'` → 404), with `--confirm` for the reset.
- **Leftover test scripts.** `test-compile.php`, `test-compiled-output.php`, `test-redirect.php` and `test-template.php` sit in the web root (ignored by git, so they only matter on servers deployed by copying). Delete them or move them under `tests/` with a deny rule.

---

## Issue 15 — LOW: Smaller Items

- Trade sign-up and password-reset confirmation IDs are `md5(uniqid(rand(), true))`; use `bin2hex(random_bytes(16))`.
- `_xTradesExport` uses `preg_replace('…~e')`. The `/e` modifier was removed in PHP 7, so export is broken; use `preg_replace_callback()`.
- `lib/utility.php:1800` has a bare `{ return; … }` block. The `function` line of the old nameserver lookup was lost, so the block runs (and returns) when `utility.php` is included. It is harmless today because only function declarations follow, but it should be either restored as a function or deleted. It also contains `shell_exec("dig $domain …")` with no escaping.
- `out.php` writes the minute out-stats record even when the read came back short (the `fwrite` is outside the `if`).
- Every `unserialize()` of local files (`new_trade_defaults`, toplist fields, network caches) should pass `['allowed_classes' => false]`.
- `VT_EQUALS` uses `==`; the e-mail check in the forgotten-password flow should use `===` (the trade login was fixed in Issue 4).
- Found while testing Phase 1:
  - `error_handler()` in `lib/global.php` exits on every `E_WARNING`. In PHP 8 an undefined array key is a warning, so any setting missing from `lib/config.php` (for example `toplist_rebuild_interval`, `dec_point`, `trades_satisfied_url` or `flag_filter_no_image` on an install whose Global Settings were never saved) kills the request. Fill `$C` with the defaults from `get_config_defaults()` on every request.
  - `out.php` warns on every click without `s`, `ss` or `fc`, and `$r[6 + cq]` / `$r[4 + cq]` index past the 6-item click record when `cq` is 1 or 2, so click quality is never stored. Use `isset()`/`??` and check the record layout.
  - On an install at the web root, the default Cookie Path is empty and Global Settings refuses to save until one is typed in.
  - The control panel's settings and the tracker scripts are PHP files. With OPcache's default `revalidate_freq=2`, a saved change takes up to 2 seconds to apply.

---

## Suggested Order

1. **Phase 1 (do first):**
   - Issue 1: delete `toplist.php`. One line, removes unauthenticated RCE.
   - Issue 2: escape output in the control-panel stats pages and validate languages and URLs.
   - Issue 3: new signed JSON cookie, no `unserialize()`, random passphrase.
   - Issue 4: password hashing, rate limits, session IDs, cookie flags, timeouts.
   - Issue 5: `.htaccess` for Apache 2.4 plus an nginx block. Until then, check on the live server that `https://<site>/data/cp_user` returns 403 or 404.
2. **Phase 2:**
   - Issue 6: CSRF and `write_config()`.
   - Issues 7–11: SSRF and mass assignment; path traversal; network sync; auto-update removal; signed `u`.
3. **Phase 3:**
   - Issues 12–15: `btl`, error output and debug logging, deployment hygiene, smaller items.

Issues 1 and 2 can be exploited by anyone today, without logging in. If the live site cannot be updated soon, deleting
`toplist.php` from the server and blocking `/data/` at the web server are the two stopgaps that matter most.
