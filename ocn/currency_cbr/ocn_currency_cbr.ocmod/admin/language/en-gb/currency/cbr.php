<?php
// Heading
$_['heading_title']    = 'OCN: Bank of Russia (CBR rates)';

// Text
$_['text_extension']   = 'Extensions';
$_['text_success']     = 'Bank of Russia rates settings saved.';
$_['text_edit']        = 'Bank of Russia rates';
$_['text_engine']      = 'The rates are taken from another source now. To take them from the Bank of Russia, choose «Bank of Russia (CBR rates)» in the Currency Rate Engine field: <a href="%s">System → Settings</a>, the store, the Local tab, the Currency block.';
$_['text_auto_on']     = 'Auto Update Currency is on (<a href="%s">store settings</a>, the Local tab): the rates are updated once a day by the «currency» task of the <a href="%s">cron jobs</a>, if the OpenCart cron is set up on the server.';
$_['text_auto_off']    = 'Auto Update Currency is off: the rates change only by this button and by the Refresh button of System → Localisation → Currencies. It is turned on in the <a href="%s">store settings</a>, the Local tab; then the «currency» task of the <a href="%s">cron jobs</a> updates them once a day, if the OpenCart cron is set up on the server.';
$_['text_state']       = 'Bank of Russia rates for %s, updated %s: %s.';
$_['text_state_none']  = 'The rates have not been updated yet.';
$_['text_state_error'] = 'The last attempt %s failed: %s';
$_['text_updated']     = 'Bank of Russia rates for %s updated: %s.';
$_['text_missing']     = 'Not quoted by the Bank of Russia and left as they are: %s.';
$_['text_info']        = 'The rates come from cbr.ru (https://www.cbr.ru/scripts/XML_daily.asp): the official rates of the Bank of Russia for the nearest day, usually set the day before. The default currency of the store may be any the Bank of Russia quotes: ruble, dollar, euro, yuan. Currencies it does not quote stay as they are. The store contacts cbr.ru only by the refresh buttons and by the cron while auto update is on.';

// Entry
$_['entry_status']     = 'Status';
$_['entry_markup']     = 'Rate markup';
$_['entry_update']     = 'Update';

// Help
$_['help_markup']      = 'Rubles for a unit of a currency are that many percent more than the Bank of Russia rate, from −50 to 50. For a catalog priced in dollars or euros with customers paying in rubles: at a rate of 80 and a markup of 2, a product of $100 costs 8160 ₽. 0 keeps the Bank of Russia rate.';

// Button
$_['button_refresh']   = 'Update rates now';

// Error
$_['error_permission'] = 'You do not have permission to modify the Bank of Russia rates.';
$_['error_markup']     = 'The markup is a number from −50 to 50.';
$_['error_status']     = 'The extension is off: turn it on and save.';
$_['error_connect']    = 'No connection to cbr.ru: %s';
$_['error_http']       = 'cbr.ru answered with code %s.';
$_['error_format']     = 'The answer of cbr.ru does not look like Bank of Russia rates.%s';
$_['error_default']    = 'The Bank of Russia has no rate for the default currency of the store %s.';
