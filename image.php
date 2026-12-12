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


/*#<CONFIG>*/
$C = array('dir_base' => '/home/soft/html/tradex',
'domain' => 'soft.jmb-soft.com',
'keyphrase' => 'd06c8abb142c4eda4d60df1aed2dde25');
/*#</CONFIG>*/


@ini_set('display_errors', 'Off');

// Visitor session helpers (signed JSON cookie)
require_once __DIR__ . '/lib/tracker.php';
$C = tdx_config('image', $C);

// Session variables
$now = time();
$g_session = null;
$session_length = 3600;
$ip_hash = md5($_SERVER['REMOTE_ADDR']);
$session_file = "data/sessions/{$ip_hash[0]}/{$ip_hash[0]}/{$_SERVER['REMOTE_ADDR']}";

// Session cookie is set with a good signature: mark the visitor as loading images
if( isset($_COOKIE['tdxsess']) && ($cookie_data = tdx_cookie_data($C['keyphrase'])) !== false && ($g_session = tdx_session_decode($cookie_data)) !== false )
{
    $g_session['ni'] = false;

    // Update cookie
    $serialized = tdx_session_encode($g_session);
    setcookie('tdxsess', base64_encode($serialized), $now + $session_length, '/', $C['domain']);
    setcookie('tdxsig', tdx_sign($serialized, $C['keyphrase']), $now + $session_length, '/', $C['domain']);

    // Update session file
    tdx_session_write_file($session_file, $serialized);
}

$images = array('actions-16x16.png',
                'add-16x16.png',
                'build-16x16.png',
                'calendar-16x16.png',
                'detailed-16x16.png');

header('Content-type: image/png');
readfile(__DIR__ . '/cp/images/' . $images[array_rand($images)]);



?>