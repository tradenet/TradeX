      <?php
      global $C;

      check_image_resizer();
      ?>
      <div id="dialog-content">

        <div id="dialog-header">
          <img src="images/dialog-close-22x22.png" id="dialog-close"/>
          Global Software Settings
        </div>

        <form method="post" action="xhr.php" enctype="multipart/form-data" class="xhr-form">

          <div id="dialog-panel" dwidth="900px">
            <div style="padding-top: 2px;">

              <fieldset>
                <legend>Base Settings</legend>

                <div class="field">
                  <label>Site Name:</label>
                  <span><input type="text" size="70" value="<?php echo h($C['site_name']); ?>" name="site_name"/></span>
                </div>

                <div class="field">
                  <label>Traffic URL:</label>
                  <span><input type="text" size="80" value="<?php echo h($C['traffic_url']); ?>" name="traffic_url"/></span>
                </div>

                <div class="field">
                  <label>TradeX URL:</label>
                  <span><input type="text" size="80" value="<?php echo h($C['base_url']); ?>" name="base_url"/></span>
                </div>

                <div class="field">
                  <label>Cookie Domain:</label>
                  <span><input type="text" size="40" value="<?php echo h($C['cookie_domain']); ?>" name="cookie_domain"/></span>
                </div>

                <div class="field">
                  <label>Cookie Path:</label>
                  <span><input type="text" size="20" value="<?php echo h($C['cookie_path']); ?>" name="cookie_path"/></span>
                </div>

                <div class="field">
                  <label>Passphrase:</label>
                  <span><input type="text" size="40" value="<?php echo h($C['keyphrase']); ?>" name="keyphrase"/></span>
                </div>

                <div class="field">
                  <label>Date Format:</label>
                  <span><input name="date_format" value="<?php echo h($C['date_format']); ?>" size="10" type="text"></span>
                </div>

                <div class="field">
                  <label>Time Format:</label>
                  <span><input name="time_format" value="<?php echo h($C['time_format']); ?>" size="10" type="text"></span>
                </div>

                <!--
                <div class="field">
                  <label>Decimal Point:</label>
                  <span><input name="dec_point" value="<?php echo h(isset($C['dec_point']) ? $C['dec_point'] : '.'); ?>" size="2" type="text"></span>
                </div>

                <div class="field">
                  <label>Thousands Separator:</label>
                  <span><input name="thousands_sep" value="<?php echo h(isset($C['thousands_sep']) ? $C['thousands_sep'] : ','); ?>" size="2" type="text"></span>
                </div>
                -->

                <input name="dec_point" value="." size="2" type="hidden">
                <input name="thousands_sep" value="," size="2" type="hidden">

              </fieldset>

              <fieldset>
                <legend>E-mail Settings</legend>

                <div class="field">
                  <label>E-mail Address:</label>
                  <span><input type="text" size="50" value="<?php echo h($C['email_address']); ?>" name="email_address"/></span>
                </div>

                <div class="field">
                  <label>E-mail Name:</label>
                  <span><input type="text" size="50" value="<?php echo h($C['email_name']); ?>" name="email_name"/></span>
                </div>

                <div class="field">
                  <label>E-mail Method:</label>
                  <span>
                    <select name="email_method">
                      <?php
                      require_once 'mailer.php';
                      $mailers = array(MAILER_METHOD_PHP, MAILER_METHOD_SENDMAIL, MAILER_METHOD_SMTP);
                      echo form_options($mailers, $C['email_method']);
                      ?>
                    </select>
                  </span>
                </div>

                <div class="field" style="display: none;">
                  <label>Sendmail Path:</label>
                  <span><input type="text" class="mailer-field mailer-sendmail" size="50" value="<?php echo h(isset($C['sendmail_path']) ? $C['sendmail_path'] : ''); ?>" name="sendmail_path"/></span>
                </div>

                <div class="field" style="display: none;">
                  <label>SMTP Hostname:</label>
                  <span><input type="text" class="mailer-field mailer-smtp" size="50" value="<?php echo h(isset($C['smtp_hostname']) ? $C['smtp_hostname'] : ''); ?>" name="smtp_hostname"/></span>
                </div>

                <div class="field" style="display: none;">
                  <label>SMTP Port:</label>
                  <span><input type="text" class="mailer-field mailer-smtp" size="10" value="<?php echo h(isset($C['smtp_port']) ? $C['smtp_port'] : ''); ?>" name="smtp_port"/></span>
                </div>

                <div class="field" style="display: none;">
                  <label></label>
                  <span>
                    <?php echo form_checkbox('flag_smtp_ssl', 'Use SSL for SMTP server connection', isset($C['flag_smtp_ssl']) ? $C['flag_smtp_ssl'] : false, 'class="mailer-field mailer-smtp"'); ?>
                  </span>
                </div>

                <div class="field" style="display: none;">
                  <label>SMTP Username:</label>
                  <span><input type="text" class="mailer-field mailer-smtp" size="50" value="<?php echo h(isset($C['smtp_username']) ? $C['smtp_username'] : ''); ?>" name="smtp_username"/></span>
                </div>

                <div class="field" style="display: none;">
                  <label>SMTP Password:</label>
                  <span><input type="password" class="mailer-field mailer-smtp" size="50" value="" name="smtp_password" autocomplete="new-password" placeholder="<?php echo string_is_empty($C['smtp_password'] ?? '') ? 'Not set' : 'Saved; leave empty to keep it'; ?>"/></span>
                </div>

                <?php if( !string_is_empty($C['smtp_password'] ?? '') ): ?>
                <div class="field" style="display: none;">
                  <label></label>
                  <span>
                    <?php echo form_checkbox('smtp_password_remove', 'Remove the saved password', 0, 'class="mailer-field mailer-smtp"'); ?>
                  </span>
                </div>
                <?php endif; ?>

              </fieldset>



              <fieldset>
                <legend>Cloudflare Turnstile</legend>

                <div class="field">
                  <label></label>
                  <span>
                    The registration form asks visitors to pass a <a href="https://developers.cloudflare.com/turnstile/" target="_blank">Cloudflare Turnstile</a>
                    check when "Use Turnstile on registration form" is ticked. Get the keys for this domain from
                    <a href="https://dash.cloudflare.com/?to=/:account/turnstile" target="_blank">dash.cloudflare.com</a>.
                    The form refuses every registration until both keys are entered.
                  </span>
                </div>

                <div class="field">
                  <label>Site Key:</label>
                  <span><input type="text" size="60" value="<?php echo h($C['turnstile_site_key'] ?? ''); ?>" name="turnstile_site_key"/></span>
                </div>

                <div class="field">
                  <label>Secret Key:</label>
                  <span><input type="password" size="60" value="" name="turnstile_secret_key" autocomplete="new-password"
                               placeholder="<?php echo empty($C['turnstile_secret_key']) ? 'Not set' : 'Saved; leave empty to keep it'; ?>"/></span>
                </div>

              </fieldset>



              <fieldset>
                <legend>Registration &amp; Account Settings</legend>

                <div class="field">
                  <label></label>
                  <span><?php echo form_checkbox('flag_accept_new_trades', 'Accepting new trades', isset($C['flag_accept_new_trades']) ? $C['flag_accept_new_trades'] : false); ?></span>
                </div>

                <div class="field">
                  <label></label>
                  <span><?php echo form_checkbox('flag_captcha_register', 'Use Turnstile on registration form', isset($C['flag_captcha_register']) ? $C['flag_captcha_register'] : false); ?></span>
                </div>

                <div class="field">
                  <label></label>
                  <span><?php echo form_checkbox('flag_allow_select_category', 'Allow users to select a category for their site on the registration form', isset($C['flag_allow_select_category']) ? $C['flag_allow_select_category'] : false); ?></span>
                </div>

                <div class="field">
                  <label></label>
                  <span><?php echo form_checkbox('flag_allow_login', 'Allow users to login with a password to view their stats', isset($C['flag_allow_login']) ? $C['flag_allow_login'] : false); ?></span>
                </div>

                <div class="field">
                  <label></label>
                  <span><?php echo form_checkbox('flag_register_email_user', 'Send confirmation e-mail to user upon successful registration', isset($C['flag_register_email_user']) ? $C['flag_register_email_user'] : false); ?></span>
                </div>

                <div class="field">
                  <label></label>
                  <span><?php echo form_checkbox('flag_register_email_admin', 'E-mail administrator when new trades are registered', isset($C['flag_register_email_admin']) ? $C['flag_register_email_admin'] : false); ?></span>
                </div>

                <div class="field">
                  <label>Site Name Length:</label>
                  <span>
                    <input type="text" size="5" value="<?php echo h($C['site_name_min']); ?>" name="site_name_min"/>
                    to
                    <input type="text" size="5" value="<?php echo h($C['site_name_max']); ?>" name="site_name_max"/>
                    characters
                  </span>
                </div>

                <div class="field">
                  <label>Site Description Length:</label>
                  <span>
                    <input type="text" size="5" value="<?php echo h($C['site_description_min']); ?>" name="site_description_min"/>
                    to
                    <input type="text" size="5" value="<?php echo h($C['site_description_max']); ?>" name="site_description_max"/>
                    characters
                  </span>
                </div>

                <div class="field">
                  <label>Required Fields:</label>
                  <span>
                    <?php echo form_checkbox('flag_req_email', 'E-mail Address', isset($C['flag_req_email']) ? $C['flag_req_email'] : false); ?><br />
                    <?php echo form_checkbox('flag_req_site_name', 'Site Name', isset($C['flag_req_site_name']) ? $C['flag_req_site_name'] : false); ?><br />
                    <?php echo form_checkbox('flag_req_site_description', 'Site Description', isset($C['flag_req_site_description']) ? $C['flag_req_site_description'] : false); ?><br />
                    <?php echo form_checkbox('flag_req_icq', 'Telegram Username', isset($C['flag_req_icq']) ? $C['flag_req_icq'] : false); ?><br />
                    <?php echo form_checkbox('flag_req_nickname', 'Name/Nickname', isset($C['flag_req_nickname']) ? $C['flag_req_nickname'] : false); ?><br />
                    <?php echo form_checkbox('flag_req_banner', 'Banner URL', isset($C['flag_req_banner']) ? $C['flag_req_banner'] : false); ?>
                  </span>
                </div>

              </fieldset>


              <fieldset>
                <legend>Thumbnail Grabber Settings</legend>

                <!--
                <div class="field">
                  <label>Interval:</label>
                  <span><input type="text" size="3" value="<?php echo h(isset($C['thumb_grab_interval']) ? $C['thumb_grab_interval'] : ''); ?>" name="thumb_grab_interval"/> hours</span>
                </div>
                -->

                <div class="field">
                  <label># to Grab:</label>
                  <span><input type="text" size="3" value="<?php echo h($C['thumb_grab_amount']); ?>" name="thumb_grab_amount"/></span>
                </div>

                <div class="field">
                  <label>Trigger Strings:</label>
                  <span><input type="text" size="80" value="<?php echo h($C['thumb_trigger_strings']); ?>" name="thumb_trigger_strings"/></span>
                </div>

                <div class="field">
                  <label>Minimum Dimensions:</label>
                  <span>
                    <input type="text" size="3" value="<?php echo h($C['thumb_width_min']); ?>" name="thumb_width_min"/>
                    x
                    <input type="text" size="3" value="<?php echo h($C['thumb_height_min']); ?>" name="thumb_height_min"/>
                  </span>
                </div>

                <div class="field">
                  <label>Maximum Dimensions:</label>
                  <span>
                    <input type="text" size="3" value="<?php echo h($C['thumb_width_max']); ?>" name="thumb_width_max"/>
                    x
                    <input type="text" size="3" value="<?php echo h($C['thumb_height_max']); ?>" name="thumb_height_max"/>
                  </span>
                </div>

                <div class="field">
                  <label>mogrify Path:</label>
                  <span>
                    <input type="text" size="50" value="<?php echo h($C['magick_mogrify_path']); ?>" name="magick_mogrify_path"/>
                    <img src="images/test-16x16.png" title="Test This Path" class="c-click" id="test-mogrify" />
                  </span>
                </div>

                <div class="field">
                  <label>mogrify Options:</label>
                  <span><input type="text" size="80" value="<?php echo h($C['magick_mogrify_options']); ?>" name="magick_mogrify_options"/></span>
                </div>

                <div class="field">
                  <label>Resize Dimensions:</label>
                  <span>
                    <input type="text" size="3" value="<?php echo h($C['thumb_resize_width']); ?>" name="thumb_resize_width"/>
                    x
                    <input type="text" size="3" value="<?php echo h($C['thumb_resize_height']); ?>" name="thumb_resize_height"/>
                  </span>
                </div>

              </fieldset>


              <fieldset>
                <legend>Points Modifiers - Bonuses</legend>

                <div class="settings-header">Good Productivity</div>

                <div class="field">
                  <label>Range:</label>
                  <span>
                    <input type="text" size="5" value="<?php echo h($C['bonus_prod_low']); ?>" name="bonus_prod_low"/> % to
                    <input type="text" size="5" value="<?php echo h($C['bonus_prod_high']); ?>" name="bonus_prod_high"/> %
                  </span>
                </div>

                <div class="field">
                  <label>Modifier:</label>
                  <span><input type="text" size="5" value="<?php echo h($C['mod_bonus_prod']); ?>" name="mod_bonus_prod"/> %</span>
                </div>


                <div class="settings-header">Good Percentage of Uniques</div>

                <div class="field">
                  <label>Range:</label>
                  <span>
                    <input type="text" size="5" value="<?php echo h($C['bonus_unique_low']); ?>" name="bonus_unique_low"/> % to
                    <input type="text" size="5" value="<?php echo h($C['bonus_unique_high']); ?>" name="bonus_unique_high"/> %
                  </span>
                </div>

                <div class="field">
                  <label>Modifier:</label>
                  <span><input type="text" size="5" value="<?php echo h($C['mod_bonus_unique']); ?>" name="mod_bonus_unique"/> %</span>
                </div>


                <div class="settings-header">Low Return Percentage</div>

                <div class="field">
                  <label>Range:</label>
                  <span>
                    <input type="text" size="5" value="<?php echo h($C['bonus_return_low']); ?>" name="bonus_return_low"/> % to
                    <input type="text" size="5" value="<?php echo h($C['bonus_return_high']); ?>" name="bonus_return_high"/> %
                  </span>
                </div>

                <div class="field">
                  <label>Modifier:</label>
                  <span><input type="text" size="5" value="<?php echo h($C['mod_bonus_return']); ?>" name="mod_bonus_return"/> %</span>
                </div>

              </fieldset>



              <fieldset>
                <legend>Points Modifiers - Penalties</legend>

                <div class="settings-header">Too High or Too Low Proxy Percentage</div>

                <div class="field">
                  <label>Allowed Range:</label>
                  <span>
                    <input type="text" size="5" value="<?php echo h($C['penalty_proxy_low']); ?>" name="penalty_proxy_low"/> % to
                    <input type="text" size="5" value="<?php echo h($C['penalty_proxy_high']); ?>" name="penalty_proxy_high"/> %
                  </span>
                </div>

                <div class="field">
                  <label>Modifier:</label>
                  <span><input type="text" size="5" value="<?php echo h($C['mod_penalty_proxy']); ?>" name="mod_penalty_proxy"/> %</span>
                </div>


                <div class="settings-header">Too High or Too Low Unique Percentage</div>

                <div class="field">
                  <label>Allowed Range:</label>
                  <span>
                    <input type="text" size="5" value="<?php echo h($C['penalty_unique_low']); ?>" name="penalty_unique_low"/> % to
                    <input type="text" size="5" value="<?php echo h($C['penalty_unique_high']); ?>" name="penalty_unique_high"/> %
                  </span>
                </div>

                <div class="field">
                  <label>Modifier:</label>
                  <span><input type="text" size="5" value="<?php echo h($C['mod_penalty_unique']); ?>" name="mod_penalty_unique"/> %</span>
                </div>


                <div class="settings-header">Too High Return Percentage</div>

                <div class="field">
                  <label>Allowed Range:</label>
                  <span>
                    <input type="text" size="5" value="<?php echo h($C['penalty_return_low']); ?>" name="penalty_return_low"/> % to
                    <input type="text" size="5" value="<?php echo h($C['penalty_return_high']); ?>" name="penalty_return_high"/> %
                  </span>
                </div>

                <div class="field">
                  <label>Modifier:</label>
                  <span><input type="text" size="5" value="<?php echo h($C['mod_penalty_return']); ?>" name="mod_penalty_return"/> %</span>
                </div>

              </fieldset>



              <fieldset>
                <legend>Traffic Distribution</legend>

                <div class="field">
                  <label>Forces:</label>
                  <span><input type="text" size="5" value="<?php echo h($C['distrib_forces']); ?>" name="distrib_forces"/> %</span>
                </div>

                <div class="field">
                  <label>Main:</label>
                  <span><input type="text" size="5" value="<?php echo h($C['distrib_main']); ?>" name="distrib_main"/> %</span>
                </div>

                <div class="field">
                  <label>Primary Bonus:</label>
                  <span><input type="text" size="5" value="<?php echo h($C['distrib_primary']); ?>" name="distrib_primary"/> %</span>
                </div>

                <div class="field">
                  <label>Secondary Bonus:</label>
                  <span><input type="text" size="5" value="<?php echo h($C['distrib_secondary']); ?>" name="distrib_secondary"/> %</span>
                </div>

              </fieldset>



              <fieldset>
                <legend>Other Settings</legend>

                <div class="field">
                  <label>Trades Satisfied URL:</label>
                  <span><input type="text" size="80" value="<?php echo h(isset($C['trades_satisfied_url']) ? $C['trades_satisfied_url'] : ''); ?>" name="trades_satisfied_url"/></span>
                </div>

                <div class="field">
                  <label>Count Clicks:</label>
                  <span><input type="text" size="5" value="<?php echo h(isset($C['count_clicks']) ? $C['count_clicks'] : ''); ?>" name="count_clicks"/></span>
                </div>

                <div class="field">
                  <label>Fast Click:</label>
                  <span><input type="text" size="5" value="<?php echo h(isset($C['fast_click']) ? $C['fast_click'] : ''); ?>" name="fast_click"/> seconds</span>
                </div>

                <div class="field">
                  <label></label>
                  <span><?php echo form_checkbox('flag_filter_no_image', 'Filter users that do not load the image.php script', isset($C['flag_filter_no_image']) ? $C['flag_filter_no_image'] : false); ?></span>
                </div>

                <div class="field">
                  <label></label>
                  <span><?php echo form_checkbox('flag_signed_urls', 'Only redirect to content URLs (out.php?u=) in links made by TradeX (signed with the passphrase), or by TGPX or LinkX with their link keys (lib/suite-link-keys.php)', isset($C['flag_signed_urls']) ? $C['flag_signed_urls'] : false); ?></span>
                </div>

                <div class="field">
                  <label>Autostop Interval:</label>
                  <span><input type="text" size="5" value="<?php echo h(isset($C['autostop_interval']) ? $C['autostop_interval'] : ''); ?>" name="autostop_interval"/> hours</span>
                </div>

                <div class="field">
                  <label></label>
                  <span><?php echo form_checkbox('flag_reactivate_autostopped', 'Automatically re-activate trades that have been autostopped', isset($C['flag_reactivate_autostopped']) ? $C['flag_reactivate_autostopped'] : false); ?></span>
                </div>

                <div class="field">
                  <label>Toplist Build Interval:</label>
                  <span><input type="text" size="5" value="<?php echo h(isset($C['toplist_rebuild_interval']) ? $C['toplist_rebuild_interval'] : ''); ?>" name="toplist_rebuild_interval"/> minutes</span>
                </div>

              </fieldset>

            </div>
          </div>

          <div id="dialog-help">
            <a href="docs/global-settings.html" target="_blank"><img src="images/help-22x22.png"></a>
          </div>

          <div id="dialog-buttons">
            <img src="images/activity-16x16.gif" height="16" width="16" border="0" title="Working..." />
            <input type="submit" id="button-save" value="Save Settings" />
            <input type="button" id="dialog-button-cancel" value="Cancel" style="margin-left: 10px;" />
          </div>

          <input type="hidden" name="r" value="_xGlobalSettingsSave"/>
        </form>

      </div>

<script language="JavaScript" type="text/javascript">
$('#dialog-panel')
.bind('dialog-visible', function()
{
    // [Skeleton]
    $('select[name="email_method"]')
    .change(function()
    {
        var mailer = $(this).val().toLowerCase();
        $('.mailer-field').parents('div.field').hide();
        $('.mailer-' + mailer).parents('div.field').show();
    })
    .change();
});


$('#test-mogrify')
.click(function()
{
    var $icon = $(this);
    $icon.attr('src', 'images/activity-16x16.gif');

    $.ajax({
        data: 'r=_xMogrifyTest&magick_mogrify_path=' + escape($('input[name="magick_mogrify_path"]').val()),
        complete: function()
        {
            $icon.attr('src', 'images/test-16x16.png');
        }
    });
});
</script>
