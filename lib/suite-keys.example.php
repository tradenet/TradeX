<?php
// Who may call TradeX's suite API (cp/api.php), and what they may do.
//
// Copy to lib/suite-keys.php (not in git), fill in, and make it readable
// by TradeX but not writeable by it. Without lib/suite-keys.php the API is off.
//
//   secret      64 hex characters, the same as the caller's copy (NetPanel:
//               this app's 'token' in its includes/config.local.php, made by
//               NetPanel's tools/rotate-secrets.php tokens tradex)
//   actions     the only actions this caller may use
//   ips         optional: the only caller addresses accepted
//   per_minute  optional: calls a minute (default 60)
//   autologin_as  for get_autologin_url: the control panel username (TradeX
//               has one login, in data/cp_user)
//
// The contract is suite-api/API.md in the NetPanel repo.

return array(
    'netpanel' => array(
        'secret' => '',
        'actions' => array('stats', 'get_autologin_url', 'approve_trades', 'run_cron', 'sync_network', 'list_peers'),
        'autologin_as' => 'administrator',
        // 'ips' => array('10.0.0.5'),
    ),
    // LinkX's central signup: LinkX's includes/suite-apps.php holds the same secret
    'linkx-signup' => array(
        'secret' => '',
        // end_member_sessions and unlink_member: the shared member login (Phase 7)
        'actions' => array('signup_form', 'create_account', 'end_member_sessions', 'unlink_member'),
        'per_minute' => 20,
    ),
);
