/*
 * age-gate.js: the suite's "adults only" warning (suite-ui/age-gate.js in the NetPanel repo).
 *
 * One file, copied unchanged into each app's public JavaScript folder. Change it
 * here first, then copy it again everywhere (see suite-ui/README.md).
 *
 * Include it in the <head> of every visitor page:
 *
 *   <script src="/js/age-gate.js"></script>
 *
 * Optional attributes on that script tag (data-*), all with English defaults:
 *   data-title, data-body, data-enter, data-leave   the texts
 *   data-leave-url     where "Leave" goes (default https://www.google.com/)
 *   data-notice, data-policy   the cookie line under the buttons and its link text
 *   data-policy-url    the terms and privacy page that line links to (default
 *                      /privacy.html on this site; http(s) or a path). The warning
 *                      is never shown on that page itself, so it can be read first
 *   data-days          how long the answer is remembered (default 30)
 *   data-cookie-domain "auto" (default): the parent domain, so one answer covers
 *                      every app on its subdomains (links.example.com and
 *                      tube.example.com share .example.com); "host": this site only;
 *                      or a domain such as ".example.com"
 *
 * The texts can also come from the page, which is safer for translated texts
 * that may hold quote marks (TubeX):
 *
 *   <div id="suite-age-texts" hidden>
 *     <span data-text="title">...</span> <span data-text="body">...</span>
 *     <span data-text="enter">...</span> <span data-text="leave">...</span>
 *     <span data-text="notice">...</span> <span data-text="policy">...</span>
 *   </div>
 *
 * Order: the page's #suite-age-texts, then the script tag's data-*, then English.
 *
 * A click-through warning is not age verification. Pages keep the RTA label
 * (meta name="rating" and nginx's Rating header) for parental filters.
 */
