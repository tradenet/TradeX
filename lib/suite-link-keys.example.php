<?php
// Link keys: other suite apps that may sign content URLs for out.php (u= and
// its us= signature), so "Only redirect to content URLs in links made by
// TradeX" (Global Settings) follows their links too.
//
// Written by NetPanel's server/wire.php as lib/suite-link-keys.php (not in
// git), root:<this TradeX's user> 640: run wire.php again to change the
// secrets. Each value is 64 hex characters, the same as the app's copy.
//
//   tgpx   TGPX's gallery links on the pages of the domain this TradeX
//          serves (TGPX includes/suite-tx-links.php, its template
//          modifier suite_tx_out)
//   linkx  LinkX's directory site links (the hub TradeX only; LinkX
//          includes/suite-tx-links.php, the same modifier)
//
// The signature: the first 32 hex characters of
// HMAC-SHA256('out-u|' . u, secret), as tdx_url_signature() makes it.

return array(
    'tgpx' => '',
    'linkx' => '',
);
