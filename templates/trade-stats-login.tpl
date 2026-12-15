{template file="global-header.tpl" title="Stats Login"}

    <form action="trade-stats.php" method="post">

      <table align="center" width="900" cellspacing="0" cellpadding="4">
        <tr>
          <td colspan="2">
            <div class="ta-center">
              <h2>Stats Login</h2>
            </div>
          </td>
        </tr>
        {if $g_logged_out}
        <tr>
          <td colspan="2">
            <div class="ta-center">You have been logged out.</div>
            <br />
          </td>
        </tr>
        {/if}
        {if !empty($g_errors)}
        <tr>
          <td colspan="2">
            <div class="error">
            Login failed, please fix the following items:

            <ul>
            {foreach var=$error from=$g_errors}
              <li>{$error}</li>
            {/foreach}
            </ul>
            </div>
            <br />
          </td>
        </tr>
        {/if}
        <tr>
          <td class="fw-bold ta-right va-top" width="40%">Domain</td>
          <td>
            <input type="text" size="25" name="domain" value="{$g_request.domain}" />
          </td>
        </tr>
        <tr>
          <td class="fw-bold ta-right va-top">Password</td>
          <td>
            <input type="password" size="25" name="password" value="" />
            <a href="trade-stats.php?r=forgot" class="fs-9pt">Lost Password?</a>
          </td>
        </tr>
        <tr>
          <td class="ta-center" colspan="2">
            <input type="hidden" name="r" value="stats" />
            <input type="hidden" name="login_token" value="{$g_login_token}" />
            <input type="submit" value="View Stats" />
          </td>
        </tr>
        {if !empty($g_suite_login_url)}
        <tr>
          <td class="ta-center" colspan="2">
            <br />
            Have a LinkX account? <a href="{$g_suite_login_url}"><b>Log in with LinkX</b></a>
          </td>
        </tr>
        {/if}
      </table>

    </form>

{template file="global-footer.tpl"}