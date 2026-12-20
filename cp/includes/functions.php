<?php
// Copyright 2011 JMB Software, Inc.
//
// Licensed under the Apache License, Version 2.0 (the "License");
// you may not use this file except in compliance with the License.
// You may obtain a copy of the License at
//
//    http://www.apache.org/licenses/LICENSE-2.0
//
// Unless required by applicable law or agreed to in writing, software
// distributed under the License is distributed on an "AS IS" BASIS,
// WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
// See the License for the specific language governing permissions and
// limitations under the License.


// Indicate we are in the control panel (must be before global.php)
define('IN_CONTROL_PANEL', true);

require_once '../lib/global.php';
require_once 'utility.php';

// Directories
define('DIR_CP_INCLUDES', DIR_BASE . '/cp/includes');
define('DIR_CP_SESSION', DIR_DATA . '/cp_sessions');

// Files
define('FILE_CP_USER', DIR_DATA . '/cp_user');

// Misc defines
define('CP_USERNAME_FIELD', 'cp_username');
define('CP_PASSWORD_FIELD', 'cp_password');
define('CP_SESSION_FIELD', 'cp_session');
define('CP_COOKIE_NAME', 'tradexcp');
define('CP_COOKIE_PATH', preg_replace('~/cp/.*~', '/cp/', parse_url($_SERVER['REQUEST_URI'] ?? '/cp/', PHP_URL_PATH) ?: '/cp/'));

// A session ends after this many seconds without a request, and in any
// case this long after login. Define either before this file to override.
if( !defined('CP_SESSION_IDLE_TIMEOUT') ) define('CP_SESSION_IDLE_TIMEOUT', 14400);
if( !defined('CP_SESSION_DURATION') ) define('CP_SESSION_DURATION', 604800);


// Setup include path
set_include_path(join(PATH_SEPARATOR, array(get_include_path(), DIR_CP_INCLUDES)));


// Check if it is time for an update
stats_check_update_time();

function cp_authenticate($session = true)
{
    cp_session_cleanup();

    if( isset($_REQUEST[CP_USERNAME_FIELD]) )
    {
        $req_username = $_REQUEST[CP_USERNAME_FIELD];
        $req_password = $_REQUEST[CP_PASSWORD_FIELD] ?? null;

        if( !is_string($req_username) || string_is_empty($req_username) )
        {
            return 'The username field was left blank';
        }

        if( !is_string($req_password) || string_is_empty($req_password) )
        {
            return 'The password field was left blank';
        }

        if( login_throttled('cp') )
        {
            return 'Too many failed logins; please wait 15 minutes and try again';
        }

        $parts = explode('|', file_first_line(FILE_CP_USER));
        if( count($parts) >= 2 )
        {
            list($username, $password) = $parts;
        }
        else
        {
            return 'Invalid user data file';
        }

        $rehash = false;
        if( hash_equals($username, $req_username) && tx_password_verify($req_password, $password, $rehash) )
        {
            login_clear('cp');

            // Upgrade a SHA-1 or outdated hash
            if( $rehash && is_writable(FILE_CP_USER) )
            {
                file_write(FILE_CP_USER, $username . '|' . tx_password_hash($req_password), 0600);
            }

            if( $session )
            {
                cp_session_create($username);
            }

            return true;
        }

        login_failed('cp');

        return 'The supplied username/password combination is not valid';
    }
    else if( isset($_COOKIE[CP_COOKIE_NAME]) )
    {
        return cp_session_authenticate($_COOKIE[CP_COOKIE_NAME]);
    }
}

// Parse the control panel cookie; returns array(username, session id) or null
function cp_cookie_parse($cookie)
{
    if( !is_string($cookie) )
    {
        return null;
    }

    parse_str($cookie, $cookie_data);

    $username = $cookie_data[CP_USERNAME_FIELD] ?? null;
    $session = $cookie_data[CP_SESSION_FIELD] ?? null;

    if( !is_string($username) || !is_string($session) || !preg_match('~^[0-9a-f]{40,64}$~', $session) )
    {
        return null;
    }

    return array($username, $session);
}

