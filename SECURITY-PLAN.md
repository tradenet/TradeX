# TradeX Security Hardening Plan

**Prepared:** 2026-12-11
**Phase 1 completed:** 2026-12-11 on branch `security-phase1`
**Phase 2 completed:** 2026-12-12 on branch `security-phase2`
**Phase 3 completed:** 2026-12-12 on branch `security-phase3`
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
| 6 | HIGH | 2 | ✅ | No CSRF protection; every handler accepts GET; `write_config()` writes PHP code from request data; shell and file-path sinks in the control panel | `cp/xhr.php`, `cp/index.php`, `cp/includes/functions.php`, `lib/utility.php` |
| 7 | MEDIUM | 2 | ✅ | `register.php`: SSRF with an error oracle, and mass assignment of trade fields | `register.php`, `lib/http.php`, `lib/utility.php` |
| 8 | MEDIUM | 2 | ✅ | Path traversal through flat-file record IDs (`savedlinks.php?links=../cp_user` works) | `lib/dirdb.php`, `savedlinks.php`, `trade-stats.php`, `cp/xhr.php` |
| 9 | MEDIUM | 2 | ✅ | Network sync: peer admin passwords stored in plain text, `unserialize()` of peer responses, client broken on PHP 8 | `lib/network-util.php`, `cp/network.php`, `cp/xhr.php`, `lib/utility.php` |
| 10 | MEDIUM | 2 | ✅ | Auto-update downloads over plain HTTP from `jmbsoft.com` and unpacks files anywhere | `cp/xhr.php`, `lib/utility.php` |
| 11 | MEDIUM | 2 | ✅ | Open redirect through `out.php?u=` | `out.php` |
| 12 | MEDIUM | 3 | ✅ | Unauthenticated `cp/index.php?r=btl` rebuilds every toplist | `cp/index.php` |
| 13 | LOW | 3 | ✅ | Error output and logging: `display_errors` on, paths shown in the control panel, `out.php` writes a debug log of every click | `lib/global.php`, `out.php` |
| 14 | LOW | 3 | ✅ ¹ | Deployment hygiene: self-modifying `in.php`/`out.php`/`image.php` (mode 666), live data tracked in git, utilities in the web root, `test-*.php` files | repo root, `utilities/`, `.gitignore` |
| 15 | LOW | 3 | ✅ | Smaller items: weak trade reset tokens, no trade login rate limit, `/e` regex modifier, stray `return` block in `utility.php`, other PHP 8 breakage | several |

¹ Done except moving live data out of git, which needs a migration step on each server; see Issue 14.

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

**Done:**
- `cp/xhr.php` accepts only POST requests that carry the session's CSRF token, in an `X-CSRF-Token` header or a `csrf_token` field. The token is `hash_hmac('sha256', session_id, 'tradex-csrf')`. It is published in a `<meta>` tag, and `cp/js/csrf.js` adds it to every same-origin jQuery AJAX request. All control panel forms post through `ajaxForm` (XHR), none uploads files, and nothing calls `window.open`, so hidden form fields were not needed. The network-login form is re-pointed at other sites, so it is deliberately left alone.
- `cp/index.php` only shows pages. Its one action, logout, now needs the token, and the menu link carries it. `btl` is Issue 12.
- `cp/network.php` ignores the control panel cookie and requires a POSTed username and password.
- `write_config()` keeps only keys matching `^[a-z0-9_]{1,64}$` with scalar values, writes them with `var_export()`, and writes `lib/config.php` under `flock()`. It also drops `r`, `csrf_token` and the login fields. The settings blocks in `in.php`, `out.php` and `image.php` are built with `var_export()` and replaced with `preg_replace_callback()`, so `$` and `\` in values stay literal.
- Global Settings also validates the cookie domain (host name), the TradeX and Trades Satisfied URLs, the whole-number distribution and click fields, Fast Click, and the mogrify path and options.
- The mogrify path must be an absolute path ending in `/mogrify`, or `/magick` followed by ` mogrify`, with no `..`. It is quoted with `escapeshellarg()` (the plan said `escapeshellcmd()`; quoting the path is stricter). It is checked for its shape, not for whether the file exists. Mogrify options are limited to letters, digits, spaces and `+ - " * . % : # , = /`. `_xMogrifyTest`, `check_image_resizer()` and `resize_thumb()` all check both.
- Toplist output files must end in `.html`, `.htm`, `.shtml`, `.txt`, `.js`, `.xml` or `.inc`, may not be dot-files, and may not be written inside `data`, `lib`, `logs`, `cp`, `utilities`, `templates` or `assets`. Adding or editing a toplist checks this, and so do `build_toplist()` and `build_saved_links_toplist()`. This is an extension rule plus a list of forbidden folders, not the single configured output folder the plan suggested.
- `cp_exec()` takes only a bare `_x` name. It used to accept `r=_xName(arg1,arg2)` and pass the text as arguments, including to `_xIncludeCapture($file)`. Unknown names run the default function instead of calling `trigger_error(E_USER_ERROR)`, which PHP 8.4 deprecates and which printed the server path.
- Template saving still accepts `{php}`. With CSRF fixed, only the administrator can save templates, which is the intended design.

