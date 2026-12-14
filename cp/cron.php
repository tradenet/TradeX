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

$path = realpath(dirname(__FILE__));
chdir($path);

require_once 'includes/functions.php';


$start = date('r');
CronAppendLog(FILE_LOG_CRON, 'Cron starting...', true);

switch($GLOBALS['argv'][1])
{
    case '--grab-thumbs':
        _xCronGrabThumbs();
        break;


    case '--build-toplists':
        build_all_toplists();
        break;

    case '--build-saved-link-toplists':
        build_all_saved_links_toplists_cron();
        break;

    case '--network-sync-blacklist':
        $exit_code = _xCronNetworkSyncBlacklist();
        break;

    default:
        CronAppendLog(FILE_LOG_CRON, 'Invalid command line argument: ' . $GLOBALS['argv'][1]);
        break;
}

CronAppendLog(FILE_LOG_CRON, 'Cron exiting...', true);
exit($exit_code ?? 0);

function _xCronGrabThumbs()
{
    global $start;

    CronAppendLog(FILE_LOG_GRABBER, 'Grabber starting...', true);

    require_once 'dirdb.php';

    $db = new TradeDB();

    foreach( $db->RetrieveAll() as $trade )
    {
        if( $trade['flag_grabber'] )
        {
            if( string_is_empty($trade['grabber_url']) )
            {
                $trade['grabber_url'] = $trade['return_url'];
            }

            $thumbnails = grab_thumbs($trade['domain'], $trade['grabber_url'], $trade['trigger_strings']);

            switch($thumbnails)
            {
                case null:
                    CronAppendLog(FILE_LOG_GRABBER, 'Thumbnails could not be downloaded from ' . $trade['domain']);
                    break;

                case 0:
                    CronAppendLog(FILE_LOG_GRABBER, 'HTTP connection for ' . $trade['domain'] . ' has failed');
                    break;

                default:
                    $db->Update($trade['domain'], array('thumbnails' => $thumbnails));
                    break;
            }
        }
    }

    CronAppendLog(FILE_LOG_GRABBER, 'Grabber exiting...', true);
}

// Send this site's blacklists to every network site, as the control panel's
// Network Sync does with only "Blacklist" ticked. One line per site.
function _xCronNetworkSyncBlacklist()
{
    require_once 'network-util.php';
    require_once 'textdb.php';

    if( ($payload = network_sync_payload(array(NETWORK_SYNC_BLACKLIST))) === false )
    {
        echo "The blacklists could not be encoded; check that they are valid UTF-8\n";
        return 1;
    }

    $db = new NetworkDB();
    $failed = 0;
    foreach( $db->RetrieveAll() as $site )
    {
        $result = network_sync_site($site, $payload);
        echo $site['domain'] . ': ' . ($result === true ? 'synced' : 'failed: ' . html_entity_decode((string)$result, ENT_QUOTES)) . "\n";
        $failed += $result === true ? 0 : 1;
    }

    CronAppendLog(FILE_LOG_CRON, 'Network blacklist sync finished' . ($failed ? ", $failed site(s) failed" : ''));
    return $failed ? 1 : 0;
}

function CronAppendLog($file, $message, $time = false)
{
    if( $time )
    {
        $message = '[' . date('r') . '] ' . $message;
    }
    else
    {
        $message = "\t$message";
    }

    file_append($file, "$message\n");
}

function build_all_saved_links_toplists_cron()
{
    require_once 'textdb.php';

    $db = new ToplistsSavedLinksDB();
    $toplists = $db->RetrieveAll();

    $built = 0;

    foreach( $toplists as $toplist )
    {
        // Skip if no auto-rebuild interval configured
        if( empty($toplist['rebuild_interval']) || (int) $toplist['rebuild_interval'] <= 0 )
        {
            continue;
        }

        $time_file = DIR_TIMES . '/saved-link-toplist-' . $toplist['toplist_id'];
        $minutes_since_build = file_exists($time_file) ? (time() - filemtime($time_file)) / 60 : PHP_INT_MAX;

        if( $minutes_since_build >= (int) $toplist['rebuild_interval'] )
        {
            CronAppendLog(FILE_LOG_CRON, 'Building saved link toplist ID ' . $toplist['toplist_id'] . ' -> ' . $toplist['outfile']);
            build_saved_links_toplist($toplist);
            $built++;
        }
    }

    CronAppendLog(FILE_LOG_CRON, "Built $built saved link toplist(s)");
}

function ParseCommandLine()
{
    $args = array();

    foreach( $GLOBALS['argv'] as $arg )
    {
        // Check if this is a valid argument in --ARG or --ARG=SOMETHING format
        if( preg_match('~--([a-z0-9\-_]+)(=?)(.*)?~i', $arg, $matches) )
        {
            if( $matches[2] == '=' )
            {
                $args[$matches[1]] = $matches[3];
            }
            else
            {
                $args[$matches[1]] = true;
            }

        }
    }

    return $args;
}


?>