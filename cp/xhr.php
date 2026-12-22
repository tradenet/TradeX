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



define('XHR', true);

require_once 'includes/functions.php';
require_once 'validator.php';
require_once 'json.php';

headers_no_cache();
prepare_request();

if( ($auth_error = cp_authenticate()) === true )
{
    // Every control panel action must be a POST carrying the session's CSRF token
    if( ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !cp_csrf_valid() )
    {
        JSON::Error('The security token is missing or invalid; reload the page and try again');
        exit;
    }

    cp_exec($_REQUEST['r'] ?? '', '_xFunctionMissing');
}
else
{
    JSON::Logout();
}

function _xMogrifyTest()
{
    global $C;

    $C['magick_mogrify_path'] = $_REQUEST['magick_mogrify_path'] ?? '';

    if( !string_is_empty($C['magick_mogrify_path']) && !mogrify_path_ok($C['magick_mogrify_path']) )
    {
        return JSON::Warning('The mogrify path must be an absolute path ending in /mogrify, or in /magick followed by " mogrify"');
    }

    check_image_resizer();

    if( $C['have_magick'] )
    {
        JSON::Success('The mogrify path appears to be valid!');
    }
    else if( $C['have_gd'] )
    {
        JSON::Warning('The mogrify path does not appear to be valid, however the GD PHP extension is installed and can be used instead');
    }
    else
    {
        JSON::Warning('The mogrify path does not appear to be valid and the GD PHP extension is either not installed or configured without JPEG support.  Thumbnail resizing will not be possible.');
    }
}

function _xGrabThumbs()
{
    require_once 'dirdb.php';

    $db = new TradeDB();
    $trade = $db->Retrieve($_REQUEST['trade']);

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
                JSON::Warning('Thumbnails could not be downloaded from ' . $trade['domain']);
                break;

            case 0:
                JSON::Warning('HTTP connection for ' . $trade['domain'] . ' has failed');
                break;

            default:
                $db->Update($_REQUEST['trade'], array('thumbnails' => $thumbnails));

                $html = '';
                for( $i = 1; $i <= $thumbnails; $i++ )
                {
                    $html .= '<img src="../thumbs/' . $trade['domain'] . '-' . $i . '.jpg?' . mt_rand() . '" />';
                }

                JSON::Success(
                    array(
                        JSON_KEY_MESSAGE => 'Thumbnails have been successfully grabbed. Total: ' . $thumbnails,
                        JSON_KEY_HTML => $html,
                        JSON_KEY_ITEM_ID => $trade['domain']
                    )
                );
                break;
        }
    }
    else
    {
        JSON::Warning($trade['domain'] . ' does not have the "Grab thumbs" option enabled');
    }
}

function _xPatch()
{
    global $C;

    require_once 'dirdb.php';

    write_config($C);
    recompile_templates();

    $db = new TradeDB();
    foreach( $db->RetrieveAll() as $trade )
    {
        if( $trade['thumbnails'] == STRING_BLANK )
        {
            $trade['thumbnails'] = 0;
            $db->Update($trade['domain'], $trade);
        }
    }

    JSON::Success();
}

function _xLinkGenerateShow()
{
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('link-generate.php')));
}

function _xLinkGenerate()
{
    global $C;

    $params = array();

    if( !string_is_empty($_REQUEST['link']) )
    {
        $params[] = 'l=' . urlencode($_REQUEST['link']);
    }

    $link_url = '';
    $link_saved = false;

    switch( $_REQUEST['type'] )
    {
        case 'trade':
            $params[] = 't=' . urlencode($_REQUEST['trade']);
            $link_url = $C['base_url'] . '/out.php?' . join('&', $params);
            break;

        case 'scheme':
        case 'percent':
            if( $_REQUEST['type'] == 'scheme' )
            {
                $params[] = 'ss=' . urlencode($_REQUEST['skim_scheme']);
            }
            else
            {
                $params[] = 's=' . $_REQUEST['percent'];

                if( $_REQUEST['flag_fc'] )
                {
                    $params[] = 'fc=1';
                }
            }

            if( !string_is_empty($_REQUEST['category']) )
            {
                $params[] = 'c=' . urlencode($_REQUEST['category']);
            }

            if( !string_is_empty($_REQUEST['group']) )
            {
                $params[] = 'g=' . urlencode($_REQUEST['group']);
            }

            if( !string_is_empty($_REQUEST['content_url']) )
            {
                require_once 'tracker.php';
                $params[] = tdx_url_param($_REQUEST['content_url'], $_REQUEST['encoding'] ?? '', $C['keyphrase'] ?? null);
            }
            
            $link_url = $C['base_url'] . '/out.php?' . join('&', $params);
            break;
    }

    // Save link if requested
    if( isset($_REQUEST['save_link']) && $_REQUEST['save_link'] && !empty($_REQUEST['link']) )
    {
        require_once 'dirdb.php';
        $db = new SavedLinksDB();
        
        $link_data = array(
            'link_id' => $_REQUEST['link'],
            'link_name' => isset($_REQUEST['link_name']) ? $_REQUEST['link_name'] : $_REQUEST['link'],
            'type' => $_REQUEST['type'],
            'custom_thumbs' => isset($_REQUEST['custom_thumbs']) ? trim($_REQUEST['custom_thumbs']) : '',
            'percent' => isset($_REQUEST['percent']) ? $_REQUEST['percent'] : '',
            'flag_fc' => isset($_REQUEST['flag_fc']) ? '1' : '0',
            'skim_scheme' => isset($_REQUEST['skim_scheme']) ? $_REQUEST['skim_scheme'] : '',
            'content_url' => isset($_REQUEST['content_url']) ? $_REQUEST['content_url'] : '',
            'encoding' => isset($_REQUEST['encoding']) ? $_REQUEST['encoding'] : '',
            'category' => isset($_REQUEST['category']) ? $_REQUEST['category'] : '',
            'group' => isset($_REQUEST['group']) ? $_REQUEST['group'] : '',
            'trade' => isset($_REQUEST['trade']) ? $_REQUEST['trade'] : ''
        );
        
        if ($db->Exists($_REQUEST['link'])) {
            $db->Update($_REQUEST['link'], $link_data);
        } else {
            $db->Add($link_data);
        }
        
        $link_saved = true;
    }

    JSON::Success(array('url' => $link_url, 'saved' => $link_saved));
}

function _xCustomThumbsShow()
{
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('custom-thumbs.php')));
}

function _xCustomThumbsSave()
{
    require_once 'dirdb.php';
    
    $thumbs_data = $_REQUEST['thumbs'] ?? array();
    $updated_count = 0;
    $errors = array();
    
    $db = new TradeDB();
    
    foreach($thumbs_data as $domain => $thumbs_text) {
        // Validate domain exists
        if (!$db->Exists($domain)) {
            $errors[] = "Trade '$domain' not found";
            continue;
        }
        
        // Update custom_thumbs field
        $update_data = array('custom_thumbs' => trim($thumbs_text));
        
        // Validate URLs if provided
        if (!empty($update_data['custom_thumbs'])) {
            $urls = explode("\n", $update_data['custom_thumbs']);
            foreach($urls as $url) {
                $url = trim($url);
                if (!empty($url) && !preg_match('~^https?://~i', $url)) {
                    $errors[] = "Invalid URL for '$domain': $url (must start with http:// or https://)";
                }
            }
        }
        
        // Save the trade data
        $db->Update($domain, $update_data);
        $updated_count++;
    }
    
    if (!empty($errors)) {
        JSON::Warning(array(
            JSON_KEY_MESSAGE => "Custom thumbnails saved with warnings ($updated_count trades updated)",
            JSON_KEY_WARNINGS => $errors
        ));
    } else {
        JSON::Success(array(
            JSON_KEY_MESSAGE => "Custom thumbnails saved successfully for $updated_count trade(s)"
        ));
    }
}

function _xSavedLinkEditShow()
{
    require_once 'dirdb.php';
    $db = new SavedLinksDB();
    $link = $db->Retrieve($_REQUEST['id']);
    
    if ($link === null) {
        JSON::Error('Saved link not found');
        return;
    }
    
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('saved-link-edit.php', $link)));
}

function _xSavedLinkEdit()
{
    require_once 'dirdb.php';
    $db = new SavedLinksDB();

    $link_data = array(
        'link_name'    => $_REQUEST['link_name'],
        'custom_thumbs' => isset($_REQUEST['custom_thumbs']) ? trim($_REQUEST['custom_thumbs']) : ''
    );

    $updated = $db->Update($_REQUEST['link_id'], $link_data);

    JSON::Success(array(JSON_KEY_MESSAGE   => 'Saved link updated successfully',
                        JSON_KEY_ROW       => _xIncludeCapture('saved-links-tr.php', $updated),
                        JSON_KEY_ITEM_ID   => $_REQUEST['link_id'],
                        JSON_KEY_ITEM_TYPE => 'saved-links'));
}

function _xSavedLinkDelete()
{
    require_once 'dirdb.php';
    $db = new SavedLinksDB();
    $db->Delete($_REQUEST['id']);

    JSON::Success(array(JSON_KEY_MESSAGE  => 'Saved link deleted successfully',
                        JSON_KEY_ITEM_TYPE => 'saved-links',
                        JSON_KEY_ITEM_ID   => $_REQUEST['id']));
}

function _xSavedLinksDeleteBulk()
{
    require_once 'dirdb.php';
    $db = new SavedLinksDB();

    foreach( explode(',', $_REQUEST['ids']) as $id )
    {
        $db->Delete(trim($id));
    }

    JSON::Success(array(JSON_KEY_MESSAGE => 'Selected saved links deleted successfully'));
}

function _xSavedLinkCopyUrl()
{
    global $C;
    
    if (!isset($_REQUEST['id'])) {
        JSON::Error('No link ID provided');
        return;
    }
    
    $toplist_url = $C['base_url'] . '/savedlinks.php?links=' . urlencode($_REQUEST['id']);
    
    JSON::Success(array(JSON_KEY_MESSAGE => 'Toplist URL: ' . $toplist_url));
}

function _xSavedLinksGenerateToplist()
{
    global $C;

    if( !isset($_REQUEST['link_ids']) || !is_array($_REQUEST['link_ids']) || empty($_REQUEST['link_ids']) )
    {
        return JSON::Error('No links selected');
    }

    $link_ids = array_filter(array_map('trim', $_REQUEST['link_ids']));

    $toplist_url = $C['base_url'] . '/savedlinks.php?links=' . urlencode(join(',', $link_ids));

    JSON::Success(array(JSON_KEY_MESSAGE => 'Toplist URL: ' . $toplist_url));
}

// ---------------------------------------------------------------------------
// Saved Link Toplists (static generation)
// ---------------------------------------------------------------------------