Tested on a scratch copy (`t6_http`, 32 checks; `csrf.js` in Node with stub jQuery, 6 checks):
- POST without the token, GET with it, a wrong token, an array token and another session's token are all refused. The header and the field are both accepted.
- `network.php` refuses cookie-only and GET requests, and works with a POSTed login.
- A settings key of `x'];file_put_contents('pwned','1');//` is dropped and nothing runs. A site name with `'`, `$`, `\` and `"` round-trips. Hostile cookie-domain and satisfied-URL values are refused, or stored as literals when `write_config()` is called directly. `config.php` and the three tracker scripts still lint.
- Shell metacharacters in the mogrify path or options are refused and no command runs. The path and option rules were checked directly.
- A `.php` toplist output is refused when added and when built.
- `csrf.js` adds the header for relative and same-origin URLs, and never for other hosts, protocol-relative URLs or `http://` downgrades.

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

**Done:**
- `HTTP` has a `restrict_targets` setting. When it is on, only `http`/`https` URLs on ports 80 or 443 are fetched. The host must be a host name whose every IPv4 address is public (`FILTER_FLAG_GLOBAL_RANGE`). The request connects to the address that was checked, so a second DNS answer cannot swap it, and every redirect is checked again. A refused target gets one generic message. `register.php` (return and banner URLs) and `grab_thumbs()` use it. Network sync and the toplist self-request use admin-set URLs and are not restricted.
- Responses are capped at 4 MiB, and `grab_thumbs()` tries at most 50 candidate images per page.
- Connections go through `stream_socket_client()` with `peer_name` set to the host name. Before this, HTTPS connected to `ssl://<ip>`, so certificate checks compared the certificate against the IP and no `https://` URL could be fetched. IP-literal URLs, which were reported as "could not resolve", also work now.
- `register.php` builds the trade from the sign-up fields (`return_url`, `email`, `site_name`, `site_description`, `icq`, `nickname`, `banner`) and the values it works out (`domain`, `server_ip`, `dns`, `header`, `content`, `categories`), then the new trade defaults. Form fields must be strings. Registration confirmation codes come from `random_bytes()`.
- Found while testing: every sign-up crashed before the trade was saved, so this port's registration had never worked:
  - `get_dns()` had lost its `function` line (the stray block in Issue 15). It is restored, using `dns_get_record()` instead of `dig` through the shell.
  - `check_blacklist()` read `header`/`content`, which are only set after a successful fetch.
  - `string_is_empty(null)` passed null to `preg_match()`.
  - `register.php` and its templates read flags that `get_config_defaults()` never set. Those settings now have defaults, and the flags are read with `empty()`.

