<?php
// Shared member login (suite Phase 7) and the stats page session.
//
// Members log in once on LinkX, the suite's identity provider, and open their
// trade's stats from there:
//
//  1. suite-login.php (no token) puts a random state in a cookie and sends the
//     browser to LinkX's account.php?r=suite.
//  2. LinkX, once the member is logged in there, sends the browser back to
//     suite-login.php with a single-use, 60-second token and the same state.
//  3. TradeX checks the state against its cookie, redeems the token with LinkX's
//     API (redeem_login, with TradeX's own key), and starts a stats session for
//     the trade linked to the member (data/suite_members).
//  4. A member without a linked trade logs in once with the trade's domain and
//     password; TradeX then links it (link_account).
//
// A linked trade logs in only through LinkX: its own password and "Lost Password"
// are refused. LinkX ends its sessions (end_member_sessions) when the member's
// password changes there, and unlink_member undoes the link.
//
// Stats sessions (password or LinkX login alike): one per trade, for an hour, in
// data/stats_sessions/<domain> (a hash of the token and the start time). The
// cookie holds the domain and the token.
//
// LinkX's address and TradeX's key are in lib/suite-login-config.php (not in git;
// template lib/suite-login-config.example.php). Without it, every trade logs in
// with its own password as before.
// The contract is suite-api/API.md, "Shared member login", in the NetPanel repo.

require_once DIR_BASE . '/cp/includes/SuiteApi.php';
require_once 'textdb.php';

define('SUITE_LOGIN_APP', 'tradex');
define('SUITE_STATE_COOKIE', 'tradex_suite_state');
define('SUITE_LINK_COOKIE', 'tradex_suite_link');
define('SUITE_STATE_TTL', 600);
define('STATS_COOKIE', 'tradexstats');
define('STATS_SESSION_LENGTH', 3600);
define('DIR_STATS_SESSIONS', DIR_DATA . '/stats_sessions');
define('DIR_SUITE_LINK', DIR_DATA . '/suite_link');

function suite_cookie($name, $value, $expires)
{
    // SameSite=Lax: the state cookie must come back on the top-level redirect from LinkX
    setcookie($name, $value, array('expires' => $expires,
                                   'path' => '/',
                                   'secure' => is_https_request(),
                                   'httponly' => true,
                                   'samesite' => 'Lax'));
}

function suite_private_dir($dir)
{
    if( !is_dir($dir) )
    {
        @mkdir($dir, 0700, true);
    }
    return $dir;
}


// ─── Stats sessions ──────────────────────────────────────────────────────────

function stats_session_file($domain)
{
    return suite_private_dir(DIR_STATS_SESSIONS) . '/' . $domain;
}

// The stats login form carries a token that must match a cookie of this site
// (double submit), so another site cannot log a visitor in to a trade of its
// choosing (login CSRF). On HTTPS the __Host- prefix keeps other sites under the
// same domain from setting that cookie.
function stats_login_cookie_name()
{
    return is_https_request() ? '__Host-tradex_login' : 'tradex_login';
}

/** The token for the login form, set as a cookie if the visitor has none yet. */
function stats_login_token()
{
    $name = stats_login_cookie_name();
    $token = isset($_COOKIE[$name]) ? $_COOKIE[$name] : '';

    if( !is_string($token) || !preg_match('~^[0-9a-f]{64}$~', $token) )
    {
        $token = bin2hex(random_bytes(32));
        suite_cookie($name, $token, 0);
        $_COOKIE[$name] = $token;
    }

    return $token;
}

function stats_login_token_valid()
{
    $cookie = isset($_COOKIE[stats_login_cookie_name()]) ? $_COOKIE[stats_login_cookie_name()] : '';
    $posted = isset($_POST['login_token']) ? $_POST['login_token'] : '';

    return is_string($cookie) && is_string($posted) && preg_match('~^[0-9a-f]{64}$~', $cookie) && hash_equals($cookie, $posted);
}

/** Start the trade's stats session (ending any other one it had). */
function stats_session_start($domain)
{
    $token = bin2hex(random_bytes(32));
    file_put_contents(stats_session_file($domain), hash('sha256', $token) . '|' . time(), LOCK_EX);
    suite_cookie(STATS_COOKIE, $domain . '|' . $token, time() + STATS_SESSION_LENGTH);
}