function _xSavedLinkToplistsShow()
{
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('saved-links-toplists.php')));
}

function _xSavedLinkToplistsAddShow()
{
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('saved-links-toplist-add.php')));
}

function _xSavedLinkToplistsAdd()
{
    

    $v = Validator::Get();
    $v->Register($_REQUEST['outfile'], VT_NOT_EMPTY, 'The Output File field is required');
    $v->Register(is_dir($_REQUEST['outfile']), VT_IS_FALSE, 'The Output File cannot point to a directory');
    $v->Register(toplist_outfile_ok($_REQUEST['outfile'] ?? null), VT_IS_TRUE, 'The Output File must end in .html, .htm, .shtml, .txt, .js, .xml or .inc and must not be inside the TradeX data directories');

    if( !$v->Validate() )
    {
        return JSON::Warning(array(JSON_KEY_MESSAGE   => 'Toplist could not be added; please fix the following items',
                                   JSON_KEY_WARNINGS  => $v->GetErrors()));
    }

    // Serialize link_ids_multi array (consistent with other multi-value fields)
    if( isset($_REQUEST['link_ids_multi']) && is_array($_REQUEST['link_ids_multi']) )
    {
        $_REQUEST['link_ids'] = serialize(array_values(array_map('trim', $_REQUEST['link_ids_multi'])));
    }
    else
    {
        $_REQUEST['link_ids'] = serialize(array());
    }

    require_once 'textdb.php';
    $db = new ToplistsSavedLinksDB();
    $_REQUEST['toplist_id'] = $db->Add($_REQUEST);

    JSON::Success(array(JSON_KEY_MESSAGE    => 'Saved link toplist has been added',
                        JSON_KEY_ROW        => _xIncludeCapture('saved-links-toplist-tr.php', $_REQUEST),
                        JSON_KEY_ITEM_TYPE  => 'saved-link-toplists',
                        JSON_KEY_DIALOG     => _xIncludeCapture('saved-links-toplist-add.php')));
}

function _xSavedLinkToplistsEditShow()
{
    require_once 'textdb.php';
    $db = new ToplistsSavedLinksDB();
    $item = $db->Retrieve($_REQUEST['toplist_id']);

    if( $item === null )
    {
        return JSON::Error('Saved link toplist not found');
    }

    // Unserialize link_ids so the dialog multi-select pre-selects correctly
    if( !empty($item['link_ids']) && is_string($item['link_ids']) )
    {
        $item['link_ids'] = unserialize($item['link_ids'], array('allowed_classes' => false)) ?: array();
    }

    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('saved-links-toplist-add.php', $item)));
}

function _xSavedLinkToplistsEdit()
{
    

    $v = Validator::Get();
    $v->Register($_REQUEST['outfile'], VT_NOT_EMPTY, 'The Output File field is required');
    $v->Register(is_dir($_REQUEST['outfile']), VT_IS_FALSE, 'The Output File cannot point to a directory');
    $v->Register(toplist_outfile_ok($_REQUEST['outfile'] ?? null), VT_IS_TRUE, 'The Output File must end in .html, .htm, .shtml, .txt, .js, .xml or .inc and must not be inside the TradeX data directories');

    if( !$v->Validate() )
    {
        return JSON::Warning(array(JSON_KEY_MESSAGE   => 'Toplist could not be updated; please fix the following items',
                                   JSON_KEY_WARNINGS  => $v->GetErrors()));
    }

    if( isset($_REQUEST['link_ids_multi']) && is_array($_REQUEST['link_ids_multi']) )
    {
        $_REQUEST['link_ids'] = serialize(array_values(array_map('trim', $_REQUEST['link_ids_multi'])));
    }
    else
    {
        $_REQUEST['link_ids'] = serialize(array());
    }

    require_once 'textdb.php';
    $db = new ToplistsSavedLinksDB();
    $db->Update($_REQUEST['toplist_id'], $_REQUEST);

    // Unserialize link_ids before passing to _xIncludeCapture: string_htmlspecialchars
    // would convert the " delimiters in the serialized string to &quot;, corrupting byte counts
    // and causing unserialize() to fail when the dialog template tries to read them.
    if( !empty($_REQUEST['link_ids']) && is_string($_REQUEST['link_ids']) )
    {
        $_REQUEST['link_ids'] = unserialize($_REQUEST['link_ids'], array('allowed_classes' => false)) ?: array();
    }

    JSON::Success(array(JSON_KEY_MESSAGE    => 'Saved link toplist has been updated',
                        JSON_KEY_ROW        => _xIncludeCapture('saved-links-toplist-tr.php', $_REQUEST),
                        JSON_KEY_ITEM_ID    => $_REQUEST['toplist_id'],
                        JSON_KEY_ITEM_TYPE  => 'saved-link-toplists',
                        JSON_KEY_DIALOG     => _xIncludeCapture('saved-links-toplist-add.php', $_REQUEST)));
}

function _xSavedLinkToplistsDelete()
{
    

    require_once 'textdb.php';
    $db = new ToplistsSavedLinksDB();
    $db->Delete($_REQUEST['toplist_id']);
    @unlink(DIR_TIMES . '/saved-link-toplist-' . $_REQUEST['toplist_id']);

    JSON::Success(array(JSON_KEY_MESSAGE    => 'Saved link toplist has been deleted',
                        JSON_KEY_ITEM_TYPE  => 'saved-link-toplists',
                        JSON_KEY_ITEM_ID    => $_REQUEST['toplist_id']));
}

function _xSavedLinkToplistsDeleteBulk()
{
    

    require_once 'textdb.php';
    $db = new ToplistsSavedLinksDB();

    foreach( explode(',', $_REQUEST['toplist_id']) as $id )
    {
        $db->Delete(trim($id));
        @unlink(DIR_TIMES . '/saved-link-toplist-' . trim($id));
    }

    JSON::Success(array(JSON_KEY_MESSAGE => 'Selected saved link toplists have been deleted'));
}

function _xSavedLinkToplistsBuild()
{
    

    require_once 'textdb.php';
    $db = new ToplistsSavedLinksDB();

    foreach( explode(',', $_REQUEST['toplist_id']) as $id )
    {
        $config = $db->Retrieve(trim($id));
        build_saved_links_toplist($config);
    }

    JSON::Success(array(JSON_KEY_MESSAGE => 'Selected saved link toplists have been built<br />If a toplist was not generated, check the logs/error.log file for details'));
}

function _xSavedLinkToplistsBuildAll()
{
    

    build_all_saved_links_toplists();

    JSON::Success(array(JSON_KEY_MESSAGE => 'All saved link toplists have been built<br />If a toplist was not generated, check the logs/error.log file for details'));
}

// ---------------------------------------------------------------------------

function _xNetworkSync()
{
    
    require_once 'network-util.php';

    $settings = null;

    // Cache settings for next request
    if( isset($_REQUEST['cache']) )
    {
        $trades = isset($_REQUEST['trades']) ? explode(',', $_REQUEST['trades']) : array();
        if( ($settings = network_sync_payload(explode(',', $_REQUEST['settings']), $trades)) === false )
        {
            return JSON::Warning(array('response' => 'The data to sync could not be encoded; check that it is valid UTF-8'));
        }

        file_write(FILE_NETWORK_SYNC_CACHE, $settings);
    }
    else
    {
        // Read settings from cache
        $settings = file_get_contents(FILE_NETWORK_SYNC_CACHE);
    }

    require_once 'textdb.php';

    $db = new NetworkDB();
    $site = $db->Retrieve($_REQUEST['domain']);

    if( empty($site) )
    {
        return JSON::Warning(array('response' => 'Site no longer exists in the database'));
    }


    // Sync settings to network site
    if( ($error = network_sync_site($site, $settings)) !== true )
    {
        return JSON::Warning(array('response' => $error));
    }

    JSON::Success();
}

function _xNetworkStatsTotalGet()
{
    require_once 'stats.php';

    $so_total = new StatsOverall(array('domain' => 'Network Totals'));
    $cache = unserialize(file_get_contents(FILE_NETWORK_SITES_CACHE), array('allowed_classes' => array('StatsOverall')));

    if( is_array($cache) )
    {
        foreach( $cache as $domain => $data )
        {
            $so_total->AddStats($data['so']);
        }
    }

    JSON::Success(array('response' => $so_total));
}

function _xNetworkStatsGet()
{
    require_once 'network-util.php';
    require_once 'textdb.php';

    $db = new NetworkDB();
    $site = $db->Retrieve($_REQUEST['domain']);

    if( empty($site) )
    {
        network_stats_cache_remove($_REQUEST['domain']);
        return JSON::Warning(array('response' => 'Site no longer exists in the database'));
    }

    // Get stats for a network site
    $nr = new NetworkRequest($site, NETWORK_FNC_GET_STATS);
    if( ($response = $nr->Execute()) === false )
    {
        network_stats_cache_remove($_REQUEST['domain']);
        return JSON::Warning(array('response' => $nr->error));
    }

    if( ($so = network_stats_cache_update($site, $response)) === null )
    {
        network_stats_cache_remove($_REQUEST['domain']);
        return JSON::Warning(array('response' => 'The site sent stats in an unknown format; it may need updating'));
    }

    JSON::Success(array('response' => $so));
}

function _xNetworkSitesAddShow()
{
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('network-sites-add.php')));
}

function _xNetworkSitesAdd()
{
    

    $v = Validator::Get();

    $v->Register($_REQUEST['url'], VT_VALID_HTTP_URL, 'The Control Panel URL field must be a valid HTTP URL');
    $v->Register(preg_match('~^https://~i', (string)($_REQUEST['url'] ?? '')) === 1, VT_IS_TRUE, 'The Control Panel URL must start with https://');
    $v->Register($_REQUEST['username'], VT_NOT_EMPTY, 'The Username field is required');
    $v->Register($_REQUEST['password'], VT_NOT_EMPTY, 'The Password field is required');

    if( !$v->Validate() )
    {
        return JSON::Warning(array(JSON_KEY_MESSAGE => 'Network site could not be added; please fix the following items',
                                   JSON_KEY_WARNINGS => $v->GetErrors()));
    }

    $_REQUEST['domain'] = domain_from_url($_REQUEST['url']);
    $_REQUEST['url'] = preg_replace(array('~index.php$~i', '~(?<!/)$~'), array('', '/'), $_REQUEST['url']);

    require_once 'textdb.php';

    if( string_is_empty($_REQUEST['category']) )
    {
        $_REQUEST['category'] = '-- NONE --';
    }

    if( string_is_empty($_REQUEST['owner']) )
    {
        $_REQUEST['owner'] = '-- NONE --';
    }

    $db = new NetworkDB();
    $db->Add($_REQUEST);

    network_site_update_stored_values();

    JSON::Success(array(JSON_KEY_MESSAGE => 'Network site has been successfully added',
                        JSON_KEY_ROW => _xIncludeCapture('network-sites-tr.php', $_REQUEST),
                        JSON_KEY_ITEM_TYPE => 'network-sites',
                        JSON_KEY_DIALOG => _xIncludeCapture('network-sites-add.php')));
}

