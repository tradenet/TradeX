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

require_once 'lib/global.php';
require_once 'template.php';
require_once 'utility.php';


$functions = array('stats' => '_xStatsShow',
                   'logout' => '_xStatsLogout',
                   'forgot' => '_xForgotPasswordShow',
                   'remind' => '_xForgotPasswordConfirm',
                   'confirm' => '_xForgotPasswordConfirmed');

prepare_request();

// Form fields are plain strings, and always set: the templates print them
// (an array would reach htmlspecialchars(), a missing one stops the page)
foreach( array('r', 'domain', 'password', 'email', 'id') as $field )
{
    if( !isset($_REQUEST[$field]) || !is_string($_REQUEST[$field]) )
    {
        $_REQUEST[$field] = '';
    }
}

$t = new Template();
$t->AssignByRef('g_config', $C);
$t->AssignByRef('g_request', $_REQUEST);

// Stats sessions and the shared member login from LinkX (lib/suite-login.php)
require_once DIR_LIB . '/suite-login.php';
$t->Assign('g_suite_login_url', suite_login_config() ? 'suite-login.php' : '');
$t->Assign('g_logged_out', false);


if( !$C['flag_allow_login'] )
{
    $t->Display('trade-stats-disabled.tpl');
    exit;
}


$r = isset($_REQUEST['r']) ? $_REQUEST['r'] : '';
if( isset($functions[$r]) )
{
    call_user_func($functions[$r]);
}
else if( ($trade = stats_session_trade()) !== null )
{
    _xStatsRender($trade);
}
else
{
    _xStatsLoginShow();
}

function _xStatsLogout()
{
    global $t;

    // Logging out takes a POST with the form's token, so a link or another site
    // cannot log a trade out
    if( ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !stats_login_token_valid() )
    {
        $trade = stats_session_trade();
        return $trade !== null ? _xStatsRender($trade) : _xStatsLoginShow();
    }

    stats_session_logout();
    $t->Assign('g_logged_out', true);
    _xStatsLoginShow();
}

function _xStatsLoginShow()
{
    global $t, $C;

    if( !isset($t->vars['g_errors']) )
    {
        $t->Assign('g_errors', array());
    }

    $t->Assign('g_login_token', stats_login_token());
    $t->Display('trade-stats-login.tpl');
}

function _xStatsShow()
{
    global $t, $C;

    // A login takes its fields from a POST only, never from a link (where the password
    // would end up in logs), and only with the login form's token (no login CSRF)
    $posted = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    $domain = $posted && isset($_POST['domain']) && is_string($_POST['domain']) ? $_POST['domain'] : '';
    $password = $posted && isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';

    // Already logged in: the session's trade, not one named in the request
    if( string_is_empty($password) && ($trade = stats_session_trade()) !== null )
    {
        return _xStatsRender($trade);
    }

    if( !$posted )
    {
        return _xStatsLoginShow();
    }

    require_once 'validator.php';

    $v =& Validator::Get();

    $v->Register($domain, VT_NOT_EMPTY, "The 'Domain' field is required");
    $v->Register($password, VT_NOT_EMPTY, "The 'Password' field is required");

    $trade = null;
    if( !stats_login_token_valid() )
    {
        $v->SetError('The login form has expired; please log in again');
    }
    else if( login_throttled('trade') )
    {
        $v->SetError('Too many failed logins; please wait 15 minutes and try again');
    }
    else if( !string_is_empty($domain) && !string_is_empty($password) )
    {
        require_once 'dirdb.php';

        $db = new TradeDB();
        $trade = $db->Retrieve($domain);

        $v->Register(empty($trade), VT_NOT_TRUE, "The Domain you entered is not in our database");
        $valid = false;
        if( !empty($trade) && suite_login_required($trade['domain']) )
        {
            // Shared member login: a trade linked to a LinkX member logs in only there
            $v->SetError('This trade is linked to your LinkX account: use "Log in with LinkX" below');
            $trade = null;
        }
        else if( !empty($trade) )
        {
            $rehash = false;
            $valid = tx_password_verify($password, $trade['password'], $rehash);
            $v->Register($valid, VT_IS_TRUE, "Invalid password for this domain");

            // Upgrade a SHA-1 or outdated hash
            if( $valid && $rehash )
            {
                $db->Update($trade['domain'], array('password' => tx_password_hash($password)));
            }
        }

        if( empty($trade) || !$valid )
        {
            login_failed('trade');
        }
        else
        {
            login_clear('trade');
        }
    }

    if( !$v->Validate() )
    {
        $t->Assign('g_errors', $v->GetErrors());
        return _xStatsLoginShow();
    }

    stats_session_start($trade['domain']);
    _xStatsRender($trade);
}

