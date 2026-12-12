<?php
// One-off repair for history files written by an old TradeX version.
// Run from a shell on the server:  php utilities/history-fixer.php

if( PHP_SAPI !== 'cli' )
{
    http_response_code(404);
    exit;
}

chdir(dirname(__DIR__));

require_once 'lib/global.php';
require_once 'utility.php';

$regex_search = '~\|(\d*)(2010\d\d\d\d)\|~';
$regex_replace = "|$1\n$2|";

foreach( array(DIR_SYSTEM => DIR_SYSTEM_STATS, DIR_TRADES => DIR_TRADE_STATS) as $dir => $stats_dir )
{
    foreach( dir_read_files($dir) as $trade )
    {
        $file = "$stats_dir/$trade-history";
        if( !is_file($file) )
        {
            continue;
        }

        $history = trim(file_get_contents($file));
        $history = preg_replace($regex_search, $regex_replace, $history);
        file_write($file, $history . "\n");
    }
}

echo "DONE!\n";

?>