function _xNetworkSitesEditShow()
{
    require_once 'textdb.php';

    $db = new NetworkDB();
    $data = $db->Retrieve($_REQUEST['domain']);

    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('network-sites-add.php', $data)));
}

function _xNetworkSitesEdit()
{
    

    $v = Validator::Get();

    $v->Register($_REQUEST['url'], VT_VALID_HTTP_URL, 'The Control Panel URL field must be a valid HTTP URL');
    $v->Register(preg_match('~^https://~i', (string)($_REQUEST['url'] ?? '')) === 1, VT_IS_TRUE, 'The Control Panel URL must start with https://');
    $v->Register($_REQUEST['username'], VT_NOT_EMPTY, 'The Username field is required');
    $v->Register($_REQUEST['password'], VT_NOT_EMPTY, 'The Password field is required');

    if( !$v->Validate() )
    {
        return JSON::Warning(array(JSON_KEY_MESSAGE => 'Network site could not be updated; please fix the following items',
                                   JSON_KEY_WARNINGS => $v->GetErrors()));
    }

    $_REQUEST['domain'] = domain_from_url($_REQUEST['url']);
    $_REQUEST['url'] = preg_replace(array('~index.php$~i', '~(?<!/)$~'), array('', '/'), $_REQUEST['url']);

    require_once 'textdb.php';

    if( string_is_empty($_REQUEST['category']) )
    {
        $_REQUEST['category'] = '-- NONE --';
    }

    if( string_is_empty($_REQUEST['owner']) )
    {
        $_REQUEST['owner'] = '-- NONE --';
    }

    $db = new NetworkDB();
    $db->Update($_REQUEST['domain'], $_REQUEST);

    network_site_update_stored_values();

    JSON::Success(array(JSON_KEY_MESSAGE => 'Network site has been successfully updated',
                        JSON_KEY_DIALOG => _xIncludeCapture('network-sites-add.php', $_REQUEST)));
}

function _xNetworkSitesBulkEditShow()
{
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('network-sites-bulk-edit.php', $data)));
}

function _xNetworkSitesBulkEdit()
{
    

    $v = Validator::Get();

    if( $_REQUEST['flag_update']['username'] )
    {
        $v->Register($_REQUEST['username'], VT_NOT_EMPTY, 'The Username field is required');
    }

    if( $_REQUEST['flag_update']['password'] )
    {
        $v->Register($_REQUEST['password'], VT_NOT_EMPTY, 'The Password field is required');
    }

    if( !$v->Validate() )
    {
        return JSON::Warning(array(JSON_KEY_MESSAGE => 'Network sites could not be updated; please fix the following items',
                                   JSON_KEY_WARNINGS => $v->GetErrors()));
    }

    if( $_REQUEST['flag_update']['category'] && string_is_empty($_REQUEST['category']) )
    {
        $_REQUEST['category'] = '-- NONE --';
    }

    if( $_REQUEST['flag_update']['owner'] && string_is_empty($_REQUEST['owner']) )
    {
        $_REQUEST['owner'] = '-- NONE --';
    }

    foreach( $_REQUEST['flag_update'] as $field => $update )
    {
        if( !$update )
        {
            unset($_REQUEST[$field]);
        }
    }

    require_once 'textdb.php';
    $db = new NetworkDB();

    foreach( explode(',', $_REQUEST['domain']) as $domain )
    {
        if( string_is_empty($domain) )
        {
            continue;
        }

        $db->Update($domain, $_REQUEST);
    }

    network_site_update_stored_values();

    JSON::Success(array(JSON_KEY_MESSAGE => 'The selected network sites have been updated',
                        JSON_KEY_DIALOG => _xIncludeCapture('network-sites-bulk-edit.php', $_REQUEST)));
}

function _xNetworkSitesDelete()
{
    

    network_site_delete($_REQUEST['domain']);

    JSON::Success(array(JSON_KEY_MESSAGE => 'Network site has been deleted',
                        JSON_KEY_ITEM_TYPE => 'network-sites',
                        JSON_KEY_ITEM_ID => $_REQUEST['domain']));
}

function _xNetworkSitesDeleteBulk()
{
    

    network_site_delete(explode(',', $_REQUEST['domain']));

    JSON::Success(array(JSON_KEY_MESSAGE => 'The selected network sites have been deleted'));
}

function _xSystemTradesEditShow($message = null)
{
    require_once 'dirdb.php';
    $db = new SystemDB();

    $data = $db->Retrieve($_REQUEST['domain']);

    JSON::Success(array(JSON_KEY_MESSAGE => $message,
                        JSON_KEY_DIALOG => _xIncludeCapture('system-trades-edit.php', $data)));
}

function _xSystemTradesEdit()
{
    

    require_once 'dirdb.php';

    $db = new SystemDB();

    $v = Validator::Get();

    if( $_REQUEST['send_method'] >= 2 )
    {
        $v->Register($_REQUEST['traffic_url'], VT_VALID_HTTP_URL, 'The Traffic URL must be a valid HTTP URL');
    }

    if( !$v->Validate() )
    {
        return JSON::Warning(array(JSON_KEY_MESSAGE => 'System trade could not be edited; please fix the following items',
                                   JSON_KEY_WARNINGS => $v->GetErrors()));
    }

    $db->Update($_REQUEST['domain'], system_trade_prepare_data($_REQUEST));

    _xSystemTradesEditShow('System trade has been successfully updated');
}

function _xTradesExportShow()
{
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('trades-export.php')));
}

function _xTradesExport()
{
    

    require_once 'dirdb.php';

    $db = new TradeDB();

    $lines = array();
    foreach( $db->RetrieveAll() as $trade )
    {
        // {$field} is replaced with the trade's value (the /e modifier this
        // used was removed in PHP 7)
        $lines[] = preg_replace_callback('~\{\$([a-z_]+)\}~', function($m) use ($trade) { return (string)($trade[$m[1]] ?? ''); }, (string)($_REQUEST['format'] ?? ''));
    }

    JSON::Success(array(JSON_KEY_MESSAGE => 'Export data has been generated',
                        'lines' => join(STRING_LF_UNIX, $lines)));
}

function _xTradesDefaultsShow($message = null)
{
    $vars = array('dialog_title' => 'New Trade Defaults',
                  'function_name' => '_xTradesDefaultsSave',
                  'button_text' => 'Save Settings',
                  'editing' => false,
                  'default' => true,
                  'bulk' => false);

    $data = trade_defaults_load();

    JSON::Success(array(JSON_KEY_MESSAGE => $message,
                        JSON_KEY_DIALOG => _xIncludeCapture('trades-add.php', $data, $vars)));
}

function _xTradesDefaultsSave()
{
    

    unset($_REQUEST['r']);
    file_write(FILE_NEW_TRADE_DEFAULTS, serialize($_REQUEST));
    _xTradesDefaultsShow('New trade defaults have been saved');
}

function _xTradesBulkAddShow($message = null)
{
    $vars = array('dialog_title' => 'Bulk Add Trades',
                  'function_name' => '_xTradesBulkAdd',
                  'button_text' => 'Add Trades',
                  'editing' => false,
                  'default' => false,
                  'bulk' => true);

    $data = trade_defaults_load();

    JSON::Success(array(JSON_KEY_MESSAGE => $message,
                        JSON_KEY_DIALOG => _xIncludeCapture('trades-add.php', $data, $vars)));
}

function _xTradesBulkAdd()
{
    global $C;

    $C['flag_register_email_admin'] = false;

    

    $v = Validator::Get();

    $v->Register($_REQUEST['data'], VT_NOT_EMPTY, 'The trade data field is required');
    $v->Register(in_array('return_url', $_REQUEST['fields']), VT_IS_TRUE, 'The Return URL field must be one of the selected fields');

    if( !$v->Validate() )
    {
        return JSON::Warning(array(JSON_KEY_MESSAGE => 'Trades could not be added; please fix the following items',
                                   JSON_KEY_WARNINGS => $v->GetErrors()));
    }

    require_once 'dirdb.php';

    $db = new TradeDB();

    $added = 0;
    $duplicate = 0;
    $invalid = 0;
    $loginfo = array('Importing trades');

    $_REQUEST['fields'] = array_values(array_filter($_REQUEST['fields']));

    foreach( explode(STRING_LF_UNIX, string_format_lf($_REQUEST['data'])) as $line )
    {
        $data = array();
        $line_fields = explode($_REQUEST['separator'], $line);
        foreach( $_REQUEST['fields'] as $i => $field )
        {
            $data[$field] = $line_fields[$i];
        }

        $data['domain'] = domain_from_url($data['return_url']);

        if( !empty($data['domain']) && $db->Exists($data['domain']) )
        {
            $loginfo[] = "\t$line [Duplicate]";
            $duplicate++;
            continue;
        }

        $data = array_merge($_REQUEST, $data);

        $v->Reset();
        $v->Register($data['return_url'], VT_VALID_HTTP_URL, 'The Return URL is not a properly formatted URL');
        $v->Register($data['status'], VT_IS_IN, 'The Status value is not valid', array(STATUS_UNCONFIRMED, STATUS_NEW, STATUS_ACTIVE, STATUS_AUTOSTOPPED, STATUS_DISABLED));

        if( !$v->Validate() )
        {
            $loginfo[] = "\t$line [" . join(', ', $v->GetErrors()) . "]";
            $invalid++;
            continue;
        }

        trade_add($data);

        $added++;
    }

    log_append('import.log', join(STRING_LF_UNIX, $loginfo));

    if( $duplicate == 0 && $invalid == 0 )
    {
        $message = format_int_to_string($added) . ' trades successfully added';
        JSON::Success(array(JSON_KEY_MESSAGE => $message));
    }
    else
    {
        $message = format_int_to_string($added) . ' trades successfully added<br />' .
                   format_int_to_string($duplicate) . ' duplicates were skipped<br />' .
                   format_int_to_string($invalid) . ' with invalid formatting were skipped<br /><br />' .
                   'For details, check the import.log file in the logs directory of your TradeX installation';

        JSON::Warning(array(JSON_KEY_MESSAGE => $message));
    }
}

function _xTradesAddShow($message = null)
{
    $vars = array('dialog_title' => 'Add a Trade',
                  'function_name' => '_xTradesAdd',
                  'button_text' => 'Add Trade',
                  'editing' => false,
                  'default' => false,
                  'bulk' => false);

    $data = trade_defaults_load();

    JSON::Success(array(JSON_KEY_MESSAGE => $message,
                        JSON_KEY_DIALOG => _xIncludeCapture('trades-add.php', $data, $vars)));
}

