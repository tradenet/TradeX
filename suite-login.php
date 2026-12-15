<?php
// Shared member login (suite Phase 7): the address LinkX sends members to with a
// login token, and where they start when they come here first. The steps are in
// lib/suite-login.php.

require_once 'lib/global.php';
require_once 'template.php';
require_once 'utility.php';
require_once 'dirdb.php';
require_once DIR_LIB . '/suite-login.php';

prepare_request();

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

foreach( array('domain', 'password') as $field )
{
    if( !isset($_REQUEST[$field]) || !is_string($_REQUEST[$field]) )
    {
        $_REQUEST[$field] = '';
    }
}

$t = new Template();
$t->AssignByRef('g_config', $C);
$t->AssignByRef('g_request', $_REQUEST);
$t->Assign('g_suite_login_url', 'suite-login.php');
$t->Assign('g_logged_out', false);
$t->Assign('g_errors', array());

if( !$C['flag_allow_login'] )
{
    $t->Display('trade-stats-disabled.tpl');
}
else if( suite_login_config() === null )
{
    header('Location: trade-stats.php', true, 303);
}
else if( ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' )
{
    _xSuiteLinkSubmit();
}
else if( isset($_GET['token']) )
{
    _xSuiteLoginFinish();
}
else
{
    suite_login_start();
}


function _xSuiteShowError($message)
{
    global $t;

    $t->Assign('g_errors', array($message));
    $t->Display('trade-stats-login.tpl');
}

function _xSuiteShowLink($linkx_username, $errors)
{
    global $t;

    $t->Assign('g_linkx_username', $linkx_username);
    $t->Assign('g_errors', $errors);
    $t->Display('trade-stats-suite-link.tpl');
}

// Back from LinkX with a token
function _xSuiteLoginFinish()
{
    $member = suite_login_redeem($_GET['token'], $_GET['state'] ?? '');
    if( is_string($member) )
    {
        return _xSuiteShowError($member);
    }

    $domains = suite_domains_of_member($member['member_id']);
    $db = new TradeDB();
    $trade = count($domains) == 1 ? $db->Retrieve($domains[0]) : null;

    // LinkX and TradeX must agree on which trade is the member's
    if( $trade && $member['account'] !== null && $member['account'] !== $trade['domain'] )
    {
        error_log("TradeX shared login: LinkX names trade {$member['account']} for member {$member['member_id']}, TradeX {$trade['domain']}");
        return _xSuiteShowError('Your LinkX account and this trade do not match; please contact us');
    }

    if( !$trade )
    {
        if( empty($member['link_ticket']) || $domains )
        {
            return _xSuiteShowError('Your LinkX account names a trade that is not here; please contact us');
        }

        // A member who trades with us from before the suite links the trade once
        suite_link_save($member);
        return _xSuiteShowLink($member['username'], array());
    }

    stats_session_start($trade['domain']);
    header('Location: trade-stats.php?r=stats', true, 303);
}

// The member logs in to the existing trade with its own password, once
function _xSuiteLinkSubmit()
{
    $link = suite_link_load();
    if( !$link )
    {
        return _xSuiteShowError('The time to link your trade has run out; please start again from your LinkX account');
    }

    if( login_throttled('trade') )
    {
        return _xSuiteShowLink($link['linkx_username'], array('Too many failed logins; please wait 15 minutes and try again'));
    }

    $db = new TradeDB();
    $trade = $_REQUEST['domain'] !== '' ? $db->Retrieve($_REQUEST['domain']) : null;
    $rehash = false;

    if( empty($trade) || $_REQUEST['password'] === '' || !tx_password_verify($_REQUEST['password'], $trade['password'], $rehash) )
    {
        login_failed('trade');
        return _xSuiteShowLink($link['linkx_username'], array('Invalid domain or password'));
    }

    login_clear('trade');

    if( suite_member_of($trade['domain']) !== null )
    {
        return _xSuiteShowLink($link['linkx_username'], array('This trade is already linked to a LinkX member'));
    }

    $linked = suite_link_trade($link, $trade);
    suite_link_forget();

    if( $linked !== true )
    {
        return _xSuiteShowError($linked);
    }

    // From now on the trade logs in through LinkX; a session from its old password ends
    stats_session_end($trade['domain']);
    stats_session_start($trade['domain']);
    header('Location: trade-stats.php?r=stats', true, 303);
}
?>
