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
                file_write(FILE_CP_USER, $username . '|' . tx_password_hash($req_password));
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

    file_write($filename, "$username|$session|" . time() . "|" . sha1($_SERVER['HTTP_USER_AGENT'] ?? '') . "|{$_SERVER['REMOTE_ADDR']}");

    cp_set_cookie(CP_USERNAME_FIELD . '=' . urlencode($username) . '&' . CP_SESSION_FIELD . '=' . urlencode($session), 0);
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

    foreach( array(FILE_IN_PHP, FILE_OUT_PHP, FILE_IMAGE_PHP) as $file )
    {
        $code = @file_get_contents($file);

        if( $code === false || !preg_match("~'keyphrase' => '([^']*)'~", $code, $matches) || !tdx_key_ok($matches[1]) )
        {
            return true;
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

function write_config($settings)
{
    global $C;

    if( !file_exists(FILE_HISTORY) )
    {
        file_create(FILE_HISTORY);
    }

    unset($settings['r']);

    $settings['domain'] = preg_replace('~^www\.~i', '', $_SERVER['HTTP_HOST']);

    $C = array_merge($C, $settings);

    check_image_resizer();

    $C['base_url'] = preg_replace('~/$~', '', $C['base_url']);

    $fp = fopen(DIR_LIB . '/config.php', 'r+');
    flock($fp, LOCK_EX);
    fwrite($fp, "<?php\nglobal \$C;\n\$C = array();\n");

    foreach( $C as $key => $val )
    {
        $val = str_replace(array('\"', '\.'), array('"', '.'), addslashes($val));
        fwrite($fp, "\$C['$key'] = '$val';\n");
    }

    fwrite($fp, "?>");
    ftruncate($fp, ftell($fp));
    flock($fp, LOCK_UN);
    fclose($fp);


    $in_settings = "\$C = array('cookie_domain' => '{$C['cookie_domain']}',\n" .
                   "'domain' => '{$C['domain']}',\n" .
                   "'keyphrase' => '{$C['keyphrase']}',\n" .
                   "'flag_filter_no_image' => '{$C['flag_filter_no_image']}');";

    $out_settings = "\$C = array('domain' => '{$C['cookie_domain']}',\n" .
                    "'keyphrase' => '{$C['keyphrase']}',\n" .
                    "'distrib_forces' => '{$C['distrib_forces']}',\n" .
                    "'distrib_main' => '{$C['distrib_main']}',\n" .
                    "'distrib_primary' => '{$C['distrib_primary']}',\n" .
                    "'distrib_secondary' => '{$C['distrib_secondary']}',\n" .
                    "'count_clicks' => '{$C['count_clicks']}',\n" .
                    "'fast_click' => '{$C['fast_click']}',\n" .
                    "'trades_satisfied_url' => '{$C['trades_satisfied_url']}',\n" .
                    "'flag_filter_no_image' => '{$C['flag_filter_no_image']}');";

    $img_settings = "\$C = array('dir_base' => '" . DIR_BASE . "',\n" .
                    "'domain' => '{$C['cookie_domain']}',\n" .
                    "'keyphrase' => '{$C['keyphrase']}');";

    // Write settings to in.php
    $in = string_format_lf(file_get_contents(FILE_IN_PHP));
    $in = preg_replace('~/\*#<CONFIG>\*/(.*?)/\*#</CONFIG>\*/~msi', "/*#<CONFIG>*/\n" . $in_settings . "\n/*#</CONFIG>*/", $in);
    if( version_compare(PHP_VERSION, '5.1.0', '>=') )
    {
        $timezone = date_default_timezone_get();
        $in = preg_replace('~/?/?date_default_timezone_set\(\'.*?\'\);~', "date_default_timezone_set('$timezone');", $in);
        $in = str_replace('//date_default_timezone_set($timezone);', 'date_default_timezone_set($timezone);', $in);
        $in = str_replace('//$timezone = date_default_timezone_get();', '$timezone = date_default_timezone_get();', $in);
    }
    file_write(FILE_IN_PHP, $in, null);

    // Write settings to out.php
    $out = string_format_lf(file_get_contents(FILE_OUT_PHP));
    $out = preg_replace('~/\*#<CONFIG>\*/(.*?)/\*#</CONFIG>\*/~msi', "/*#<CONFIG>*/\n" . $out_settings . "\n/*#</CONFIG>*/", $out);
    file_write(FILE_OUT_PHP, $out, null);

    // Write settings to image.php
    $img = string_format_lf(file_get_contents(FILE_IMAGE_PHP));
    $img = preg_replace('~/\*#<CONFIG>\*/(.*?)/\*#</CONFIG>\*/~msi', "/*#<CONFIG>*/\n" . $img_settings . "\n/*#</CONFIG>*/", $img);
    file_write(FILE_IMAGE_PHP, $img, null);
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

function cp_exec($function, $default = '_xIndexShow')
{
    if( empty($function) )
    {
        call_user_func($default);
        return;
    }
    else if( preg_match('~^(_x[a-zA-Z0-9_]+)(\((.*?)\))?~', $function, $matches) )
    {
        $function = $matches[1];
        $arguments = isset($matches[3]) ? explode(',', $matches[3]) : array();

        if( function_exists($function) )
        {
            call_user_func_array($function, $arguments);
            return;
        }
    }

    trigger_error('Not a valid TradeX function', E_USER_ERROR);
}

function check_image_resizer()
{
    global $C;

    $C['have_magick'] = 0;
    $C['have_gd'] = 0;

    // Check ImageMagick
    if( !string_is_empty($C['magick_mogrify_path']) )
    {
        set_error_handler('shell_exec_error_handler');
        $output = shell_exec($C['magick_mogrify_path'] . ' -resize "90x120^" 2>&1');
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
