https://itsawonder.icu

# TradeX

A PHP 8 port of JMB Software's TradeX traffic-trading script. It stores everything in flat files under `data/`; there is no database.

## Keeping private files private

Everything TradeX knows sits in plain files under the web root:

| Path | Contains |
| --- | --- |
| `data/cp_user` | Control panel username and password hash |
| `data/cp_sessions/` | One file per control panel session, named after the session ID |
| `data/trades/` | Each trade's e-mail address and password hash |
| `data/network_sites` | Logins for the other TradeX sites in your network |
| `data/sessions/` | Visitor sessions, by IP address |
| `logs/` | Error and click logs |

These must never be served over HTTP.

**Apache:** `data/`, `logs/`, `lib/`, `assets/`, `utilities/`, `cp/includes/` and `templates/_compiled/` contain `.htaccess` files that deny all access on Apache 2.2 and 2.4. They only work if `AllowOverride` allows them (`AllowOverride All`, or at least `AuthConfig Limit`).

**nginx:** ignores `.htaccess` files. Add this inside the `server {}` block, **above** the `location ~ \.php$` block. Adjust the prefix if TradeX is in a subdirectory (for example `^/tradex/(…)`):

```nginx
    # Never serve TradeX data, logs, libraries, scripts or the repository
    location ~ ^/(\.git|data|logs|lib|assets|utilities|cp/includes|templates/_compiled|deprecated)(/|$) {
        deny all;
        return 404;
    }
    location ~ ^/([^/]*\.md|\.gitignore|test-[^/]*\.php)$ {
        deny all;
        return 404;
    }
```

**Check:** open `https://your-site/data/cp_user` in a browser. It must return 403 or 404. The control panel makes the same check on every page and shows a warning if the file can be downloaded.

## Adults-only warning for TGP pages

`js/age-gate.js` is the suite's adults-only warning: an unchanged copy of `suite-ui/age-gate.js`
in the NetPanel repo. TradeX does not load it itself. It ships here so that every domain running
TradeX also has a copy. TGPX's TGP pages on that domain load it from `/tx/js/age-gate.js`, so
install TradeX in the `tx/` folder of each domain, as the installation guide recommends. If the
copy is missing, the pages load TGPX's copy instead.

## Telegram Username (was ICQ Number)

The signup form and the control panel ask for a Telegram username where they used to ask for an ICQ number.

- Signup accepts `john_doe`, `@john_doe` or `https://t.me/john_doe`, and stores `john_doe`. A name has 4 to 32 letters, numbers and underscores, and starts with a letter. What you enter in the control panel is saved as typed.
- The field is optional. To require it, tick "Telegram Username" among the required fields in Global Settings. LinkX's shared signup form asks for it only then.
- **In code the field is still called `icq`:** in the trade files, the templates (`{$g_trade.icq}`), the setting `flag_req_icq` and the suite API. Don't rename it in one place only.
- When upgrading, a `templates/register.tpl` you have edited keeps its old "ICQ Number" label. Change it by hand, then run Templates > Recompile All Templates.

## Tracking passphrase

`in.php`, `out.php` and `image.php` sign the visitor cookie with the passphrase from **Global Settings**. The control panel writes their settings, the passphrase included, to `data/tracker-config.php`. That file is generated and is not in git; the scripts themselves are never modified, so `git pull` updates them cleanly.

- On a new install, log in to the control panel and save **Global Settings** once.
- If `data/tracker-config.php` is missing or out of date, the control panel writes it again the next time a page is opened.

Until the file exists, the scripts still count and redirect traffic with their built-in defaults, but they ignore visitor cookies, and the control panel shows a warning and opens Global Settings.

## Upgrading to the security fixes (Phase 1)

- **Passwords:** admin and trade passwords are now stored with `password_hash()`. Existing SHA-1 hashes keep working and are upgraded at the next login.
- **Control panel sessions:** sessions end after 4 hours without a request, and 7 days after login. The limits are `CP_SESSION_IDLE_TIMEOUT` and `CP_SESSION_DURATION` (in seconds) near the top of `cp/includes/functions.php`. Saving Global Settings rewrites `lib/config.php`, so don't define them there.
- **Failed logins:** 10 failed logins from one IP address within 15 minutes block that address for the rest of the 15 minutes (control panel and trade stats are counted separately). The counters live in `data/login_failures/`. If TradeX is behind a proxy or CDN, make sure the web server sets `REMOTE_ADDR` to the visitor's address (for example with `mod_remoteip` or nginx `real_ip`); otherwise all visitors share one counter.
- **Visitor cookies:** the cookie format changed, so returning visitors are counted as new once after the upgrade.

## Upgrading to the security fixes (Phase 2)

- **Reload the control panel** after updating. Control panel requests now carry a security token from the page, so a tab opened before the update shows "The security token is missing or invalid" until it is reloaded.
- **Network sites must use `https://`** control panel URLs, and every site in the network must run this version: sync data and stats now travel as JSON. Edit each network site and change its URL to `https://…/cp/`. A peer that has not been updated reports an "unknown format" error.
- **Automatic updates are gone.** The **Check For Update** page downloaded code over plain HTTP from the old JMB Software site. Update with `git pull`.
- **Signed content links (optional):** Global Settings has a new option, *Only redirect to content URLs in links made by TradeX*. When it is on, `out.php?u=` follows only links made by the link generator or saved links, so others cannot use your domain to redirect visitors anywhere. Links made before this version have no signature: generate them again before turning the option on. Changing the passphrase also invalidates them.
- **Settings checks:** Global Settings now refuses a Cookie Domain that is not a host name, a mogrify path that is not an absolute path to `mogrify` (or `magick mogrify`), and mogrify options with shell characters. Toplist output files must end in `.html`, `.htm`, `.shtml`, `.txt`, `.js`, `.xml` or `.inc`, and may not be inside `data`, `lib`, `logs`, `cp`, `utilities`, `templates` or `assets`.
- **Trade sign-up works again.** `register.php` crashed on every sign-up in earlier versions of this port. It now only fetches public `http`/`https` addresses on the standard ports, and a sign-up can set only the fields on the form.

## Upgrading to the security fixes (Phase 3)

- **Tracker settings moved.** `in.php`, `out.php` and `image.php` no longer hold your settings; they read `data/tracker-config.php`, which the control panel writes (see *Tracking passphrase*). If `git pull` refuses to update those three scripts because of local changes, run `git checkout -- in.php out.php image.php`, pull again, and open the control panel once. The scripts no longer need to be writable: set them back to mode 644.
- **Toplist rebuilds over HTTP need a token.** `cp/index.php?r=btl` without the token now returns 403. The control panel adds the token itself. If a cron job requests that URL, change it to `php /path/to/tradex/cp/cron.php --build-toplists`.
- **Errors are logged, not shown.** PHP errors go to `logs/error.log`; visitors see a short generic message. `logs/debug.log` is no longer written and can be deleted.
- **Resetting the admin password:** run `php utilities/reset-access.php --confirm` on the server. Copying the script into `cp/` and opening it in a browser still works once: it deletes itself afterwards (delete it by hand if it warns that it could not).
- **Fixed:** trade export, the trade-stats login and forgotten-password pages, registration with a captcha, and click-quality stats. Settings missing from `lib/config.php` now fall back to their defaults instead of stopping the page.