Tested (`t7_http`, 16 checks, with real DNS and network):
- `CheckTarget()` refuses loopback (`localtest.me`, `127.0.0.1`), private and metadata addresses, other ports and other schemes, and allows `example.com` on 80 and 443.
- A restricted GET refuses loopback and fetches `https://example.com/` with a verified certificate. Unrestricted requests behave as before.
- A redirect hop to `127.0.0.1` is refused, and the size cap works.
- `register.php` refuses loopback and metadata return URLs and a loopback banner URL, and handles array input.
- A registration that also posted `grabber_url`, `trade_weight`, `force_instant`, `notes`, `push_to`, `status` and `password` stored none of them. It stored the form fields and a bcrypt hash of the generated password, which matches the password shown on the confirmation page.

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

**Done:**
- `DirDB::ValidId()` accepts letters, digits, dot, dash and underscore, at most 255 characters, not starting with a dot. `Retrieve`, `Exists`, `Add`, `Update`, `Delete` and `ChangePrimaryKey` refuse any other ID, and `Update` no longer writes a record that does not exist.
- `trade_add()` and `trade_delete()` skip invalid domains. Adding or editing a trade in the control panel requires a plain host name.
- The skim-scheme save, delete, bulk-delete and dynamic-rule handlers, and the dynamic-rules view, accept only valid scheme names that exist. `out.php` already cleans scheme names.
- `StatsHistory` returns empty stats for an invalid trade name. The per-trade log readers already used `file_sanitize()`.
- `savedlinks.php` takes one string of at most 100 distinct IDs.
- `TextDB` keeps each table in a single file, so its IDs never become paths. Only the skim-scheme callers that set `db_file` needed the rule.

Tested (`t8_http`, 17 checks):
- The ID rule was checked directly, including `..`, `/`, `\`, NUL, newlines, 256 characters and non-ASCII.
- `../cp_user` and `../../lib/x.php` are refused by every `DirDB` method, and nothing is written, renamed or deleted.
- `savedlinks.php?links=../cp_user` no longer prints `administrator`. A valid link still works, and 5,000 IDs with duplicates are capped and de-duplicated.
- `trade-stats.php` login with `../cp_user` is refused.
- Hostile scheme names in all four handlers are refused, and `data/cp_user` and `lib/config.php` are unchanged. Adding, saving and deleting a real scheme still works.
- Stats history with `../../lib/x` and with a real trade.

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

**Done:**
- `NetworkRequest`'s constructor is `__construct()`.
- Stats responses and sync data are JSON:
  - Peer stats are copied into a new `StatsOverall`, numbers only, into properties the class already has.
  - `network.php` decodes sync data with `json_decode()`.
  - Local network caches are unserialized with an allowed-classes list.
- Peers must use `https://` control panel URLs. Adding or editing a site requires it, and `NetworkRequest` refuses other URLs. With the certificate fix in Issue 7, peer certificates are verified against the host name.
- `network.php` writes only these:
  - the eight known blacklist files
  - valid, complete skim-scheme sets
  - trades with valid domains
  - network sites with valid domains and `https://` URLs
  - string values for the text files
- Peer error text is HTML-escaped before the control panel shows it.
- **Not done:** the per-peer API key. Peers still store and send each other's control panel passwords (now only over HTTPS). Replacing them needs a key exchange in both control panels, so it is left as follow-up work.
- Both sites must run this version. An older peer gets an "unknown format" error instead of unsafe data.

Tested (`t9_http`, 16 checks) with two scratch sites. Site B ran behind nginx with TLS and a self-signed certificate that site A trusted through `openssl.cafile`:
- An `http://` peer is refused. An `https://` peer is added, and its stats are fetched over verified TLS.
- A sync of categories, skim schemes, a trade and the word blacklist arrived on site B.
- Hostile sync data sent straight to `network.php` wrote nothing outside its folders and stored no `http://` site. That data included `../` blacklist names, a `../../lib/pwn2.php` scheme, a `../../lib/pwn3.php` trade, an `http://` site and non-string categories.
- `serialize()` sync data and a wrong password are refused.
- A serialized object in a stats response is rejected without instantiating anything. Stats values that are not numbers are dropped.

