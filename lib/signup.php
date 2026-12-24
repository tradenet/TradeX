<?php
// Trade registration, shared by the registration page (register.php) and the suite
// API's create_account, so both apply the same checks, blacklist and e-mails.
// Needs lib/global.php and utility.php loaded.

require_once 'validator.php';
require_once 'dirdb.php';
require_once 'textdb.php';

/** The fields of the registration form. */
function trade_register_fields()
{
    return array('return_url', 'email', 'site_name', 'site_description', 'category', 'icq', 'nickname', 'banner');
}

/**
 * The username alone, from "@name", "t.me/name" or "https://t.me/name".
 * The field is still called 'icq' in the trade files, templates, settings and the
 * suite API: it held the ICQ number until ICQ closed.
 */
function trade_telegram_username($value)
{
    return preg_replace('~^(?:(?:https?://)?(?:www\.)?(?:t|telegram)\.me/|@)|/$~i', '', trim($value));
}

/**
 * Check the registration fields and, unless $options['dry_run'], add the trade.
 *
 * $input    the form fields; tidied on the way (tags stripped, missing ones empty)
 * $options  'dry_run'         check everything but add nothing and send nothing
 *           'captcha'         check the Turnstile token (the registration page; not the API)
 *           'password'        the password the member chose (suite signup); without it
 *                             one is made up, as the registration page always has done
 *           'suite_member_id' the suite member ID to store with the trade (32 hex)
 *
 * Returns array('errors' => [...], 'trade' => [...]): no errors means the trade was
 * added (or would be). 'trade' holds the new trade, with the password in plain text.
 */
