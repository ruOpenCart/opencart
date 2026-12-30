<?php
$_['entry_region'] = 'Store region';
$_['text_region_auto'] = 'Use default language settings';
$_['help_region'] = 'The selected region is enabled in addition to the country list. Demo prices are not converted. Review prices, taxes, exchange rates and delivery methods before taking orders.';
$_['entry_primary_language'] = 'Default storefront and admin language';
$_['entry_bilingual'] = 'Install both languages (English and Russian)';
$_['help_bilingual'] = 'Leave off to install only the default language. With both languages enabled, demo content and consent pages include translations. Replace the templates in both languages before launch.';
$_['error_store_language'] = 'Check the store language selection.';
// Heading
$_['heading_title']          = 'Configuration';

// Text
$_['text_step_3']            = 'Enter your database and administration details';
$_['text_db_connection']     = '1. Please enter your database connection details.';
$_['text_db_advanced']       = 'Advanced DB Settings';
$_['text_db_administration'] = '2. Please enter a username and password for the administration.';
$_['text_mysqli']            = 'MySQLi';
$_['text_pdo']               = 'mPDO';
$_['text_help']              = 'Information about setting up a databases on different platforms:';
$_['text_cpanel']            = 'CPanel DB Setup';
$_['text_plesk']             = 'Plesk DB Setup';
$_['text_db_ssl']            = 'Certificate inputs should be added as a single line like: "MIIDrzCCApegAwIBAgIQ....=="';
$_['text_store']             = '3. Choose the store settings.';
$_['text_countries_cis']     = 'Russia and the CIS';
$_['text_countries_ru']      = 'Russia only';
$_['text_countries_all']     = 'All countries';

$_['text_packages']          = '4. Choose the theme and modules.';
$_['text_packages_theme']    = 'Theme';
$_['text_packages_core']     = 'Store basics';
$_['text_packages_services'] = 'Delivery and services';
$_['text_packages_storefront'] = 'Storefront';
$_['text_package_missing']   = 'The files are not on the server. Add the module in "Extensions > Installer" once the store is installed.';

// Column
$_['column_package']         = 'Module';
$_['column_copy']            = 'Copy';
$_['column_install']         = 'Install';
$_['text_default_extensions'] = 'Default OpenCart extensions';
$_['help_default_extensions'] = 'Uncheck extensions you do not need. Their files stay in the store so you can install them later in the admin panel. If you skip a payment or shipping method, configure an alternative before accepting orders.';
$_['text_default_dashboard_map'] = 'Dashboard map';
$_['text_default_module_banner'] = 'Banners';
$_['text_default_module_featured'] = 'Featured products';
$_['text_default_payment_cod'] = 'Cash on delivery';
$_['text_default_payment_free_checkout'] = 'Free checkout';
$_['text_default_shipping_flat'] = 'Flat rate shipping';

// Button
$_['button_packages_default'] = 'Default';
$_['button_packages_all']    = 'Select all';
$_['button_packages_none']   = 'Clear all';

// Entry
$_['entry_db_driver']        = 'DB Driver';
$_['entry_db_hostname']      = 'Hostname';
$_['entry_db_username']      = 'Username';
$_['entry_db_password']      = 'Password';
$_['entry_db_database']      = 'Database';
$_['entry_db_port']          = 'Port';
$_['entry_db_prefix']        = 'Prefix';
$_['entry_db_advanced']      = 'Advanced';
$_['entry_db_ssl_key']       = 'SSL Key';
$_['entry_db_ssl_cert']      = 'SSL Cert';
$_['entry_db_ssl_ca']        = 'SSL CA';
$_['entry_username']         = 'Username';
$_['entry_password']         = 'Password';
$_['entry_email']            = 'E-Mail';
$_['entry_countries']        = 'Enabled countries';
$_['entry_demo']             = 'Install demo data';
$_['entry_seo_url']          = 'Use SEO URLs';

// Help
$_['help_demo']              = 'Products, categories, manufacturers, banners, options and attributes to see the store at work. Without them the store starts empty.';
$_['help_packages']          = '"Copy" puts the module files in the store, so you can install it later in "Extensions". "Install" also connects the module; some modules are installed on the first visit to the admin panel. Modules with neither box stay as archives in "Extensions > Installer". Set up the storefront modules and place them on layouts after the installation.';
$_['help_seo_url']           = 'Readable page addresses instead of index.php?route=… The installer creates .htaccess from .htaccess.txt, which works on Apache and LiteSpeed with mod_rewrite. On OpenLiteSpeed, enable automatic .htaccess loading for the virtual host and perform a graceful restart after installation. On nginx leave it off, set up rewriting in the server configuration and switch SEO URLs on in the store settings.';

// Error
$_['error_db_driver']        = 'Database Driver required!';
$_['error_db_hostname']      = 'Hostname required!';
$_['error_db_username']      = 'Username required!';
$_['error_db_database']      = 'Database Name required!';
$_['error_db_port']          = 'Database Port required!';
$_['error_db_prefix']        = 'DB Prefix can only contain lowercase characters in the a-z range, 0-9 and underscores';
$_['error_db_connect']       = 'Error: Could not connect to the database please make sure the database server, username and password is correct!';
$_['error_username']         = 'Username required!';
$_['error_password']         = 'Password required!';
$_['error_email']            = 'E-Mail Address does not appear to be valid!';
$_['error_config']           = 'Error: Could not write to config.php please check you have set the correct permissions on: ';
