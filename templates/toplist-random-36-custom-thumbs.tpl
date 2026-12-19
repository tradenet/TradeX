<table cellspacing="0" cellpadding="5" border="0">
{assign var=$base_url_https code=str_replace('http://','https://',$g_config.base_url)}
{assign var=$counter code=0}
{* Up to 36 places: places with no trade yet show 'Add Your Site' (TradeX passes only the trades it has) *}
{assign var=$slots code=array_pad(array_values((array)$g_trades),36,array())}
{foreach var=$trade from=$slots}
  {if !empty($trade)}
    {if !empty($trade.custom_thumbs)}
      {* One URL per line; blank lines and stray carriage returns dropped *}
      {assign var=$thumbs code=array_values(array_filter(array_map('trim',explode(chr(10),$trade.custom_thumbs)),'strlen'))}
      {foreach var=$thumb from=$thumbs}
        {assign var=$counter code=$counter+1}
        {if $counter % 6 == 1}<tr>{/if}
        <td align="center" valign="top">
          {assign var=$domain_enc code=urlencode($trade.domain)}
          <a href="{$base_url_https}/out.php?t={$domain_enc}" target="_blank">
            <img src="{$thumb}" border="0" alt="{$trade.domain}" /><br />
            {$trade.domain}
          </a>
        </td>
        {if $counter % 6 == 0}</tr>{/if}
        {if $counter == 36}{foreachdone}{/if}
      {/foreach}
    {else}
      {assign var=$counter code=$counter+1}
      {if $counter % 6 == 1}<tr>{/if}
      <td align="center" valign="top">
        {assign var=$domain_enc code=urlencode($trade.domain)}
        <a href="{$base_url_https}/out.php?t={$domain_enc}" target="_blank">
          <img src="{$base_url_https}/images/no-thumb.jpg" border="0" alt="{$trade.domain}" /><br />
          {$trade.domain}
        </a>
      </td>
      {if $counter % 6 == 0}</tr>{/if}
      {if $counter == 36}{foreachdone}{/if}
    {/if}
  {else}
    {assign var=$counter code=$counter+1}
    {if $counter % 6 == 1}<tr>{/if}
    <td align="center" valign="top">
      <a href="{$base_url_https}/register.php" target="_blank">
        <img src="{$base_url_https}/images/add-your-site.jpg" border="0" alt="Add Your Site" /><br />
        Add Your Site
      </a>
    </td>
    {if $counter % 6 == 0}</tr>{/if}
    {if $counter == 36}{foreachdone}{/if}
  {/if}
  {if $counter == 36}{foreachdone}{/if}
{/foreach}
{* Close any remaining open table rows *}
{if $counter % 6 != 0}</tr>{/if}
</table>
