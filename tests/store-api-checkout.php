<?php
/**
 * Taxi bookings through the WooCommerce Store API: the checkout block and the Apple Pay /
 * Google Pay express buttons (WooPayments, Stripe) place orders through /wc/store/v1/checkout,
 * which never runs the classic form's woocommerce_after_checkout_validation.
 *
 * - The booking keeps its trip details (pickup date/time, places, chauffeur fields) and gets
 *   its booking record, as on the classic checkout.
 * - A vehicle taken since it was added to the cart is refused before an order is created or
 *   paid, as the classic checkout refuses it.
 * - If the vehicle is taken in the moment between that check and the booking write, the
 *   checkout stops: the order is not marked paid without a charge. Before the fix eCab set it
 *   on-hold, which the Store API read as "no payment needed" and completed as paid.
 *
 * Uses Direct bank transfer as the gateway (the express buttons post to the same endpoint and
 * fire the same hooks). Every post, product, order and option it touches is restored. No network.
 *
 * Run with: wp --path=/var/www/html/magepeople eval-file wp-content/plugins/ecab-taxi-booking-manager/tests/store-api-checkout.php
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

if (!function_exists('wc_load_cart') || !class_exists('MPTBM_Hidden_Product') || !class_exists('MPTBM_Woocommerce') || !class_exists('Automattic\\WooCommerce\\StoreApi\\StoreApi')) {
	WP_CLI::error('WooCommerce (with the Store API) and E-cab must be active.');
}

$unavailable = 'The selected vehicle is no longer available for this time. Please choose another vehicle.';
$made_posts  = array();
$made_orders = array();
$saved_post  = $_POST;
$saved_req   = $_REQUEST;
$saved_ip    = $_SERVER['REMOTE_ADDR'] ?? null;
$saved_bacs  = get_option('woocommerce_bacs_settings', null);
$no_nonce = '__return_true';
$no_mail  = static function () {
	return true;
};

/** The MPTBM_Woocommerce instance the plugin registered. */
$wc = null;
foreach ($GLOBALS['wp_filter']['woocommerce_after_checkout_validation']->callbacks ?? array() as $callbacks) {
	foreach ($callbacks as $callback) {
		if (is_array($callback['function']) && $callback['function'][0] instanceof MPTBM_Woocommerce) {
			$wc = $callback['function'][0];
		}
	}
}