function _xStatsRender($trade)
{
    global $t;

    require_once 'lib/stats.php';

    $stats = load_overall_stats(DIR_TRADE_STATS, array($trade));

    $t->AssignByRef('g_stats', get_object_vars($stats[0]));
    $t->AssignByRef('g_trade', $trade);
    $t->Assign('g_login_token', stats_login_token());
    $t->Display('trade-stats.tpl');
}

function _xForgotPasswordShow()
{
    global $t, $C;

    if( !isset($t->vars['g_errors']) )
    {
        $t->Assign('g_errors', array());
    }

    $t->Display('trade-stats-forgot.tpl');
}

function _xForgotPasswordConfirm()
{
    global $t, $C;

    require_once 'validator.php';

    $v =& Validator::Get();

    $v->Register(isset($_REQUEST['domain']) ? $_REQUEST['domain'] : '', VT_NOT_EMPTY, "The 'Domain' field is required");
    $v->Register(isset($_REQUEST['email']) ? $_REQUEST['email'] : '', VT_VALID_EMAIL, "The 'E-mail' field must be a valid e-mail address");

    $trade = null;
    if( !string_is_empty($_REQUEST['domain'] ?? '') )
    {
        require_once 'dirdb.php';

        $db = new TradeDB();
        $trade = $db->Retrieve($_REQUEST['domain']);

        $v->Register(empty($trade), VT_IS_FALSE, "The Domain entered does not exist in our database");

        if( !empty($trade) )
        {
            $v->Register(($_REQUEST['email'] ?? '') === (string)$trade['email'], VT_IS_TRUE, "The E-mail entered does not match the e-mail address for this domain");
            $v->Register(suite_login_required($trade['domain']), VT_IS_FALSE, "This trade is linked to your LinkX account: reset your password on LinkX");
        }
    }

    if( !$v->Validate() )
    {
        $t->Assign('g_errors', $v->GetErrors());
        return _xForgotPasswordShow();
    }

    require_once 'textdb.php';
    $trade['confirm_id'] = bin2hex(random_bytes(16));

    $db = new PasswordConfirmsDB();
    $db->Add(array('confirm_id' => $trade['confirm_id'],
                   'domain' => $_REQUEST['domain'] ?? '',
                   'timestamp' => time()));

    $t->AssignByRef('g_trade', $trade);

    require_once 'mailer.php';
    $m = new Mailer();
    $m->Mail('email-forgot-confirm.tpl', $t, $trade['email'], $trade['email']);

    $t->Display('trade-stats-forgot-confirm.tpl');
}

function _xForgotPasswordConfirmed()
{
    global $t, $C;

    require_once 'textdb.php';

    $db = new PasswordConfirmsDB();
    $db->DeleteExpired();
    $confirm = $db->Retrieve($_REQUEST['id'] ?? '');

    require_once 'validator.php';
    $v =& Validator::Get();

    $v->Register(empty($confirm), VT_IS_FALSE, 'Invalid or expired confirmation code');

    if( !$v->Validate() )
    {
        $t->Assign('g_invalid_confirm', true);
    }
    else if( suite_login_required($confirm['domain']) )
    {
        // A link sent before the trade was linked: the password is on LinkX now
        $db->Delete($_REQUEST['id'] ?? '');
        $t->Assign('g_invalid_confirm', true);
    }
    else
    {
        $db->Delete($_REQUEST['id'] ?? '');

        $password = get_random_password();

        require_once 'dirdb.php';
        $db = new TradeDB();
        $trade = $db->Update($confirm['domain'], array('password' => tx_password_hash($password)));
        $trade['password'] = $password;
        $t->AssignByRef('g_trade', $trade);
    }

    $t->Display('trade-stats-forgot-confirmed.tpl');
}

?>