/** The trade of this browser's stats session, or null. */
function stats_session_trade()
{
    $cookie = $_COOKIE[STATS_COOKIE] ?? '';
    if( !is_string($cookie) || !preg_match('~^([A-Za-z0-9._-]{1,255})\|([0-9a-f]{64})$~', $cookie, $m) )
    {
        return null;
    }

    require_once 'dirdb.php';
    if( !DirDB::ValidId($m[1]) || !is_file(stats_session_file($m[1])) )
    {
        return null;
    }

    $stored = explode('|', (string)file_get_contents(stats_session_file($m[1])));
    if( count($stored) != 2 || !hash_equals($stored[0], hash('sha256', $m[2])) || (int)$stored[1] < time() - STATS_SESSION_LENGTH )
    {
        return null;
    }

    $db = new TradeDB();
    return $db->Retrieve($m[1]);
}

/** End a trade's stats session (LinkX's end_member_sessions); 1 if it had one. */
function stats_session_end($domain)
{
    require_once 'dirdb.php';
    if( DirDB::ValidId($domain) && is_file(DIR_STATS_SESSIONS . '/' . $domain) )
    {
        return (int)@unlink(DIR_STATS_SESSIONS . '/' . $domain);
    }

    return 0;
}

/** Log out: only a cookie with the session's own token ends it. */
function stats_session_logout()
{
    $trade = stats_session_trade();
    if( $trade )
    {
        stats_session_end($trade['domain']);
    }
    suite_cookie(STATS_COOKIE, '', time() - 3600);
}


// ─── Shared member login ─────────────────────────────────────────────────────

/** LinkX's address and this app's key, or null when shared login is off. */
function suite_login_config()
{
    static $config = false;

    if( $config === false )
    {
        $file = DIR_LIB . '/suite-login-config.php';
        $loaded = is_file($file) ? require $file : null;
        $config = null;

        if( is_array($loaded) &&
            preg_match('~^https://[^/?#]+(/[^?#]*)?$~i', (string)($loaded['linkx_url'] ?? '')) &&
            preg_match('~^https://[^?#]+$~i', (string)($loaded['api_url'] ?? '')) &&
            is_string($loaded['key_id'] ?? null) && $loaded['key_id'] !== '' &&
            is_string($loaded['secret'] ?? null) && preg_match('~^[0-9a-f]{64}$~', $loaded['secret']) )
        {
            $loaded['linkx_url'] = rtrim($loaded['linkx_url'], '/');
            $config = $loaded;
        }
    }

    return $config;
}

/** The suite member ID a trade is linked to, or null. */
function suite_member_of($domain)
{
    if( !is_file(FILE_SUITE_MEMBERS) )
    {
        return null;
    }

    $db = new SuiteMembersDB();
    $row = $db->Retrieve((string)$domain);
    return !empty($row['member_id']) ? $row['member_id'] : null;
}

/** Whether the trade must log in through LinkX. */
function suite_login_required($domain)
{
    return suite_login_config() !== null && suite_member_of($domain) !== null;
}

/** The trades linked to a member (normally one). */
function suite_domains_of_member($member_id)
{
    if( !is_file(FILE_SUITE_MEMBERS) )
    {
        return array();
    }

    $db = new SuiteMembersDB();
    $domains = array();
    foreach( $db->RetrieveAll() as $row )
    {
        if( $row['member_id'] === $member_id )
        {
            $domains[] = $row['domain'];
        }
    }

    return $domains;
}

/** Step 1: send the browser to LinkX with a new state. */
function suite_login_start()
{
    $config = suite_login_config();
    $state = bin2hex(random_bytes(32));

    suite_cookie(SUITE_STATE_COOKIE, $state, time() + SUITE_STATE_TTL);
    header('Location: ' . $config['linkx_url'] . '/account.php?r=suite&app=' . SUITE_LOGIN_APP . '&state=' . $state, true, 303);
}

/** Step 3: check the state, redeem the token. LinkX's answer, or an error message string. */
function suite_login_redeem($token, $state)
{
    $cookie = $_COOKIE[SUITE_STATE_COOKIE] ?? '';
    suite_cookie(SUITE_STATE_COOKIE, '', time() - 3600);

    if( !is_string($token) || !preg_match('~^[0-9a-f]{64}$~', $token) ||
        !is_string($state) || !preg_match('~^[0-9a-f]{64}$~', $state) ||
        !is_string($cookie) || !hash_equals($cookie, $state) )
    {
        return 'This login link is not valid in this browser; please try again';
    }

    $config = suite_login_config();
    $answer = SuiteApi::call($config['api_url'], $config['key_id'], $config['secret'], 'redeem_login',
                             array('token' => $token, 'state' => $state), 'POST', 10);

    if( ($answer['status'] ?? '') != 'ok' || !is_array($answer['data'] ?? null) ||
        !preg_match('~^[0-9a-f]{32}$~', (string)($answer['data']['member_id'] ?? '')) )
    {
        error_log('TradeX shared login: redeem_login: ' . ($answer['message'] ?? 'no answer'));
        return 'The login could not be completed; please try again';
    }

    return $answer['data'];
}

