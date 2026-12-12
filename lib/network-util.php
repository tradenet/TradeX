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