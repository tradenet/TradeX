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

// Autologin from NetPanel (suite-api/API.md in the NetPanel repo): NetPanel asks
// cp/api.php for get_autologin_url, then sends the browser here with a
// single-use, 60-second token. A valid token starts a normal control panel
// session for the account named in lib/suite-keys.php, which must be the
// control panel login (data/cp_user); anything else gets the login page.

chdir(__DIR__);

require_once 'includes/functions.php';
require_once 'includes/SuiteApi.php';

header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

$token = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
$account = SuiteApi::useLoginToken(DIR_DATA . '/suite-api', $token, $_SERVER['REMOTE_ADDR'] ?? '');

if( $account !== null )
{
    $parts = explode('|', (string)file_first_line(FILE_CP_USER));
    if( count($parts) >= 2 && $parts[0] !== '' && hash_equals($parts[0], $account) )
    {
        cp_session_create($account);
    }
}

header('Location: index.php');
exit;