function _xTradesAdd()
{
    global $C;

    $C['flag_register_email_admin'] = false;

    

    require_once 'dirdb.php';

    $db = new TradeDB();
    $domain = domain_from_url($_REQUEST['return_url']);

    $v = Validator::Get();

    $v->Register($_REQUEST['return_url'], VT_VALID_HTTP_URL, 'The Return URL must be a valid HTTP URL');
    $v->Register(DirDB::ValidId($domain), VT_IS_TRUE, 'The Return URL must use a plain host name');

    if( !empty($domain) )
    {
        $v->Register($db->Exists($domain), VT_IS_FALSE, 'The trade you are trying to add already exists');
    }

    if( !$v->Validate() )
    {
        return JSON::Warning(array(JSON_KEY_MESSAGE => 'Trade could not be added; please fix the following items',
                                   JSON_KEY_WARNINGS => $v->GetErrors()));
    }

    $_REQUEST['domain'] = $domain;
    trade_add($_REQUEST);

    _xTradesAddShow('Trade has been successfully added');
}

function _xTradesEditShow($message = null)
{
    $vars = array('dialog_title' => 'Edit a Trade',
                  'function_name' => '_xTradesEdit',
                  'button_text' => 'Update Trade',
                  'editing' => true,
                  'default' => false,
                  'bulk' => false);

    require_once 'dirdb.php';
    $db = new TradeDB();

    $data = $db->Retrieve($_REQUEST['domain']);

    JSON::Success(array(JSON_KEY_MESSAGE => $message,
                        JSON_KEY_DIALOG => _xIncludeCapture('trades-add.php', $data, $vars)));
}

function _xTradesEdit()
{
    

    require_once 'dirdb.php';

    $db = new TradeDB();
    $domain = domain_from_url($_REQUEST['return_url']);

    $v = Validator::Get();

    $v->Register($_REQUEST['return_url'], VT_VALID_HTTP_URL, 'The Return URL must be a valid HTTP URL');
    $v->Register(DirDB::ValidId($domain), VT_IS_TRUE, 'The Return URL must use a plain host name');

    if( $domain != $_REQUEST['domain'] )
    {
        $v->Register($db->Exists($domain), VT_IS_FALSE, 'A trade already exists with the domain you are trying to edit');
    }

    if( !$v->Validate() )
    {
        return JSON::Warning(array(JSON_KEY_MESSAGE => 'Trade could not be edited; please fix the following items',
                                   JSON_KEY_WARNINGS => $v->GetErrors()));
    }

    $trade = $db->Retrieve($_REQUEST['domain']);

    if( !empty($trade) )
    {
        // Update owed instance forces, if necessary
        if( $trade['force_instant'] != $_REQUEST['force_instant'] )
        {
            $_REQUEST['force_instant_owed'] = $_REQUEST['force_instant'];
        }

        // Update owed hourly forces, if necessary
        if( $trade['force_hourly'] != $_REQUEST['force_hourly'] )
        {
            $_REQUEST['force_hourly_owed'] = $_REQUEST['force_hourly'];
        }

        if( empty($_REQUEST['force_hourly']) )
        {
            $_REQUEST['force_hourly_end'] = '';
        }

        // Domain change
        if( $domain != $_REQUEST['domain'] )
        {
            $db->ChangePrimaryKey($_REQUEST['domain'], $domain);

            rename(DIR_TRADE_STATS . "/{$_REQUEST['domain']}", DIR_TRADE_STATS . "/{$domain}");
            rename(DIR_TRADE_STATS . "/{$_REQUEST['domain']}-in", DIR_TRADE_STATS . "/{$domain}-in");
            rename(DIR_TRADE_STATS . "/{$_REQUEST['domain']}-out", DIR_TRADE_STATS . "/{$domain}-out");
            rename(DIR_TRADE_STATS . "/{$_REQUEST['domain']}-clicks", DIR_TRADE_STATS . "/{$domain}-clicks");
            rename(DIR_TRADE_STATS . "/{$_REQUEST['domain']}-history", DIR_TRADE_STATS . "/{$domain}-history");

            $_REQUEST['domain'] = $domain;
        }

        $_REQUEST = trade_prepare_data($_REQUEST, true);
        unset($_REQUEST['thumbnails']);

        $db->Update($_REQUEST['domain'], $_REQUEST);
    }

    _xTradesEditShow('Trade has been successfully updated');
}

function _xTradesBulkEditShow()
{
    $_REQUEST['domain'] = filter_system_trades($_REQUEST['domain']);

    if( empty($_REQUEST['domain']) )
    {
        return JSON::Warning(array(JSON_KEY_DIALOG_CLOSE => true, JSON_KEY_MESSAGE => 'No valid trades were selected'));
    }

    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('trades-bulk-edit.php')));
}

function _xTradesBulkEdit()
{
    

    require_once 'dirdb.php';

    $_REQUEST = trade_prepare_data($_REQUEST, true);
    unset($_REQUEST['thumbnails']);

    foreach( $_REQUEST['flag_update'] as $field => $update )
    {
        if( !$update )
        {
            unset($_REQUEST[$field]);
        }
    }

    if( $_REQUEST['flag_update']['force_instant'] )
    {
        $_REQUEST['force_instant_owed'] = $_REQUEST['force_instant'];
    }

    if( $_REQUEST['flag_update']['force_hourly'] )
    {
        $_REQUEST['force_hourly_owed'] = $_REQUEST['force_hourly'];
    }

    require_once 'dirdb.php';
    $db = new TradeDB();

    foreach( explode(',', $_REQUEST['domain']) as $domain )
    {
        if( string_is_empty($domain) )
        {
            continue;
        }

        $db->Update($domain, $_REQUEST);
    }

    JSON::Success(array(JSON_KEY_MESSAGE => 'The selected trades have been updated',
                        JSON_KEY_DIALOG => _xIncludeCapture('trades-bulk-edit.php', $_REQUEST)));
}

function _xTradesEnable()
{
    

    $_REQUEST['domain'] = filter_system_trades($_REQUEST['domain']);

    if( empty($_REQUEST['domain']) )
    {
        return JSON::Warning(array(JSON_KEY_DIALOG_CLOSE => true, JSON_KEY_MESSAGE => 'No valid trades were selected'));
    }

    trades_enable(explode(',', $_REQUEST['domain']));

    JSON::Success(array(JSON_KEY_MESSAGE => 'The selected trades have been enabled',
                        JSON_KEY_JS => 'markEnabled("' . $_REQUEST['domain'] . '");'));
}

function _xTradesDisable()
{
    

    $_REQUEST['domain'] = filter_system_trades($_REQUEST['domain']);

    if( empty($_REQUEST['domain']) )
    {
        return JSON::Warning(array(JSON_KEY_DIALOG_CLOSE => true, JSON_KEY_MESSAGE => 'No valid trades were selected'));
    }

    require_once 'dirdb.php';
    $db = new TradeDB();

    foreach( explode(',', $_REQUEST['domain']) as $domain )
    {
        $trade = $db->Retrieve($domain);

        if( $trade['status'] != STATUS_DISABLED )
        {
            $db->Update($trade['domain'], array('status' => STATUS_DISABLED));
        }
    }

    JSON::Success(array(JSON_KEY_MESSAGE => 'The selected trades have been disabled',
                        JSON_KEY_JS => 'markDisabled("' . $_REQUEST['domain'] . '");'));
}

function _xTradesEmailShow()
{
    require_once 'mailer.php';

    $_REQUEST['domain'] = filter_system_trades($_REQUEST['domain']);

    if( empty($_REQUEST['domain']) )
    {
        return JSON::Warning(array(JSON_KEY_DIALOG_CLOSE => true, JSON_KEY_MESSAGE => 'No valid trades were selected'));
    }

    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('trades-email.php')));
}

function _xTradesEmail()
{
    global $C, $compiler;

    require_once 'mailer.php';

    

    $v =& Validator::Get();

    $v->Register($_REQUEST[MAILER_KEY_SUBJECT], VT_NOT_EMPTY, "The 'Subject' field is required");
    $v->Register($_REQUEST[MAILER_KEY_BODY], VT_NOT_EMPTY, "The 'Body' field is required");

    if( !$v->Validate() )
    {
        return JSON::Warning(array(JSON_KEY_MESSAGE => 'E-mail could not be sent; please fix the following items',
                                   JSON_KEY_WARNINGS => $v->GetErrors()));
    }

    require_once 'dirdb.php';

    require_once 'template.php';
    require_once 'compiler.php';

    $_REQUEST[MAILER_KEY_SUBJECT] = $compiler->Compile($_REQUEST[MAILER_KEY_SUBJECT]);
    $_REQUEST[MAILER_KEY_BODY] = $compiler->Compile($_REQUEST[MAILER_KEY_BODY]);

    $mailer = new Mailer();
    $db = new TradeDB();

    $t = new Template();
    $t->AssignByRef('g_config', $C);

    foreach( explode(',', $_REQUEST['domain']) as $domain )
    {
        $trade = $db->Retrieve($domain);

        if( !empty($trade) && !string_is_empty($trade['email']) )
        {
            $t->AssignByRef('g_trade', $trade);
            $mailer->Mail($_REQUEST, $t, $trade['email'], string_is_empty($trade['nickname']) ? $trade['email'] : $trade['nickname']);
        }
    }

    JSON::Success('E-mail message has been sent to the selected trades');
}

function _xTradesDeleteShow()
{
    $_REQUEST['domain'] = filter_system_trades(explode(',', $_REQUEST['domain']));

    if( empty($_REQUEST['domain']) )
    {
        return JSON::Warning(array(JSON_KEY_DIALOG_CLOSE => true, JSON_KEY_MESSAGE => 'No valid trades were selected'));
    }

    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('trades-delete.php')));
}

function _xTradesDelete()
{
    

    trade_delete(explode(',', $_REQUEST['domain']));

    JSON::Success(array(JSON_KEY_DIALOG_CLOSE => true,
                        JSON_KEY_JS => 'markDeleted("' . $_REQUEST['domain'] . '");',
                        JSON_KEY_MESSAGE => 'The selected trades have been deleted'));
}

function _xTradesInfoBox()
{
    require_once 'dirdb.php';

    $db = new TradeDB();
    $trade = $db->Retrieve($_REQUEST['trade']);

    JSON::Success(array(JSON_KEY_HTML => _xIncludeCapture('trades-info-box.php', $trade)));
}

function _xTradesReset()
{
    

    trade_reset(explode(',', $_REQUEST['domain']));

    JSON::Success(array(JSON_KEY_JS => 'markReset("' . $_REQUEST['domain'] . '");',
                        JSON_KEY_MESSAGE => 'The selected trades have been reset'));
}