---

## Issue 10 — MEDIUM: Insecure Auto-Update

`_xUpdateGetInstaller` POSTs to `http://www.jmbsoft.com/download-tradex.php` (plain HTTP), saves the body as
`data/install.dat`, and checks it only against a SHA-1 sent **in the same response**. `_xUpdateExtractInstaller` then
writes every listed file, with any path, permissions included. Whoever controls that domain (JMB Software is defunct)
or the network path can push code. The `' + $http->error` on line 153 is also a type error in PHP 8.

### Fix

Remove the update functions, `cp/includes/update.php` and the menu entry. This fork is updated with `git pull`.

**Done:**
- Removed `_xUpdateGetInstaller`, `_xUpdateExtractInstaller`, `cp/includes/update.php`, the **Check For Update** menu entry, the `_xUpdateShow` view, and the `LIC_KEY` and `URL_DOWNLOAD` constants.
- The update page also embedded a third-party site (`unofficialjmbsupport.com`) in an iframe inside the control panel. That is gone too.
- `_xPatch` (rewrites config, recompiles templates) is harmless and stays.

Tested: no references remain, all PHP lints, the menu loads, and `r=_xUpdateGetInstaller` returns the normal unknown-function error.

---

## Issue 11 — MEDIUM: Open Redirect through `out.php?u=`

`out.php` redirects to any `http(s)` URL in `u` (plain or base64). Tested: `out.php?u=https://attacker.example/` returned `301` to that URL. Gallery and content links need this by design, but it lets phishing links borrow the site's domain.

### Fix

Add an optional setting, off by default: when on, `u` must be signed (`&us=` HMAC of the URL with the passphrase; the link generator and saved links add it) or its host must be in an allowlist. Also stop rewriting `http://` to `https://` anywhere in the string (it changes query strings too), and only upgrade the scheme.

**Done:**
- Links that TradeX makes carry `us=`, an HMAC-SHA256 of the `u` value keyed with the passphrase and truncated to 128 bits. That covers the link generator, `savedlinks.php` and saved-link toplists (`tdx_url_param()` in `lib/tracker.php`).
- A new Global Settings checkbox, **Only redirect to content URLs in links made by TradeX**, is off by default. When it is on, `out.php` ignores a `u` without a valid `us=` and uses its normal destination (the trade, or the Trades Satisfied URL). No host allowlist was added.
- `http://` becomes `https://` only at the start of the URL. Query strings are left alone.
- Found while testing: base64 `u` values were not URL-encoded, so a `+` arrived as a space and the link broke. They are URL-encoded now.
- Changing the passphrase invalidates signatures on links already pasted into pages.

Tested (`t11_http`, 16 checks):
- With the setting off, an unsigned `u` is followed as before, and only the scheme is upgraded.
- With it on, these are refused: an unsigned `u`, a wrong signature, another URL's signature, an array `u`, and an unsigned `u` alongside `t=`.
- A signed `u` is followed, and generated links (urlencode and base64, including `+`) and saved links lead to the exact URL.

---

## Issue 12 — MEDIUM: Unauthenticated Toplist Rebuild

`cp/index.php` checks `r=btl` **before** authentication and calls `build_all_toplists()`. Anyone can make the server
rebuild every toplist on each request, which is a cheap DoS and lets them choose when toplists change. The cron script
already has `--build-toplists`.

### Fix

Remove the `btl` branch, or require a secret token from the config (`hash_equals`) for HTTP-triggered builds, and
document the cron command instead.

