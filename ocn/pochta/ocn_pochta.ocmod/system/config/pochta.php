<?php
// Kinds of parcels and default settings of the ocn_pochta extension.
// Read by admin/controller/shipping/pochta.php, catalog/model/shipping/pochta.php and by
// ocn/re/build.php, which writes the settings into the install SQL of the Russian Edition.

// Objects of the public tariff calculator of Russian Post (tariff.pochta.ru): without and with a
// declared value. parcel: Посылка; first: Посылка 1 класса; ems: EMS (by courier to the door);
// online: Посылка онлайн, for the shops with a contract of Russian Post.
$_['ocn_pochta_kinds'] = [
	'parcel' => ['plain' => 4030, 'declared' => 4020],
	'first'  => ['plain' => 47030, 'declared' => 47020],
	'ems'    => ['plain' => 7030, 'declared' => 7020],
	'online' => ['plain' => 23030, 'declared' => 23020]
];

// status, sort_order, tax_class_id, geo_zone_id: as other shipping methods; from: postal code
// the parcels are sent from; kind_*: the kind is offered; declared: with a declared value equal
// to the subtotal of the cart; period: days of delivery in the name; weight: grams of an item
// without a weight; length, width, height: cm of the parcel when products have no dimensions;
// markup_percent, markup_fixed: added to the price of Russian Post; free_total: subtotal from
// which delivery is free, 0 for never.
$_['ocn_pochta_settings'] = [
	'shipping_pochta_status'         => '0',
	'shipping_pochta_sort_order'     => '2',
	'shipping_pochta_tax_class_id'   => '0',
	'shipping_pochta_geo_zone_id'    => '0',
	'shipping_pochta_from'           => '101000',
	'shipping_pochta_kind_parcel'    => '1',
	'shipping_pochta_kind_first'     => '1',
	'shipping_pochta_kind_ems'       => '1',
	'shipping_pochta_kind_online'    => '0',
	'shipping_pochta_declared'       => '1',
	'shipping_pochta_period'         => '1',
	'shipping_pochta_weight'         => '500',
	'shipping_pochta_length'         => '20',
	'shipping_pochta_width'          => '15',
	'shipping_pochta_height'         => '10',
	'shipping_pochta_markup_percent' => '0',
	'shipping_pochta_markup_fixed'   => '0',
	'shipping_pochta_free_total'     => '0'
];