/** Vehicle, its mirror product, and a quoted search for it (as a guest). */
$make_vehicle = static function (string $title) use (&$made_posts): array {
	$vehicle = (int) wp_insert_post(array('post_type' => 'mptbm_rent', 'post_status' => 'publish', 'post_title' => $title));
	foreach (array('mptbm_price_based' => 'fixed_hourly', 'mptbm_hour_price' => 45, 'mptbm_price_display_type' => 'normal') as $key => $value) {
		update_post_meta($vehicle, $key, $value);
	}
	$made_posts[] = $vehicle;
	return array($vehicle, MPTBM_Hidden_Product::get_or_create_wc_product($vehicle));
};
$search_handler = null;
foreach ($GLOBALS['wp_filter']['wp_ajax_nopriv_get_mptbm_map_search_result']->callbacks ?? array() as $callbacks) {
	foreach ($callbacks as $callback) {
		$search_handler = is_array($callback['function']) ? $callback['function'][0] : $search_handler;
	}
}
$pickup_day = gmdate('Y-m-d', time() + 9 * DAY_IN_SECONDS);
$search = static function () use ($search_handler, $pickup_day): void {
	$_POST = array(
		'price_based' => 'fixed_hourly', 'mptbm_original_price_base' => 'fixed_hourly',
		'start_place' => 'Fort Lauderdale-Hollywood International Airport (FLL)', 'end_place' => 'PortMiami, Miami, FL',
		'fixed_time' => '2', 'start_date' => $pickup_day, 'start_time' => '10.00', 'two_way' => '1',
	);
	$_REQUEST = $_POST;
	$render = new ReflectionMethod($search_handler, 'render_search_results');
	$render->setAccessible(true);
	$level = ob_get_level();
	ob_start();
	$render->invoke($search_handler);
	while (ob_get_level() > $level) {
		ob_end_clean();
	}
};
$chauffeur = array('mptbm_flight_number' => 'AA 1234', 'mptbm_lead_passenger_name' => 'Silvia Fernandez', 'mptbm_lead_passenger_phone' => '+1 305 555 0100');
$add_ride = static function (int $product) use ($chauffeur) {
	WC()->cart->empty_cart();
	wc_clear_notices();
	$_POST = array_merge(array(
		'mptbm_start_place' => 'Fort Lauderdale-Hollywood International Airport (FLL)', 'mptbm_end_place' => 'PortMiami, Miami, FL',
		'mptbm_original_price_base' => 'fixed_hourly', 'transport_quantity' => 1,
	), $chauffeur);
	$_REQUEST = $_POST;
	$key = WC()->cart->add_to_cart($product, 1);
	WC()->cart->calculate_totals();
	return $key;
};
/** POST /wc/store/v1/checkout as an express payment sheet would, with the billing it supplies. */
$store_checkout = static function (): WP_REST_Response {
	$_POST    = array();
	$_REQUEST = array();
	$request  = new WP_REST_Request('POST', '/wc/store/v1/checkout');
	$request->set_header('Content-Type', 'application/json');
	$request->set_body(wp_json_encode(array(
		'billing_address' => array(
			'first_name' => 'Silvia', 'last_name' => 'Fernandez', 'email' => 'zz-store-api@example.com', 'phone' => '+13055550100',
			'address_1' => '1 Main St', 'city' => 'Miami', 'state' => 'FL', 'postcode' => '33101', 'country' => 'US',
		),
		'payment_method' => 'bacs',
	)));
	// A refused checkout throws out of do_action(), which leaves its name on WordPress's
	// current-filter stack; the real request ends there, so put the stack back.
	$stack    = $GLOBALS['wp_current_filter'];
	$response = rest_ensure_response(rest_do_request($request));
	$GLOBALS['wp_current_filter'] = $stack;
	return $response;
};
$bookings_for = static function (int $order_id): array {
	return get_posts(array('post_type' => 'mptbm_booking', 'post_status' => 'any', 'fields' => 'ids', 'posts_per_page' => -1, 'meta_key' => 'mptbm_order_id', 'meta_value' => $order_id));
};
/** Orders created by this run after $floor, newest first. */
$new_orders = static function (int $floor): array {
	return array_values(array_filter(wc_get_orders(array('limit' => 20, 'orderby' => 'ID', 'order' => 'DESC', 'return' => 'ids', 'status' => array_merge(array_keys(wc_get_order_statuses()), array('checkout-draft')))), static function ($id) use ($floor) {
		return $id > $floor;
	}));
};
/** Errors the Store API availability check adds for a cart (none when the check is missing). */
$cart_errors = static function ($cart) use (&$wc): WP_Error {
	$errors = new WP_Error();
	if ($wc && method_exists($wc, 'store_api_cart_errors')) {
		$wc->store_api_cart_errors($errors, $cart);
	}
	return $errors;
};
$paid_without_charge = static function (WC_Order $order): bool {
	$notes = wp_list_pluck(wc_get_order_notes(array('order_id' => $order->get_id())), 'content');
	return $order->is_paid() || in_array('Payment complete.', $notes, true);
};

