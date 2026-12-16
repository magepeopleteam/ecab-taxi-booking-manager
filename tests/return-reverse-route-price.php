<?php
/**
 * Return trips on directional fixed routes (support ticket #9077).
 *
 * A vehicle priced Bath -> Heathrow at 230 and Heathrow -> Bath at 300 charged a Bath -> Heathrow
 * return at 460 (the outward route twice) instead of 530, and a Heathrow -> Bath return at 600.
 * A return now costs the outward route plus its reverse route whenever the vehicle has one, on
 * the manual-location form, Combined Pricing with Manual Pricing on the map form, and Fixed Map
 * route overrides (Zone To Location and Zone To Zone). Without a priced reverse route it is still
 * the outward route twice. Posts, terms and options are throwaway and removed at the end.
 *
 * Run with: wp --path=/var/www/html/magepeople eval-file wp-content/plugins/ecab-taxi-booking-manager/tests/return-reverse-route-price.php
 */

if (!defined('ABSPATH')) {
	die;
}

$failures = array();
$checks   = 0;
$check    = static function ($condition, $message) use (&$failures, &$checks): void {
	++$checks;
	if (!$condition) {
		$failures[] = $message;
	}
};

$made_posts = array();
$made_terms = array();
$vehicle    = static function (array $meta) use (&$made_posts): int {
	$id = (int) wp_insert_post(array('post_type' => 'mptbm_rent', 'post_status' => 'publish', 'post_title' => 'Return Route Test'));
	$meta += array(
		'mptbm_price_display_type'             => 'normal',
		'mptbm_display_taxi_base_fare_pricing' => 'off',
		'mptbm_hour_price'                     => 0,
		'mptbm_km_price'                       => 2,
	);
	foreach ($meta as $key => $value) {
		update_post_meta($id, $key, $value);
	}
	$made_posts[] = $id;
	return $id;
};
$location = static function (string $name, string $geo) use (&$made_terms): WP_Term {
	$term = wp_insert_term($name, 'locations');
	$id   = is_wp_error($term) ? (int) get_term_by('name', $name, 'locations')->term_id : (int) $term['term_id'];
	if (!is_wp_error($term)) {
		$made_terms[] = $id;
	}
	update_term_meta($id, 'mptbm_geo_location', $geo);
	return get_term($id);
};
// A square operation area of +-0.05 degrees around a point.
$area = static function (float $lat, float $lng) use (&$made_posts): string {
	$id = (int) wp_insert_post(array('post_type' => 'mptbm_operate_areas', 'post_status' => 'publish', 'post_title' => 'Return Route Area'));
	update_post_meta($id, 'mptbm-operation-type', 'fixed-operation-area-type');
	update_post_meta($id, 'mptbm-coordinates-three', array(
		$lat - 0.05, $lng - 0.05,
		$lat - 0.05, $lng + 0.05,
		$lat + 0.05, $lng + 0.05,
		$lat + 0.05, $lng - 0.05,
	));
	$made_posts[] = $id;
	return 'post_' . $id;
};
// Price one trip the way the search binds its pricing mode (160 km, ~2 h).
$price = static function (int $id, string $mode, string $start, string $end, int $two_way, $from = null, $to = null) {
	$bind = static function () use ($mode) {
		return $mode;
	};
	add_filter('mptbm_original_price_based', $bind, 99);
	try {
		return MPTBM_Function::get_price($id, 160000, 7000, $start, $end, 0, $two_way, 0, null, $from, $to);
	} finally {
		remove_filter('mptbm_original_price_based', $bind, 99);
	}
};
$is = static function ($value, float $expected): bool {
	return is_numeric($value) && abs((float) $value - $expected) < 0.01;
};

$bath_point = array('latitude' => 51.3782, 'longitude' => -2.3596);
$lhr_point  = array('latitude' => 51.4701, 'longitude' => -0.4542);

