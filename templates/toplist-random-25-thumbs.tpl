<table cellspacing="0" cellpadding="5" border="0">
{assign var=$base_url_https code=str_replace('http://','https://',$g_config.base_url)}
{* Up to 25 places: places with no trade yet show 'Add Your Site' (TradeX passes only the trades it has) *}
{assign var=$slots code=array_pad(array_values((array)$g_trades),25,array())}
{foreach var=$trade from=$slots counter=$counter}
  {if $counter % 5 == 1}<tr>{/if}
    <td align="center" valign="top">
    {if !empty($trade)}
      {assign var=$domain_enc code=urlencode($trade.domain)}
      <a href="{$base_url_https}/out.php?t={$domain_enc}" target="_blank">
        {if !empty($trade.thumbnails)}
        {assign var=$thumb code=mt_rand(1,(int)$trade.thumbnails)}
        <img src="{$base_url_https}/thumbs/{$trade.domain}-{$thumb}.jpg" border="0" alt="{$trade.domain}" /><br />
        {else}
        {* No thumbnails grabbed yet *}
        <img src="{$base_url_https}/images/no-thumb.jpg" border="0" alt="{$trade.domain}" /><br />
        {/if}
        {$trade.domain}
      </a>
    {else}
      <a href="{$base_url_https}/register.php" target="_blank">
        <img src="{$base_url_https}/images/add-your-site.jpg" border="0" alt="Add Your Site" /><br />
        Add Your Site
      </a>
    {/if}
    </td>
  {if $counter % 5 == 0}</tr>{/if}
  {if $counter == 25}{foreachdone}{/if}
{/foreach}
{* Close any remaining open table rows *}
{if $counter % 5 != 0}</tr>{/if}
</table>
