<?php
// Visitor session handling shared by in.php, out.php and image.php.
//
// The tdxsess cookie holds the session as base64-encoded JSON, and tdxsig
// holds an HMAC-SHA256 of that JSON keyed with the TradeX passphrase. The
// signature is checked with hash_equals() before anything is decoded, and
// every field is validated before use, because session values end up in
// file paths and pipe-separated log files.
//
// These scripts run on every hit, so this file must stay small and must not
// depend on the rest of lib/.

if( !defined('TDX_DEFAULT_KEYPHRASE') )
{

// The passphrase shipped in in.php, out.php and image.php before an admin
// saves Global Settings. It is public, so cookies signed with it are ignored.
define('TDX_DEFAULT_KEYPHRASE', 'd06c8abb142c4eda4d60df1aed2dde25');

define('TDX_SESSION_TYPES', 'trade,no-referrer,no-cookie,no-image,non-trade,not-counted,search-engine,unknown');
define('TDX_REGEX_HOST', '~^[a-z0-9][a-z0-9.\-]{0,253}$~');
define('TDX_REGEX_LANGUAGE', '~^[a-z]{1,8}(?:-[a-z0-9]{1,8})*$~');
define('TDX_REGEX_EXTERNAL', '~^[A-Za-z0-9\-]{1,16}$~');
define('TDX_REGEX_ENGINE', '~^[a-z0-9.\-]{1,64}$~');
define('TDX_MAX_LIST', 200);

// A passphrase is usable if it is long enough and is not the public default
// Settings saved by the control panel live in data/tracker-config.php,
// generated with var_export(). The block at the top of each script only
// holds defaults, so the scripts are never rewritten.
define('TDX_CONFIG_FILE', dirname(__DIR__) . '/data/tracker-config.php');

function tdx_config($script, $defaults)
{
    $saved = is_file(TDX_CONFIG_FILE) ? include TDX_CONFIG_FILE : null;

    if( is_array($saved) && isset($saved[$script]) && is_array($saved[$script]) )
    {
        return array_merge($defaults, $saved[$script]);
    }

    return $defaults;
}

function tdx_key_ok($key)
{
    return is_string($key) && strlen($key) >= 16 && $key !== TDX_DEFAULT_KEYPHRASE;
}

function tdx_sign($data, $key)
{
    return hash_hmac('sha256', $data, $key);
}

function tdx_session_encode($session)
{
    return json_encode($session, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
}

// Return the verified session JSON from the cookies, or false
function tdx_cookie_data($key)
{
    if( !tdx_key_ok($key) || !isset($_COOKIE['tdxsess'], $_COOKIE['tdxsig']) || !is_string($_COOKIE['tdxsess']) || !is_string($_COOKIE['tdxsig']) )
    {
        return false;
    }

    $data = base64_decode($_COOKIE['tdxsess'], true);

    if( $data === false || strlen($data) > 16384 || !hash_equals(tdx_sign($data, $key), $_COOKIE['tdxsig']) )
    {
        return false;
    }

    return $data;
}

// Decode and validate session JSON; returns the cleaned array or false
function tdx_session_decode($data)
{
    if( !is_string($data) || $data === '' || strlen($data) > 16384 )
    {
        return false;
    }

    $session = json_decode($data, true, 4);

    return is_array($session) ? tdx_session_clean($session) : false;
}

function tdx_session_read_file($file)
{
    return is_file($file) ? tdx_session_decode(@file_get_contents($file)) : false;
}

function tdx_session_write_file($file, $data)
{
    $dir = dirname($file);
    if( !is_dir($dir) )
    {
        @mkdir($dir, 0755, true);
    }

    if( ($fp = @fopen($file, 'c')) !== false )
    {
        flock($fp, LOCK_EX);
        ftruncate($fp, 0);
        fwrite($fp, $data);
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

function tdx_valid_host($value)
{
    return is_string($value) && preg_match(TDX_REGEX_HOST, $value) === 1;
}

// Keep only list entries that match a pattern
function tdx_clean_list($list, $regex)
{
    $clean = array();

    if( is_array($list) )
    {
        foreach( $list as $item )
        {
            if( is_string($item) && preg_match($regex, $item) === 1 )
            {
                $clean[] = $item;
            }
        }
    }

    return array_slice($clean, -TDX_MAX_LIST);
}

// Validate every session field. Returns false if the session type or trade
// domain is unusable, otherwise a session with all fields present.
function tdx_session_clean($s)
{
    if( !isset($s['t']) || !is_string($s['t']) || !in_array($s['t'], explode(',', TDX_SESSION_TYPES), true) )
    {
        return false;
    }

    $d = isset($s['d']) && tdx_valid_host($s['d']) ? $s['d'] : null;
    $sys = !empty($s['sys']);

    // A trade session must name a trade
    if( !$sys && $d === null )
    {
        return false;
    }

    $st = isset($s['st']) && is_scalar($s['st']) ? substr(tdx_log_field($s['st']), 0, 255) : null;

    return array(
        't'   => $s['t'],
        'sys' => $sys,
        'l'   => isset($s['l']) && is_string($s['l']) && preg_match(TDX_REGEX_LANGUAGE, $s['l']) === 1 ? $s['l'] : null,
        'p'   => !empty($s['p']),
        'd'   => $d,
        'se'  => isset($s['se']) && is_string($s['se']) && preg_match(TDX_REGEX_ENGINE, $s['se']) === 1 ? $s['se'] : null,
        'st'  => $st === '' ? null : $st,
        'c'   => isset($s['c']) && is_numeric($s['c']) ? max(0, min(1000, (int)$s['c'])) : 246,
        'cq'  => isset($s['cq']) && is_numeric($s['cq']) ? max(0, min(2, (int)$s['cq'])) : 1,
        'cl'  => isset($s['cl']) && is_numeric($s['cl']) ? max(0, min(1000000, (int)$s['cl'])) : 0,
        'v'   => tdx_clean_list(isset($s['v']) ? $s['v'] : array(), TDX_REGEX_HOST),
        'ei'  => tdx_clean_list(isset($s['ei']) ? $s['ei'] : array(), TDX_REGEX_EXTERNAL),
        'ca'  => isset($s['ca']) && tdx_valid_host($s['ca']) ? $s['ca'] : null,
        'ct'  => isset($s['ct']) && is_numeric($s['ct']) ? (float)$s['ct'] : 0.0,
        'ni'  => !empty($s['ni'])
    );
}

// Make a value safe for the pipe-separated log files
// Signature of an out.php content URL: the value of u exactly as PHP decodes
// it from the query string. Empty when the passphrase is not usable.
function tdx_url_signature($u, $key)
{
    return (is_string($u) && tdx_key_ok($key)) ? substr(hash_hmac('sha256', 'out-u|' . $u, $key), 0, 32) : '';
}

// Is us= a signature of u= made by TradeX (the passphrase) or by another suite
// app with a link key (lib/suite-link-keys.php, written by NetPanel's wire.php:
// TGPX signs its gallery links on pages whose domain this TradeX serves)?
function tdx_url_signed($u, $us, $keyphrase)
{
    if( !is_string($u) || !is_string($us) || $us === '' )
    {
        return false;
    }

    $keys = array($keyphrase);
    $file = __DIR__ . '/suite-link-keys.php';
    if( is_file($file) )
    {
        $more = include $file;
        if( is_array($more) )
        {
            foreach( $more as $key )
            {
                $keys[] = $key;
            }
        }
    }

    foreach( $keys as $key )
    {
        // tdx_key_ok inside: an empty, short or default key signs nothing
        $expected = tdx_url_signature($u, $key);
        if( $expected !== '' && hash_equals($expected, $us) )
        {
            return true;
        }
    }

    return false;
}

// The u= parameter for an out.php link, followed by its us= signature
function tdx_url_param($url, $encoding, $key)
{
    // base64 is URL-encoded too: a bare + would arrive as a space
    $raw = urlencode($encoding == 'urlencode' ? $url : base64_encode($url));
    $sig = tdx_url_signature(urldecode($raw), $key);

    return 'u=' . $raw . ($sig !== '' ? '&us=' . $sig : '');
}

function tdx_log_field($value)
{
    return is_scalar($value) ? str_replace(array('|', "\r", "\n"), '', (string)$value) : '';
}

}
?>
