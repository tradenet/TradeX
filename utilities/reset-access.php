<?php
// Reset the control panel login to "administrator" with a new random password,
// end every control panel session and clear the failed-login counters.
//
// From a shell on the server (preferred):
//     php utilities/reset-access.php --confirm
//
// Without shell access: upload this file to the cp folder, open
// cp/reset-access.php in a browser once, and write down the password. The
// script deletes itself after that one use, and the control panel refuses to
// run while it is present.

$cli = PHP_SAPI === 'cli';

if( $cli )
{
    if( !in_array('--confirm', $argv ?? array(), true) )
    {
        fwrite(STDERR, "This replaces the TradeX control panel login and ends every session.\n" .
                       "Run it again with --confirm to go ahead:\n" .
                       "    php " . ($argv[0] ?? 'utilities/reset-access.php') . " --confirm\n");
        exit(1);
    }

    $_SERVER += array('HTTP_HOST' => 'localhost', 'REQUEST_URI' => '/cp/', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'cli');
}
else if( basename(__DIR__) != 'cp' || !is_file(__DIR__ . '/includes/functions.php') )
{
    // In a browser, only the copy placed in the cp folder works
    http_response_code(404);
    exit;
}

chdir(dirname(__DIR__) . '/cp');
require_once 'includes/functions.php';

$password = get_random_password();
file_write(FILE_CP_USER, 'administrator|' . tx_password_hash($password), 0600);
cp_session_cleanup(true);

foreach( glob(DIR_LOGIN_FAILURES . '/*') ?: array() as $file )
{
    @unlink($file);
}

if( $cli )
{
    echo "The TradeX control panel login has been reset and every session ended.\n\n" .
         "Username: administrator\n" .
         "Password: $password\n";
    exit(0);
}

// One use only in a browser
$deleted = @unlink(__FILE__);

require_once 'global-header.php';
?>

    <div class="block-center margin-top-bottom-10px" style="width: 550px;">
      Your TradeX control panel login information has been set and is listed below.
      Please bookmark the control panel and write down both the username and password
      for safe keeping!

      <br /><br />

      <?php if( !$deleted ): ?>
      <b style="color: red;">This script could not delete itself. Delete cp/reset-access.php from your server now:
      the control panel will not run while it is there, and anyone who opens it gets a new password.</b>
      <br /><br />
      <?php endif; ?>

      <a href="index.php">TradeX Control Panel</a><br />
      <b>Username:</b> administrator<br />
      <b>Password:</b> <?php echo h($password); ?>
    </div>

<?php
require_once 'global-footer.php';
?>