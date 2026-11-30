<?php
/**
 * Checkout "file" fields accept only this site's uploads, and the airport surcharge also follows the
 * trip's map position ("Airport Locations"), not only the words in the address.
 *
 * - A file field is a hidden input the browser fills in with the uploader's URL; any other link
 *   (another site, javascript:, a path outside the uploads folder) is not saved, and orders saved
 *   before the check show such a value as text, not as a link.
 * - A trip that starts or ends inside an "Airport Locations" area pays the airport fee even when the
 *   address has no airport word; an area never removes a fee the name already triggers.
 *
 * Every post, product and order it makes is deleted; options it changes are restored. No network.
 *
 * Run with: wp --path=/var/www/html/magepeople eval-file wp-content/plugins/ecab-taxi-booking-manager/tests/checkout-file-and-airport.php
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

$made_posts    = array();
$made_orders   = array();
$saved_post    = $_POST;
$saved_options = array();
$set_option    = static function (string $name, $value) use (&$saved_options): void {
	if (!array_key_exists($name, $saved_options)) {
		$saved_options[$name] = get_option($name, null);
	}
	update_option($name, $value);
};
$has = static function (string $method): bool {
	return method_exists('MPTBM_Function', $method);
};

try {
	$uploads = wp_upload_dir(null, false);
	$inside  = trailingslashit($uploads['baseurl']) . '2026/11/licence-scan.pdf';
	$outside = 'https://evil.example/licence-scan.pdf';

	/* 1. Which file URLs count as this site's uploads. */
	$check($has('uploaded_file_url'), 'MPTBM_Function::uploaded_file_url() is missing.');
	if ($has('uploaded_file_url')) {
		$check($inside === MPTBM_Function::uploaded_file_url($inside), 'An upload inside the uploads folder was refused.');
		$other_scheme = preg_match('#^https://#i', $inside) ? preg_replace('#^https://#i', 'http://', $inside) : preg_replace('#^http://#i', 'https://', $inside);
		$check('' !== MPTBM_Function::uploaded_file_url($other_scheme), 'The same upload over the other scheme (http/https) was refused.');
		$check($inside === MPTBM_Function::uploaded_file_url(array('url' => $inside)), 'An upload passed as {url} was refused.');
		foreach (array(
			'another site'      => $outside,
			'javascript'        => 'javascript:alert(1)',
			'data'              => 'data:text/html;base64,PHNjcmlwdD4=',
			'traversal'         => trailingslashit($uploads['baseurl']) . '../wp-config.php',
			'query string'      => $inside . '?download=1',
			'look-alike prefix' => untrailingslashit($uploads['baseurl']) . '-evil/file.pdf',
			'site root'         => home_url('/wp-config.php'),
			'empty'             => '',
			'not a string'      => 42,
		) as $label => $bad) {
			$check('' === MPTBM_Function::uploaded_file_url($bad), "A {$label} URL was accepted as an upload.");
		}
		// A URL the uploader itself returned (offloaded to a CDN) is accepted for two days.
		$cdn = 'https://cdn.example-media.test/uploads/2026/11/scan-' . wp_generate_password(6, false) . '.pdf';
		$check('' === MPTBM_Function::uploaded_file_url($cdn), 'A CDN URL the uploader never issued was accepted.');
		MPTBM_Function::remember_uploaded_file_url($cdn);
		$check($cdn === MPTBM_Function::uploaded_file_url($cdn), 'A CDN URL the uploader issued was refused.');
		delete_transient('mptbm_upl_' . md5($cdn));

		$link = MPTBM_Function::file_link_html($inside);
		$check(false !== strpos($link, '<a href="' . esc_url($inside) . '"') && false !== strpos($link, 'licence-scan.pdf'), 'An upload is not shown as a link.');
		$text = MPTBM_Function::file_link_html('javascript:alert(1)<b>');
		$check(false === strpos($text, '<a ') && false === strpos($text, '<b'), 'A foreign value is shown as a link or markup: ' . $text);
		$check(false === strpos(MPTBM_Function::file_link_html($outside), '<a '), 'A link to another site is shown as a link.');
	}

	/* 2. "Additional Information" checkout fields: save and admin display. */
	if (!function_exists('wc_create_order') || !class_exists('MPTBM_Woocommerce')) {
		throw new RuntimeException('WooCommerce is not active: the order checks did not run.');
	}
	$woo = null;
	foreach ($GLOBALS['wp_filter']['woocommerce_checkout_update_order_meta']->callbacks ?? array() as $callbacks) {
		foreach ($callbacks as $callback) {
			if (is_array($callback['function']) && $callback['function'][0] instanceof MPTBM_Woocommerce) {
				$woo = $callback['function'][0];
			}
		}
	}
	$check($woo instanceof MPTBM_Woocommerce, 'The WooCommerce integration is not loaded (test setup).');
	$set_option('mptbm_checkout_fields_settings', array('fields' => array(
		'zz_licence' => array('show' => 1, 'type' => 'file', 'label' => 'Driving licence'),
		'zz_note'    => array('show' => 1, 'type' => 'text', 'label' => 'Note'),
	)));
	$order = wc_create_order();
	$made_orders[] = $order->get_id();
	$_POST = array('zz_licence' => $outside, 'zz_note' => 'Hello');
	$woo->save_custom_checkout_fields($order->get_id());
	$check('' === (string) get_post_meta($order->get_id(), 'zz_licence', true), 'A file field saved a link to another site.');
	$check('Hello' === get_post_meta($order->get_id(), 'zz_note', true), 'A text field next to it is no longer saved.');
	$_POST = array('zz_licence' => $inside);
	$woo->save_custom_checkout_fields($order->get_id());
	$check($inside === get_post_meta($order->get_id(), 'zz_licence', true), 'A file field refused this site\'s upload.');

	// An order saved before the check: the foreign link is shown as text on the order screen and in emails.
	update_post_meta($order->get_id(), 'zz_licence', $outside);
	ob_start();
	$woo->display_custom_fields_in_admin_order(wc_get_order($order->get_id()));
	$admin_html = (string) ob_get_clean();
	$check(false !== strpos($admin_html, 'Driving licence') && false === strpos($admin_html, 'href="https://evil.example'), 'The order screen links a stored foreign file URL: ' . substr($admin_html, 0, 200));
	$email_fields = $woo->add_custom_fields_to_email(array(), true, wc_get_order($order->get_id()));
	$check(isset($email_fields['zz_licence']) && false === strpos((string) $email_fields['zz_licence']['value'], 'href='), 'The order email links a stored foreign file URL.');
	update_post_meta($order->get_id(), 'zz_licence', $inside);
	$email_fields = $woo->add_custom_fields_to_email(array(), true, wc_get_order($order->get_id()));
	$check(isset($email_fields['zz_licence']) && false !== strpos((string) $email_fields['zz_licence']['value'], 'href="' . esc_url($inside) . '"'), 'The order email no longer links this site\'s upload.');

	/* 3. Billing Fields registry file fields (the hidden "<key>_url" input). */
	$helper = null;
	foreach ($GLOBALS['wp_filter']['woocommerce_checkout_update_order_meta']->callbacks ?? array() as $callbacks) {
		foreach ($callbacks as $callback) {
			if (is_array($callback['function']) && $callback['function'][0] instanceof MPTBM_Wc_Checkout_Fields_Helper) {
				$helper = $callback['function'][0];
			}
		}
	}
	if ($helper) {
		$add_field = static function ($fields) {
			$fields['billing']['billing_zz_doc'] = array('label' => 'Passport', 'type' => 'file', 'custom_field' => '1', 'required' => '0');
			return $fields;
		};
		add_filter('woocommerce_checkout_fields', $add_field, 999);
		$billing_order = wc_create_order();
		$made_orders[] = $billing_order->get_id();
		$_POST = array('billing_zz_doc_url' => $outside);
		$helper->save_custom_checkout_fields_to_order($billing_order->get_id(), array());
		$check('' === (string) get_post_meta($billing_order->get_id(), '_billing_zz_doc', true), 'A billing file field saved a link to another site.');
		$_POST = array('billing_zz_doc_url' => $inside);
		$helper->save_custom_checkout_fields_to_order($billing_order->get_id(), array());
		$check($inside === get_post_meta($billing_order->get_id(), '_billing_zz_doc', true), 'A billing file field refused this site\'s upload (or the field was not registered: test setup).');
		remove_filter('woocommerce_checkout_fields', $add_field, 999);
	} else {
		echo "NOTE: the Billing Fields checkout system is off on this site; section 3 skipped.\n";
	}

	/* 4. Airport surcharge by map position. */
	$general = get_option('mptbm_general_settings', array());
	$general = is_array($general) ? $general : array();
	$general['airport_pickup_fee']  = 15;
	$general['rush_booking_hours']  = 0;
	$general['mptbm_airport_zones'] = "Heathrow | 51.4700, -0.4543 | 4\nnot a line\n95.0, 10.0 | 3\nGatwick | 51.1537, -0.1821";
	$set_option('mptbm_general_settings', $general);
	$fee = static function (string $start, array $start_coords = array(), string $end = 'Paddington Station', array $end_coords = array()): float {
		$result = MPTBM_Function::calculate_surcharges(0, array('start_place' => $start, 'end_place' => $end, 'start_coords' => $start_coords, 'end_coords' => $end_coords));
		return (float) $result['airport_fee'];
	};
	$at_heathrow = array('latitude' => 51.4712, 'longitude' => -0.4490);
	$in_london   = array('latitude' => 51.5074, 'longitude' => -0.1278);
	$check(15.0 === $fee('Bath Road, Hounslow TW6', $at_heathrow), 'A pickup inside the Heathrow area without the word "airport" paid no airport fee.');
	$check(15.0 === $fee('Oxford Street', $in_london, 'North Terminal Approach', array('latitude' => 51.1600, 'longitude' => -0.1770)), 'A drop-off inside the Gatwick area (default radius) paid no airport fee.');
	$check(0.0 === $fee('Oxford Street', $in_london), 'A trip in central London paid the airport fee.');
	$check(15.0 === $fee('Heathrow Airport Terminal 5', $in_london), 'An airport name stopped charging the fee when its coordinates are elsewhere.');
	$check(0.0 === $fee('Oxford Street'), 'A trip with no coordinates and no airport name paid the fee.');
	if ($has('airport_zones')) {
		$zones = MPTBM_Function::airport_zones();
		$check(2 === count($zones), 'Invalid "Airport Locations" lines were not skipped: ' . count($zones) . ' zones.');
		$check(isset($zones[1]['km']) && 3.0 === $zones[1]['km'], 'A zone without a radius did not default to 3 km.');
	}
	$general['mptbm_airport_zones'] = '';
	update_option('mptbm_general_settings', $general);
	$check(0.0 === $fee('Bath Road, Hounslow TW6', $at_heathrow), 'With no Airport Locations, a non-airport name paid the fee (name-only detection changed).');
	$check(15.0 === $fee('Heathrow Airport', $at_heathrow), 'With no Airport Locations, an airport name no longer paid the fee.');

	// The real cart: the quote's coordinates decide the fee on the booking line.
	$general['mptbm_airport_zones'] = 'Heathrow | 51.4700, -0.4543 | 4';
	update_option('mptbm_general_settings', $general);
	$vehicle = (int) wp_insert_post(array('post_type' => 'mptbm_rent', 'post_status' => 'publish', 'post_title' => 'Airport Fee Hourly Taxi'));
	foreach (array('mptbm_price_based' => 'fixed_hourly', 'mptbm_hour_price' => 30, 'mptbm_price_display_type' => 'normal') as $key => $value) {
		update_post_meta($vehicle, $key, $value);
	}
	$made_posts[] = $vehicle;
	MPTBM_Function::set_search_context(array(
		'price_based' => 'fixed_hourly', 'start_place' => 'Bath Road, Hounslow TW6', 'end_place' => 'Paddington Station',
		'start_coords' => $at_heathrow, 'end_coords' => array(), 'distance' => 0, 'duration' => 0, 'distance_verified' => false,
		'fixed_time' => 1, 'two_way' => 1, 'start_date' => wp_date('Y-m-d', time() + 5 * DAY_IN_SECONDS), 'start_time' => '10.00',
		'booking_datetime' => wp_date('Y-m-d', time() + 5 * DAY_IN_SECONDS) . ' 10:00',
	));
	wc_load_cart();
	WC()->cart->empty_cart();
	wc_clear_notices();
	$_POST = array('mptbm_start_place' => 'Bath Road, Hounslow TW6', 'mptbm_end_place' => 'Paddington Station', 'mptbm_original_price_base' => 'fixed_hourly', 'transport_quantity' => 1);
	$_REQUEST = $_POST;
	$key  = WC()->cart->add_to_cart(MPTBM_Hidden_Product::get_or_create_wc_product($vehicle), 1);
	$line = $key ? WC()->cart->get_cart_item($key) : array();
	$check((bool) $key, 'The hourly booking could not be added to the cart: ' . implode(' | ', wp_list_pluck(wc_get_notices('error'), 'notice')));
	$check(15.0 === (float) ($line['mptbm_airport_fee'] ?? -1), 'The cart line did not charge the airport fee for a pickup inside the area: ' . ($line['mptbm_airport_fee'] ?? 'missing'));
	WC()->cart->empty_cart();
} catch (Throwable $e) {
	$failures[] = get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
} finally {
	$_POST = $saved_post;
	$_REQUEST = array();
	if (function_exists('WC') && WC()->cart) {
		WC()->cart->empty_cart();
		wc_clear_notices();
	}
	MPTBM_Function::set_search_context(array());
	foreach ($saved_options as $name => $value) {
		if (null === $value) {
			delete_option($name);
		} else {
			update_option($name, $value);
		}
	}
	foreach ($made_orders as $order_id) {
		$o = wc_get_order($order_id);
		if ($o) {
			$o->delete(true);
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
	WP_CLI::error(sprintf("%d of %d checkout file / airport checks failed:\n- %s", count($failures), $checks, implode("\n- ", $failures)));
}
WP_CLI::success(sprintf('All %d checkout file / airport checks passed.', $checks));