function _xTradesGraphShow()
{
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('trades-graph.php', $_REQUEST)));
}

function _xTradesCountriesShow()
{
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('trades-countries.php', $_REQUEST)));
}

function _xTradesReferrersShow()
{
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('trades-referrers.php', $_REQUEST)));
}

function _xTradesLinksShow()
{
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('trades-links.php', $_REQUEST)));
}

function _xTradesPagesShow()
{
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('trades-pages.php', $_REQUEST)));
}

function _xTradesLandingsShow()
{
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('trades-landings.php', $_REQUEST)));
}

function _xTradesLanguagesShow()
{
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('trades-languages.php', $_REQUEST)));
}

function _xTradesDetailedShow()
{
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('trades-detailed.php', $_REQUEST)));
}

function _xTradesHistoryShow()
{
    require_once 'stats.php';
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('trades-historical.php', $_REQUEST)));
}

function _xGlobalSettingsShow()
{
    global $C;

    require_once 'tracker.php';

    get_config_defaults();

    // Replace a missing, short or public default passphrase
    if( !tdx_key_ok($C['keyphrase'] ?? null) )
    {
        $C['keyphrase'] = bin2hex(random_bytes(16));
    }

    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('global-settings.php')));
}

function _xGlobalSettingsSave()
{
    global $C;

    // Required fields
    $required = array('site_name' => 'Site Name',
                      'traffic_url' => 'Traffic URL',
                      'base_url' => 'TradeX URL',
                      'cookie_domain' => 'Cookie Domain',
                      'cookie_path' => 'Cookie Path',
                      'keyphrase' => 'Passphrase',
                      'email_address' => 'E-mail Address',
                      'email_name' => 'E-mail Name',
                      'date_format' => 'Date Format',
                      'time_format' => 'Time Format',
                      'site_name_min' => 'Site Name Length (Min)',
                      'site_name_max' => 'Site Name Length (Max)',
                      'site_description_min' => 'Site Description Length (Min)',
                      'site_description_max' => 'Site Description Length (Max)',
                      'autostop_interval' => 'Autostop Interval',
                      'bonus_prod_low' => 'Good Productivity - Range (Low)',
                      'bonus_prod_high' => 'Good Productivity - Range (High)',
                      'mod_bonus_prod' => 'Good Productivity - Modifier',
                      'bonus_unique_low' => 'Good Percentage of Uniques - Range (Low)',
                      'bonus_unique_high' => 'Good Percentage of Uniques - Range (High)',
                      'mod_bonus_unique' => 'Good Percentage of Uniques - Modifier',
                      'bonus_return_low' => 'Low Return Percentage - Range (Low)',
                      'bonus_return_high' => 'Low Return Percentage - Range (High)',
                      'mod_bonus_return' => 'Low Return Percentage - Modifier',
                      'penalty_proxy_low' => 'Too High or Too Low Proxy Percentage - Range (Low)',
                      'penalty_proxy_high' => 'Too High or Too Low Proxy Percentage - Range (High)',
                      'mod_penalty_proxy' => 'Too High or Too Low Proxy Percentage - Modifier',
                      'penalty_unique_low' => 'Too High or Too Low Unique Percentage - Range (Low)',
                      'penalty_unique_high' => 'Too High or Too Low Unique Percentage - Range (High)',
                      'mod_penalty_unique' => 'Too High or Too Low Unique Percentage - Modifier',
                      'penalty_return_low' => 'Too High Return Percentage - Range (Low)',
                      'penalty_return_high' => 'Too High Return Percentage - Range (High)',
                      'mod_penalty_return' => 'Too High Return Percentage - Modifier',
                      'distrib_forces' => 'Forces',
                      'distrib_main' => 'Main',
                      'distrib_primary' => 'Primary Bonus',
                      'distrib_secondary' => 'Secondary Bonus',
                      'trades_satisfied_url' => 'Trades Satisified URL',
                      'toplist_rebuild_interval' => 'Toplist Build Interval',
                      'fast_click' => 'Fast Click',
                      'count_clicks' => 'Count Clicks');

    $v = Validator::Get();

    $v->Register(DIR_DATA, VT_FILE_IS_WRITEABLE, 'The ' . DIR_DATA . ' folder must be writable by the web server');

    foreach( $required as $field => $label )
    {
        $v->Register($_REQUEST[$field], VT_NOT_EMPTY, "The '$label' field is required");
    }

    // Check traffic distribution
    $traffic_distrib = $_REQUEST['distrib_forces'] + $_REQUEST['distrib_main'] + $_REQUEST['distrib_primary'] + $_REQUEST['distrib_secondary'];
    $v->Register($traffic_distrib, VT_EQUALS, 'The traffic distribution values must total 100%', 100);

    $v->Register($_REQUEST['keyphrase'], VT_IS_ALPHANUM, "The 'Passphrase' field may contain only English letters and numbers");

    require_once 'tracker.php';
    $v->Register(tdx_key_ok($_REQUEST['keyphrase'] ?? null), VT_IS_TRUE, "The 'Passphrase' field must be at least 16 characters and must not be the TradeX default");

    // Values that are written into in.php/out.php or run through the shell
    $v->Register(preg_match('~^\.?[a-z0-9]([a-z0-9.-]*[a-z0-9])?$~i', (string)($_REQUEST['cookie_domain'] ?? '')) === 1, VT_IS_TRUE, "The 'Cookie Domain' field must be a host name");
    $v->Register($_REQUEST['base_url'] ?? '', VT_VALID_HTTP_URL, "The 'TradeX URL' field must be a valid HTTP URL");
    if( !string_is_empty($_REQUEST['trades_satisfied_url'] ?? '') )
    {
        $v->Register($_REQUEST['trades_satisfied_url'], VT_VALID_HTTP_URL, "The 'Trades Satisified URL' field must be a valid HTTP URL");
    }
    foreach( array('distrib_forces' => 'Forces', 'distrib_main' => 'Main', 'distrib_primary' => 'Primary Bonus', 'distrib_secondary' => 'Secondary Bonus', 'count_clicks' => 'Count Clicks') as $field => $label )
    {
        $v->Register(ctype_digit((string)($_REQUEST[$field] ?? '')), VT_IS_TRUE, "The '$label' field must be a whole number");
    }
    $v->Register(is_numeric($_REQUEST['fast_click'] ?? null), VT_IS_TRUE, "The 'Fast Click' field must be a number");

    // Turnstile: an empty secret field keeps the saved key; the registration check needs both keys
    $_REQUEST['turnstile_site_key'] = trim((string)($_REQUEST['turnstile_site_key'] ?? ''));
    $_REQUEST['turnstile_secret_key'] = trim((string)($_REQUEST['turnstile_secret_key'] ?? ''));
    if( $_REQUEST['turnstile_secret_key'] === '' )
    {
        $_REQUEST['turnstile_secret_key'] = (string)($C['turnstile_secret_key'] ?? '');
    }
    if( !empty($_REQUEST['flag_captcha_register']) && ($_REQUEST['turnstile_site_key'] === '' || $_REQUEST['turnstile_secret_key'] === '') )
    {
        $v->SetError('Enter both Turnstile keys, or untick "Use Turnstile on registration form"');
    }
    $v->Register(string_is_empty($_REQUEST['magick_mogrify_path'] ?? '') || mogrify_path_ok($_REQUEST['magick_mogrify_path']), VT_IS_TRUE, 'The mogrify path must be an absolute path ending in /mogrify, or in /magick followed by " mogrify"');
    $v->Register(mogrify_options_ok($_REQUEST['magick_mogrify_options'] ?? ''), VT_IS_TRUE, 'The mogrify options may contain only letters, digits, spaces and + - " * . % : # , = /');

    // SMTP password: never sent back to the browser, so an empty field keeps the saved one.
    // It is stored encrypted; a value saved before encryption is encrypted when kept.
    $smtp_password = (string)($_REQUEST['smtp_password'] ?? '');
    if( !empty($_REQUEST['smtp_password_remove']) )
    {
        $smtp_password = '';
    }
    else if( $smtp_password === '' )
    {
        $smtp_password = (string)($C['smtp_password'] ?? '');
        if( $smtp_password !== '' && strpos($smtp_password, 'gcm:') !== 0 )
        {
            $smtp_password = smtp_encrypt($smtp_password);
        }
    }
    else
    {
        $smtp_password = smtp_encrypt($smtp_password);
    }
    unset($_REQUEST['smtp_password_remove']);
    $v->Register($smtp_password !== false, VT_IS_TRUE, 'The SMTP password could not be encrypted: the ' . DIR_DATA . ' folder must be writable by TradeX');

    if( !$v->Validate() )
    {
        return JSON::Warning(array(JSON_KEY_MESSAGE => 'Settings could not be saved; please fix the following items',
                                   JSON_KEY_WARNINGS => $v->GetErrors()));
    }

    $_REQUEST['smtp_password'] = $smtp_password;
    write_config($_REQUEST);

    JSON::Success(array(JSON_KEY_MESSAGE => 'Global software settings have been saved!',
                        JSON_KEY_DIALOG => _xIncludeCapture('global-settings.php')));
}

function _xSkimSchemesAddShow()
{
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('skim-schemes-add.php')));
}

function _xSkimSchemesAdd()
{
    

    require_once 'dirdb.php';

    $db = new SkimSchemeBaseDB();

    $v = Validator::Get();
    $v->Register($_REQUEST['scheme'], VT_NOT_EMPTY, 'The Scheme Name field is required');

    if( !string_is_empty($_REQUEST['scheme']) )
    {
        $v->Register($_REQUEST['scheme'], VT_REGEX_MATCH, 'The Scheme Name may contain only English letters, numbers, dashes and underscores', '~^[a-z0-9\-_]+$~i');
        $v->Register($db->Retrieve($_REQUEST['scheme']), VT_IS_NULL, 'This Scheme Name already exists');
    }

    $v->Register($_REQUEST['cycle_1'], VT_NOT_EMPTY, 'The first cycle value must be filled in');

    if( ($bad = skim_scheme_bad_field($_REQUEST)) !== null )
    {
        $v->SetError("Each click and cycle value must be empty or a whole number from 0 to 100 (% to content); $bad is not");
    }

    if( !$v->Validate() )
    {
        return JSON::Warning(array(JSON_KEY_MESSAGE => 'Skim scheme could not be added; please fix the following items',
                                   JSON_KEY_WARNINGS => $v->GetErrors()));
    }

    $db->Add($_REQUEST);

    require_once 'textdb.php';

    $rules = new SkimSchemesDynamicDB();
    $rules->db_file = DIR_SKIM_SCHEMES_DYNAMIC . '/' . $_REQUEST['scheme'];
    $rules->Add($rules->Defaults());

    // out.php reads 50 values; the base file holds the 7 clicks and 3 cycle values
    apply_skim_scheme($_REQUEST['scheme']);

    JSON::Success(array(JSON_KEY_MESSAGE => 'Skim scheme has been successfully added',
                        JSON_KEY_ROW => _xIncludeCapture('skim-schemes-tr.php', $db->Retrieve($_REQUEST['scheme'])),
                        JSON_KEY_ITEM_TYPE => 'skim-schemes',
                        JSON_KEY_DIALOG => _xIncludeCapture('skim-schemes-add.php')));
}