function trade_register(array &$input, array $options = array())
{
    global $C;

    $input = string_strip_tags($input);

    // Form fields are plain strings
    foreach( trade_register_fields() as $field )
    {
        if( !is_string($input[$field] ?? null) )
        {
            $input[$field] = '';
        }
    }

    $v = new Validator();

    $v->Register($input['return_url'], VT_VALID_HTTP_URL, "The 'URL to Send Traffic' field must be a valid HTTP URL");

    if( !string_is_empty($input['return_url']) )
    {
        require_once 'http.php';
        $http = new HTTP();
        $http->restrict_targets = true;
        $v->Register($http->GET($input['return_url'], null, true), VT_NOT_FALSE, "The 'URL to Send Traffic' does not seem to be working: " . $http->error);
        $input['header'] = $http->response_headers;
        $input['content'] = $http->body;
    }

    if( !empty($C['flag_req_email']) || !empty($input['email']) )
    {
        $v->Register($input['email'], VT_VALID_EMAIL, "The 'E-mail Address' field must be a valid email");
    }

    if( !empty($C['flag_req_site_name']) || !empty($input['site_name']) )
    {
        $v->Register($input['site_name'], VT_LENGTH_BETWEEN, "The 'Site Name' field must have between {$C['site_name_min']} and {$C['site_name_max']} characters", array($C['site_name_min'], $C['site_name_max']));
    }

    if( !empty($C['flag_req_site_description']) || !empty($input['site_description']) )
    {
        $v->Register($input['site_description'], VT_LENGTH_BETWEEN, "The 'Site Description' field must have between {$C['site_description_min']} and {$C['site_description_max']} characters", array($C['site_description_min'], $C['site_description_max']));
    }

    if( !empty($C['flag_req_icq']) || !empty($input['icq']) )
    {
        $input['icq'] = trade_telegram_username($input['icq']);
        $v->Register(preg_match('~^[a-z][a-z0-9_]{3,31}$~i', $input['icq']) === 1, VT_IS_TRUE, "The 'Telegram Username' field must be a Telegram username: 4 to 32 letters, numbers and underscores, starting with a letter");
    }

    if( !empty($C['flag_req_nickname']) || !empty($input['nickname']) )
    {
        $v->Register($input['nickname'], VT_NOT_EMPTY, "The 'Nickname' field is required");
    }

    if( !empty($C['flag_req_banner']) || !empty($input['banner']) )
    {
        $v->Register($input['banner'], VT_VALID_HTTP_URL, "The 'Banner URL' field must be a valid HTTP URL");

        if( !string_is_empty($input['banner']) )
        {
            require_once 'http.php';
            $http = new HTTP();
            $http->restrict_targets = true;
            $v->Register($http->GET($input['banner'], null, true), VT_NOT_FALSE, "The 'Banner URL' does not seem to be working: " . $http->error);
        }
    }

    // Cloudflare Turnstile through the suite's shared module; a missing key refuses the form
    if( !empty($options['captcha']) && !empty($C['flag_captcha_register']) )
    {
        require_once 'SuiteCaptcha.php';

        $captcha_error = SuiteCaptcha::verify($C['turnstile_site_key'] ?? '', $C['turnstile_secret_key'] ?? '', 'tradex-register');
        if( $captcha_error !== null )
        {
            $v->SetError(SuiteCaptcha::message($captcha_error));
        }
    }

    $input['domain'] = domain_from_url($input['return_url']);
    $v->Register(preg_match('~^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$~', $input['domain']) === 1, VT_IS_TRUE, "The 'URL to Send Traffic' field must use a plain host name");

    $db = new TradeDB();
    $v->Register($db->Exists($input['domain']), VT_IS_FALSE, "The site you are trying to register already exists in our database");


    // Check blacklist
    $input['server_ip'] = gethostbyname($input['domain']);
    $input['dns'] = gethostbyname($input['domain']);
    if( ($blacklisted = check_blacklist($input)) !== false )
    {
        $v->SetError("You have matched one or more of our blacklist items and cannot register new trade accounts" . (!empty($blacklisted[1]) ? ": " . $blacklisted[1] : ''));
    }


    // Check category
    $categories = array_map('trim', file(FILE_CATEGORIES));
    if( !empty($C['flag_allow_select_category']) && count($categories) )
    {
        $v->Register(in_array($input['category'], $categories), VT_IS_TRUE, "You have selected an invalid category");
        $input['categories'] = array($input['category']);
    }

    // A password the member chose must be one TradeX accepts at login
    if( isset($options['password']) && (!is_string($options['password']) || strlen($options['password']) < 4) )
    {
        $v->SetError("The password must have at least 4 characters");
    }


    if( !$v->Validate() )
    {
        return array('errors' => $v->GetErrors(), 'trade' => array());
    }

    if( !empty($options['dry_run']) )
    {
        return array('errors' => array(), 'trade' => array());
    }

    // Build the trade from the sign-up fields and the values worked out
    // above; every other setting comes from the new trade defaults
    $trade = array();
    foreach( array('return_url', 'email', 'site_name', 'site_description', 'icq', 'nickname', 'banner',
                   'domain', 'server_ip', 'dns', 'header', 'content', 'categories') as $field )
    {
        if( isset($input[$field]) )
        {
            $trade[$field] = $input[$field];
        }
    }

    $trade = array_merge($trade, trade_defaults_load());
    $password = $trade['password'] = isset($options['password']) ? $options['password'] : get_random_password();

    trade_add($trade, true);

    // The suite member ID, for the suite's shared member login
    if( !empty($options['suite_member_id']) )
    {
        $members = new SuiteMembersDB();
        $members->Add(array('domain' => $trade['domain'],
                            'member_id' => $options['suite_member_id'],
                            'timestamp' => time()));
    }

    $trade['password'] = $password;

    return array('errors' => array(), 'trade' => $trade);
}

/**
 * What a signup form elsewhere (LinkX's central signup) needs to ask for: whether
 * registration is open, which fields are required, their limits and the categories.
 */
function trade_register_form()
{
    global $C;

    $categories = array_values(array_filter(array_map('trim', file(FILE_CATEGORIES))));

    return array('open' => !empty($C['flag_accept_new_trades']),
                 'required' => array('email' => !empty($C['flag_req_email']),
                                     'site_name' => !empty($C['flag_req_site_name']),
                                     'site_description' => !empty($C['flag_req_site_description']),
                                     'nickname' => !empty($C['flag_req_nickname']),
                                     'icq' => !empty($C['flag_req_icq']),
                                     'banner' => !empty($C['flag_req_banner'])),
                 'site_name_length' => array((int)$C['site_name_min'], (int)$C['site_name_max']),
                 'site_description_length' => array((int)$C['site_description_min'], (int)$C['site_description_max']),
                 'categories' => !empty($C['flag_allow_select_category']) ? $categories : array(),
                 'traffic_url' => (string)($C['traffic_url'] ?? ''),
                 'trade_rules' => is_file(FILE_TRADE_RULES) ? (string)file_get_contents(FILE_TRADE_RULES) : '');
}
