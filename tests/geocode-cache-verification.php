<?php
/**
 * The public Google geocode cache (mptbm_geocode_cache_set) stores only results the server can match to the name.
 *
 * Anyone can write to the cache and the first entry for a name and area is kept for 90 days, so an unchecked
 * write could pin "JFK Airport" to 0,0 for every later visitor: the stop markers, the fixed route's endpoints
 * and the service-area check would all use it. A result is now stored only when the geocoder, searching near
 * the same bias point the browser used, ranks a place at that position first.
 * Every outbound request is stubbed (Photon, Google Geocoding): no network is used, no option is saved.
 *
 * Run with: wp --path=/var/www/html/magepeople eval-file wp-content/plugins/ecab-taxi-booking-manager/tests/geocode-cache-verification.php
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

if (!class_exists('MPTBM_Dependencies') || !class_exists('MPTBM_Function')) {
	echo "SKIPPED: E-cab Taxi Booking Manager is not active.\n";
	return;
}

/** Run an admin-ajax action and return the decoded JSON reply. */
$ajax = static function (string $action, array $post) {
	$_POST    = $post;
	$_REQUEST = $post;
	add_filter('wp_doing_ajax', '__return_true');
	$die = static function () {
		return static function () {
			throw new RuntimeException('ajax-done');
		};
	};
	add_filter('wp_die_ajax_handler', $die);
	ob_start();
	try {
		do_action($action);
	} catch (RuntimeException $e) {
		// wp_send_json() ended the request.
	}
	$out = (string) ob_get_clean();
	remove_filter('wp_die_ajax_handler', $die);
	remove_filter('wp_doing_ajax', '__return_true');
	$_POST = $_REQUEST = array();
	return json_decode($out, true);
};

// --- Stubbed geocoders ------------------------------------------------------------------------------------
// label => places [lat, lng, photon extent [west, north, east, south] | null]. Each answer is ranked by
// distance from the request's bias point, the way both geocoders favour nearby matches.
$suffix = strtolower(wp_generate_password(6, false));
$jfk_name = 'JFK Airport zz' . $suffix;
$victoria_name = 'Victoria Station zz' . $suffix;
$places = array(
	strtolower($jfk_name)      => array(array(40.6413, -73.7781, array(-73.8300, 40.6650, -73.7400, 40.6200))),
	strtolower($victoria_name) => array(array(51.4952, -0.1441, null), array(53.4875, -2.2425, null)), // London, Manchester
);
$http = array('photon' => 0, 'google' => 0, 'bias' => array());
$photon_down = false;
$google_on = false;
$respond = static function ($body) {
	return array('headers' => array(), 'body' => wp_json_encode($body), 'response' => array('code' => 200, 'message' => 'OK'), 'cookies' => array(), 'filename' => null);
};
$ranked = static function (string $label, float $lat, float $lng) use ($places): array {
	$list = $places[strtolower($label)] ?? array();
	usort($list, static function ($a, $b) use ($lat, $lng) {
		// Planar distance is enough to rank a handful of far-apart test places.
		return (($a[0] - $lat) ** 2 + ($a[1] - $lng) ** 2) <=> (($b[0] - $lat) ** 2 + ($b[1] - $lng) ** 2);
	});
	return $list;
};
$http_stub = static function ($pre, $args, $url) use (&$http, &$photon_down, $respond, $ranked) {
	$parts = wp_parse_url($url);
	parse_str($parts['query'] ?? '', $query);
	if (strpos($url, 'photon.komoot.io') !== false) {
		++$http['photon'];
		$http['bias'][] = array((float) $query['lat'], (float) $query['lon']);
		if ($photon_down) {
			return new WP_Error('http_request_failed', 'Photon down');
		}
		$features = array();
		foreach ($ranked((string) $query['q'], (float) $query['lat'], (float) $query['lon']) as $place) {
			$properties = array('name' => $query['q']);
			if ($place[2]) {
				$properties['extent'] = $place[2];
			}
			$features[] = array('geometry' => array('coordinates' => array($place[1], $place[0])), 'properties' => $properties);
		}
		return $respond(array('type' => 'FeatureCollection', 'features' => $features));
	}
	if (strpos($url, 'maps.googleapis.com/maps/api/geocode') !== false) {
		++$http['google'];
		$box = array_map('floatval', preg_split('/[|,]/', (string) $query['bounds']));
		$list = $ranked((string) $query['address'], ($box[0] + $box[2]) / 2, ($box[1] + $box[3]) / 2);
		if (!$list) {
			return $respond(array('status' => 'ZERO_RESULTS', 'results' => array()));
		}
		$results = array();
		foreach ($list as $place) {
			$results[] = array('geometry' => array('location' => array('lat' => $place[0], 'lng' => $place[1])));
		}
		return $respond(array('status' => 'OK', 'results' => $results));
	}
	return $pre;
};
add_filter('pre_http_request', $http_stub, 10, 3);

