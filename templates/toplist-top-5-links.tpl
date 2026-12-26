<ol>
{assign var=$base_url_https code=str_replace('http://','https://',$g_config.base_url)}
{* The first 5 trades in the toplist's Sort By order, as text links; places with no trade yet show 'Add Your Site' *}
{assign var=$slots code=array_pad(array_values((array)$g_trades),5,array())}
{foreach var=$trade from=$slots counter=$counter}
  {if !empty($trade)}
  {assign var=$domain_enc code=urlencode($trade.domain)}
  <li><a href="{$base_url_https}/out.php?t={$domain_enc}" target="_blank">{$trade.domain}</a></li>
  {else}
  <li><a href="{$base_url_https}/register.php" target="_blank">Add Your Site</a></li>
  {/if}
  {if $counter == 5}{foreachdone}{/if}
{/foreach}
</ol>