function cp_session_authenticate($cookie)
{
    if( ($parsed = cp_cookie_parse($cookie)) === null )
    {
        cp_logout();
        return 'Your control panel session has expired';
    }

    list($cookie_username, $cookie_session) = $parsed;
    $filename = DIR_CP_SESSION . '/' . $cookie_session;

    if( file_exists($filename) && is_file($filename) )
    {
        $parts = explode('|', file_first_line($filename));
        if( count($parts) < 5 )
        {
            cp_logout();
            return 'Invalid session data';
        }
        list($username, $session, $timestamp, $browser, $ip) = $parts;

        $now = time();
        $last_seen = (int)@filemtime($filename);

        if( $timestamp < $now - CP_SESSION_DURATION || $last_seen < $now - CP_SESSION_IDLE_TIMEOUT )
        {
            cp_logout();
            return 'Your control panel session has expired';
        }

        if( hash_equals($session, $cookie_session) &&
            hash_equals($username, $cookie_username) &&
            hash_equals($browser, sha1($_SERVER['HTTP_USER_AGENT'] ?? '')) &&
            hash_equals($ip, $_SERVER['REMOTE_ADDR']) )
        {
            // Sliding idle timeout: the file's mtime is the last request time
            if( $last_seen < $now - 60 )
            {
                @touch($filename);
            }

            define('CP_LOGGED_IN_USERNAME', $username);
            $GLOBALS['CP_SESSION_ID'] = $session;
            return true;
        }

        cp_logout();
        return 'Invalid control panel account';
    }
    else
    {
        cp_logout();
        return 'Your control panel session has expired';
    }
}

function cp_session_create($username)
{
    $session = bin2hex(random_bytes(32));
    $filename = DIR_CP_SESSION . '/' . $session;

    define('CP_LOGGED_IN_USERNAME', $username);
    $GLOBALS['CP_SESSION_ID'] = $session;

    // Only TradeX's own user reads the control panel's sessions
    file_write($filename, "$username|$session|" . time() . "|" . sha1($_SERVER['HTTP_USER_AGENT'] ?? '') . "|{$_SERVER['REMOTE_ADDR']}", 0600);

    cp_set_cookie(CP_USERNAME_FIELD . '=' . urlencode($username) . '&' . CP_SESSION_FIELD . '=' . urlencode($session), 0);
}

// CSRF token for the current control panel session: an HMAC of the session
// ID, so it needs no storage and changes with every login. Empty when not
// logged in.
function cp_csrf_token()
{
    return isset($GLOBALS['CP_SESSION_ID']) ? hash_hmac('sha256', $GLOBALS['CP_SESSION_ID'], 'tradex-csrf') : '';
}

// The token arrives in the X-CSRF-Token header (added to every jQuery AJAX
// request by js/csrf.js) or in a POSTed csrf_token field
function cp_csrf_valid()
{
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? null);
    $expected = cp_csrf_token();

    return is_string($token) && $expected !== '' && hash_equals($expected, $token);
}

// Set (or with an expiry in the past, delete) the control panel cookie.
// The cookie is host-only, HttpOnly, SameSite=Lax, and Secure over HTTPS.
function cp_set_cookie($value, $expires)
{
    setcookie(CP_COOKIE_NAME, $value, array('expires' => $expires,
                                            'path' => CP_COOKIE_PATH,
                                            'secure' => is_https_request(),
                                            'httponly' => true,
                                            'samesite' => 'Lax'));
}

function cp_logout()
{
    if( ($parsed = cp_cookie_parse($_COOKIE[CP_COOKIE_NAME] ?? null)) !== null )
    {
        file_delete(DIR_CP_SESSION . '/' . $parsed[1]);
    }

    if( isset($_COOKIE[CP_COOKIE_NAME]) )
    {
        cp_set_cookie('', time() - 86400);
    }
}

function cp_session_cleanup($clean_all = false)
{
    $now = time();

    foreach( dir_read_files(DIR_CP_SESSION) as $file )
    {
        // Leave placeholder files such as .Empty_Directory.txt alone
        if( !preg_match('~^[0-9a-f]{40,64}$~', $file) )
        {
            continue;
        }

        $file = DIR_CP_SESSION . '/' . $file;
        $parts = explode('|', file_first_line($file));

        // Delete malformed session files
        if( count($parts) < 5 )
        {
            file_delete($file);
            continue;
        }

        list($username, $session, $timestamp, $browser, $ip) = $parts;

        if( $clean_all || $timestamp < $now - CP_SESSION_DURATION || (int)@filemtime($file) < $now - CP_SESSION_IDLE_TIMEOUT )
        {
            file_delete($file);
        }
    }
}