function suite_link_file($cookie)
{
    return suite_private_dir(DIR_SUITE_LINK) . '/' . hash('sha256', $cookie);
}

/** Keep LinkX's link ticket on the server, for this browser only. */
function suite_link_save(array $member)
{
    $cookie = bin2hex(random_bytes(32));
    $data = array('ticket' => (string)$member['link_ticket'],
                  'member_id' => $member['member_id'],
                  'linkx_username' => (string)$member['username'],
                  'expires' => time() + min(SUITE_STATE_TTL, (int)($member['link_expires_in'] ?? SUITE_STATE_TTL)));

    foreach( glob(DIR_SUITE_LINK . '/*') ?: array() as $file )
    {
        if( filemtime($file) < time() - SUITE_STATE_TTL )
        {
            @unlink($file);
        }
    }

    file_put_contents(suite_link_file($cookie), json_encode($data), LOCK_EX);
    suite_cookie(SUITE_LINK_COOKIE, $cookie, $data['expires']);
}

function suite_link_load()
{
    $cookie = $_COOKIE[SUITE_LINK_COOKIE] ?? '';
    if( !is_string($cookie) || !preg_match('~^[0-9a-f]{64}$~', $cookie) )
    {
        return null;
    }

    $file = suite_link_file($cookie);
    $data = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
    if( !is_array($data) || (int)($data['expires'] ?? 0) < time() )
    {
        @unlink($file);
        return null;
    }

    return $data;
}

function suite_link_forget()
{
    $cookie = $_COOKIE[SUITE_LINK_COOKIE] ?? '';
    if( is_string($cookie) && preg_match('~^[0-9a-f]{64}$~', $cookie) )
    {
        @unlink(suite_link_file($cookie));
    }
    suite_cookie(SUITE_LINK_COOKIE, '', time() - 3600);
}

/** Step 4: link the trade on LinkX and here. true, or an error message. */
function suite_link_trade(array $link, array $trade)
{
    $config = suite_login_config();
    $answer = SuiteApi::call($config['api_url'], $config['key_id'], $config['secret'], 'link_account',
                             array('link_ticket' => $link['ticket'], 'account' => $trade['domain']), 'POST', 10);

    if( ($answer['status'] ?? '') != 'ok' || ($answer['data']['member_id'] ?? '') !== $link['member_id'] )
    {
        error_log('TradeX shared login: link_account: ' . ($answer['message'] ?? 'no answer'));
        return ($answer['message'] ?? '') === 'This account belongs to another member' ?
               'This trade is already linked to another member' :
               'The trade could not be linked; please start again from your LinkX account';
    }

    $db = new SuiteMembersDB();
    if( $db->Exists($trade['domain']) )
    {
        $db->Delete($trade['domain']);
    }
    $db->Add(array('domain' => $trade['domain'], 'member_id' => $link['member_id'], 'timestamp' => time()));

    return true;
}


// ─── Called by LinkX (cp/api.php) ────────────────────────────────────────────

function suite_member_param(array $params)
{
    $member_id = $params['member_id'] ?? '';
    return is_string($member_id) && preg_match('~^[0-9a-f]{32}$~', $member_id) ? $member_id : null;
}

/** end_member_sessions: the member's password changed on LinkX, or the account was suspended. */
function suite_end_member_sessions(array $params)
{
    $member_id = suite_member_param($params);
    if( $member_id === null )
    {
        return array('error' => 400, 'message' => 'member_id must be 32 lower-case hex characters');
    }

    $ended = 0;
    foreach( suite_domains_of_member($member_id) as $domain )
    {
        $ended += stats_session_end($domain);
    }

    return array('sessions_ended' => $ended);
}

/** unlink_member: the LinkX account was deleted; the trade logs in with its own password again. */
function suite_unlink_member(array $params)
{
    $ended = suite_end_member_sessions($params);
    if( isset($ended['error']) )
    {
        return $ended;
    }

    $unlinked = 0;
    $db = new SuiteMembersDB();
    foreach( suite_domains_of_member(suite_member_param($params)) as $domain )
    {
        $db->Delete($domain);
        $unlinked++;
    }

    return array('sessions_ended' => $ended['sessions_ended'], 'unlinked' => $unlinked);
}
?>