try {
	$check($wc instanceof MPTBM_Woocommerce, 'MPTBM_Woocommerce is not registered (test setup).');
	$check($wc && false !== has_action('woocommerce_store_api_cart_errors', array($wc, 'store_api_cart_errors')), 'The Store API availability check is not hooked.');
	$check(is_object($search_handler), 'The search handler is not registered (test setup).');

	add_filter('woocommerce_store_api_disable_nonce_check', $no_nonce);
	add_filter('pre_wp_mail', $no_mail, 9999);
	// PRO's Quote Requests, when it covers every vehicle, offers only its own request method at checkout.
	// These checks are about paying, so book as if it were off (this run only; no setting is changed).
	add_filter('mptbm_quote_request_applies', '__return_false', 999);
	update_option('woocommerce_bacs_settings', array('enabled' => 'yes', 'title' => 'Direct bank transfer', 'description' => '', 'instructions' => '', 'account_details' => ''));
	WC()->payment_gateways()->init();
	wc_load_cart();
	wp_set_current_user(0);
	$_SERVER['REMOTE_ADDR'] = '198.51.100.' . wp_rand(2, 250);
	delete_transient('mptbm_route_rate_' . md5($_SERVER['REMOTE_ADDR']));

	/* 1. A free slot: the Store API order keeps the trip and gets its booking. */
	list($vehicle, $product) = $make_vehicle('Store API Sedan');
	$search();
	$key  = $add_ride($product);
	$line = $key ? WC()->cart->get_cart_item($key) : array();
	$check((bool) $key, 'The ride could not be added to the cart: ' . implode(' | ', wp_list_pluck(wc_get_notices('error'), 'notice')));
	$customer_b_cart = WC()->cart->get_cart_for_session();
	$check(!$cart_errors(WC()->cart)->has_errors(), 'The Store API check refused a vehicle that is free.');

	$response = $store_checkout();
	$data     = (array) $response->get_data();
	$order_id = absint($data['order_id'] ?? 0);
	$order    = $order_id ? wc_get_order($order_id) : false;
	if ($order_id) {
		$made_orders[] = $order_id;
	}
	$check(200 === $response->get_status() && $order, 'A Store API checkout for a free vehicle failed: ' . $response->get_status() . ' ' . wp_json_encode($data));
	if ($order) {
		$check('store-api' === $order->get_created_via(), 'The order was not created by the Store API (test setup).');
		$item = current($order->get_items());
		$check($item && ($line['mptbm_date'] ?? 'x') === $item->get_meta('_mptbm_date'), 'The pickup date/time is missing from the Store API order line.');
		$check($item && 'Fort Lauderdale-Hollywood International Airport (FLL)' === $item->get_meta('_mptbm_start_place'), 'The pickup place is missing from the Store API order line.');
		$check($item && 'AA 1234' === $item->get_meta('_mptbm_flight_number'), 'The flight number is missing from the Store API order line.');
		$check($item && 'Silvia Fernandez' === $item->get_meta('_mptbm_lead_passenger_name'), 'The lead passenger is missing from the Store API order line.');
		$bookings = $bookings_for($order_id);
		$check(1 === count($bookings), 'The Store API order did not get exactly one booking record: ' . count($bookings));
		$check($bookings && 'zz-store-api@example.com' === get_post_meta($bookings[0], 'mptbm_billing_email', true), 'The booking record does not carry the express billing email.');
		$check(!$paid_without_charge($order), 'A bank-transfer order was marked paid.');
	}

	/* 2. Customer B put the same ride in the cart before that order: both checkouts refuse it. */
	WC()->cart->empty_cart();
	foreach ($customer_b_cart as $cart_key => $values) {
		$values['data'] = wc_get_product($values['variation_id'] ?: $values['product_id']);
		WC()->cart->cart_contents[$cart_key] = $values;
	}
	WC()->cart->calculate_totals();
	wc_clear_notices();
	$wc && $wc->after_checkout_validation();
	$check(in_array($unavailable, wp_list_pluck(wc_get_notices('error'), 'notice'), true), 'The classic checkout no longer refuses a taken vehicle.');
	wc_clear_notices();
	$check(in_array('mptbm_vehicle_unavailable', $cart_errors(WC()->cart)->get_error_codes(), true), 'The Store API check does not refuse a taken vehicle.');

	$floor    = (int) (current($new_orders(0)) ?: 0);
	$response = $store_checkout();
	$data     = (array) $response->get_data();
	$check($response->get_status() >= 400, 'The Store API checkout accepted a vehicle that is already booked (status ' . $response->get_status() . ').');
	$check(false !== strpos(wp_json_encode($data), 'no longer available'), 'The shopper is not told the vehicle is no longer available: ' . wp_json_encode($data));
	foreach ($new_orders($floor) as $id) {
		$made_orders[] = $id;
		$extra = wc_get_order($id);
		$check($extra && !$paid_without_charge($extra), "Order #{$id} for the taken vehicle was marked paid without a charge (the reported bug).");
		$check(array() === $bookings_for($id), "Order #{$id} for the taken vehicle got a second booking record.");
	}
	WC()->session->set('store_api_draft_order', null);

	/* 3. Taken in the moment between the check and the booking write: never paid without a charge. */
	list($vehicle2, $product2) = $make_vehicle('Store API Race Van');
	$search();
	$add_ride($product2);
	$race_booking = 0;
	$take_it = static function () use (&$race_booking, &$made_posts, $vehicle2, $line): void {
		$race_booking = (int) wp_insert_post(array('post_type' => 'mptbm_booking', 'post_status' => 'publish', 'post_title' => 'zz race booking'));
		$made_posts[] = $race_booking;
		foreach (array('mptbm_id' => $vehicle2, 'mptbm_date' => $line['mptbm_date'] ?? '', 'mptbm_fixed_hours' => 2, 'mptbm_transport_quantity' => 1, 'mptbm_order_status' => 'processing') as $key => $value) {
			update_post_meta($race_booking, $key, $value);
		}
	};
	add_action('woocommerce_store_api_checkout_order_processed', $take_it, 1);
	$floor    = (int) (current($new_orders(0)) ?: 0);
	$response = $store_checkout();
	remove_action('woocommerce_store_api_checkout_order_processed', $take_it, 1);
	$data = (array) $response->get_data();
	$check($race_booking > 0, 'The race booking was not created (test setup).');
	$check($response->get_status() >= 400, 'The Store API checkout succeeded although the booking could not be written (status ' . $response->get_status() . ').');
	$race_orders = $new_orders($floor);
	$check(1 === count($race_orders), 'Expected the one stopped Store API order, found ' . count($race_orders) . ' (test setup).');
	foreach ($race_orders as $id) {
		$made_orders[] = $id;
		$stopped = wc_get_order($id);
		$check($stopped && !$paid_without_charge($stopped), "Order #{$id} was marked paid without a charge when its booking could not be written (the reported bug).");
		$check($stopped && $stopped->has_status(array('pending', 'checkout-draft')), "Order #{$id} is not left awaiting payment: " . ($stopped ? $stopped->get_status() : 'missing'));
		$check(array() === $bookings_for($id), "Order #{$id} got a booking record for a taken vehicle.");
	}
	WC()->session->set('store_api_draft_order', null);

	/* 4. The classic path keeps its manual-review status (outside the Store API action). */
	$classic = wc_create_order();
	$made_orders[] = $classic->get_id();
	WC()->checkout()->create_order_line_items($classic, WC()->cart);
	$classic->set_billing_email('zz-store-api@example.com');
	$classic->save();
	$wc && $wc->checkout_order_processed($classic->get_id());
	$classic = wc_get_order($classic->get_id());
	$check($classic && $classic->has_status('on-hold'), 'A classic order whose booking could not be written is no longer put on hold: ' . ($classic ? $classic->get_status() : 'missing'));

	/* 5. Carts without a taxi line are left alone. */
	WC()->cart->empty_cart();
	$plain = new WC_Product_Simple();
	$plain->set_props(array('name' => 'zz plain product', 'regular_price' => '5', 'virtual' => true));
	$plain->save();
	$made_posts[] = $plain->get_id();
	WC()->cart->add_to_cart($plain->get_id(), 1);
	$check(!$cart_errors(WC()->cart)->has_errors(), 'The Store API check added an error to a cart without a taxi booking.');
	$check(!$cart_errors(null)->has_errors(), 'The Store API check failed without a cart argument.');
} catch (Throwable $e) {
	$failures[] = get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
} finally {
	remove_filter('woocommerce_store_api_disable_nonce_check', $no_nonce);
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
	if (function_exists('WC') && WC()->session) {
		WC()->session->set('store_api_draft_order', null);
	}
	MPTBM_Function::set_search_context(array());
	foreach (array_unique($made_orders) as $order_id) {
		foreach (get_posts(array('post_type' => array('mptbm_booking', 'mptbm_service_book'), 'post_status' => 'any', 'fields' => 'ids', 'posts_per_page' => -1, 'meta_key' => 'mptbm_order_id', 'meta_value' => $order_id)) as $booking_id) {
			wp_delete_post($booking_id, true);
		}
		$order = wc_get_order($order_id);
		if ($order) {
			$order->delete(true);
		}
	}
	foreach ($made_posts as $post_id) {
		$product_id = (int) get_post_meta($post_id, 'link_wc_product', true);
		if ($product_id) {
			wp_delete_post($product_id, true);
		}
		wp_delete_post($post_id, true);
	}
	if (null === $saved_bacs) {
		delete_option('woocommerce_bacs_settings');
	} else {
		update_option('woocommerce_bacs_settings', $saved_bacs);
	}
	remove_filter('pre_wp_mail', $no_mail, 9999);
}

if ($failures) {
	WP_CLI::error(sprintf("%d of %d Store API checkout checks failed:\n- %s", count($failures), $checks, implode("\n- ", $failures)));
}
WP_CLI::success(sprintf('All %d Store API checkout checks passed.', $checks));
