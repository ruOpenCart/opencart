<?php
// Heading
$_['heading_title']        = 'OCN: Russian Post';

// Text
$_['text_extension']       = 'Extensions';
$_['text_success']         = 'Success: You have modified Russian Post shipping!';
$_['text_edit']            = 'Edit Russian Post shipping';
$_['text_none']            = '--- None ---';
$_['text_all_zones']       = 'All zones';
$_['text_gram']            = 'g';
$_['text_cm']              = 'cm';
$_['text_kind_parcel']     = 'Parcel';
$_['text_kind_first']      = 'First class parcel';
$_['text_kind_ems']        = 'EMS';
$_['text_kind_online']     = 'Online parcel';

// Tab
$_['tab_general']          = 'General';
$_['tab_price']            = 'Price';
$_['tab_parcel']           = 'Parcel';

// Entry
$_['entry_status']         = 'Status';
$_['entry_from']           = 'Postal code of sending';
$_['entry_kinds']          = 'Ways';
$_['entry_declared']       = 'With a declared value';
$_['entry_tax_class']      = 'Tax Class';
$_['entry_geo_zone']       = 'Geo Zone';
$_['entry_sort_order']     = 'Sort Order';
$_['entry_period']         = 'Days of delivery in the name';
$_['entry_markup_percent'] = 'Markup';
$_['entry_markup_fixed']   = 'Added to the price';
$_['entry_free_total']     = 'Free from the total';
$_['entry_weight']         = 'Weight of a product without one';
$_['entry_length']         = 'Length';
$_['entry_width']          = 'Width';
$_['entry_height']         = 'Height';

// Help
$_['help_from']            = 'Postal code of the office the parcels are sent from. It is checked on saving.';
$_['help_kind_parcel']     = 'Ordinary parcel up to 20 kg, to the post office of the buyer.';
$_['help_kind_first']      = 'Faster than an ordinary parcel, carried by air.';
$_['help_kind_ems']        = 'Express delivery by courier to the door.';
$_['help_kind_online']     = 'Tariff for shops with a contract of Russian Post.';
$_['help_declared']        = 'A parcel with a declared value equal to the products of the order: dearer, but Russian Post pays it if the parcel is lost. Without it: an ordinary parcel.';
$_['help_markup']          = 'Russian Post price in rubles with VAT × (1 + markup/100) + the addition, rounded up to a ruble. Both may be negative.';
$_['help_free_total']      = 'Delivery is free from this subtotal (in the default currency). 0: never free.';
$_['help_weight']          = 'Weight of one product that has no weight.';
$_['help_size']            = 'Size of the parcel when not every product of the order has its dimensions. When all have them, the parcel is as long and as wide as the largest product and as high as the products stacked. A large parcel costs more.';

// Error
$_['error_permission']     = 'Warning: You do not have permission to modify Russian Post shipping!';
$_['error_from']           = 'The postal code is six digits!';
$_['error_from_unknown']   = 'Russian Post does not take parcels at this postal code: %s';
$_['error_connection']     = 'The postal code could not be checked, Russian Post did not answer (%s).';
$_['error_number']         = 'Give a number!';
$_['error_weight']         = 'The weight is a whole number of grams above zero!';
$_['error_length']         = 'The length is a whole number of centimetres above zero!';
$_['error_width']          = 'The width is a whole number of centimetres above zero!';
$_['error_height']         = 'The height is a whole number of centimetres above zero!';