// Read-time settings only (nothing is saved): OpenStreetMap mode unless a test turns Google on.
$settings_filter = static function ($value) use (&$google_on) {
	$value = is_array($value) ? $value : array();
	$value['display_map'] = $google_on ? 'enable' : 'openstreetmap';
	$value['gmap_server_api_key'] = $google_on ? 'zz-test-key' : '';
	$value['gmap_api_key'] = '';
	return $value;
};
add_filter('option_mptbm_map_api_settings', $settings_filter);
add_filter('default_option_mptbm_map_api_settings', $settings_filter);

$key_method = new ReflectionMethod('MPTBM_Dependencies', 'geocode_cache_key');
$key_method->setAccessible(true);
$deps = (new ReflectionClass('MPTBM_Dependencies'))->newInstanceWithoutConstructor();
$cache_key = static function (string $name, $lat = null, $lon = null) use ($key_method, $deps) {
	return $key_method->invoke($deps, sanitize_text_field($name), $lat, $lon);
};

$saved_failure = get_transient('mptbm_geocode_failure');
$saved_denied = get_transient('mptbm_geocode_google_denied');
$saved_ip = $_SERVER['REMOTE_ADDR'] ?? null;
$ip = '198.51.100.' . wp_rand(10, 250);
$_SERVER['REMOTE_ADDR'] = $ip;
$rate_key = 'mptbm_geocode_set_' . md5($ip);
$used_keys = array();
$verdict_keys = static function () {
	global $wpdb;
	return $wpdb->get_col("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_mptbm\\_addr\\_%'");
};
$addr_before = $verdict_keys();

$nonce = wp_create_nonce('mptbm_geocode_cache');
$set = static function (string $name, $lat, $lng, $bias = null) use ($ajax, $nonce) {
	$post = array('nonce' => $nonce, 'q' => $name, 'result_lat' => (string) $lat, 'result_lng' => (string) $lng);
	if ($bias) {
		$post['lat'] = (string) $bias[0];
		$post['lon'] = (string) $bias[1];
	}
	return $ajax('wp_ajax_nopriv_mptbm_geocode_cache_set', $post);
};
$get = static function (string $name, $bias = null) use ($ajax, $nonce) {
	$post = array('nonce' => $nonce, 'q' => $name);
	if ($bias) {
		$post['lat'] = (string) $bias[0];
		$post['lon'] = (string) $bias[1];
	}
	return $ajax('wp_ajax_nopriv_mptbm_geocode_cache_get', $post);
};
$cached_at = static function ($reply, $lat, $lng): bool {
	return is_array($reply) && !empty($reply['success']) && abs((float) $reply['data']['lat'] - $lat) < 0.0001 && abs((float) $reply['data']['lng'] - $lng) < 0.0001;
};
$not_cached = static function ($reply): bool {
	return is_array($reply) && empty($reply['success']);
};

$new_york = array(40.71, -74.01);
$london = array(51.51, -0.13);

