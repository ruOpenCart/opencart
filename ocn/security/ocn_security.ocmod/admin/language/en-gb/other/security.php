<?php
// Heading
$_['heading_title']      = 'OCN: Security';

// Text
$_['text_extension']     = 'Extensions';
$_['text_edit']          = 'Edit OCN: Security';
$_['text_success']       = 'OCN: Security settings saved.';
$_['text_ocn_menu']      = 'Security';
$_['text_about']         = 'Password reset requests from guests get the same answer whether or not the address is registered, so the form cannot be used to find customers. The number of requests per address and per IP address is limited. OpenCart still sends the email, checks the link and saves the new password.';

// Entry
$_['entry_status']       = 'Protection enabled';
$_['entry_window']       = 'Period, minutes';
$_['entry_email_limit']  = 'Requests per email address';
$_['entry_ip_limit']     = 'Requests per IP address';
$_['entry_min_time']     = 'Minimum response time, ms';

// Help
$_['help_status']        = 'When off, the standard OpenCart handler runs and tells a visitor whether the address is registered.';
$_['help_window']        = 'Requests are counted over this sliding period.';
$_['help_email_limit']   = 'Further requests for the same address in the period get the usual answer, but no email is sent.';
$_['help_ip_limit']      = 'The limit uses REMOTE_ADDR. Behind a reverse proxy, restore the visitor address on the trusted server.';
$_['help_min_time']      = 'Only for servers without PHP-FPM, where the lookup and the email are sent before the answer. Evens out the response time. Slow SMTP can still exceed it.';

// Tab and button
$_['tab_general']        = 'Settings';
$_['tab_version']        = 'Version';
$_['button_save']        = 'Save';
$_['button_save_close']  = 'Save and close';
$_['button_cancel']      = 'Back';

// Error
$_['error_permission']   = 'You do not have permission to modify OCN: Security.';
$_['error_range']        = 'Enter a whole number from %d to %d.';
$_['error_request']      = 'The request failed. Reload the page and try again.';
$_['error_restore']      = 'The copy has values outside the allowed range and cannot be restored.';