function _xSkimSchemesSave()
{
    

    require_once 'dirdb.php';

    $db = new SkimSchemeBaseDB();
    $schemes = (array)($_REQUEST['scheme'] ?? array());

    foreach( $schemes as $scheme => $settings )
    {
        if( is_array($settings) && ($bad = skim_scheme_bad_field($settings)) !== null )
        {
            return JSON::Warning(array(JSON_KEY_MESSAGE => "Nothing saved: skim scheme $scheme, $bad must be empty or a whole number from 0 to 100 (% to content)"));
        }
    }

    foreach( $schemes as $scheme => $settings )
    {
        if( DirDB::ValidId($scheme) && is_array($settings) && !string_is_empty($settings['cycle_1'] ?? '') )
        {
            $db->Update($scheme, $settings);
            apply_skim_scheme($scheme);
        }
    }

    JSON::Success(array(JSON_KEY_MESSAGE => 'Skim scheme settings have been saved'));
}

function _xSkimSchemesDelete()
{
    

    require_once 'dirdb.php';

    if( !DirDB::ValidId($_REQUEST['scheme'] ?? null) )
    {
        return JSON::Error('Invalid skim scheme name');
    }

    $db = new SkimSchemeBaseDB();
    $db->Delete($_REQUEST['scheme']);

    @unlink(DIR_SKIM_SCHEMES . '/' . $_REQUEST['scheme']);
    @unlink(DIR_SKIM_SCHEMES_DYNAMIC . '/' . $_REQUEST['scheme']);

    JSON::Success(array(JSON_KEY_MESSAGE => 'Skim scheme has been deleted',
                        JSON_KEY_ITEM_TYPE => 'skim-schemes',
                        JSON_KEY_ITEM_ID => $_REQUEST['scheme']));
}

function _xSkimSchemesDeleteBulk()
{
    

    require_once 'dirdb.php';

    $db = new SkimSchemeBaseDB();

    foreach( explode(',', (string)($_REQUEST['scheme'] ?? '')) as $scheme )
    {
        if( !DirDB::ValidId($scheme) )
        {
            continue;
        }

        $db->Delete($scheme);
        @unlink(DIR_SKIM_SCHEMES . '/' . $scheme);
        @unlink(DIR_SKIM_SCHEMES_DYNAMIC . '/' . $scheme);
    }

    JSON::Success(array(JSON_KEY_MESSAGE => 'Skim schemes have been deleted'));
}

function _xSkimSchemesDynamicEditShow()
{
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('skim-schemes-dynamic.php', $_REQUEST)));
}



function _xSkimSchemesDynamicEdit()
{
    

    require_once 'textdb.php';

    require_once 'dirdb.php';

    // Only existing schemes have rules
    $base = new SkimSchemeBaseDB();
    if( !$base->Exists($_REQUEST['scheme'] ?? null) )
    {
        return JSON::Error('Invalid skim scheme name');
    }

    $db = new SkimSchemesDynamicDB();
    $db->db_file = DIR_SKIM_SCHEMES_DYNAMIC . '/' . $_REQUEST['scheme'];

    // Each rule from the dialog's lists (one entry per rule); check them all before
    // saving any. A rule with no click or cycle value is left out.
    $rules = array();
    $count = count((array)($_REQUEST['rule'] ?? array()));
    for( $i = 0; $i < $count; $i++ )
    {
        $data = array();
        foreach( $db->fields as $field )
        {
            $list = $_REQUEST[$field] ?? null;
            $data[$field] = is_array($list) && isset($list[$i]) && is_string($list[$i]) ? trim($list[$i]) : '';
        }

        $values = array_slice($data, 6, 10);
        if( count(array_diff($values, array(''))) == 0 )
        {
            continue;
        }

        $n = $i + 1;
        if( ($bad = skim_scheme_bad_field($data)) !== null )
        {
            return JSON::Warning(array(JSON_KEY_MESSAGE => "Nothing saved: rule #$n, $bad must be empty or a whole number from 0 to 100 (% to content)"));
        }

        foreach( array('start_day' => 8, 'end_day' => 8, 'start_hour' => 23, 'end_hour' => 23, 'start_minute' => 59, 'end_minute' => 59) as $field => $max )
        {
            if( !ctype_digit($data[$field]) || (int)$data[$field] > $max )
            {
                return JSON::Warning(array(JSON_KEY_MESSAGE => "Nothing saved: rule #$n has no valid $field"));
            }
        }

        if( $data['start_day'] < 7 && $data['end_day'] > 6 )
        {
            return JSON::Warning(array(JSON_KEY_MESSAGE => "Nothing saved: rule #$n starts on a single day, so it must end on one (Sunday to Saturday)"));
        }

        if( $data['cycle_1'] === '' )
        {
            $data['cycle_1'] = 70;
        }

        $rules[] = $data;
    }

    $db->Clear();
    foreach( $rules as $data )
    {
        $db->Add($data);
    }

    // A rule that covers the current time takes effect now, not at the next stats update
    apply_skim_scheme($_REQUEST['scheme']);

    JSON::Success(array(JSON_KEY_MESSAGE => 'Dynamic skim scheme settings have been saved',
                        JSON_KEY_DIALOG => _xIncludeCapture('skim-schemes-dynamic.php', $_REQUEST)));
}

function _xToplistsAddShow()
{
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('toplists-add.php')));
}

function _xToplistsAdd()
{
    

    $v = Validator::Get();

    $v->Register($_REQUEST['outfile'], VT_NOT_EMPTY, 'The Output File field is required');
    $v->Register(is_dir($_REQUEST['outfile']), VT_IS_FALSE, 'The Output File value cannot point to a directory');
    $v->Register(toplist_outfile_ok($_REQUEST['outfile'] ?? null), VT_IS_TRUE, 'The Output File must end in .html, .htm, .shtml, .txt, .js, .xml or .inc and must not be inside the TradeX data directories');

    if( $_REQUEST['source'] == TOPLIST_SOURCE_FILE )
    {
        $v->Register($_REQUEST['infile'], VT_NOT_EMPTY, 'The Input File field is required');
        $v->Register(is_dir($_REQUEST['infile']), VT_IS_FALSE, 'The Input File value cannot point to a directory');
    }
    else
    {
        $v->Register($_REQUEST['template'], VT_NOT_EMPTY, 'The Template field is required');
    }


    foreach( toplist_path_problems($_REQUEST['source'] ?? null, $_REQUEST['infile'] ?? null, $_REQUEST['outfile'] ?? null) as $problem )
    {
        $v->SetError($problem);
    }

    if( !$v->Validate() )
    {
        return JSON::Warning(array(JSON_KEY_MESSAGE => 'Toplist could not be added; please fix the following items',
                                   JSON_KEY_WARNINGS => $v->GetErrors()));
    }

    $_REQUEST['categories'] = empty($_REQUEST['categories']) ? '' : join(',', $_REQUEST['categories']);
    $_REQUEST['groups'] = empty($_REQUEST['groups']) ? '' : join(',', $_REQUEST['groups']);
    $_REQUEST['req_field'] = serialize($_REQUEST['req_field']);
    $_REQUEST['req_operator'] = serialize($_REQUEST['req_operator']);
    $_REQUEST['req_value'] = serialize($_REQUEST['req_value']);
    $_REQUEST['trade_sources'] = serialize($_REQUEST['trade_sources']);

    require_once 'textdb.php';

    $db = new ToplistsDB();
    $_REQUEST['toplist_id'] = $db->Add($_REQUEST);

    JSON::Success(array(JSON_KEY_MESSAGE => 'Toplist has been successfully added',
                        JSON_KEY_ROW => _xIncludeCapture('toplists-tr.php', $_REQUEST),
                        JSON_KEY_ITEM_TYPE => 'toplists',
                        JSON_KEY_DIALOG => _xIncludeCapture('toplists-add.php')));
}

function _xToplistsEditShow()
{
    require_once 'textdb.php';

    $db = new ToplistsDB();
    $data = $db->Retrieve($_REQUEST['toplist_id']);

    $data['req_field'] = unserialize($data['req_field'], array('allowed_classes' => false));
    $data['req_operator'] = unserialize($data['req_operator'], array('allowed_classes' => false));
    $data['req_value'] = unserialize($data['req_value'], array('allowed_classes' => false));
    $data['trade_sources'] = unserialize($data['trade_sources'], array('allowed_classes' => false));

    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('toplists-add.php', $data)));
}

function _xToplistsEdit()
{
    

    $v = Validator::Get();

    $v->Register($_REQUEST['outfile'], VT_NOT_EMPTY, 'The Output File field is required');
    $v->Register(is_dir($_REQUEST['outfile']), VT_IS_FALSE, 'The Output File value cannot point to a directory');
    $v->Register(toplist_outfile_ok($_REQUEST['outfile'] ?? null), VT_IS_TRUE, 'The Output File must end in .html, .htm, .shtml, .txt, .js, .xml or .inc and must not be inside the TradeX data directories');

    if( $_REQUEST['source'] == TOPLIST_SOURCE_FILE )
    {
        $v->Register($_REQUEST['infile'], VT_NOT_EMPTY, 'The Input File field is required');
        $v->Register(is_dir($_REQUEST['infile']), VT_IS_FALSE, 'The Input File value cannot point to a directory');
    }
    else
    {
        $v->Register($_REQUEST['template'], VT_NOT_EMPTY, 'The Template field is required');
    }


    foreach( toplist_path_problems($_REQUEST['source'] ?? null, $_REQUEST['infile'] ?? null, $_REQUEST['outfile'] ?? null) as $problem )
    {
        $v->SetError($problem);
    }

    if( !$v->Validate() )
    {
        return JSON::Warning(array(JSON_KEY_MESSAGE => 'Toplist could not be updated; please fix the following items',
                                   JSON_KEY_WARNINGS => $v->GetErrors()));
    }

    $_REQUEST['categories'] = empty($_REQUEST['categories']) ? '' : join(',', $_REQUEST['categories']);
    $_REQUEST['groups'] = empty($_REQUEST['groups']) ? '' : join(',', $_REQUEST['groups']);
    $_REQUEST['req_field'] = serialize($_REQUEST['req_field']);
    $_REQUEST['req_operator'] = serialize($_REQUEST['req_operator']);
    $_REQUEST['req_value'] = serialize($_REQUEST['req_value']);
    $_REQUEST['trade_sources'] = serialize($_REQUEST['trade_sources']);

    require_once 'textdb.php';

    $db = new ToplistsDB();
    $db->Update($_REQUEST['toplist_id'], $_REQUEST);

    $_REQUEST['trade_sources'] = unserialize($_REQUEST['trade_sources'], array('allowed_classes' => false));
    $_REQUEST['req_field'] = unserialize($_REQUEST['req_field'], array('allowed_classes' => false));
    $_REQUEST['req_operator'] = unserialize($_REQUEST['req_operator'], array('allowed_classes' => false));
    $_REQUEST['req_value'] = unserialize($_REQUEST['req_value'], array('allowed_classes' => false));

    JSON::Success(array(JSON_KEY_MESSAGE => 'Toplist has been successfully updated',
                        JSON_KEY_ROW => _xIncludeCapture('toplists-tr.php', $_REQUEST),
                        JSON_KEY_ITEM_ID => $_REQUEST['toplist_id'],
                        JSON_KEY_ITEM_TYPE => 'toplists',
                        JSON_KEY_DIALOG => _xIncludeCapture('toplists-add.php', $_REQUEST)));
}

