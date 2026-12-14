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

// The suite API (SUITE-API-1): signed calls from NetPanel and the suite's other
// apps. The contract is suite-api/API.md in the NetPanel repo; the check itself
// is cp/includes/SuiteApi.php, an unchanged copy of NetPanel's.
//
// Who may call which action is set in lib/suite-keys.php (not in git;
// template: lib/suite-keys.example.php). Without that file the API is off.

declare(strict_types=1);

chdir(__DIR__);

require_once('includes/SuiteApi.php');

// Answer in JSON whatever happens; details go to the error log only
set_exception_handler(function(Throwable $e): void
{
    error_log('TradeX suite API: ' . $e);
    SuiteApi::sendError(500, 'Server error');
});

$keys_file = dirname(__DIR__) . '/lib/suite-keys.php';
$keys = is_file($keys_file) ? require $keys_file : null;

if( !is_array($keys) || empty($keys) )
{
    SuiteApi::sendError(503, 'The suite API is not enabled');
}

$state_dir = dirname(__DIR__) . '/data/suite-api';
if( !is_dir($state_dir) && !@mkdir($state_dir, 0770) && !is_dir($state_dir) )
{
    throw new RuntimeException("$state_dir could not be created");
}

$request = SuiteApi::verifyRequest($keys, $state_dir);

// Only now load TradeX itself: its error handler prints a page, so put JSON ones back.
// get_trades() filters on $_REQUEST, which must not come from the caller.
$_REQUEST = array();
require_once('../lib/global.php');
require_once('utility.php');
require_once('stats.php');
header_remove('Content-Security-Policy');

set_error_handler(function(int $severity, string $message, string $file, int $line): bool
{
    if( !(error_reporting() & $severity) )
    {
        return false;
    }

    throw new ErrorException($message, 0, $severity, $file, $line);
});
set_exception_handler(function(Throwable $e): void
{
    error_log('TradeX suite API: ' . $e);
    SuiteApi::sendError(500, 'Server error');
});

switch( $request['action'] )
{
    case 'stats':
        SuiteApi::sendOk(SuiteStats());

    case 'get_autologin_url':
        SuiteApi::sendOk(SuiteAutologinUrl($keys[$request['key']], $request['key'], $state_dir, (string)($C['base_url'] ?? '')));

    case 'approve_trades':
        // New trades wait for an administrator to enable them; unconfirmed ones stay unconfirmed
        $new = array();
        foreach( get_trades() as $trade )
        {
            if( ($trade['status'] ?? '') === STATUS_NEW )
            {
                $new[] = $trade['domain'];
            }
        }
        SuiteApi::sendOk(array('approved' => trades_enable(filter_system_trades($new))));

    case 'run_cron':
        // The every-15-minutes jobs of TradeX's cron documentation; thumbnail
        // grabbing stays on its own twice-daily schedule
        $started = SuiteApi::startJob($state_dir, $request['key'], 'run_cron', __DIR__,
                                      array(array('cron.php', '--build-toplists'), array('cron.php', '--build-saved-link-toplists')));
        $started ? SuiteApi::sendOk(array('started' => 'toplists, then saved link toplists'))
                 : SuiteApi::sendError(409, 'The previous run has not finished yet');

    case 'sync_network':
        // Blacklists only: the other settings overwrite each peer's own and stay a
        // choice made in the control panel's Network Sync
        $peers = count(SuitePeers());
        if( $peers == 0 )
        {
            SuiteApi::sendOk(array('peers' => 0, 'started' => FALSE));
        }
        $started = SuiteApi::startJob($state_dir, $request['key'], 'sync_network', __DIR__, array(array('cron.php', '--network-sync-blacklist')));
        $started ? SuiteApi::sendOk(array('peers' => $peers, 'started' => 'blacklist sync; results in data/suite-api/jobs.log'))
                 : SuiteApi::sendError(409, 'The previous sync has not finished yet');

    case 'list_peers':
        SuiteApi::sendOk(array('peers' => SuitePeers()));

    default:
        // Allowed for the key, but not offered by this version of TradeX
        SuiteApi::sendError(404, 'Unknown action');
}


// The network sites, without the control panel logins TradeX keeps for them
function SuitePeers(): array
{
    require_once 'textdb.php';
    $db = new NetworkDB();

    $peers = array();
    foreach( $db->RetrieveAll() as $site )
    {
        $peers[] = array('domain' => (string)$site['domain'],
                         'url' => (string)$site['url'],
                         'category' => (string)($site['category'] ?? ''),
                         'owner' => (string)($site['owner'] ?? ''),
                         'stats' => !empty($site['flag_stats']));
    }

    return $peers;
}


// A single-use, 60-second link that logs the browser in to the control panel
// as the account the key names in 'autologin_as' (see autologin.php)
function SuiteAutologinUrl(array $key, string $key_id, string $state_dir, string $base_url): array
{
    $account = $key['autologin_as'] ?? '';
    if( !is_string($account) || $account === '' )
    {
        SuiteApi::sendError(403, 'Autologin is not set up');
    }

    // The link must be absolute: NetPanel only follows https:// links under the app's address
    if( !preg_match('~^https?://[^/]+~i', $base_url) )
    {
        SuiteApi::sendError(503, "The app's URL is not set in its settings");
    }

    $token = SuiteApi::issueLoginToken($state_dir, $key_id, $account);

    return array('url' => rtrim($base_url, '/') . '/cp/autologin.php?token=' . $token,
                 'expires_in' => SuiteApi::LOGIN_TTL);
}


// Trades by status, and the last 24 hours of traffic as the Overall Stats
// page totals it (trades and system trades together)
function SuiteStats(): array
{
    $trades = array(STATUS_ACTIVE => 0, STATUS_NEW => 0, STATUS_UNCONFIRMED => 0, STATUS_AUTOSTOPPED => 0, STATUS_DISABLED => 0);
    $all = get_trades();
    foreach( $all as $trade )
    {
        $status = (string)($trade['status'] ?? '');
        $trades[$status] = ($trades[$status] ?? 0) + 1;
    }

    $total = new StatsOverall(array('domain' => 'Grand Total'));
    foreach( array_merge(load_overall_stats_trades(), load_overall_stats_system()) as $so )
    {
        $total->AddStats($so);
    }

    return array('trades_total' => count($all),
                 'trades_active' => $trades[STATUS_ACTIVE],
                 'trades_new' => $trades[STATUS_NEW],
                 'trades_unconfirmed' => $trades[STATUS_UNCONFIRMED],
                 'trades_autostopped' => $trades[STATUS_AUTOSTOPPED],
                 'trades_disabled' => $trades[STATUS_DISABLED],
                 'in_raw_24h' => (int)$total->i_raw_24,
                 'in_unique_24h' => (int)$total->i_uniq_24,
                 'clicks_24h' => (int)$total->c_raw_24,
                 'out_24h' => (int)$total->o_raw_24,
                 // When in.php/out.php last updated the stats (once a minute while traffic arrives)
                 'last_stats_update' => is_file(FILE_TIME_STATS) ? date('Y-m-d H:i:s', filemtime(FILE_TIME_STATS)) : null);
}