try {
	wp_set_current_user(0);
	delete_transient($rate_key);
	delete_transient('mptbm_geocode_google_denied');
	$used_keys[] = $cache_key($jfk_name, $new_york[0], $new_york[1]);
	$used_keys[] = $cache_key($victoria_name, $london[0], $london[1]);
	$used_keys[] = $cache_key($jfk_name);
	foreach ($used_keys as $k) {
		delete_transient($k);
	}

	// 1. The report: an unauthenticated write of 0,0 for "JFK Airport" with a New York bias is refused ...
	$reply = $set($jfk_name, 0, 0, $new_york);
	$check(is_array($reply) && empty($reply['success']), 'a 0,0 result for JFK Airport is refused');
	$check($not_cached($get($jfk_name, $new_york)), 'the next visitor does not receive 0,0 from the cache');
	$check(end($http['bias']) == array($new_york[0], $new_york[1]), 'the server searched near the bias point the browser used');

	// ... and a genuine visitor's result is then stored and served.
	$reply = $set($jfk_name, 40.6413, -73.7781, $new_york);
	$check(is_array($reply) && !empty($reply['success']), 'the genuine JFK result is accepted');
	$check($cached_at($get($jfk_name, $new_york), 40.6413, -73.7781), 'the next visitor receives the genuine JFK coordinates');

	// 2. A stored entry is still never replaced, even by another result inside the airport.
	$set($jfk_name, 40.6440, -73.7850, $new_york);
	$check($cached_at($get($jfk_name, $new_york), 40.6413, -73.7781), 'a cached place keeps its first coordinates');

	// 3. A name shared by two real places: only the one the bias area finds is accepted.
	$reply = $set($victoria_name, 53.4875, -2.2425, $london);
	$check(is_array($reply) && empty($reply['success']), 'Manchester Victoria is refused for a London-biased lookup');
	$check($not_cached($get($victoria_name, $london)), 'the London cache entry was not pinned to Manchester');
	$reply = $set($victoria_name, 51.4952, -0.1441, $london);
	$check(!empty($reply['success']) && $cached_at($get($victoria_name, $london), 51.4952, -0.1441), 'London Victoria is accepted near London');
	// Callers that pass no area keep the earlier rule: any result near the posted point.
	$check(MPTBM_Function::verify_place_coordinates($victoria_name, array('latitude' => 53.4875, 'longitude' => -2.2425))['verified'], 'the address check without an area is unchanged');

	// 4. Nothing is stored when no geocoder can check the result.
	$photon_down = true;
	$reply = $set($jfk_name, 40.6413, -73.7781);
	$check(is_array($reply) && empty($reply['success']) && $not_cached($get($jfk_name)), 'an unverifiable result is not stored');
	$photon_down = false;

	// 5. Google map mode (the mode the cache serves) verifies through the server-side Geocoding API.
	$google_on = true;
	delete_transient($cache_key($jfk_name));
	$google_before = $http['google'];
	$reply = $set($jfk_name, 0, 0);
	$check(is_array($reply) && empty($reply['success']) && $http['google'] > $google_before, 'Google mode checks the result with Google and refuses 0,0');
	$reply = $set($jfk_name, 40.6413, -73.7781);
	$check(!empty($reply['success']) && $cached_at($get($jfk_name), 40.6413, -73.7781), 'Google mode stores a matching result');
	$google_on = false;

	// 6. Entries written before this check are not served.
	$legacy_key = 'mptbm_geocode_' . md5(strtolower(sanitize_text_field($victoria_name)) . '|' . round($new_york[0], 2) . '|' . round($new_york[1], 2));
	set_transient($legacy_key, array('lat' => 0, 'lng' => 0), HOUR_IN_SECONDS);
	$check($not_cached($get($victoria_name, $new_york)), 'a pre-fix cache entry is no longer read');
	delete_transient($legacy_key);

	// 7. Malformed bias points are refused before any lookup.
	$before = $http['photon'] + $http['google'];
	$reply = $set($jfk_name . ' x', 40.6413, -73.7781, array(999, -73.9));
	$check(is_array($reply) && empty($reply['success']) && $http['photon'] + $http['google'] === $before, 'an out-of-range bias point is refused without a lookup');

	// 8. The per-client write cap still holds, and also caps the lookups one client can cause.
	set_transient($rate_key, 30, HOUR_IN_SECONDS);
	$before = $http['photon'] + $http['google'];
	$reply = $set($victoria_name . ' over', 51.4952, -0.1441, $london);
	$check(is_array($reply) && empty($reply['success']) && $http['photon'] + $http['google'] === $before, 'a client over the limit causes no lookup');
	$used_keys[] = $cache_key($victoria_name . ' over', $london[0], $london[1]);
	$used_keys[] = $cache_key($jfk_name . ' x', 999, -73.9);
} catch (Throwable $e) {
	$failures[] = 'Unexpected ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine();
} finally {
	$_POST = $_REQUEST = array();
	foreach ($used_keys as $k) {
		delete_transient($k);
	}
	delete_transient($rate_key);
	// Verdicts the address check cached during this run.
	foreach (array_diff($verdict_keys(), $addr_before) as $option) {
		delete_transient(substr($option, strlen('_transient_')));
	}
	foreach (array('mptbm_geocode_failure' => $saved_failure, 'mptbm_geocode_google_denied' => $saved_denied) as $name => $value) {
		if (false === $value) {
			delete_transient($name);
		} else {
			set_transient($name, $value, HOUR_IN_SECONDS);
		}
	}
	remove_filter('pre_http_request', $http_stub, 10);
	remove_filter('option_mptbm_map_api_settings', $settings_filter);
	remove_filter('default_option_mptbm_map_api_settings', $settings_filter);
	if (null !== $saved_ip) {
		$_SERVER['REMOTE_ADDR'] = $saved_ip;
	}
}

if ($failures) {
	echo "FAILED (" . count($failures) . " of $checks checks):\n - " . implode("\n - ", $failures) . "\n";
	exit(1);
}
echo "OK ($checks checks)\n";