function _xToplistsDelete()
{
    

    toplist_delete($_REQUEST['toplist_id']);

    JSON::Success(array(JSON_KEY_MESSAGE => 'Toplist has been deleted',
                        JSON_KEY_ITEM_TYPE => 'toplists',
                        JSON_KEY_ITEM_ID => $_REQUEST['toplist_id']));
}

function _xToplistsDeleteBulk()
{
    

    toplist_delete(explode(',', $_REQUEST['toplist_id']));

    JSON::Success(array(JSON_KEY_MESSAGE => 'Toplists have been deleted'));
}

function _xToplistsBuild()
{
    

    require_once 'textdb.php';

    $db = new ToplistsDB();

    foreach( explode(',', $_REQUEST['toplist_id']) as $toplist_id )
    {
        $toplist = $db->Retrieve($toplist_id);

        build_toplist($toplist);
    }

    JSON::Success(array(JSON_KEY_MESSAGE => 'Selected toplists have been built<br />If one or more of your toplists does not get generated, check the logs/error.log file for possible error messages'));
}

function _xToplistsBuildAll()
{
    

    build_all_toplists();

    JSON::Success(array(JSON_KEY_MESSAGE => 'All toplists have been built<br />If one or more of your toplists does not get generated, check the logs/error.log file for possible error messages'));
}

function _xUrlEncodeShow()
{
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('url-encode.php')));
}

function _xUrlEncode()
{
    $_REQUEST['urls'] = string_format_lf($_REQUEST['urls']);

    $urls = array();
    foreach( explode(STRING_LF_UNIX, $_REQUEST['urls']) as $url )
    {
        switch($_REQUEST['format'])
        {
            case 'base64_encode':
                $url = base64_encode($url);
                break;

            case 'base64_decode':
                $url = base64_decode($url);
                break;

            case 'urlencode':
                $url = urlencode($url);
                break;

            case 'urldecode':
                $url = urldecode($url);
                break;
        }

        $urls[] = $url;
    }

    $_REQUEST['urls'] = join(STRING_LF_UNIX, $urls);

    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('url-encode.php')));
}

function _xTemplatesRecompileAll()
{
    if( ($result = recompile_templates()) !== true )
    {
        return JSON::Warning($result);
    }

    JSON::Success('All templates have been recompiled!');
}

function _xEmailTemplatesLoad()
{
    $template = DIR_TEMPLATES . '/' . file_sanitize($_REQUEST['template']);
    $code = file($template);
    $subject = trim(array_shift($code));
    $body = string_format_lf(join('', $code));

    JSON::Success(array(JSON_KEY_SUBJECT => $subject,
                        JSON_KEY_BODY => $body));
}

function _xEmailTemplatesSave()
{
    global $compiler;

    

    $filename = file_sanitize($_REQUEST['template'], 'tpl', 'tpl');
    $template = DIR_TEMPLATES . "/$filename";
    $compiled = DIR_COMPILED . "/$filename";

    if( !is_writable($template) )
    {
        return JSON::Warning('The template file must be writable by TradeX\'s own user (not by everyone); fix that and try again');
    }

    require_once 'compiler.php';

    $template_code = $_REQUEST['subject'] . STRING_LF_UNIX .
                     string_format_lf($_REQUEST['template_code']);

    if( ($code = $compiler->Compile($template_code)) === false )
    {
        return JSON::Warning(array(JSON_KEY_MESSAGE => 'Template contains errors',
                                   JSON_KEY_WARNINGS => $compiler->GetErrors()));
    }

    $template_code = $_REQUEST['subject'] . STRING_LF_UNIX .
                     string_format_lf($_REQUEST['template_code']);

    file_write($template, $template_code);
    file_write($compiled, $code);
    JSON::Success('Template has been successfully saved');
}

function _xEmailTemplatesReplaceShow()
{
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('email-templates-replace.php')));
}

function _xEmailTemplatesReplace()
{
    global $compiler;

    

    $v =& Validator::Get();

    $v->Register(is_array($_REQUEST['templates']), VT_NOT_FALSE, 'You must select at least one template for this action');
    $v->Register($_REQUEST['search'], VT_NOT_EMPTY, 'The Search For field is required');

    if( is_array($_REQUEST['templates']) )
    {
        $templates = array();
        foreach( $_REQUEST['templates'] as $template )
        {
            $template = file_sanitize($template, 'tpl,css', 'tpl');
            $filename = DIR_TEMPLATES . "/$template";
            $templates[$template] = $filename;
            $v->Register($filename, VT_FILE_IS_WRITEABLE, "The template file $template must be writable by TradeX's own user (not by everyone); fix that and try again");
        }
    }

    if( !$v->Validate() )
    {
        return JSON::Warning(array(JSON_KEY_MESSAGE => 'Search and replace could not be executed; please fix the following items',
                                   JSON_KEY_WARNINGS => $v->GetErrors()));
    }

    require_once 'compiler.php';

    $search = string_format_lf($_REQUEST['search']);
    $replace = string_format_lf($_REQUEST['replace']);
    $replacements = 0;

    foreach( $templates as $template => $filename )
    {
        $template_code = file_get_contents($filename);
        $new_code = str_replace($search, $replace, $template_code);

        // Changes have been made
        if( $new_code != $template_code && ($code = $compiler->Compile($new_code)) !== false )
        {
            file_write($filename, $new_code);
            file_write(DIR_COMPILED . "/$template", $code);
            $replacements++;
        }
    }

    JSON::Success(array(JSON_KEY_MESSAGE => 'Search and replace has been completed.  Templates updated: ' . format_int_to_string($replacements),
                        JSON_KEY_DIALOG => _xIncludeCapture('email-templates-replace.php')));
}

function _xEmailSignatureShow()
{
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('email-signature.php')));
}

function _xEmailSignatureSave()
{
    global $compiler;

    

    $v =& Validator::Get();

    $greeting_template = DIR_TEMPLATES . '/email-global-greeting.tpl';
    $signature_template = DIR_TEMPLATES . '/email-global-signature.tpl';
    $greeting_compiled = DIR_COMPILED . '/email-global-greeting.tpl';
    $signature_compiled = DIR_COMPILED . '/email-global-signature.tpl';

    if( !is_writable($greeting_template) || !is_writable($signature_template) )
    {
        return JSON::Warning('Both the email-global-greeting.tpl and email-global-signature.tpl files must be writable by TradeX\'s own user (not by everyone).  Please fix that, and then try saving again.');
    }

    require_once 'compiler.php';

    file_write($greeting_compiled, $compiler->Compile($_REQUEST['greeting']));
    file_write($greeting_template, $_REQUEST['greeting']);

    file_write($signature_compiled, $compiler->Compile($_REQUEST['signature']));
    file_write($signature_template, $_REQUEST['signature']);

    JSON::Success(array(JSON_KEY_MESSAGE => 'The e-mail greeting and signature have been saved',
                        JSON_KEY_DIALOG => _xIncludeCapture('email-signature.php')));
}

function _xSiteTemplatesLoad()
{
    $template = DIR_TEMPLATES . '/' . file_sanitize($_REQUEST['template']);
    $code = string_format_lf(file_get_contents($template));

    JSON::Success(array(JSON_KEY_CODE => $code));
}

function _xSiteTemplatesSave()
{
    global $compiler;

    

    $filename = file_sanitize($_REQUEST['template'], 'tpl,css', 'tpl');
    $template = DIR_TEMPLATES . "/$filename";
    $compiled = DIR_COMPILED . "/$filename";

    if( !is_writeable($template) )
    {
        return JSON::Warning('The template file must be writable by TradeX\'s own user (not by everyone); fix that and try again');
    }

    require_once 'compiler.php';

    if( ($code = $compiler->Compile($_REQUEST['template_code'])) === false )
    {
        return JSON::Warning(array(JSON_KEY_MESSAGE => 'Template contains errors',
                                   JSON_KEY_WARNINGS => $compiler->GetErrors()));
    }

    file_write($template, $_REQUEST['template_code']);
    file_write($compiled, $code);

    JSON::Success('Template has been successfully saved');
}

function _xSiteTemplatesReplaceShow()
{
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('site-templates-replace.php')));
}

function _xSiteTemplatesReplace()
{
    global $compiler;

    

    $v =& Validator::Get();

    $v->Register(is_array($_REQUEST['templates']), VT_NOT_FALSE, 'You must select at least one template for this action');
    $v->Register($_REQUEST['search'], VT_NOT_EMPTY, 'The Search For field is required');

    if( is_array($_REQUEST['templates']) )
    {
        $templates = array();
        foreach( $_REQUEST['templates'] as $template )
        {
            $template = file_sanitize($template, 'tpl,css', 'tpl');
            $filename = DIR_TEMPLATES . "/$template";
            $templates[$template] = $filename;
            $v->Register($filename, VT_FILE_IS_WRITEABLE, "The template file $template must be writable by TradeX's own user (not by everyone); fix that and try again");
        }
    }

    if( !$v->Validate() )
    {
        return JSON::Warning(array(JSON_KEY_MESSAGE => 'Search and replace could not be executed; please fix the following items',
                                   JSON_KEY_WARNINGS => $v->GetErrors()));
    }

    require_once 'compiler.php';

    $search = string_format_lf($_REQUEST['search']);
    $replace = string_format_lf($_REQUEST['replace']);
    $replacements = 0;

    foreach( $templates as $template => $filename )
    {
        $template_code = file_get_contents($filename);
        $new_code = str_replace($search, $replace, $template_code);

        // Changes have been made
        if( $new_code != $template_code && ($code = $compiler->Compile($new_code)) !== false )
        {
            file_write($filename, $new_code);
            file_write(DIR_COMPILED . "/$template", $code);

            $replacements++;
        }
    }

    JSON::Success(array(JSON_KEY_MESSAGE => 'Search and replace has been completed.  Templates updated: ' . format_int_to_string($replacements),
                        JSON_KEY_DIALOG => _xIncludeCapture('site-templates-replace.php')));
}

