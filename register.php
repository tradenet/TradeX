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
require_once 'utility.php';
require_once 'template.php';


$functions = array('register' => '_xRegister',
                   'confirm' => '_xConfirmShow');

prepare_request();

// Initialize form field defaults to avoid undefined array key errors
$form_defaults = array(
    'return_url' => '',
    'email' => '',
    'site_name' => '',
    'site_description' => '',
    'category' => '',
    'icq' => '',
    'nickname' => '',
    'banner' => ''
);
$_REQUEST = array_merge($form_defaults, $_REQUEST);

$t = new Template();
$t->AssignByRef('g_config', $C);
$t->AssignByRef('g_request', $_REQUEST);


if( empty($C['flag_accept_new_trades']) )
{
    $t->Display('register-closed.tpl');
    exit;
}


$r = $_REQUEST['r'] ?? null;
if( isset($r) && isset($functions[$r]) )
{
    call_user_func($functions[$r]);
}
else
{
    _xRegisterShow();
}

function _xRegisterShow()
{
    global $t, $C;

    // Get trade rules
    $t->Assign('g_trade_rules', file_get_contents(FILE_TRADE_RULES));
    $t->Assign('g_trade_rules_array', file(FILE_TRADE_RULES));

    // Categories
    $t->Assign('g_categories', array_map('trim', file(FILE_CATEGORIES)));

    // Default new trade settings
    $t->Assign('g_trade_defaults', trade_defaults_load());

    // Initialize errors array (will be overwritten if there are actual errors)
    if (!isset($t->vars['g_errors'])) {
        $t->Assign('g_errors', array());
    }

    $t->Display('register.tpl');
}

function _xRegister()
{
    global $t;

    require_once 'signup.php';

    $result = trade_register($_REQUEST, array('captcha' => true));

    if( count($result['errors']) )
    {
        $t->Assign('g_errors', $result['errors']);
        return _xRegisterShow();
    }

    $trade = $result['trade'];
    $_REQUEST['password'] = $trade['password'];
    $t->AssignByRef('g_trade', $trade);
    $t->Display('register-complete.tpl');
}

function _xConfirmShow()
{
    global $t, $C;

    require_once 'textdb.php';

    $db = new RegisterConfirmsDB();
    $db->DeleteExpired();
    $confirm = $db->Retrieve($_REQUEST['id'] ?? '');

    require_once 'validator.php';
    $v =& Validator::Get();

    $v->Register(empty($confirm), VT_IS_FALSE, 'Invalid or expired confirmation code');

    if( !$v->Validate() )
    {
        $t->Assign('g_invalid_confirm', true);
    }
    else
    {
        $db->Delete($_REQUEST['id'] ?? '');

        $defaults = trade_defaults_load();

        require_once 'dirdb.php';

        $password = get_random_password();

        $db = new TradeDB();
        $trade = $db->Update($confirm['domain'], array('status' => $defaults['status'], 'timestamp_autostop' => time(), 'password' => tx_password_hash($password)));
        $trade['password'] = $password;
        $t->AssignByRef('g_trade', $trade);


        require_once 'mailer.php';

        if( !empty($C['flag_register_email_user']) && !string_is_empty($trade['email']) )
        {
            $m = new Mailer();
            $m->Mail('email-register-complete.tpl', $t, $trade['email'], $trade['email']);
        }


        if( !empty($C['flag_register_email_admin']) )
        {
            $m = new Mailer();
            $m->Mail('email-register-admin.tpl', $t, $C['email_address'], $C['email_name']);
        }
    }

    $t->Display('register-confirm.tpl');
}

?>