**Done:**
- `btl` now needs `k=`, an HMAC-SHA256 of `build-toplists` keyed with the passphrase (`toplist_build_token()`), compared with `hash_equals()`. Without it the request gets 403 and nothing is built.
- The control panel's own background rebuild (the stats page requests `btl` after the rebuild interval) sends the token. Before the passphrase is set there is no token, so HTTP rebuilds stay off; cron (`cp/cron.php --build-toplists`) is unchanged.

Tested: no `k`, a wrong `k` and an array `k` got 403 and left the toplist time file alone; the right token got 200 and rebuilt.

---

## Issue 13 — LOW: Error Output and Debug Logging

- `lib/global.php` forces `display_errors` on. The control-panel error handler prints `$errstr in $errfile on $errline`; uncaught exceptions and `TypeError`s on public pages print full paths.
- `out.php` appends a line per click to `logs/debug.log` (IP, URLs), with no rotation: a privacy issue and unbounded disk growth.
- `lib/global.php` calls `error_log()` on every request to say which CSP it set.

### Fix

Turn `display_errors` off, log details only, and escape what is shown. Remove the `out.php` debug log and the CSP `error_log()` lines, or put them behind a `DEBUG` constant that defaults to off.

**Done:**
- `lib/global.php` turns `display_errors` off and sends PHP's own errors (uncaught exceptions, `TypeError`s) to `logs/error.log`. `in.php`, `out.php` and `image.php` also turn it off, since they do not load `global.php`.
- The control panel still shows the handler's message, escaped, with the file path relative to the TradeX folder. Visitors get the generic message.
- The `out.php` debug log, the commented-out debug lines in `in.php` and `image.php`, and the CSP `error_log()` calls are removed.

Tested: a click writes no `logs/debug.log` and redirects as before, no CSP lines are logged, and a control-panel error shows `cp/xhr.php on line …` escaped.

---

## Issue 14 — LOW: Deployment Hygiene

- **Self-modifying scripts.** `in.php`, `out.php` and `image.php` must be mode 666 so the control panel can rewrite their config blocks. Any code running as the web user can backdoor the tracking scripts, and every settings save makes the git working tree dirty. Move their settings to a generated `data/tracker-config.php` (written with `var_export()`), loaded with a fixed path.
- **Live data in git.** `data/cp_user`, `data/trades/`, `data/new_trade_defaults`, `data/countries` and the stats files are tracked, so `git pull` on a live site conflicts with, or overwrites, real data. Ship them as `*.dist` templates that an install step copies, and ignore `data/` (with exceptions for `.htaccess`).
- **Utilities in the web root.** `utilities/reset-access.php` gives anyone a new admin password if it is copied into `cp/` as the docs describe; `cp/index.php` refuses to run while it exists there, which helps but only after the fact. `utilities/history-fixer.php` uses the undefined `DIR_SYSTEM`. Make both CLI-only (`PHP_SAPI !== 'cli'` → 404), with `--confirm` for the reset.
- **Leftover test scripts.** `test-compile.php`, `test-compiled-output.php`, `test-redirect.php` and `test-template.php` sit in the web root (ignored by git, so they only matter on servers deployed by copying). Delete them or move them under `tests/` with a deny rule.

**Done:**
- **Tracker settings** are written to `data/tracker-config.php` (`write_tracker_config()`: `var_export()`, temp file and rename, mode 644, cleared from OPcache). `in.php`, `out.php` and `image.php` read it through `tdx_config()` in `lib/tracker.php`, over their built-in defaults, and are never rewritten, so they no longer need mode 666 and saving settings leaves the git tree clean. The file holds each script's settings, plus the timezone and search-engine list for `in.php`. Search-engine edits and network sync rewrite it. The file is ignored by git.
- **Upgrade:** if the file is missing, or a script's passphrase does not match the control panel's, the next control-panel page writes it. Without the file the scripts fall back to their defaults (no cookies with the default passphrase, per Issue 3).
- **`utilities/reset-access.php`** works from the shell (`php utilities/reset-access.php --confirm`). In a browser it runs only from `cp/`, deletes itself after one use, and warns if it cannot. Either way it writes a bcrypt hash, ends all sessions and clears login lockouts. **`utilities/history-fixer.php`** is CLI-only and its paths are fixed. The installation guides describe the shell step and drop the 666 rows for the tracker scripts.