function _xGroupsShow()
{
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('groups.php')));
}

function _xGroupsSave()
{
    

    $v =& Validator::Get();
    $v->Register(FILE_GROUPS, VT_FILE_IS_WRITEABLE, 'The ' . FILE_GROUPS . ' file must be writable by TradeX\'s own user (not by everyone)');
    $v->Register($_REQUEST['groups'], VT_REGEX_NO_MATCH, 'Group names may not contain commas', '~,~');

    if( !$v->Validate() )
    {
        return JSON::Warning(array(JSON_KEY_MESSAGE => 'Groups could not be updated; please fix the following items',
                                   JSON_KEY_WARNINGS => $v->GetErrors()));
    }

    file_write(FILE_GROUPS, string_remove_blank_lines($_REQUEST['groups']));

    JSON::Success(array(JSON_KEY_MESSAGE => 'Groups have been successfully updated',
                        JSON_KEY_DIALOG => _xIncludeCapture('groups.php')));
}

function _xCategoriesShow()
{
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('categories.php')));
}

function _xCategoriesSave()
{
    

    $v =& Validator::Get();
    $v->Register(FILE_CATEGORIES, VT_FILE_IS_WRITEABLE, 'The ' . FILE_CATEGORIES . ' file must be writable by TradeX\'s own user (not by everyone)');
    $v->Register($_REQUEST['categories'], VT_REGEX_NO_MATCH, 'Category names may not contain commas', '~,~');

    if( !$v->Validate() )
    {
        return JSON::Warning(array(JSON_KEY_MESSAGE => 'Categories could not be updated; please fix the following items',
                                   JSON_KEY_WARNINGS => $v->GetErrors()));
    }

    file_write(FILE_CATEGORIES, string_remove_blank_lines($_REQUEST['categories']));

    JSON::Success(array(JSON_KEY_MESSAGE => 'Categories have been successfully updated',
                        JSON_KEY_DIALOG => _xIncludeCapture('categories.php')));
}

function _xCountriesShow()
{
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('countries.php')));
}

function _xCountriesSave()
{
    

    global $geoip_country_codes, $geoip_country_names;

    require_once 'geoip-utility.php';

    $v =& Validator::Get();
    $v->Register(FILE_COUNTRIES, VT_FILE_IS_WRITEABLE, 'The ' . FILE_COUNTRIES . ' file must be writable by TradeX\'s own user (not by everyone)');

    if( !$v->Validate() )
    {
        return JSON::Warning(array(JSON_KEY_MESSAGE => 'Country settings could not be updated; please fix the following items',
                                   JSON_KEY_WARNINGS => $v->GetErrors()));
    }

    $fp = fopen(FILE_COUNTRIES, 'r+');
    flock($fp, LOCK_EX);
    fwrite($fp, str_pad(join('|', array($_REQUEST['weight_good'], $_REQUEST['weight_normal'], $_REQUEST['weight_bad'])), RECORD_SIZE_COUNTRY_WEIGHT), RECORD_SIZE_COUNTRY_WEIGHT);
    foreach( $geoip_country_codes as $i => $code )
    {
        $quality = 1;
        if( in_array($code, $_REQUEST['countries_good']) )
        {
            $quality = 0;
        }
        else if( in_array($code, $_REQUEST['countries_bad']) )
        {
            $quality = 2;
        }

        fwrite($fp, str_pad($quality, RECORD_SIZE_COUNTRY), RECORD_SIZE_COUNTRY);
    }
    flock($fp, LOCK_UN);
    fclose($fp);

    JSON::Success(array(JSON_KEY_MESSAGE => 'Country settings have been successfully updated',
                        JSON_KEY_DIALOG => _xIncludeCapture('countries.php')));
}

function _xBlacklistShow()
{
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('blacklist.php')));
}

function _xBlacklistSave()
{
    

    $v =& Validator::Get();
    $v->Register(FILE_BLACKLIST_DNS, VT_FILE_IS_WRITEABLE, 'The ' . FILE_BLACKLIST_DNS . ' file must be writable by TradeX\'s own user (not by everyone)');
    $v->Register(FILE_BLACKLIST_DOMAIN, VT_FILE_IS_WRITEABLE, 'The ' . FILE_BLACKLIST_DOMAIN . ' file must be writable by TradeX\'s own user (not by everyone)');
    $v->Register(FILE_BLACKLIST_EMAIL, VT_FILE_IS_WRITEABLE, 'The ' . FILE_BLACKLIST_EMAIL . ' file must be writable by TradeX\'s own user (not by everyone)');
    $v->Register(FILE_BLACKLIST_SERVER_IP, VT_FILE_IS_WRITEABLE, 'The ' . FILE_BLACKLIST_SERVER_IP . ' file must be writable by TradeX\'s own user (not by everyone)');
    $v->Register(FILE_BLACKLIST_USER_IP, VT_FILE_IS_WRITEABLE, 'The ' . FILE_BLACKLIST_USER_IP . ' file must be writable by TradeX\'s own user (not by everyone)');
    $v->Register(FILE_BLACKLIST_CONTENT, VT_FILE_IS_WRITEABLE, 'The ' . FILE_BLACKLIST_CONTENT . ' file must be writable by TradeX\'s own user (not by everyone)');
    $v->Register(FILE_BLACKLIST_HEADER, VT_FILE_IS_WRITEABLE, 'The ' . FILE_BLACKLIST_HEADER . ' file must be writable by TradeX\'s own user (not by everyone)');

    if( !$v->Validate() )
    {
        return JSON::Warning(array(JSON_KEY_MESSAGE => 'Blacklist could not be updated; please fix the following items',
                                   JSON_KEY_WARNINGS => $v->GetErrors()));
    }

    foreach( $_REQUEST['bl'] as $file => $items )
    {
        $file = DIR_BLACKLIST . '/' . file_sanitize($file);
        file_write($file, string_remove_blank_lines($items) . STRING_LF_UNIX);
    }

    JSON::Success(array(JSON_KEY_MESSAGE => 'Blacklist has been successfully updated',
                        JSON_KEY_DIALOG => _xIncludeCapture('blacklist.php')));
}

function _xSearchEnginesShow()
{
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('search-engines.php')));
}

function _xSearchEnginesSave()
{
    

    $v =& Validator::Get();
    $v->Register(FILE_SEARCH_ENGINES, VT_FILE_IS_WRITEABLE, 'The ' . FILE_SEARCH_ENGINES . ' file must be writable by TradeX\'s own user (not by everyone)');
    $v->Register(DIR_DATA, VT_FILE_IS_WRITEABLE, 'The ' . DIR_DATA . ' folder must be writable by the web server');

    if( !$v->Validate() )
    {
        return JSON::Warning(array(JSON_KEY_MESSAGE => 'Search engines could not be updated; please fix the following items',
                                   JSON_KEY_WARNINGS => $v->GetErrors()));
    }

    $engines = string_remove_blank_lines(str_replace("'", '', (string)($_REQUEST['engines'] ?? '')));

    // Update the search_engines file, then the settings in.php reads
    file_write(FILE_SEARCH_ENGINES, $engines);
    write_tracker_config();

    JSON::Success(array(JSON_KEY_MESSAGE => 'Search engines have been successfully updated',
                        JSON_KEY_DIALOG => _xIncludeCapture('search-engines.php')));
}

function _xTradeRulesShow()
{
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('trade-rules.php')));
}

function _xTradeRulesSave()
{
    

    $v =& Validator::Get();
    $v->Register(FILE_TRADE_RULES, VT_FILE_IS_WRITEABLE, 'The ' . FILE_TRADE_RULES . ' file must be writable by TradeX\'s own user (not by everyone)');

    if( !$v->Validate() )
    {
        return JSON::Warning(array(JSON_KEY_MESSAGE => 'Trade rules could not be updated; please fix the following items',
                                   JSON_KEY_WARNINGS => $v->GetErrors()));
    }

    file_write(FILE_TRADE_RULES, string_remove_blank_lines($_REQUEST['rules']));

    JSON::Success(array(JSON_KEY_MESSAGE => 'Trade rules have been successfully updated',
                        JSON_KEY_DIALOG => _xIncludeCapture('trade-rules.php')));
}

function _xChangeLoginShow()
{
    JSON::Success(array(JSON_KEY_DIALOG => _xIncludeCapture('change-login.php')));
}

function _xChangeLogin()
{
    

    $v =& Validator::Get();

    $parts = explode('|', file_first_line(FILE_CP_USER));
    if( count($parts) < 2 )
    {
        return JSON::Error('Unable to read user data file');
    }
    list($username, $password) = $parts;

    $v->Register($_REQUEST['username'], VT_NOT_EMPTY, 'The Username field is required');
    $v->Register($_REQUEST['password'], VT_NOT_EMPTY, 'The Password field is required');
    $v->Register(tx_password_verify($_REQUEST['old_password'] ?? null, $password), VT_IS_TRUE, 'The Old Password is invalid');
    $v->Register($_REQUEST['username'] . $_REQUEST['password'], VT_NOT_CONTAINS, 'The | character is not allowed in your username or password', '|');
    $v->Register(FILE_CP_USER, VT_FILE_IS_WRITEABLE, 'The ' . FILE_CP_USER . ' file is not writable; it must be writable by TradeX\'s own user (not by everyone)');

    if( !$v->Validate() )
    {
        return JSON::Warning(array(JSON_KEY_MESSAGE => 'Login information could not be updated; please fix the following items',
                                   JSON_KEY_WARNINGS => $v->GetErrors()));
    }

    file_write(FILE_CP_USER, $_REQUEST['username'] . '|' . tx_password_hash($_REQUEST['password']), 0600);

    JSON::Success(array(JSON_KEY_MESSAGE => 'Control panel login has been successfully updated',
                        JSON_KEY_DIALOG => _xIncludeCapture('change-login.php')));
}

function _xIncludeCapture($file, $original = null, $vars = array())
{
    extract($vars, EXTR_SKIP);

    $item = string_htmlspecialchars($original);

    ob_start();
    include $file;
    return ob_get_clean();
}

function _xFunctionMissing()
{
    JSON::Error('Function argument was missing from the request');
}


?>