(function () {
    'use strict';

    var COOKIE = 'suite_age_ok';
    var LEGACY = ['tbx_age_verified'];   // TubeX's own gate before this one
    var script = document.currentScript || {};
    var data = script.dataset || {};

    function getCookie(name) {
        var m = document.cookie.match(new RegExp('(?:^|; )' + name + '=([^;]*)'));
        return m ? m[1] : null;
    }

    function confirmed() {
        if (getCookie(COOKIE) === '1') {
            return true;
        }
        for (var i = 0; i < LEGACY.length; i++) {
            if (getCookie(LEGACY[i]) === '1') {
                return true;
            }
        }
        return false;
    }

    if (confirmed()) {
        return;
    }

    // The terms and privacy page: http(s) or a path on this site, nothing else
    var policyUrl = data.policyUrl || '';
    if (!/^(https?:\/\/|\/(?!\/))/i.test(policyUrl)) {
        policyUrl = '/privacy.html';
    }
    var policyLink = document.createElement('a');
    policyLink.href = policyUrl;
    if (policyLink.host === location.host && policyLink.pathname === location.pathname) {
        return;   // the visitor must be able to read it before answering
    }

    // Hide the page until the warning is on screen, so nothing shows first
    var root = document.documentElement;
    root.className += ' suite-age-pending';
    var hide = document.createElement('style');
    hide.textContent = 'html.suite-age-pending body > *:not(#suite-age-gate){visibility:hidden!important}' +
                       'html.suite-age-open{overflow:hidden}';
    (document.head || root).appendChild(hide);

    function setCookie(days) {
        var expires = new Date(Date.now() + days * 86400000).toUTCString();
        var base = COOKIE + '=1; expires=' + expires + '; path=/; SameSite=Lax' +
                   (location.protocol === 'https:' ? '; Secure' : '');
        var host = location.hostname;
        var wanted = (data.cookieDomain || 'auto').toLowerCase();
        var candidates = [];

        if (wanted !== 'auto' && wanted !== 'host') {
            candidates.push(wanted);
        } else if (wanted === 'auto' && !/^[\d.]+$/.test(host) && host.indexOf(':') < 0 &&
                   host.split('.').length >= 3) {
            // links.example.com -> .example.com. The browser refuses a public
            // suffix (example.co.uk -> .co.uk), and then this site's own is used.
            candidates.push('.' + host.split('.').slice(1).join('.'));
        }

        for (var i = 0; i < candidates.length; i++) {
            document.cookie = base + '; domain=' + candidates[i];
            if (getCookie(COOKIE) === '1') {
                return;
            }
        }
        document.cookie = base;
    }

    // A text from #suite-age-texts, the script tag, or the English default
    function text(name, fallback) {
        var holder = document.getElementById('suite-age-texts');
        var el = holder && holder.querySelector('[data-text="' + name + '"]');
        var value = el ? el.textContent.replace(/\s+/g, ' ').trim() : '';
        return value || data[name] || fallback;
    }

    function show() {
        var days = parseInt(data.days, 10);
        days = days > 0 ? days : 30;

        var gate = document.createElement('div');
        gate.id = 'suite-age-gate';
        gate.setAttribute('role', 'dialog');
        gate.setAttribute('aria-modal', 'true');
        gate.setAttribute('aria-labelledby', 'suite-age-title');
        gate.style.cssText = 'position:fixed;top:0;left:0;right:0;bottom:0;z-index:2147483647;' +
            'background:#000;display:flex;align-items:center;justify-content:center;padding:16px;' +
            'font-family:Arial,Helvetica,sans-serif;';

        var box = document.createElement('div');
        box.style.cssText = 'background:#1a1a1a;border:1px solid #444;border-radius:6px;padding:32px;' +
            'max-width:500px;width:100%;text-align:center;color:#ddd;box-sizing:border-box;';

        var title = document.createElement('div');
        title.id = 'suite-age-title';
        title.style.cssText = 'font-size:24px;font-weight:bold;color:#c0392b;margin-bottom:15px;';
        title.textContent = text('title', 'Adults only — 18+');

        var body = document.createElement('p');
        body.style.cssText = 'font-size:14px;line-height:1.6;margin:0 0 25px;';
        body.textContent = text('body',
            'This website contains sexually explicit material intended for adults only. ' +
            'You must be 18 years of age or older, and of legal age where you live, to enter. ' +
            'By clicking "Enter" you confirm that you are and that viewing such material is legal where you are.');

        function button(text, primary) {
            var b = document.createElement('button');
            b.type = 'button';
            b.textContent = text;
            b.style.cssText = 'display:block;width:100%;border:none;border-radius:4px;cursor:pointer;' +
                (primary ? 'margin-bottom:12px;padding:12px;background:#c0392b;color:#fff;font-size:15px;'
                         : 'padding:10px;background:#444;color:#ccc;font-size:13px;');
            return b;
        }

        var enter = button(text('enter', 'I am 18 or older — Enter'), true);
        var leave = button(text('leave', 'I am under 18 — Leave'), false);

        enter.addEventListener('click', function () {
            setCookie(days);
            gate.parentNode.removeChild(gate);
            root.className = root.className.replace(/\s*suite-age-(pending|open)/g, '');
        });
        leave.addEventListener('click', function () {
            var url = data.leaveUrl || 'https://www.google.com/';
            location.replace(/^https?:\/\//i.test(url) ? url : 'https://www.google.com/');
        });

        box.appendChild(title);
        box.appendChild(body);
        var notice = document.createElement('div');
        notice.id = 'suite-age-notice';
        notice.style.cssText = 'font-size:12px;line-height:1.5;color:#999;margin-top:18px;';
        notice.appendChild(document.createTextNode(text('notice',
            'By entering you accept our terms and the cookies that remember your answer and count clicks.') + ' '));
        policyLink.textContent = text('policy', 'Terms & Privacy');
        policyLink.style.cssText = 'color:#ccc;text-decoration:underline;';
        notice.appendChild(policyLink);

        box.appendChild(enter);
        box.appendChild(leave);
        box.appendChild(notice);
        gate.appendChild(box);
        document.body.appendChild(gate);
        root.className += ' suite-age-open';
        enter.focus();
    }

    if (document.body) {
        show();
    } else {
        document.addEventListener('DOMContentLoaded', show);
    }
})();