try {
	$bath_term = $location('Bath Return Test', '51.3781,-2.3597');
	$lhr_term  = $location('Heathrow Return Test', '51.4700,-0.4543');
	$bath      = $bath_term->slug;
	$lhr       = $lhr_term->slug;
	$both_ways = array(
		array('start_location' => $bath, 'end_location' => $lhr, 'price' => '230'),
		array('start_location' => $lhr, 'end_location' => $bath, 'price' => '300'),
	);

	// ---- Manual Routes, manual-location form (the ticket) ----
	$manual = $vehicle(array('mptbm_price_based' => 'manual', 'mptbm_terms_price_info' => $both_ways));
	$check($is($price($manual, 'manual', $bath, $lhr, 1), 230), 'Bath -> Heathrow one way is no longer 230.');
	$check($is($price($manual, 'manual', $lhr, $bath, 1), 300), 'Heathrow -> Bath one way is no longer 300.');
	$check($is($price($manual, 'manual', $bath, $lhr, 2), 530), 'Bath -> Heathrow return was not 230 + 300 = 530.');
	$check($is($price($manual, 'manual', $lhr, $bath, 2), 530), 'Heathrow -> Bath return was not 300 + 230 = 530.');

	// Rows saved by the older Manual Price screen (mptbm_manual_price_info) are read the same way.
	$legacy = $vehicle(array('mptbm_price_based' => 'manual', 'mptbm_manual_price_info' => $both_ways));
	$check($is($price($legacy, 'manual', $bath, $lhr, 2), 530), 'A return on mptbm_manual_price_info rows was not 530.');

	// No reverse route, or a reverse route without a price: the outward route twice, as before.
	$one_way = $vehicle(array('mptbm_price_based' => 'manual', 'mptbm_terms_price_info' => array($both_ways[0])));
	$check($is($price($one_way, 'manual', $bath, $lhr, 2), 460), 'A return without a reverse route was not the outward route twice (460).');
	$blank = $vehicle(array('mptbm_price_based' => 'manual', 'mptbm_terms_price_info' => array(
		$both_ways[0],
		array('start_location' => $lhr, 'end_location' => $bath, 'price' => ''),
	)));
	$check($is($price($blank, 'manual', $bath, $lhr, 2), 460), 'A blank reverse route price made the way back free.');

	// Only a reverse route: the searched direction is not a route, so it stays unpriced (0) as before.
	$reverse_only = $vehicle(array('mptbm_price_based' => 'manual', 'mptbm_terms_price_info' => array($both_ways[1])));
	$check($is($price($reverse_only, 'manual', $bath, $lhr, 2), 0), 'A trip with only its reverse route was priced from the way back.');

	// ---- Base fare settings apply to each leg ----
	$based = static function (array $extra) use ($vehicle, $both_ways): int {
		return $vehicle($extra + array(
			'mptbm_price_based'                    => 'manual',
			'mptbm_terms_price_info'               => $both_ways,
			'mptbm_display_taxi_base_fare_pricing' => 'on',
		));
	};
	$initial = $based(array('mptbm_initial_price' => 10));
	$check($is($price($initial, 'manual', $bath, $lhr, 1), 240), 'Initial price no longer adds to a one-way route.');
	$check($is($price($initial, 'manual', $bath, $lhr, 2), 550), 'Initial price was not added to each leg of a return (240 + 310).');

	$floor = $based(array('mptbm_min_price' => 260));
	$check($is($price($floor, 'manual', $bath, $lhr, 2), 560), 'Minimum Price 260 did not floor the 230 leg only (260 + 300).');
	$return_floor = $based(array('mptbm_min_price' => 260, 'mptbm_min_price_return' => 350));
	$check($is($price($return_floor, 'manual', $bath, $lhr, 2), 610), 'Return Minimum Price 350 did not floor the way back (260 + 350).');
	$check($is($price($return_floor, 'manual', $lhr, $bath, 2), 650), 'Heathrow -> Bath with both floors was not 300 + 350 = 650.');

	$discount = $vehicle(array('mptbm_price_based' => 'manual', 'mptbm_terms_price_info' => $both_ways, 'mptbm_return_discount' => '10%'));
	$check($is($price($discount, 'manual', $bath, $lhr, 2), 477), 'Return Discount 10% was not taken off the 530 total (477).');
	$flat = $vehicle(array('mptbm_price_based' => 'manual', 'mptbm_terms_price_info' => $both_ways, 'mptbm_return_discount' => '30'));
	$check($is($price($flat, 'manual', $bath, $lhr, 2), 500), 'A flat Return Discount of 30 was not taken off 530 (500).');

	// ---- Combined Pricing + Manual Pricing on the map form ----
	$combined = $vehicle(array(
		'mptbm_price_based'                => 'inclusive',
		'mptbm_inclusive_manual_locations' => 'on',
		'mptbm_terms_price_info'           => $both_ways,
	));
	$check($is($price($combined, 'dynamic', 'Bath', 'Heathrow', 1, $bath_point, $lhr_point), 230), 'Combined map form one way is no longer 230.');
	$check($is($price($combined, 'dynamic', 'Bath', 'Heathrow', 2, $bath_point, $lhr_point), 530), 'Combined map form return was not 530.');
	$check($is($price($combined, 'dynamic', 'Heathrow', 'Bath', 2, $lhr_point, $bath_point), 530), 'Combined map form Heathrow -> Bath return was not 530.');
	$combined_one = $vehicle(array(
		'mptbm_price_based'                => 'inclusive',
		'mptbm_inclusive_manual_locations' => 'on',
		'mptbm_terms_price_info'           => array($both_ways[0]),
	));
	$check($is($price($combined_one, 'dynamic', 'Bath', 'Heathrow', 2, $bath_point, $lhr_point), 460), 'Combined map form without a reverse route was not 460.');

	// ---- Fixed With Map route overrides ----
	$bath_loc = 'term_' . $bath_term->term_id;
	$lhr_loc  = 'term_' . $lhr_term->term_id;
	$zone_to_location = $vehicle(array(
		'mptbm_price_based'                    => 'fixed_map',
		'mptbm_operation_area_fixed_map_type'  => 'zone_to_location',
		'mptbm_fixed_map_route_price_info'     => array(
			array('start_location' => $bath_loc, 'end_location' => $lhr_loc, 'price' => '230'),
			array('start_location' => $lhr_loc, 'end_location' => $bath_loc, 'price' => '300'),
		),
	));
	$check($is($price($zone_to_location, 'fixed_map', 'Bath', 'Heathrow', 1, $bath_point, $lhr_point), 230), 'Zone To Location one way is no longer 230.');
	$check(MPTBM_Function::fixed_route_found($zone_to_location), 'A Zone To Location match is no longer flagged as a fixed route.');
	$check($is($price($zone_to_location, 'fixed_map', 'Heathrow', 'Bath', 1, $lhr_point, $bath_point), 300), 'Zone To Location Heathrow -> Bath one way is no longer 300.');
	$check($is($price($zone_to_location, 'fixed_map', 'Bath', 'Heathrow', 2, $bath_point, $lhr_point), 530), 'Zone To Location return was not 530.');

	$bath_area = $area(51.3781, -2.3597);
	$lhr_area  = $area(51.4700, -0.4543);
	$zone_to_zone = $vehicle(array(
		'mptbm_price_based'                       => 'fixed_map',
		'mptbm_operation_area_fixed_map_type'     => 'zone_to_zone',
		'mptbm_fixed_map_area_to_area_price_info' => array(
			array('start_location' => $bath_area, 'end_location' => $lhr_area, 'price' => '230'),
			array('start_location' => $lhr_area, 'end_location' => $bath_area, 'price' => '300'),
		),
	));
	$bath_street = array('latitude' => 51.3900, 'longitude' => -2.3400); // inside the Bath area, not at the location pin
	$check($is($price($zone_to_zone, 'fixed_map', 'Bath', 'Heathrow', 1, $bath_street, $lhr_point), 230), 'Zone To Zone one way is no longer 230.');
	$check($is($price($zone_to_zone, 'fixed_map', 'Bath', 'Heathrow', 2, $bath_street, $lhr_point), 530), 'Zone To Zone return was not 530.');
	$check($is($price($zone_to_zone, 'fixed_map', 'Heathrow', 'Bath', 2, $lhr_point, $bath_street), 530), 'Zone To Zone Heathrow -> Bath return was not 530.');

	$zone_one = $vehicle(array(
		'mptbm_price_based'                       => 'fixed_map',
		'mptbm_operation_area_fixed_map_type'     => 'zone_to_zone',
		'mptbm_fixed_map_area_to_area_price_info' => array(
			array('start_location' => $bath_area, 'end_location' => $lhr_area, 'price' => '230'),
		),
	));
	$check($is($price($zone_one, 'fixed_map', 'Bath', 'Heathrow', 2, $bath_street, $lhr_point), 460), 'Zone To Zone without a reverse row was not 460.');
	// Outside every override row: the per-km fallback is unchanged (2 x 160 km, doubled for a return).
	$per_km = round(2 * MPTBM_Function::distance_in_unit(160000), 2);
	$check($is($price($zone_one, 'fixed_map', 'A', 'B', 2, array('latitude' => 53.0, 'longitude' => -1.0), $lhr_point), $per_km * 2), 'A trip outside the overrides lost its per-km return price.');
} finally {
	foreach ($made_posts as $id) {
		wp_delete_post($id, true);
	}
	foreach ($made_terms as $id) {
		wp_delete_term($id, 'locations');
	}
}

if ($failures) {
	echo "FAIL: {$checks} checks, " . count($failures) . " failed\n - " . implode("\n - ", $failures) . "\n";
	exit(1);
}
echo "PASS: {$checks} checks\n";
