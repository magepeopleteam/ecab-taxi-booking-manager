<?php
/**
 * Combined Pricing + Manual Routes on the map booking form, and the vehicle editor screen.
 *
 * Support report (2.2.11 / 2.2.12):
 * 1. A Manual Routes vehicle could not be published: with the block editor active on the
 *    Transportation screen, the plugin's top bar covers the editor header and its Public /
 *    Publish actions need the classic form, so every click did nothing.
 * 2. A Combined Pricing vehicle with Manual Pricing ON priced Caen -> CDG per km (523.49) on
 *    the normal map form instead of its 489 route. The route rows were only read by the
 *    separate manual-location form, although the editor says "Routes not covered here fall
 *    back to the active pricing model".
 *
 * Locations, vehicles and settings are throwaway and restored at the end.
 *
 * Run with: wp --path=/var/www/html/magepeople eval-file wp-content/plugins/ecab-taxi-booking-manager/tests/combined-manual-route-price.php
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
$vehicle    = static function (string $title, array $meta) use (&$made_posts): int {
	$id = (int) wp_insert_post(array('post_type' => 'mptbm_rent', 'post_status' => 'publish', 'post_title' => $title));
	$meta += array(
		'mptbm_price_display_type'             => 'normal',
		'mptbm_display_taxi_base_fare_pricing' => 'off',
		'mptbm_hour_price'                     => 0,
		'mptbm_km_price'                       => 2.2,
	);
	foreach ($meta as $key => $value) {
		update_post_meta($id, $key, $value);
	}
	$made_posts[] = $id;
	return $id;
};
$location = static function (string $name, string $geo) use (&$made_terms): string {
	$term = wp_insert_term($name, 'locations');
	if (is_wp_error($term)) {
		$term = get_term_by('name', $name, 'locations');
		$term_id = $term ? (int) $term->term_id : 0;
	} else {
		$term_id = (int) $term['term_id'];
		$made_terms[] = $term_id;
	}
	if ('' !== $geo) {
		update_term_meta($term_id, 'mptbm_geo_location', $geo);
	}
	return get_term($term_id)->slug;
};
// Price one trip the way the search binds its pricing mode.
$price = static function (int $id, array $from, array $to, string $mode = 'dynamic', int $two_way = 1, string $start = 'map pickup', string $end = 'map drop-off') {
	$bind = static function () use ($mode) {
		return $mode;
	};
	add_filter('mptbm_original_price_based', $bind, 99);
	try {
		// 237.95 km by road, as the map reports Caen -> CDG.
		return MPTBM_Function::get_price($id, 237950, 9000, $start, $end, 0, $two_way, 0, null, $from, $to);
	} finally {
		remove_filter('mptbm_original_price_based', $bind, 99);
	}
};
$near = static function (float $lat, float $lng): array {
	return array('latitude' => $lat, 'longitude' => $lng);
};

$caen_point    = $near(49.1832, -0.3712);  // ~50 m from the Caen location
$cdg_point     = $near(49.0101, 2.5484);   // ~60 m from the CDG location
$caen_suburb   = $near(49.2200, -0.3707);  // ~4 km north of the Caen location
$rouen_point   = $near(49.4432, 1.0999);   // no route
$per_km        = round(2.2 * 237.95, 2);

$settings_backup = get_option('mp_global_settings', null);

try {
	$caen = $location('Caen MPTBM Test', '49.1829,-0.3707');
	$cdg  = $location('Aeroport CDG MPTBM Test', '49.0097,2.5479');
	$bare = $location('No Coords MPTBM Test', '');
	$routes = array(
		array('start_location' => $caen, 'end_location' => $cdg, 'price' => '489'),
		array('start_location' => $cdg, 'end_location' => $caen, 'price' => '489'),
		array('start_location' => $bare, 'end_location' => $cdg, 'price' => '300'),
	);

	$combined = $vehicle('Combined Manual Test', array(
		'mptbm_price_based'                => 'inclusive',
		'mptbm_inclusive_manual_locations' => 'on',
		'mptbm_terms_price_info'           => $routes,
	));

	// ---- 2. Map form (dynamic search) uses the matching manual route ----
	$check(abs((float) $price($combined, $caen_point, $cdg_point) - 489) < 0.01, 'Caen -> CDG on the map form was not priced at its 489 manual route.');
	$check(abs((float) $price($combined, $cdg_point, $caen_point) - 489) < 0.01, 'CDG -> Caen on the map form was not priced at its 489 manual route.');
	$check(abs((float) $price($combined, $caen_point, $cdg_point, 'dynamic', 2) - 978) < 0.01, 'A Caen -> CDG return trip was not priced at twice the route (978).');
	$check(MPTBM_Function::fixed_route_found($combined), 'A matched manual route was not flagged as a fixed-route match.');

	// Everything else keeps the per-km price.
	$check(abs((float) $price($combined, $caen_point, $rouen_point) - $per_km) < 0.01, 'A trip with no manual route lost its per-km price.');
	$check(!MPTBM_Function::fixed_route_found($combined), 'A per-km trip was flagged as a fixed-route match.');
	$check(abs((float) $price($combined, $caen_suburb, $cdg_point) - $per_km) < 0.01, 'A pickup 4 km from the Caen location matched its route (radius is 1 km).');
	$check(abs((float) $price($combined, array(), array()) - $per_km) < 0.01, 'A search without coordinates did not keep the per-km price.');
	$check(abs((float) $price($combined, $near(49.0, -0.5), $cdg_point) - $per_km) < 0.01, 'A location with no coordinates matched a route.');

	// Manual Pricing OFF: per km, even on a configured route.
	$off = $vehicle('Combined Manual Off Test', array(
		'mptbm_price_based'                => 'inclusive',
		'mptbm_inclusive_manual_locations' => 'off',
		'mptbm_terms_price_info'           => $routes,
	));
	$check(abs((float) $price($off, $caen_point, $cdg_point) - $per_km) < 0.01, 'Manual Pricing OFF still used the manual route on the map form.');

	// A route row with no price never turns the trip free.
	$zero = $vehicle('Combined Manual Zero Test', array(
		'mptbm_price_based'                => 'inclusive',
		'mptbm_inclusive_manual_locations' => 'on',
		'mptbm_terms_price_info'           => array(array('start_location' => $caen, 'end_location' => $cdg, 'price' => '')),
	));
	$check(abs((float) $price($zero, $caen_point, $cdg_point) - $per_km) < 0.01, 'A route row without a price overrode the per-km fare.');

	// A per-km-only vehicle with leftover route rows is untouched.
	$distance = $vehicle('Distance Leftover Rows Test', array(
		'mptbm_price_based'                => 'distance',
		'mptbm_inclusive_manual_locations' => 'on',
		'mptbm_terms_price_info'           => $routes,
	));
	$check(abs((float) $price($distance, $caen_point, $cdg_point) - $per_km) < 0.01, 'A Distance-priced vehicle picked up manual route prices.');

	// The manual-location form is unchanged (matches by location, no coordinates).
	$check(abs((float) $price($combined, array(), array(), 'manual', 1, $caen, $cdg) - 489) < 0.01, 'The manual-location form no longer prices Caen -> CDG at 489.');

	// ---- 1. The Transportation screen always opens in the classic editor it is built on ----
	// MPTBM_Admin registers its filter only in wp-admin; register it the same way here.
	$admin_source = (string) file_get_contents(MPTBM_PLUGIN_DIR . '/Admin/MPTBM_Admin.php');
	$check((bool) preg_match("/add_filter\('use_block_editor_for_post_type',\s*\[\\\$this,\s*'disable_gutenberg'\],\s*100,\s*2\)/", $admin_source), 'MPTBM_Admin no longer registers disable_gutenberg at priority 100.');
	$admin = new MPTBM_Admin();
	$own_filter = !has_filter('use_block_editor_for_post_type', array($admin, 'disable_gutenberg'));
	if ($own_filter) {
		add_filter('use_block_editor_for_post_type', array($admin, 'disable_gutenberg'), 100, 2);
	}
	$settings = is_array($settings_backup) ? $settings_backup : array();
	$settings['disable_block_editor'] = 'no';
	update_option('mp_global_settings', $settings);
	$check(false === use_block_editor_for_post_type('mptbm_rent'), 'With "Disable Block/Gutenberg Editor" = No, Transportation opened in the block editor.');
	$force_blocks = static function () {
		return true;
	};
	add_filter('use_block_editor_for_post_type', $force_blocks, 50);
	$check(false === use_block_editor_for_post_type('mptbm_rent'), 'Another plugin forcing the block editor reached the Transportation screen.');
	remove_filter('use_block_editor_for_post_type', $force_blocks, 50);
	$check(true === $admin->disable_gutenberg(true, 'post'), 'The Transportation rule changed the editor of an unrelated post type.');
	if ($own_filter) {
		remove_filter('use_block_editor_for_post_type', array($admin, 'disable_gutenberg'), 100);
	}
} finally {
	foreach ($made_posts as $id) {
		$product_id = (int) get_post_meta($id, 'link_wc_product', true);
		if ($product_id) {
			wp_delete_post($product_id, true);
		}
		wp_delete_post($id, true);
	}
	foreach ($made_terms as $term_id) {
		wp_delete_term($term_id, 'locations');
	}
	if (null === $settings_backup) {
		delete_option('mp_global_settings');
	} else {
		update_option('mp_global_settings', $settings_backup);
	}
}

if ($failures) {
	WP_CLI::error(sprintf("%d of %d combined-manual-route checks failed:\n- %s", count($failures), $checks, implode("\n- ", $failures)));
}
WP_CLI::success(sprintf('All %d combined-manual-route checks passed.', $checks));
