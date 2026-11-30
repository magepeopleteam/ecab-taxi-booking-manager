<?php
/**
 * Visitor booking text never becomes markup on the order screens.
 *
 * sanitize_text_field() / wp_strip_all_tags() keep "< div id=...>" (PHP's strip_tags() does not
 * treat "<" followed by a space as a tag), and WooCommerce prints visible order item meta through
 * wp_kses_post(), which does: the text became real elements in wp-admin. Place names, extra stops
 * and the chauffeur fields are now stored as plain text without "<" or ">", and booking lines saved
 * by an earlier version are shown as text. Drives the real search pipeline, the WooCommerce cart and
 * order line item writer; every post, product and order it makes is deleted. No network is used.
 *
 * Run with: wp --path=/var/www/html/magepeople eval-file wp-content/plugins/ecab-taxi-booking-manager/tests/booking-text-markup.php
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

$payload = '< div id="tagsdiv-post_tag">< /div>< div class="tagsdiv" id="x&quot;&gt;&lt;img src=x onerror=alert(document.domain)&gt;">< textarea class="the-tags">a< /textarea>< ul class="tagchecklist">< /ul>< /div>';
// True when a string, printed the way WooCommerce prints item meta, contains a real element.
$has_markup = static function (string $html): bool {
	return (bool) preg_match('/<(div|textarea|ul|img|svg|script)\b/i', $html);
};
// True when visitor text came out as a real tag (WooCommerce's own wrappers do not count).
$has_injected = static function (string $html): bool {
	return (bool) preg_match('/<[a-z][^>]*(tagsdiv|the-tags|tagchecklist|zzflight|zzterminal|zzstop|onerror|onload|javascript:)/i', $html);
};
// Every visible meta row of an order, rendered as the admin order screen does.
$admin_render = static function (WC_Order $order): string {
	$html = '';
	foreach ($order->get_items() as $item) {
		foreach ($item->get_formatted_meta_data() as $meta) {
			$html .= '<td>' . wp_kses_post(force_balance_tags($meta->display_value)) . '</td>';
		}
	}
	return $html;
};

$made_posts  = array();
$made_orders = array();
$made_users  = array();
$saved_post  = $_POST;
$saved_req   = $_REQUEST;
$saved_ip    = $_SERVER['REMOTE_ADDR'] ?? null;

try {
	/* 1. The helper. */
	$check(method_exists('MPTBM_Function', 'plain_text'), 'MPTBM_Function::plain_text() is missing.');
	if (method_exists('MPTBM_Function', 'plain_text')) {
		$clean = MPTBM_Function::plain_text($payload);
		$check(false === strpbrk($clean, '<>'), 'plain_text() kept an angle bracket: ' . $clean);
		$check(!$has_markup(wp_kses_post($clean)), 'plain_text() output still becomes markup through wp_kses_post().');
		foreach (array(
			'221B Baker Street, London NW1 6XE, UK',
			'Heathrow Airport (LHR), Hounslow TW6, UK',
			'Marks &amp; Spencer, Oxford St',
			'Café Zürich – Bahnhofstrasse 1',
			'Terminal 5',
			'BA 142',
			'+44 7700 900123',
			"O'Hare International Airport",
		) as $real) {
			$check($real === MPTBM_Function::plain_text($real), 'plain_text() changed a real value: ' . $real . ' => ' . MPTBM_Function::plain_text($real));
		}
		$check('A B' === MPTBM_Function::plain_text("  A \t\n B  "), 'plain_text() did not fold whitespace.');
		$check('' === MPTBM_Function::plain_text(array('x')), 'plain_text() accepted an array.');
		$check('' === MPTBM_Function::plain_text(null), 'plain_text() did not return "" for null.');
		$check('<b>' !== MPTBM_Function::plain_text('<b>x</b>') && 'x' === MPTBM_Function::plain_text('<b>x</b>'), 'plain_text() kept a real tag.');
	}

	if (!function_exists('wc_load_cart') || !class_exists('MPTBM_Hidden_Product') || !class_exists('MPTBM_Woocommerce')) {
		throw new RuntimeException('WooCommerce is not active: the cart and order checks did not run.');
	}

	$vehicle = (int) wp_insert_post(array('post_type' => 'mptbm_rent', 'post_status' => 'publish', 'post_title' => 'Markup Guard Hourly Taxi'));
	foreach (array('mptbm_price_based' => 'fixed_hourly', 'mptbm_hour_price' => 30, 'mptbm_price_display_type' => 'normal') as $key => $value) {
		update_post_meta($vehicle, $key, $value);
	}
	$made_posts[] = $vehicle;
	$product = MPTBM_Hidden_Product::get_or_create_wc_product($vehicle);

	/* 2. The search quote (the reported hourly search, as a guest). */
	wp_set_current_user(0);
	$_SERVER['REMOTE_ADDR'] = '198.51.100.' . wp_rand(2, 250);
	delete_transient('mptbm_route_rate_' . md5($_SERVER['REMOTE_ADDR']));
	$search = null;
	foreach ($GLOBALS['wp_filter']['wp_ajax_nopriv_get_mptbm_map_search_result']->callbacks ?? array() as $callbacks) {
		foreach ($callbacks as $callback) {
			$search = is_array($callback['function']) ? $callback['function'][0] : $search;
		}
	}
	$check(is_object($search), 'The search handler is not registered (test setup).');
	$_POST = array(
		'price_based' => 'fixed_hourly', 'mptbm_original_price_base' => 'fixed_hourly',
		'start_place' => wp_slash($payload), 'end_place' => wp_slash('Union < b>Square'), 'fixed_time' => '2',
		'start_date' => gmdate('Y-m-d', time() + 5 * DAY_IN_SECONDS), 'start_time' => '10.00', 'two_way' => '1',
		'mptbm_extra_stop_place' => array(wp_slash('< img src=x onerror=alert(1)>Stop')),
	);
	$_REQUEST = $_POST;
	$render = new ReflectionMethod($search, 'render_search_results');
	$render->setAccessible(true);
	$level = ob_get_level();
	ob_start();
	$render->invoke($search);
	$results = '';
	while (ob_get_level() > $level) {
		$results .= (string) ob_get_clean();
	}
	$quote = MPTBM_Function::get_search_context();
	$check(isset($quote['start_place']) && false === strpbrk($quote['start_place'], '<>'), 'The quote stored the pickup with angle brackets (the reported bug).');
	$check(isset($quote['end_place']) && 'Union bSquare' === $quote['end_place'], 'The quote drop-off is not plain text: ' . ($quote['end_place'] ?? 'missing'));
	$check(false !== strpos($results, 'Markup Guard Hourly Taxi'), 'The hourly vehicle is no longer offered for a normal hourly search.');
	foreach ((array) ($quote['extra_stop_places'] ?? array()) as $stop) {
		$check(false === strpbrk((string) $stop, '<>'), 'The quote stored an extra stop with angle brackets.');
	}

	/* 3. The checkout gate still accepts the posted names the result page echoes back. */
	$gate = MPTBM_Function::get_checkout_search_context($payload, 'Union < b>Square', 'fixed_hourly');
	$check(!is_wp_error($gate), 'The checkout gate refused the names of its own quote: ' . (is_wp_error($gate) ? $gate->get_error_message() : ''));
	$check(is_wp_error(MPTBM_Function::get_checkout_search_context('Somewhere Else', 'Union Square', 'fixed_hourly')), 'The checkout gate accepted a different pickup.');

	/* 4. The WooCommerce cart line and the order item meta. */
	wc_load_cart();
	WC()->cart->empty_cart();
	wc_clear_notices();
	$chauffeur = array(
		'mptbm_flight_number'        => '< div class="tagsdiv" id="zzflight">BA 142',
		'mptbm_airport_terminal'     => '< div class="tagsdiv" id="zzterminal">',
		'mptbm_nameboard_text'       => '< a href="javascript:alert(1)">Mr Smith',
		'mptbm_lead_passenger_name'  => '< svg onload=alert(1)>Jane',
		'mptbm_lead_passenger_phone' => '< img src=x onerror=alert(1)>+447700900123',
	);
	$_POST = array_merge(array(
		'mptbm_start_place' => wp_slash($payload), 'mptbm_end_place' => wp_slash('Union < b>Square'),
		'mptbm_original_price_base' => 'fixed_hourly', 'transport_quantity' => 1,
	), array_map('wp_slash', $chauffeur));
	$_REQUEST = $_POST;
	$key  = WC()->cart->add_to_cart($product, 1);
	$line = $key ? WC()->cart->get_cart_item($key) : array();
	$check((bool) $key, 'A normal hourly booking could not be added to the cart: ' . implode(' | ', wp_list_pluck(wc_get_notices('error'), 'notice')));
	foreach (array_merge(array('mptbm_start_place', 'mptbm_end_place'), array_keys($chauffeur)) as $field) {
		$check(isset($line[$field]) && false === strpbrk((string) $line[$field], '<>'), "The cart line kept angle brackets in {$field}.");
	}
	$check('div class="tagsdiv" id="zzflight"BA 142' === ($line['mptbm_flight_number'] ?? ''), 'The flight number is not the posted text minus its angle brackets: ' . ($line['mptbm_flight_number'] ?? 'missing'));
	$check(30.0 * 2 === (float) ($line['mptbm_tp'] ?? -1), 'The hourly fare changed: ' . ($line['mptbm_tp'] ?? 'missing'));

	if ($key) {
		// A cart line saved by 2.2.11 still holds the markup: the order writer cleans it again.
		WC()->cart->cart_contents[$key]['mptbm_start_place'] = $payload;
		WC()->cart->cart_contents[$key]['mptbm_extra_stop_places'] = array('< div class="tagsdiv" id="zzstop">');
		$order = wc_create_order();
		$made_orders[] = $order->get_id();
		WC()->checkout()->create_order_line_items($order, WC()->cart);
		$order->save();
		$html = $admin_render(wc_get_order($order->get_id()));
		$check('' !== $html, 'The order has no visible booking meta (test setup).');
		$check(!$has_markup($html) && !$has_injected($html), 'The admin order screen prints visitor text as markup (the reported bug): ' . substr($html, 0, 300));
		$check(false !== strpos($html, 'Union bSquare'), 'The drop-off is missing from the order screen.');
		foreach ($order->get_items() as $item) {
			foreach (array('_mptbm_start_place', '_mptbm_end_place', '_mptbm_flight_number', '_mptbm_lead_passenger_name') as $meta_key) {
				$check(false === strpbrk((string) $item->get_meta($meta_key), '<>'), "Hidden order item meta {$meta_key} kept angle brackets.");
			}
		}
		// Customer emails and the account pages use the same display values.
		ob_start();
		wc_display_item_meta(current($order->get_items()));
		$customer_html = (string) ob_get_clean();
		$check(false !== strpos($customer_html, 'Union bSquare'), 'wc_display_item_meta() no longer shows the booking (test setup).');
		$check(!$has_injected($customer_html), 'wc_display_item_meta() prints visitor text as markup.');
	}

	/* 5. Orders saved by an earlier version are shown as text; real markup is left alone. */
	$legacy = wc_create_order();
	$made_orders[] = $legacy->get_id();
	$taxi_item = new WC_Order_Item_Product();
	$taxi_item->set_props(array('product_id' => $product, 'name' => 'Legacy taxi', 'quantity' => 1, 'total' => 30));
	$taxi_item->add_meta_data('Pickup Location', $payload);
	$taxi_item->add_meta_data('Base Distance Price', wp_kses_post(wc_price(12)));
	$taxi_item->add_meta_data('Stoppage', 'Coffee &amp; Co (15 min) — ' . wp_kses_post(wc_price(3)));
	$taxi_item->add_meta_data('_mptbm_id', $vehicle);
	$legacy->add_item($taxi_item);
	$other_item = new WC_Order_Item_Product();
	$other_item->set_props(array('name' => 'Another plugin item', 'quantity' => 1, 'total' => 1));
	$other_item->add_meta_data('Note', 'plain < b>text');
	$legacy->add_item($other_item);
	$legacy->save();
	$legacy = wc_get_order($legacy->get_id());
	$rows = array();
	foreach ($legacy->get_items() as $item) {
		foreach ($item->get_formatted_meta_data() as $meta) {
			$rows[$item->get_name() . '|' . $meta->key] = wp_kses_post(force_balance_tags($meta->display_value));
		}
	}
	$check(isset($rows['Legacy taxi|Pickup Location']) && !$has_markup($rows['Legacy taxi|Pickup Location']) && !$has_injected($rows['Legacy taxi|Pickup Location']), 'A booking line saved by 2.2.11 still prints its pickup as markup.');
	$check(isset($rows['Legacy taxi|Pickup Location']) && false !== strpos($rows['Legacy taxi|Pickup Location'], '&lt; div'), 'The legacy pickup is no longer readable as text.');
	$check(isset($rows['Legacy taxi|Base Distance Price']) && false !== strpos($rows['Legacy taxi|Base Distance Price'], '<span class="woocommerce-Price-amount'), 'Price markup in a booking line is no longer rendered.');
	$check(isset($rows['Legacy taxi|Stoppage']) && false !== strpos($rows['Legacy taxi|Stoppage'], '<span class="woocommerce-Price-amount'), 'The stoppage price markup is no longer rendered.');
	$untouched = !method_exists('MPTBM_Function', 'order_item_meta_display_value') ? 'missing' : MPTBM_Function::order_item_meta_display_value('kept', (object) array('key' => 'Note', 'value' => 'plain < b>text'), $other_item);
	$check('kept' === $untouched, 'The display guard changed an item that is not a taxi booking.');
	$check(has_filter('woocommerce_order_item_display_meta_value', array('MPTBM_Function', 'order_item_meta_display_value')), 'The display guard is not hooked.');

	/* 6. A change request from the app becomes an order note, which wp-admin prints through kses. */
	if (class_exists('MPTBM_App_Booking') && null === MPTBM_App_Booking::available()) {
		$customer_id = (int) wp_insert_user(array('user_login' => 'zzmk_' . wp_generate_password(6, false), 'user_pass' => wp_generate_password(20), 'user_email' => 'zzmk-' . wp_generate_password(6, false) . '@example.com', 'role' => 'customer'));
		$made_users[] = $customer_id;
		$owned = wc_create_order(array('customer_id' => $customer_id));
		$made_orders[] = $owned->get_id();
		$owned_item = new WC_Order_Item_Product();
		$owned_item->set_props(array('product_id' => $product, 'name' => 'App taxi', 'quantity' => 1, 'total' => 30));
		$owned_item->add_meta_data('_mptbm_id', $vehicle);
		$owned->add_item($owned_item);
		$owned->set_status('processing');
		$owned->save();
		$change = MPTBM_App_Booking::request_change($owned->get_id(), $customer_id, "Please pick me up at\n" . $payload);
		if (is_wp_error($change) && 'mptbm_app_changes_unsupported' === $change->get_error_code()) {
			echo "NOTE: app change requests are off on this site (PRO inactive); section 6 skipped.\n";
		} else {
			$check(!is_wp_error($change), 'A normal app change request was refused: ' . (is_wp_error($change) ? $change->get_error_message() : ''));
			$notes = wc_get_order_notes(array('order_id' => $owned->get_id()));
			$note_html = '';
			foreach ($notes as $note) {
				$note_html .= wpautop(wptexturize(wp_kses_post($note->content)));
			}
			$check(false !== strpos($note_html, 'Please pick me up at'), 'The change request note is missing (test setup).');
			$check(!$has_markup($note_html) && !$has_injected($note_html), 'The app change request prints as markup in the order notes: ' . substr($note_html, 0, 200));
			$check(false === strpbrk((string) wc_get_order($owned->get_id())->get_meta('_mptbm_modification_request'), '<>'), 'The stored change request kept angle brackets.');
		}
	}

	/* 7. The rush fee window is measured in the site's own time zone. */
	$saved_tz       = get_option('timezone_string');
	$saved_offset   = get_option('gmt_offset');
	$saved_settings = get_option('mptbm_general_settings', null);
	try {
		update_option('timezone_string', 'Asia/Dhaka'); // UTC+6, no daylight saving.
		$settings = is_array($saved_settings) ? $saved_settings : array();
		$settings['rush_booking_hours'] = 4;
		$settings['rush_booking_fee']   = 25;
		$settings['airport_pickup_fee'] = 0;
		update_option('mptbm_general_settings', $settings);
		$rush = static function (int $hours_ahead): float {
			$fees = MPTBM_Function::calculate_surcharges(0, array('start_place' => 'Main Street', 'end_place' => 'Park Road', 'booking_datetime' => wp_date('Y-m-d H:i', time() + $hours_ahead * HOUR_IN_SECONDS)));
			return (float) $fees['rush_fee'];
		};
		$check(25.0 === $rush(3), 'A pickup 3 hours ahead on a UTC+6 site paid no rush fee (the window was read as UTC).');
		$check(0.0 === $rush(5), 'A pickup 5 hours ahead on a UTC+6 site paid the rush fee.');
	} finally {
		update_option('timezone_string', $saved_tz);
		update_option('gmt_offset', $saved_offset);
		if (null === $saved_settings) {
			delete_option('mptbm_general_settings');
		} else {
			update_option('mptbm_general_settings', $saved_settings);
		}
	}
} catch (Throwable $e) {
	$failures[] = get_class($e) . ': ' . $e->getMessage();
} finally {
	$_POST    = $saved_post;
	$_REQUEST = $saved_req;
	if (null === $saved_ip) {
		unset($_SERVER['REMOTE_ADDR']);
	} else {
		$_SERVER['REMOTE_ADDR'] = $saved_ip;
	}
	if (function_exists('WC') && WC()->cart) {
		WC()->cart->empty_cart();
		wc_clear_notices();
	}
	MPTBM_Function::set_search_context(array());
	foreach ($made_orders as $order_id) {
		$order = wc_get_order($order_id);
		if ($order) {
			$order->delete(true);
		}
	}
	if ($made_users) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		foreach ($made_users as $user_id) {
			wp_delete_user($user_id);
		}
	}
	foreach ($made_posts as $post_id) {
		$product_id = (int) get_post_meta($post_id, 'link_wc_product', true);
		if ($product_id) {
			wp_delete_post($product_id, true);
		}
		wp_delete_post($post_id, true);
	}
}

if ($failures) {
	WP_CLI::error(sprintf("%d of %d booking text markup checks failed:\n- %s", count($failures), $checks, implode("\n- ", $failures)));
}
WP_CLI::success(sprintf('All %d booking text markup checks passed.', $checks));