// True when lib/config.php, in.php, out.php or image.php has no usable
// passphrase (missing, too short, or the public default shipped in git).
// The tracker scripts ignore visitor cookies until Global Settings is saved.
function tracker_needs_setup()
{
    global $C;

    require_once 'tracker.php';

    if( !tdx_key_ok($C['keyphrase'] ?? null) )
    {
        return true;
    }

    // Write data/tracker-config.php when it is missing or does not match the
    // saved settings (for example after upgrading from a version that kept
    // the settings inside in.php, out.php and image.php)
    foreach( array('in', 'out', 'image') as $script )
    {
        $config = tdx_config($script, array());

        if( ($config['keyphrase'] ?? null) !== $C['keyphrase'] )
        {
            return !write_tracker_config();
        }
    }

    return false;
}

function merge_skim_scheme($scheme)
{
    require_once 'dirdb.php';

    $scheme_base = '-1|00|00|-1|00|00|' . file_get_contents(DIR_SKIM_SCHEMES_BASE . '/' . $scheme);

    $db = new SkimSchemeBaseDB();
    $data = $db->Retrieve($scheme);

    if( $data['dynamic'] )
    {
        $scheme_dynamic = file_get_contents(DIR_SKIM_SCHEMES_DYNAMIC . '/' . $scheme);
        file_write(DIR_SKIM_SCHEMES . '/' . $scheme, $scheme_dynamic . $scheme_base);
    }
    else
    {
        file_write(DIR_SKIM_SCHEMES . '/' . $scheme, $scheme_base);
    }
}

// Request fields that are never settings
define('CONFIG_SKIP_KEYS', 'r,csrf_token,cp_username,cp_password,cp_session');

function write_config($settings)
{
    global $C;

    if( !file_exists(FILE_HISTORY) )
    {
        file_create(FILE_HISTORY);
    }

    // Only plain setting names and scalar values; anything else (array
    // fields, request-only keys, injected names) is dropped
    foreach( $settings as $key => $val )
    {
        if( !is_string($key) || !preg_match('~^[a-z0-9_]{1,64}$~', $key) || in_array($key, explode(',', CONFIG_SKIP_KEYS)) || !(is_scalar($val) || $val === null) )
        {
            unset($settings[$key]);
        }
    }

    $settings['domain'] = preg_replace('~^www\.~i', '', $_SERVER['HTTP_HOST']);

    $C = array_merge($C, $settings);

    check_image_resizer();

    $C['base_url'] = preg_replace('~/$~', '', (string)$C['base_url']);

    // Settings are stored as strings, as before
    $code = "<?php\nglobal \$C;\n\$C = array();\n";
    foreach( $C as $key => $val )
    {
        if( is_string($key) && preg_match('~^[a-z0-9_]{1,64}$~', $key) && (is_scalar($val) || $val === null) )
        {
            $code .= '$C[' . var_export($key, true) . '] = ' . var_export((string)$val, true) . ";\n";
        }
    }
    $code .= "?>";

    $fp = fopen(DIR_LIB . '/config.php', 'c+');
    flock($fp, LOCK_EX);
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, $code);
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);

    // Apply the saved settings now rather than after OPcache revalidates
    if( function_exists('opcache_invalidate') )
    {
        @opcache_invalidate(DIR_LIB . '/config.php', true);
    }

    // Settings used by in.php, out.php and image.php
    write_tracker_config();
}

// Write data/tracker-config.php, the settings of in.php, out.php and
// image.php, with var_export() (written to a temporary file and renamed
// into place). The scripts themselves are never rewritten.
function write_tracker_config()
{
    global $C;

    require_once 'tracker.php';

    // Search engines: one "domain|query parameter" per line
    $engines = array();
    $params = array();
    foreach( explode("\n", str_replace("\r", '', (string)@file_get_contents(FILE_SEARCH_ENGINES))) as $line )
    {
        $parts = explode('|', trim($line), 2);
        if( count($parts) == 2 && $parts[0] !== '' )
        {
            $engines[] = $parts[0];
            $params[] = $parts[1];
        }
    }

    $str = function($key) use (&$C) { return (string)($C[$key] ?? ''); };

    $config = array('in' => array('cookie_domain' => $str('cookie_domain'),
                                  'domain' => $str('domain'),
                                  'keyphrase' => $str('keyphrase'),
                                  'flag_filter_no_image' => $str('flag_filter_no_image'),
                                  'timezone' => date_default_timezone_get(),
                                  'engines' => $engines,
                                  'engine_params' => $params),
                    'out' => array('domain' => $str('cookie_domain'),
                                   'keyphrase' => $str('keyphrase'),
                                   'distrib_forces' => $str('distrib_forces'),
                                   'distrib_main' => $str('distrib_main'),
                                   'distrib_primary' => $str('distrib_primary'),
                                   'distrib_secondary' => $str('distrib_secondary'),
                                   'count_clicks' => $str('count_clicks'),
                                   'fast_click' => $str('fast_click'),
                                   'trades_satisfied_url' => $str('trades_satisfied_url'),
                                   'flag_filter_no_image' => $str('flag_filter_no_image'),
                                   'flag_signed_urls' => $str('flag_signed_urls')),
                    'image' => array('domain' => $str('cookie_domain'),
                                     'keyphrase' => $str('keyphrase')));

    $code = "<?php\n// Generated by the TradeX control panel from Global Settings and Search\n// Engines; saving either one rewrites this file. Do not edit.\nreturn " . var_export($config, true) . ";\n";

    $temp = TDX_CONFIG_FILE . '.' . bin2hex(random_bytes(6)) . '.tmp';
    if( file_put_contents($temp, $code, LOCK_EX) === false || !rename($temp, TDX_CONFIG_FILE) )
    {
        @unlink($temp);
        trigger_error('Could not write ' . TDX_CONFIG_FILE . '; check that the data folder is writable', E_USER_WARNING);
        return false;
    }

    @chmod(TDX_CONFIG_FILE, 0640);   // it holds the signing keyphrase: TradeX's own user only

    if( function_exists('opcache_invalidate') )
    {
        @opcache_invalidate(TDX_CONFIG_FILE, true);
    }

    return true;
}


