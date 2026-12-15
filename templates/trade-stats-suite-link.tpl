{template file="global-header.tpl" title="Link Your Trade"}

    <form action="suite-login.php" method="post">

      <table align="center" width="900" cellspacing="0" cellpadding="4">
        <tr>
          <td colspan="2">
            <div class="ta-center">
              <h2>Link Your Trade to LinkX</h2>
            </div>
          </td>
        </tr>
        <tr>
          <td colspan="2">
            You are logged in on LinkX as <b>{$g_linkx_username}</b>, but no trade here is linked to it yet.
            If you already trade with us, log in once with your trade's domain and password to link it.
            From then on, you open your stats through LinkX, with your LinkX password.
            <br /><br />
          </td>
        </tr>
        {if !empty($g_errors)}
        <tr>
          <td colspan="2">
            <div class="error">
            Linking failed, please fix the following items:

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
          </td>
        </tr>
        <tr>
          <td class="ta-center" colspan="2">
            <input type="submit" value="Link Trade" />
          </td>
        </tr>
      </table>

    </form>

{template file="global-footer.tpl"}