**Not done (decisions for the maintainer):**
- **Live data in git.** 85 files under `data/` plus `lib/config.php` are tracked. Untracking them in a commit would make `git pull` **delete** those files on every server that pulls it. A safe move needs a migration: ship `*.dist` copies, have an install/upgrade script copy any missing file into place, and only then untrack the live files (servers back up `data/` and `lib/config.php` before that pull). Left for a separate change.
- **`test-*.php`** files were left where they are; they are untracked, and deleting them is the owner's call.
- No root `.htaccess` was added, because servers may already have their own one (untracked) that a pull would conflict with.

---

## Issue 15 — LOW: Smaller Items

- Trade sign-up and password-reset confirmation IDs are `md5(uniqid(rand(), true))`; use `bin2hex(random_bytes(16))`. *(Sign-up fixed in Phase 2; the password reset in `trade-stats.php` and the captcha session in `lib/captcha.php` remain.)*
- `_xTradesExport` uses `preg_replace('…~e')`. The `/e` modifier was removed in PHP 7, so export is broken; use `preg_replace_callback()`.
- `lib/utility.php:1800` has a bare `{ return; … }` block. The `function` line of the old nameserver lookup was lost, so the block runs (and returns) when `utility.php` is included. It is harmless today because only function declarations follow, but it should be either restored as a function or deleted. It also contains `shell_exec("dig $domain …")` with no escaping. *(Fixed in Phase 2: the block was the body of `get_dns()`, whose absence crashed every trade sign-up. It is restored with `dns_get_record()`; see Issue 7.)*
- `out.php` writes the minute out-stats record even when the read came back short (the `fwrite` is outside the `if`).
- Every `unserialize()` of local files (`new_trade_defaults`, toplist fields, network caches) should pass `['allowed_classes' => false]`. *(Phase 2 did the network caches and `register.php`'s trade defaults; about 25 calls remain.)*
- `VT_EQUALS` uses `==`; the e-mail check in the forgotten-password flow should use `===` (the trade login was fixed in Issue 4).
- Found while testing Phase 1:
  - `error_handler()` in `lib/global.php` exits on every `E_WARNING`. In PHP 8 an undefined array key is a warning, so any setting missing from `lib/config.php` (for example `toplist_rebuild_interval`, `dec_point`, `trades_satisfied_url` or `flag_filter_no_image` on an install whose Global Settings were never saved) kills the request. Fill `$C` with the defaults from `get_config_defaults()` on every request.
  - `out.php` warns on every click without `s`, `ss` or `fc`, and `$r[6 + cq]` / `$r[4 + cq]` index past the 6-item click record when `cq` is 1 or 2, so click quality is never stored. Use `isset()`/`??` and check the record layout.
  - On an install at the web root, the default Cookie Path is empty and Global Settings refuses to save until one is typed in.
  - The control panel's settings and the tracker scripts are PHP files. With OPcache's default `revalidate_freq=2`, a saved change takes up to 2 seconds to apply.
- Found while testing Phase 2 (all fixed on `security-phase2`):
  - The Global Settings view ran `string_htmlspecialchars()` over all of `$C`, and Phase 1 also wrapped each field in `h()`. Values with `"`, `&`, `<` or `'` (such as the default mogrify options) came back double-escaped and were saved that way.
  - Trades Satisfied URL had become mandatory under the Phase 2 checks; it is checked only when filled in.
  - `get_config_defaults()` lacked several settings (`flag_allow_select_category`, `flag_register_email_*`, `dec_point`, SMTP fields and others), which crashed `register.php` on installs whose settings were never saved.
  - `cp_exec()` passed request text as function arguments, and called `trigger_error(E_USER_ERROR)` (deprecated in PHP 8.4); see Issue 6.
  - `HTTP` could not fetch `https://` or IP-literal URLs; see Issue 7.

**Done:**
- **Random IDs.** The forgotten-password confirmation ID is `bin2hex(random_bytes(16))`. The captcha session is `bin2hex(random_bytes(20))`, and its codes and words come from `random_int()`.
- **Trade login rate limit.** Done in Phase 1 (Issue 4).
- **`/e` regexes.** `_xTradesExport` and the three in `Mailer::EncodeQ()` use `preg_replace_callback()`. Trade export works again, and only `{$field}` is substituted.
- **`out.php`.** The minute out-stats write is inside the length check. `s`, `ss` and `fc` are read with `empty()`, and `ss` must be a string. The click record is read and written as 8 values, so the good/normal/bad counters at `6 + cq` are stored. The in-record was already 6 values with quality at `4 + cq`, which is correct.
- **`unserialize()`.** All remaining calls pass `allowed_classes => false`. The network stats cache allows only `StatsOverall`. New trade defaults are read through `trade_defaults_load()`, which always returns an array.
- **Strict comparisons.** The forgotten-password e-mail check uses `===`, and the captcha code is compared as strings.
- **Missing settings.** `config_fill_defaults()` runs when `lib/utility.php` loads and fills any setting missing from `lib/config.php` from `get_config_defaults()`. It leaves `base_url` and `keyphrase` unset, so the control panel still sees a new install. `get_config_defaults()` works without `HTTP_HOST` (cron) and uses `/` as the cookie path at the web root. `write_config()` clears `lib/config.php` from OPcache.
- Found while testing Phase 3 (fixed):
  - The trade-stats login and forgot-password pages stopped with "A fatal error has occurred" whenever `domain` or `email` was missing from the request, which is every first visit. The templates print those fields, and the undefined key is a warning that the error handler treats as fatal. `trade-stats.php` now sets missing or array fields to `''`.
  - `Captcha::Verify()` cleared its cookie with `setcookie(…, null)`. That is deprecated in PHP 8.1, so a **correct** captcha ended registration with the error page.
  - `trade-stats.php?domain[]=` was a `TypeError` (HTTP 500).
- Left as they are:
  - `Mailer::EncodeQ('comment')` falls through to the text case and encodes `=` twice. Upstream PHPMailer does the same, and TradeX never calls it that way.
  - The control-panel CSP has `form-action 'self'`. The **network login** form (`#form-network-login`) posts to another TradeX site, so browsers that enforce `form-action` will probably block it. If that matters, add the peer origins or drop `form-action` for that page.
  - Issue 9's suggestion of a per-peer API key instead of the admin password is still open.

Tested:

| Suite | What it covers | Passed |
|---|---|---|
| `t15_http` | Issue 15 | 28 |
| `t14_http` | Issue 14 | 16 |
| `t14b_util` | Issue 14 utilities, three runs | 15 |
| `t3_http` | | 20 |
| `t3_default` | | 12 |
| `t4_http` | | 33 |
| `t6_http` | | 32 |
| `t7_http` | | 16 |
| `t8_http` | | 17 |
| `t9_http` | Network over TLS | 16 |
| `t11_http` | | 16 |
| Unit checks | | 26 |
| `csrf.js` | | 6 |

The `t15_http` checks:
- Array and missing fields on every trade-stats action, and the strict e-mail match.
- The 32-hex confirmation ID and the 40-hex captcha session.
- Captcha refused without a cookie or with an array, and accepted with the right code.
- Trade export and EncodeQ.
- Click quality counted exactly once, and an array `ss`.
- Trade defaults, add and bulk-add dialogs, toplist add and edit, and a serialized object in the defaults file ignored.
- Defaults from the CLI, and `cron.php --build-toplists`.

A fresh install with no saved settings still leaves `base_url` unset.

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
