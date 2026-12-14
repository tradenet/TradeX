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

define('NETWORK_SCRIPT', 'network.php');
define('NETWORK_SUCCESS', '!!@@SUCCESS@@!!');

// Network sync options
define('NETWORK_SYNC_TRADES', 'trades');
define('NETWORK_SYNC_SKIM_SCHEMES', 'skim-schemes');
define('NETWORK_SYNC_GROUPS', 'groups');
define('NETWORK_SYNC_CATEGORIES', 'categories');
define('NETWORK_SYNC_BLACKLIST', 'blacklist');
define('NETWORK_SYNC_COUNTRIES', 'countries');
define('NETWORK_SYNC_SEARCH_ENGINES', 'search-engines');
define('NETWORK_SYNC_TRADE_RULES', 'trade-rules');
define('NETWORK_SYNC_NETWORK_SITES', 'network-sites');

// Network functions
define('NETWORK_FNC_GET_STATS', '_xStatsGet');
define('NETWORK_FNC_SYNC', '_xSync');

// Network responses and sync data are JSON, never PHP serialize(), so a
// peer cannot inject objects
function network_success($data)
{
    echo NETWORK_SUCCESS . json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE);
}

// Build a StatsOverall from a peer's JSON stats response, copying only
// numeric values into properties the class already has
function network_stats_from_response($response, $domain)
{
    require_once 'stats.php';

    $data = json_decode((string)$response, true);
    if( !is_array($data) )
    {
        return null;
    }

    $so = new StatsOverall(array('domain' => $domain));
    foreach( get_object_vars($so) as $property => $value )
    {
        if( $property != 'trade' && isset($data[$property]) && is_numeric($data[$property]) )
        {
            $so->$property = $data[$property] + 0;
        }
    }

    return $so;
}

// Peers are reached only over HTTPS: the request carries the peer's
// control panel login
function network_url_ok($url)
{
    return is_string($url) && preg_match('~^https://[^/\s]+/~i', $url) === 1;
}



// The settings a network sync sends ($to_sync: NETWORK_SYNC_* values; $trades:
// the domains of the trades to send), encoded as network.php's _xSync() reads
// them, or false if they cannot be encoded. Used by the control panel's
// Network Sync and by cron.php --network-sync-blacklist.
function network_sync_payload(array $to_sync, array $trades = array())
{
    $settings = array();
    
    if( in_array(NETWORK_SYNC_BLACKLIST, $to_sync) )
    {
        $settings[NETWORK_SYNC_BLACKLIST] = array();

        foreach( dir_read_files(DIR_BLACKLIST) as $bl_file )
        {
            $settings[NETWORK_SYNC_BLACKLIST][$bl_file] = file_get_contents(DIR_BLACKLIST . '/' . $bl_file);
        }
    }


    if( in_array(NETWORK_SYNC_CATEGORIES, $to_sync) )
    {
        $settings[NETWORK_SYNC_CATEGORIES] = file_get_contents(FILE_CATEGORIES);
    }


    if( in_array(NETWORK_SYNC_COUNTRIES, $to_sync) )
    {
        $settings[NETWORK_SYNC_COUNTRIES] = file_get_contents(FILE_COUNTRIES);
    }


    if( in_array(NETWORK_SYNC_GROUPS, $to_sync) )
    {
        $settings[NETWORK_SYNC_GROUPS] = file_get_contents(FILE_GROUPS);
    }


    if( in_array(NETWORK_SYNC_NETWORK_SITES, $to_sync) )
    {
        require_once 'textdb.php';
        $db = new NetworkDB();
        $settings[NETWORK_SYNC_NETWORK_SITES] = $db->RetrieveAll();
    }


    if( in_array(NETWORK_SYNC_SEARCH_ENGINES, $to_sync) )
    {
        $settings[NETWORK_SYNC_SEARCH_ENGINES] = file_get_contents(FILE_SEARCH_ENGINES);
    }


    if( in_array(NETWORK_SYNC_SKIM_SCHEMES, $to_sync) )
    {
        $settings[NETWORK_SYNC_SKIM_SCHEMES] = array();

        foreach( dir_read_files(DIR_SKIM_SCHEMES) as $ss_file )
        {
            $settings[NETWORK_SYNC_SKIM_SCHEMES][$ss_file] = array();
            $settings[NETWORK_SYNC_SKIM_SCHEMES][$ss_file]['merged'] = file_get_contents(DIR_SKIM_SCHEMES . '/' . $ss_file);
            $settings[NETWORK_SYNC_SKIM_SCHEMES][$ss_file]['base'] = file_get_contents(DIR_SKIM_SCHEMES_BASE . '/' . $ss_file);
            $settings[NETWORK_SYNC_SKIM_SCHEMES][$ss_file]['dynamic'] = file_get_contents(DIR_SKIM_SCHEMES_DYNAMIC . '/' . $ss_file);
        }
    }

    if( in_array(NETWORK_SYNC_TRADES, $to_sync) )
    {
        require_once 'dirdb.php';
        $db = new TradeDB();

        $settings[NETWORK_SYNC_TRADES] = array();

        foreach( $trades as $trade )
        {
            $trade = $db->Retrieve($trade);

            if( !empty($trade) )
            {
                $settings[NETWORK_SYNC_TRADES][] = $trade;
            }
        }
    }


    if( in_array(NETWORK_SYNC_TRADE_RULES, $to_sync) )
    {
        $settings[NETWORK_SYNC_TRADE_RULES] = file_get_contents(FILE_TRADE_RULES);
    }

    if( ($settings = json_encode($settings)) === false )
    {
        return false;
    }

    return base64_encode($settings);
}

// Send a sync payload to one network site: true, or the error to show
function network_sync_site(array $site, string $payload)
{
    $nr = new NetworkRequest($site, NETWORK_FNC_SYNC, array('sync' => $payload));
    return $nr->Execute() === false ? $nr->error : true;
}



class NetworkRequest
{
    var $url;
    var $post_data;
    var $error;

    function __construct($site, $fnc, $extra_post = array())
    {
        $this->url = $site['url'] . NETWORK_SCRIPT;
        $this->post_data = array_merge(array('cp_username' => $site['username'],
                                             'cp_password' => $site['password'],
                                             'r' => $fnc),
                                       $extra_post);
    }

    function Execute()
    {
        require_once 'http.php';

        if( !network_url_ok($this->url) )
        {
            $this->error = 'The site\'s control panel URL must start with https://';
            return false;
        }

        $http = new HTTP();

        // Error text is shown in the control panel as HTML
        if( $http->POST($this->url, $this->post_data) )
        {
            if( strpos($http->body, NETWORK_SUCCESS) === 0 )
            {
                return substr($http->body, strlen(NETWORK_SUCCESS));
            }
            else
            {
                $this->error = h(substr(strip_tags((string)$http->body), 0, 100));
                return false;
            }
        }
        else
        {
            $this->error = h($http->error);
            return false;
        }
    }
}


?>