function load_countries()
{
    global $geoip_country_codes, $geoip_country_names;

    require_once 'geoip-utility.php';

    $fp = fopen(FILE_COUNTRIES, 'r');
    $weights = explode('|', trim(fread($fp, RECORD_SIZE_COUNTRY_WEIGHT)));

    $countries = array(0 => array(),
                       1 => array(),
                       2 => array());

    asort($geoip_country_codes);
    foreach( $geoip_country_codes as $i => $code )
    {
        if( string_is_empty($code) )
        {
            continue;
        }

        fseek($fp, RECORD_SIZE_COUNTRY_WEIGHT + $i * RECORD_SIZE_COUNTRY);
        $quality = fread($fp, RECORD_SIZE_COUNTRY);
        $countries[$quality][]
          = array($code,
                  $geoip_country_names[$i]);
    }
    fclose($fp);

    return array($weights, $countries);
}

function recompile_templates()
{
    require_once 'compiler.php';

    $compiler = new Compiler();
    $files = dir_read_files(DIR_TEMPLATES);

    foreach( $files as $file )
    {
        $compiled = DIR_COMPILED . '/' . $file;

        if( ($code = $compiler->CompileFile($file, DIR_TEMPLATES)) === false )
        {
            return array(JSON_KEY_MESSAGE => 'Template ' . $file . ' contains errors',
                         JSON_KEY_WARNINGS => $compiler->GetErrors());
        }

        file_write($compiled, $code);
    }

    return true;
}

// Run the control panel function named in the request. Only a bare _x name
// is accepted: arguments are never taken from the request (they reached
// helpers such as _xIncludeCapture($file)). Anything else runs $default.
function cp_exec($function, $default = '_xIndexShow')
{
    if( is_string($function) && preg_match('~^_x[a-zA-Z0-9_]+$~D', $function) === 1 &&
        $function != '_xIncludeCapture' && function_exists($function) )
    {
        call_user_func($function);
        return;
    }

    call_user_func($default);
}

function check_image_resizer()
{
    global $C;

    $C['have_magick'] = 0;
    $C['have_gd'] = 0;

    // Check ImageMagick (only a validated path is ever run)
    if( !string_is_empty($C['magick_mogrify_path'] ?? '') && mogrify_path_ok($C['magick_mogrify_path']) )
    {
        set_error_handler('shell_exec_error_handler');
        $output = shell_exec(mogrify_command($C['magick_mogrify_path']) . ' -resize "90x120^" 2>&1');
        restore_error_handler();

        if( empty($output) && empty($GLOBALS['shell_exec_errors']) )
        {
            $C['have_magick'] = 1;
        }
    }


    // Check GD
    if( extension_loaded('gd') )
    {
        $gdinfo = gd_info();
        // Check for JPG/JPEG support (key name varies by PHP version)
        if( isset($gdinfo['JPG Support']) || isset($gdinfo['JPEG Support']) )
        {
            $C['have_gd'] = 1;
        }
    }
}

function shell_exec_error_handler($errno, $errstr)
{
    if( !isset($GLOBALS['shell_exec_errors']) || !is_array($GLOBALS['shell_exec_errors']) )
    {
        $GLOBALS['shell_exec_errors'] = array();
    }

    $GLOBALS['shell_exec_errors'][] = $errstr;
}





?>
