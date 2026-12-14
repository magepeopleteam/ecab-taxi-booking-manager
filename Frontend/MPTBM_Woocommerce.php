<?php
if (!function_exists('mptbm_get_translation')) {
	require_once dirname(__DIR__) . '/inc/mptbm-translation-helper.php';
}
/*
* @Author 		engr.sumonazma@gmail.com
* Copyright: 	mage-people.com
*/
if (!defined('ABSPATH')) {
	die;
} // Cannot access pages directly.
if (!class_exists('MPTBM_Woocommerce')) {
	class MPTBM_Woocommerce
	{
		private $custom_order_data = array(); // Property to store the data
		private $ordered_item_name;
		private $error;
		public function __construct()
		{
			$this->error = new WP_Error();
			add_filter('woocommerce_add_cart_item_data', array($this, 'add_cart_item_data'), 90, 3);
			add_filter('woocommerce_add_to_cart_validation', array($this, 'validate_verified_quote'), 90, 3);
			add_action('woocommerce_before_calculate_totals', array($this, 'before_calculate_totals'), 90);
			add_filter('woocommerce_cart_item_thumbnail', array($this, 'cart_item_thumbnail'), 90, 3);
			add_filter('woocommerce_get_item_data', array($this, 'get_item_data'), 90, 2);
			add_filter('woocommerce_hidden_order_itemmeta', array($this, 'hide_internal_item_meta'), 20, 1);
			// Booking text saved by earlier versions can hold "< div ...>", which kses would print as markup.
			add_filter('woocommerce_order_item_display_meta_value', array('MPTBM_Function', 'order_item_meta_display_value'), 20, 3);
			// Replace displayed quantity on order/thank-you using transport quantity meta
			add_filter('woocommerce_order_item_quantity_html', array($this, 'filter_order_item_quantity'), 10, 2);
			//************//
			add_action('woocommerce_after_checkout_validation', array($this, 'after_checkout_validation'));
			// Runs on the cart and checkout pages, the classic checkout submit and the Store API checkout.
			add_action('woocommerce_check_cart_items', array($this, 'validate_cart_bookings'));
			add_action('woocommerce_checkout_create_order_line_item', array($this, 'checkout_create_order_line_item'), 90, 4);

			add_action('woocommerce_checkout_order_processed', array($this, 'checkout_order_processed'), 90, 3);
			add_action('woocommerce_store_api_checkout_order_processed', array($this, 'checkout_order_processed'), 90, 3);
			// The Store API (checkout block, Apple Pay / Google Pay express buttons) never fires
			// woocommerce_after_checkout_validation, so it gets the same availability check here.
			add_action('woocommerce_store_api_cart_errors', array($this, 'store_api_cart_errors'), 10, 2);
			add_filter('woocommerce_order_status_changed', array($this, 'order_status_changed'));
			add_action('woocommerce_update_order', array($this, 'sync_booking_customer'), 20, 2);
			/*****************************/
			add_action('wp_ajax_mptbm_add_to_cart', [$this, 'mptbm_add_to_cart']);
			add_action('wp_ajax_nopriv_mptbm_add_to_cart', [$this, 'mptbm_add_to_cart']);

			// Add custom checkout fields
			add_action('woocommerce_after_order_notes', array($this, 'render_custom_checkout_fields'));
			add_action('woocommerce_checkout_process', array($this, 'validate_custom_checkout_fields'));
			add_action('woocommerce_checkout_update_order_meta', array($this, 'save_custom_checkout_fields'));

			// Show custom fields in admin order details
			add_action('woocommerce_admin_order_data_after_billing_address', array($this, 'display_custom_fields_in_admin_order'), 10, 1);
			// Show the operator where the priced route really runs, under each booking line.
			add_action('woocommerce_after_order_itemmeta', array($this, 'display_route_record_in_admin_order'), 10, 2);
			// Show custom fields in customer and admin emails
			add_filter('woocommerce_email_order_meta_fields', array($this, 'add_custom_fields_to_email'), 10, 3);

			add_action('wp_ajax_mptbm_file_upload', array($this, 'ajax_file_upload'));
			add_action('wp_ajax_nopriv_mptbm_file_upload', array($this, 'ajax_file_upload'));
		}

		public function validate_verified_quote($passed, $product_id, $quantity)
		{
			$vehicle_id = absint(MP_Global_Function::get_post_info($product_id, 'link_mptbm_id', 0));
			if (!$vehicle_id || get_post_type($vehicle_id) !== MPTBM_Function::get_cpt()) {
				return $passed;
			}
			$start = isset($_POST['mptbm_start_place']) ? MPTBM_Function::plain_text(wp_unslash($_POST['mptbm_start_place'])) : '';
			$end   = isset($_POST['mptbm_end_place']) ? MPTBM_Function::plain_text(wp_unslash($_POST['mptbm_end_place'])) : '';
			$mode  = isset($_POST['mptbm_original_price_base']) ? sanitize_key(wp_unslash($_POST['mptbm_original_price_base'])) : '';
			$context = MPTBM_Function::get_checkout_search_context($start, $end, $mode);
			if (is_wp_error($context)) {
				wc_add_notice($context->get_error_message(), 'error');
				return false;
			}
			$selection = MPTBM_Function::validate_checkout_selections($vehicle_id);
			if (is_wp_error($selection)) {
				wc_add_notice($selection->get_error_message(), 'error');
				return false;
			}
			// The vehicle id is posted by the browser: it must be one the search offers for this quote.
			$vehicle = MPTBM_Function::validate_vehicle_for_quote($vehicle_id, $context);
			if (is_wp_error($vehicle)) {
				wc_add_notice($vehicle->get_error_message(), 'error');
				return false;
			}
			return $passed;
		}

		/**
		 * Abort adding a cart item from woocommerce_add_cart_item_data, or a Store API checkout from
		 * woocommerce_store_api_checkout_order_processed. The classic cart turns the exception into
		 * an error notice; the Store API answers 400 with this error code (a plain Exception would
		 * come back as a 500 "unknown server error").
		 *
		 * @throws Exception Always (a Store API RouteException when WooCommerce has it).
		 */
		private function refuse_cart_item(WP_Error $error): void
		{
			$message = esc_html($error->get_error_message());
			$route_exception = 'Automattic\\WooCommerce\\StoreApi\\Exceptions\\RouteException';
			if (class_exists($route_exception)) {
				throw new $route_exception(sanitize_key((string) $error->get_error_code()), $message, 400);
			}
			throw new Exception($message);
		}

		/**
		 * Re-check every booking line before the cart is shown or paid for: the vehicle must still
		 * be one the search offers for the line's pricing mode, and its fare must be a real price.
		 * Also catches lines put in the cart before this check existed.
		 */
		public function validate_cart_bookings()
		{
			if (!function_exists('WC') || !WC()->cart) {
				return;
			}
			foreach (WC()->cart->get_cart() as $values) {
				$post_id = absint($values['mptbm_id'] ?? 0);
				if (!$post_id || get_post_type($post_id) !== MPTBM_Function::get_cpt()) {
					continue;
				}
				$mode = sanitize_key((string) ($values['original_price_based'] ?? ''));
				$price = array_key_exists('mptbm_base_price', $values) ? $values['mptbm_base_price'] : ($values['mptbm_tp'] ?? null);
				if ($mode !== '' && !MPTBM_Function::vehicle_offered_in_mode($post_id, $mode)) {
					wc_add_notice(__('This vehicle is not available for the trip you searched. Please search again and choose one of the vehicles shown.', 'ecab-taxi-booking-manager'), 'error');
					return;
				}
				$check = MPTBM_Function::validate_transport_price($post_id, $price);
				if (is_wp_error($check)) {
					wc_add_notice($check->get_error_message(), 'error');
					return;
				}
			}
		}

		public function hide_internal_item_meta($hidden)
		{
			$hidden[] = '_mptbm_passengers';
			$hidden[] = '_mptbm_bags';
			$hidden[] = '_mptbm_hand_luggage';
			$hidden[] = '_mptbm_threshold_base_price';
			$hidden[] = '_mptbm_stop_price';
			return $hidden;
		}

		private function parse_coordinates($coords)
		{
			if (empty($coords)) return null;
			if (is_array($coords)) return $coords;

			$str = $coords;
			// Try to decode/clean up to 4 levels deep
			for ($i = 0; $i < 4; $i++) {
				// Try decode
				$decoded = json_decode($str, true);
				if (is_array($decoded) && (isset($decoded['latitude']) || isset($decoded['lat'])) && (isset($decoded['longitude']) || isset($decoded['lng']))) {
					return $decoded;
				}
				
				// If it's a string (double encoded), proceed with it
				if (is_string($decoded)) {
					$str = $decoded;
					continue;
				}

				// Try strip slashes
				$stripped = stripslashes($str);
				if ($stripped !== $str) {
					$str = $stripped;
					continue;
				}
				
				// Try trimming quotes if it looks like a string literal
				$trimmed = trim($str, '"\'');
				if ($trimmed !== $str) {
					$str = $trimmed;
					continue;
				}
				
				// If no changes, break
				break;
			}

			// Fallback Regex
			$lat = null;
			$lng = null;
			if (preg_match('/(?:latitude|lat)[^0-9\-\.]*([-0-9\.]+)/i', $coords, $m_lat)) {
				$lat = floatval($m_lat[1]);
			}
			if (preg_match('/(?:longitude|lng)[^0-9\-\.]*([-0-9\.]+)/i', $coords, $m_lng)) {
				$lng = floatval($m_lng[1]);
			}

			if ($lat !== null && $lng !== null) {
				return ['latitude' => $lat, 'longitude' => $lng];
			}

			return null;
		}

		private function resolve_location_name_static($place) {
			if (strpos($place, 'term_') === 0) {
				$term_id = absint(str_replace('term_', '', $place));
				$term = get_term($term_id, 'locations');
				if ($term && !is_wp_error($term)) {
					return $term->name;
				}
				// Fallback DB query
				global $wpdb;
				$term_name = $wpdb->get_var($wpdb->prepare(
					"SELECT name FROM {$wpdb->terms} WHERE term_id = %d",
					$term_id
				));
				if ($term_name) {
					return $term_name;
				}
			}
			return $place;
		}

		public function add_cart_item_data($cart_item_data, $product_id)
		{
			
			$mptbm_original_price_base = isset($_POST['mptbm_original_price_base']) ? sanitize_text_field($_POST['mptbm_original_price_base']) : '';
			
			$quantity = isset($_POST['transport_quantity']) ? max(1, absint($_POST['transport_quantity'])) : 1;
			$cart_item_data['mptbm_transport_quantity'] = $quantity;
			$linked_id = MP_Global_Function::get_post_info($product_id, 'link_mptbm_id', $product_id);
			$post_id = is_string(get_post_status($linked_id)) ? $linked_id : $product_id;
				if (get_post_type($post_id) == MPTBM_Function::get_cpt()) {
					$start_place = isset($_POST['mptbm_start_place']) ? MPTBM_Function::plain_text(wp_unslash($_POST['mptbm_start_place'])) : '';
					$end_place = isset($_POST['mptbm_end_place']) ? MPTBM_Function::plain_text(wp_unslash($_POST['mptbm_end_place'])) : '';
					$context = MPTBM_Function::get_checkout_search_context($start_place, $end_place, $mptbm_original_price_base);
					if (is_wp_error($context)) {
						// A taxi line without a verified quote has no fare: never add it.
						$this->refuse_cart_item($context);
					}
					$vehicle = MPTBM_Function::validate_vehicle_for_quote($post_id, $context);
					if (is_wp_error($vehicle)) {
						$this->refuse_cart_item($vehicle);
					}
					$distance = absint($context['distance'] ?? 0);
					$duration = absint($context['duration'] ?? 0);
				// Price from the places the search quoted. The posted ones only match them
				// case-insensitively, while route and zone rows are matched exactly, so a
				// re-cased name missed every row and priced the trip at 0.
				$start_place = MPTBM_Function::plain_text($context['start_place'] ?? '');
				$end_place = MPTBM_Function::plain_text($context['end_place'] ?? '');
				$extra_stop_places = isset($context['extra_stop_places']) && is_array($context['extra_stop_places']) ? $context['extra_stop_places'] : array();
					$waiting_time = absint($context['waiting_time'] ?? 0);
					$return       = max(1, absint($context['two_way'] ?? 1));
					$fixed_hour   = max(0, (float) ($context['fixed_time'] ?? 0));
					$booking_date = sanitize_text_field($context['booking_datetime'] ?? ($context['start_date'] ?? ''));
					$threshold_base_price = MPTBM_Function::calculate_base_location_price($post_id, $context);
					$cart_item_data['mptbm_threshold_base_price'] = $threshold_base_price;
				
				// The quote's own pricing mode (a posted mode is only compared with it when present).
				$price_based = sanitize_key((string) ($context['price_based'] ?? ''));

				// Fixed Daily has no map route to derive a duration from (dropoff may not even
				// be routed), so the inventory/calendar-blocking duration is the full rental
				// span instead: the customer-picked day count converted to seconds.
				if ($price_based === 'fixed_daily') {
					$duration = (int) round($fixed_hour * DAY_IN_SECONDS);
				}

				// Parse coordinates for fixed_zone/fixed_zone_dropoff geo-fence validation
				$geo_fence_coords = null;
				// Relaxed condition: Check for coordinates based on price mode, don't strictly require both unless needed
				if ($price_based === 'fixed_zone' || $price_based === 'fixed_zone_dropoff') {
						$start_place_coordinates = $context['start_coords'] ?? array();
						$end_place_coordinates = $context['end_coords'] ?? array();
					
					
					if ($price_based === 'fixed_zone_dropoff' && !empty($start_place_coordinates)) {
						$geo_fence_coords = $this->parse_coordinates($start_place_coordinates);
					} elseif ($price_based === 'fixed_zone' && !empty($end_place_coordinates)) {
						$geo_fence_coords = $this->parse_coordinates($end_place_coordinates);
					}
				}
				
				// Calculate single-unit transport price
				$dist_check = MPTBM_Function::validate_distance_bounds($distance, $price_based);
				if (is_wp_error($dist_check)) {
					$this->refuse_cart_item($dist_check);
				}
				$price = MPTBM_Function::get_price($post_id, $distance, $duration, $start_place, $end_place, $waiting_time, $return, $fixed_hour, $geo_fence_coords);
				// false (no fare formula for this mode) or a fare of 0 must not become a free booking.
				$price_check = MPTBM_Function::validate_transport_price($post_id, $price);
				if (is_wp_error($price_check)) {
					$this->refuse_cart_item($price_check);
				}

				// Send the raw, tax-exclusive price to WooCommerce and let it handle tax calculations at checkout to avoid double taxation.
				$raw_price = (float) $price;
				// Multiply transport unit price by quantity
				$transport_total_price = $raw_price * $quantity;

				// Calculate extra service total (single add-on, not per transport unit)
				$extra_services = self::cart_extra_service_info($post_id);
				$extra_total_price = 0;
				foreach ($extra_services as $svc) {
					$extra_total_price += ($svc['service_price'] * $svc['service_quantity']);
				}
				// Flat charge per extra stop the customer added between pickup and drop-off,
				// scaled by quantity like the base transport price (each vehicle makes the same stops).
				$stop_price_per_unit = (float) MP_Global_Function::get_post_info($post_id, 'mptbm_stop_price', 0);
					$stop_total_price = $stop_price_per_unit * absint($context['extra_stop_count'] ?? 0) * $quantity;
				// Add Stoppage selection - a one-time charge per booking, not scaled by
				// vehicle quantity (same treatment as extra services above).
				$mptbm_stoppage_selection = self::cart_stoppage_info($post_id);
				$stoppage_total_price = 0;
				foreach ($mptbm_stoppage_selection as $stoppage) {
					$stoppage_total_price += (float) $stoppage['stoppage_price'];
				}
				// Final total: transport plus extra services plus threshold-based base distance price plus extra stops plus stoppages plus surcharges & tip
				$surcharges = MPTBM_Function::calculate_surcharges($post_id, $context);
				$tip_amount = isset($_POST['mptbm_tip_amount']) ? MPTBM_Function::sanitize_tip_amount(wp_unslash($_POST['mptbm_tip_amount'])) : 0.0;
				$total_price = $transport_total_price + $extra_total_price + $threshold_base_price + $stop_total_price + $stoppage_total_price + $surcharges['total'] + $tip_amount;
				$cart_item_data['mptbm_airport_fee'] = $surcharges['airport_fee'];
				$cart_item_data['mptbm_rush_fee'] = $surcharges['rush_fee'];
				$cart_item_data['mptbm_tip_amount'] = $tip_amount;
                
                
					$cart_item_data['mptbm_date'] = $booking_date;
				$cart_item_data['mptbm_taxi_return'] = $return;
				$cart_item_data['mptbm_waiting_time'] = $waiting_time;
				// Plain text: wp_strip_all_tags() kept "< div ...>", which order screens print as markup.
				$cart_item_data['mptbm_start_place'] = MPTBM_Function::plain_text($this->resolve_location_name_static($start_place));
			$cart_item_data['mptbm_end_place'] = MPTBM_Function::plain_text($this->resolve_location_name_static($end_place));
			
			// Store extra stops (ordered, one or more) if the setting is enabled and any were provided
			$extra_stop_enabled = MP_Global_Function::get_settings('mptbm_general_settings', 'mptbm_extra_stop_between_pickup_dropoff', 'no');
			if ($extra_stop_enabled === 'yes' && !empty($extra_stop_places)) {
				$cart_item_data['mptbm_extra_stop_places'] = array_map(function ($stop) {
					return MPTBM_Function::plain_text($this->resolve_location_name_static($stop));
				}, $extra_stop_places);
			}
			
			$cart_item_data['mptbm_distance'] = $distance;
				$cart_item_data['mptbm_route_record'] = MPTBM_Function::route_record($context);
				$cart_item_data['mptbm_distance_text'] = number_format_i18n(MPTBM_Function::distance_in_unit($distance), 2) . ' ' . strtolower(MPTBM_Function::distance_unit_label());
				$cart_item_data['mptbm_duration'] = $duration;
				$cart_item_data['mptbm_fixed_hours'] = $fixed_hour;
				$cart_item_data['mptbm_duration_text'] = ($price_based === 'fixed_daily')
					? sprintf(_n('%d Day', '%d Days', max(1, (int) round($fixed_hour)), 'ecab-taxi-booking-manager'), max(1, (int) round($fixed_hour)))
					: (string) max(1, (int) ceil($duration / 60)) . ' min';
				$cart_item_data['mptbm_base_price'] = $raw_price;
				$cart_item_data['mptbm_extra_service_info'] = self::cart_extra_service_info($post_id);
				$cart_item_data['mptbm_stoppage_info'] = $mptbm_stoppage_selection;
				$cart_item_data['mptbm_tp'] = $total_price;
				$cart_item_data['line_total'] = $total_price;
				$cart_item_data['line_subtotal'] = $total_price;
				// Handle passenger and bag data based on pro plugin settings
			$pro_active = class_exists('MPTBM_Dependencies_Pro');
			$search_filter_settings = $pro_active ? get_option('mptbm_search_filter_settings', array()) : array();
			$enable_max_passenger_filter = isset($search_filter_settings['enable_max_passenger_filter']) ? $search_filter_settings['enable_max_passenger_filter'] : 'no';
			$enable_max_bag_filter = isset($search_filter_settings['enable_max_bag_filter']) ? $search_filter_settings['enable_max_bag_filter'] : 'no';
			$enable_max_hand_luggage_filter = isset($search_filter_settings['enable_max_hand_luggage_filter']) ? $search_filter_settings['enable_max_hand_luggage_filter'] : 'no';

			if ($pro_active && $enable_max_passenger_filter === 'yes') {
				$max_passenger = isset($_POST['mptbm_max_passenger']) ? absint($_POST['mptbm_max_passenger']) : 1;
				$cart_item_data['mptbm_passengers'] = $max_passenger;
			}

			if ($pro_active && $enable_max_bag_filter === 'yes') {
				$max_bag = isset($_POST['mptbm_max_bag']) ? absint($_POST['mptbm_max_bag']) : 0;
				$cart_item_data['mptbm_bags'] = $max_bag;
			}

			if ($pro_active && $enable_max_hand_luggage_filter === 'yes') {
				$max_hand_luggage = isset($_POST['mptbm_max_hand_luggage']) ? absint($_POST['mptbm_max_hand_luggage']) : 0;
				$cart_item_data['mptbm_hand_luggage'] = $max_hand_luggage;
			}
			$cart_item_data['mptbm_child_seats'] = isset($_POST['mptbm_child_seats']) ? min(4, absint($_POST['mptbm_child_seats'])) : 0;
			$cart_item_data['mptbm_flight_number'] = isset($_POST['mptbm_flight_number']) ? MPTBM_Function::plain_text(wp_unslash($_POST['mptbm_flight_number'])) : '';
			$cart_item_data['mptbm_airport_terminal'] = isset($_POST['mptbm_airport_terminal']) ? MPTBM_Function::plain_text(wp_unslash($_POST['mptbm_airport_terminal'])) : '';
			$cart_item_data['mptbm_nameboard_text'] = isset($_POST['mptbm_nameboard_text']) ? MPTBM_Function::plain_text(wp_unslash($_POST['mptbm_nameboard_text'])) : '';
			$cart_item_data['mptbm_lead_passenger_name'] = isset($_POST['mptbm_lead_passenger_name']) ? MPTBM_Function::plain_text(wp_unslash($_POST['mptbm_lead_passenger_name'])) : '';
			$cart_item_data['mptbm_lead_passenger_phone'] = isset($_POST['mptbm_lead_passenger_phone']) ? MPTBM_Function::plain_text(wp_unslash($_POST['mptbm_lead_passenger_phone'])) : '';	
				// End modification
				if ($return > 1 && MP_Global_Function::get_settings('mptbm_general_settings', 'enable_return_in_different_date') == 'yes') {
					$return_target_date = sanitize_text_field($context['return_date'] ?? '');
					$return_target_time = sanitize_text_field($context['return_time'] ?? '');
					$cart_item_data['mptbm_return_target_date'] = $return_target_date;
					$cart_item_data['mptbm_return_target_time'] = $return_target_time;
				}
				// The mode this line was priced under; validate_cart_bookings() re-checks the vehicle against it.
				$cart_item_data['original_price_based'] = $price_based;
				$cart_item_data = apply_filters('mptbm_add_cart_item', $cart_item_data, $post_id);
			}
			$cart_item_data['mptbm_id'] = $post_id;
			// echo '<pre>';print_r($cart_item_data);echo '</pre>';
			return $cart_item_data;
		}
		public function before_calculate_totals($cart_object)
		{

			foreach ($cart_object->cart_contents as $value) {
				$post_id = array_key_exists('mptbm_id', $value) ? $value['mptbm_id'] : 0;
				if (get_post_type($post_id) == MPTBM_Function::get_cpt()) {
					$total_price = (float) $value['mptbm_tp'];
					$value['data']->set_price($total_price);
					$value['data']->set_regular_price($total_price);
					$value['data']->set_sale_price($total_price);
                    

					// Force tax status and class from the taxi booking settings to ensure they are respected
					$tax_status = get_post_meta($post_id, '_tax_status', true) ?: 'none';
					$tax_class = get_post_meta($post_id, '_tax_class', true) ?: '';
					
					// If stored as 'standard' in our UI, convert to empty string for WooCommerce
					if ($tax_class === 'standard') {
						$tax_class = '';
					}
					
					$value['data']->set_tax_status($tax_status);
					$value['data']->set_tax_class($tax_class);
					
					$value['data']->get_price();
				}
			}
		}
		public function cart_item_thumbnail($thumbnail, $cart_item)
		{
			$mptbm_id = array_key_exists('mptbm_id', $cart_item) ? $cart_item['mptbm_id'] : 0;
			if (get_post_type($mptbm_id) == MPTBM_Function::get_cpt()) {
				$thumbnail = '<div class="bg_image_area" data-href="' . esc_url(get_the_permalink($mptbm_id)) . '"><div data-bg-image="' . esc_url(MP_Global_Function::get_image_url($mptbm_id)) . '"></div></div>';
			}
			return $thumbnail;
		}
		public function get_item_data($item_data, $cart_item)
		{
			$post_id = array_key_exists('mptbm_id', $cart_item) ? $cart_item['mptbm_id'] : 0;
			if (get_post_type($post_id) == MPTBM_Function::get_cpt()) {
				$original_price_based = isset($cart_item['original_price_based']) ? $cart_item['original_price_based'] : '';
				$disable_dropoff_hourly = MP_Global_Function::get_settings('mptbm_general_settings', 'disable_dropoff_hourly', 'enable');

				// Mini-Cart / Widget Context Detection
				if (!is_cart() && !is_checkout()) {
					// Prepare simple key-value pairs for mini-cart
					
					$start_location = array_key_exists('mptbm_start_place', $cart_item) ? $cart_item['mptbm_start_place'] : '';
					$end_location = array_key_exists('mptbm_end_place', $cart_item) ? $cart_item['mptbm_end_place'] : '';
					$date = array_key_exists('mptbm_date', $cart_item) ? $cart_item['mptbm_date'] : '';

					$item_data[] = array('key' => mptbm_get_translation('pickup_label', __('Pickup', 'ecab-taxi-booking-manager')), 'value' => $start_location);

				if (!($original_price_based === 'fixed_hourly' && $disable_dropoff_hourly === 'disable')) {
					$item_data[] = array('key' => mptbm_get_translation('dropoff_label', __('Dropoff', 'ecab-taxi-booking-manager')), 'value' => $end_location);
				}
				
				// Display extra stops (one or more, in order) if the setting is enabled and any exist
				$extra_stop_enabled = MP_Global_Function::get_settings('mptbm_general_settings', 'mptbm_extra_stop_between_pickup_dropoff', 'no');
				$extra_stop_locations = array_key_exists('mptbm_extra_stop_places', $cart_item) ? (array) $cart_item['mptbm_extra_stop_places'] : [];

				if ($extra_stop_enabled === 'yes' && !empty($extra_stop_locations)) {
					$item_data[] = array('key' => mptbm_get_translation('extra_stop_location_label', __('Extra Stops', 'ecab-taxi-booking-manager')), 'value' => implode(', ', $extra_stop_locations));
				}

				$mptbm_stoppage_selection = array_key_exists('mptbm_stoppage_info', $cart_item) ? (array) $cart_item['mptbm_stoppage_info'] : [];
				if (!empty($mptbm_stoppage_selection)) {
					$item_data[] = array(
						'key'   => mptbm_get_translation('stoppages_label', __('Stoppages', 'ecab-taxi-booking-manager')),
						'value' => implode(', ', wp_list_pluck($mptbm_stoppage_selection, 'stoppage_name')),
					);
				}
					$item_data[] = array('key' => mptbm_get_translation('date_label', __('Date', 'ecab-taxi-booking-manager')), 'value' => MP_Global_Function::date_format($date));
					$item_data[] = array('key' => mptbm_get_translation('time_label', __('Time', 'ecab-taxi-booking-manager')), 'value' => MP_Global_Function::date_format($date, 'time'));

					// Passengers and Bags (Respecting the pro plugin settings)
				$pro_active = class_exists('MPTBM_Dependencies_Pro');
				$search_filter_settings = $pro_active ? get_option('mptbm_search_filter_settings', array()) : array();
				$enable_max_passenger_filter = isset($search_filter_settings['enable_max_passenger_filter']) ? $search_filter_settings['enable_max_passenger_filter'] : 'no';
				$enable_max_bag_filter = isset($search_filter_settings['enable_max_bag_filter']) ? $search_filter_settings['enable_max_bag_filter'] : 'no';
				$enable_max_hand_luggage_filter = isset($search_filter_settings['enable_max_hand_luggage_filter']) ? $search_filter_settings['enable_max_hand_luggage_filter'] : 'no';

				if ($pro_active && $enable_max_passenger_filter === 'yes') {
					$passengers = array_key_exists('mptbm_passengers', $cart_item) ? absint($cart_item['mptbm_passengers']) : '';
					if ($passengers !== '') {
						$item_data[] = array('key' => mptbm_get_translation('passengers_label', __('Passengers', 'ecab-taxi-booking-manager')), 'value' => $passengers);
					}
				}

				if ($pro_active && $enable_max_bag_filter === 'yes') {
					$bags = array_key_exists('mptbm_bags', $cart_item) ? $cart_item['mptbm_bags'] : '';
					if ($bags !== '') {
						$item_data[] = array('key' => mptbm_get_translation('bags_label', __('Bags', 'ecab-taxi-booking-manager')), 'value' => $bags);
					}
				}

				if ($pro_active && $enable_max_hand_luggage_filter === 'yes') {
					$hand_luggage = array_key_exists('mptbm_hand_luggages', $cart_item) ? $cart_item['mptbm_hand_luggages'] : '';
					if ($hand_luggage !== '' || $hand_luggage === 0) {
						$item_data[] = array('key' => mptbm_get_translation('hand_luggage_label', __('Hand Luggage', 'ecab-taxi-booking-manager')), 'value' => $hand_luggage);
					}
				}	
					
					// Extras (Optional) - Can be added if needed, but keeping it minimal for now to fix "broken overview"
					
					return $item_data;
				}

				ob_start();
				$this->show_cart_item($cart_item, $post_id);
				do_action('mptbm_show_cart_item', $cart_item, $post_id);
				$cart_html = ob_get_clean();
				// Remove Drop-Off Location row if needed
				if ($original_price_based === 'fixed_hourly' && $disable_dropoff_hourly === 'disable') {
					$cart_html = preg_replace('/<li>.*?Drop-Off Location.*?<\/li>/is', '', $cart_html);
				}
				$item_data[] = array('key' => mptbm_get_translation('booking_details_label', __('Booking Details', 'ecab-taxi-booking-manager')), 'value' => $cart_html);
				$airport_fee = isset($cart_item['mptbm_airport_fee']) ? (float) $cart_item['mptbm_airport_fee'] : 0.0;
				if ($airport_fee > 0) {
					$item_data[] = array('key' => esc_html__('Airport Surcharge', 'ecab-taxi-booking-manager'), 'value' => wp_strip_all_tags(wc_price($airport_fee)));
				}
			}
			return $item_data;
		}
		//**************//
		public function after_checkout_validation()
		{
			global $woocommerce;
			$items = $woocommerce->cart->get_cart();
			foreach ($items as $values) {
				$post_id = array_key_exists('mptbm_id', $values) ? $values['mptbm_id'] : 0;
				if (get_post_type($post_id) == MPTBM_Function::get_cpt()) {
					if (!$this->cart_line_is_available($values, $post_id)) {
						wc_add_notice(__('The selected vehicle is no longer available for this time. Please choose another vehicle.', 'ecab-taxi-booking-manager'), 'error');
					}
					do_action('mptbm_validate_cart_item', $values, $post_id);
				}
			}
		}

		/**
		 * Store API twin of after_checkout_validation(). WooCommerce runs this before it creates
		 * or pays the order, so a vehicle booked by someone else since it was added to the cart is
		 * refused here, as on the classic checkout, instead of reaching checkout_order_processed().
		 *
		 * @param WP_Error     $errors Errors to add to.
		 * @param WC_Cart|null $cart   Cart being checked out.
		 */
		public function store_api_cart_errors($errors, $cart = null)
		{
			if (!is_wp_error($errors)) {
				return;
			}
			if (!$cart instanceof WC_Cart) {
				$cart = function_exists('WC') ? WC()->cart : null;
			}
			if (!$cart instanceof WC_Cart) {
				return;
			}
			foreach ($cart->get_cart() as $values) {
				$post_id = absint($values['mptbm_id'] ?? 0);
				if ($post_id && get_post_type($post_id) === MPTBM_Function::get_cpt() && !$this->cart_line_is_available($values, $post_id)) {
					$errors->add('mptbm_vehicle_unavailable', __('The selected vehicle is no longer available for this time. Please choose another vehicle.', 'ecab-taxi-booking-manager'));
					return;
				}
			}
		}

		/**
		 * Whether a booking line's vehicle is still free for its trip, by the same rule
		 * add_cpt_data() applies when the booking is written.
		 */
		private function cart_line_is_available(array $values, $post_id): bool
		{
			$force_single = get_post_meta($post_id, 'mptbm_enable_inventory', true) !== 'yes';
			$trip_duration = max(absint($values['mptbm_duration'] ?? 0), (int) round((float) ($values['mptbm_fixed_hours'] ?? 0) * HOUR_IN_SECONDS));
			$return_datetime = trim((string) ($values['mptbm_return_target_date'] ?? '') . ' ' . (string) ($values['mptbm_return_target_time'] ?? ''));
			$available = MPTBM_Function::get_available_quantity($post_id, $values['mptbm_date'] ?? '', '', $force_single, $trip_duration, $return_datetime);
			return $available >= absint($values['mptbm_transport_quantity'] ?? 1);
		}


		public function checkout_create_order_line_item($item, $cart_item_key, $values)
		{
			$this->ordered_item_name = $item->get_name();
			$post_id = array_key_exists('mptbm_id', $values) ? $values['mptbm_id'] : 0;
			if (get_post_type($post_id) == MPTBM_Function::get_cpt()) {
				$original_price_based = isset($values['original_price_based']) ? $values['original_price_based'] : '';
				$disable_dropoff_hourly = MP_Global_Function::get_settings('mptbm_general_settings', 'disable_dropoff_hourly', 'enable');
				$date = isset($values['mptbm_date']) ? $values['mptbm_date'] : '';
				// Plain text again here: a cart saved by an earlier version may still hold markup.
				$start_location = isset($values['mptbm_start_place']) ? MPTBM_Function::plain_text($values['mptbm_start_place']) : '';
				$end_location = isset($values['mptbm_end_place']) ? MPTBM_Function::plain_text($values['mptbm_end_place']) : '';
				$item->add_meta_data(mptbm_get_translation('pickup_location_label', __('Pickup Location', 'ecab-taxi-booking-manager')), $start_location);
				if (!($original_price_based === 'fixed_hourly' && $disable_dropoff_hourly === 'disable')) {
					$item->add_meta_data(mptbm_get_translation('dropoff_location_label', __('Drop-Off Location', 'ecab-taxi-booking-manager')), $end_location);
				}
				
				$threshold_base_p = isset($values['mptbm_threshold_base_price']) ? $values['mptbm_threshold_base_price'] : 0;
				if ($threshold_base_p > 0) {
					$item->add_meta_data(mptbm_get_translation('base_price_label', __('Base Distance Price', 'ecab-taxi-booking-manager')), wp_kses_post(wc_price($threshold_base_p)));
					$item->add_meta_data('_mptbm_threshold_base_price', $threshold_base_p);
				}
			
				// Add extra stops (one or more, in order) if the setting is enabled and any exist
				$extra_stop_enabled = MP_Global_Function::get_settings('mptbm_general_settings', 'mptbm_extra_stop_between_pickup_dropoff', 'no');
				$extra_stop_locations = isset($values['mptbm_extra_stop_places']) ? array_values(array_filter(array_map(array('MPTBM_Function', 'plain_text'), (array) $values['mptbm_extra_stop_places']))) : [];

				if ($extra_stop_enabled === 'yes' && !empty($extra_stop_locations)) {
					$item->add_meta_data(mptbm_get_translation('extra_stop_location_label', __('Extra Stops', 'ecab-taxi-booking-manager')), implode(', ', $extra_stop_locations));

					$stop_price_per_unit = (float) MP_Global_Function::get_post_info($post_id, 'mptbm_stop_price', 0);
					$stop_quantity = isset($values['mptbm_transport_quantity']) ? (int) $values['mptbm_transport_quantity'] : 1;
					$stop_total_price = $stop_price_per_unit * count($extra_stop_locations) * $stop_quantity;
					if ($stop_total_price > 0) {
						$item->add_meta_data(mptbm_get_translation('extra_stop_price_label', __('Extra Stop Charge', 'ecab-taxi-booking-manager')), wp_kses_post(wc_price($stop_total_price)));
						$item->add_meta_data('_mptbm_stop_price', $stop_total_price);
					}
				}

				// Add Stoppage - persist each selected stop as its own order-item meta
				// row so it stays attached to the booking after checkout (admin
				// bookings list, driver-facing order view, etc.).
				$mptbm_stoppage_selection = isset($values['mptbm_stoppage_info']) ? (array) $values['mptbm_stoppage_info'] : [];
				foreach ($mptbm_stoppage_selection as $stoppage) {
					$label = $stoppage['stoppage_name'];
					if (!empty($stoppage['stoppage_duration'])) {
						$label .= ' (' . $stoppage['stoppage_duration'] . ')';
					}
					$item->add_meta_data(
						mptbm_get_translation('stoppage_label', __('Stoppage', 'ecab-taxi-booking-manager')),
						$label . ' — ' . wp_kses_post(wc_price((float) $stoppage['stoppage_price']))
					);
				}
				$distance = isset($values['mptbm_distance']) ? $values['mptbm_distance'] : '';
				$distance_text = isset($values['mptbm_distance_text']) ? $values['mptbm_distance_text'] : '';
				$duration = isset($values['mptbm_duration']) ? $values['mptbm_duration'] : '';
				$duration_text = isset($values['mptbm_duration_text']) ? $values['mptbm_duration_text'] : '';
				$base_price = isset($values['mptbm_base_price']) ? $values['mptbm_base_price'] : '';
				$return = $values['mptbm_taxi_return'] ?? '';
				$waiting_time = $values['mptbm_waiting_time'] ?? '';
				$fixed_time = $values['mptbm_fixed_hours'] ?? 0;
				$extra_service = $values['mptbm_extra_service_info'] ?? [];
				$price = isset($values['mptbm_tp']) ? $values['mptbm_tp'] : '';
				$transport_quantity = isset($values['mptbm_transport_quantity']) ? $values['mptbm_transport_quantity'] : 1;
				$item->set_quantity( $transport_quantity );
				if ($original_price_based !== 'manual') {
					$item->add_meta_data(mptbm_get_translation('approximate_distance_label', __('Approximate Distance', 'ecab-taxi-booking-manager')), $distance_text);
					$item->add_meta_data(mptbm_get_translation('approximate_time_label', __('Approximate Time', 'ecab-taxi-booking-manager')), $duration_text);
				}

				if ($waiting_time && $waiting_time > 0) {
					$item->add_meta_data(mptbm_get_translation('extra_waiting_hours_label', __('Extra Waiting Hours', 'ecab-taxi-booking-manager')), $waiting_time . ' ' . mptbm_get_translation('hours_in_waiting_label', __('Hour', 'ecab-taxi-booking-manager')));
				}
				if ($fixed_time && $fixed_time > 0) {
					$service_times_value = ($original_price_based === 'fixed_daily')
						? sprintf(_n('%d Day', '%d Days', (int) round($fixed_time), 'ecab-taxi-booking-manager'), (int) round($fixed_time))
						: $fixed_time . ' ' . mptbm_get_translation('hours_in_waiting_label', __('Hour', 'ecab-taxi-booking-manager'));
					$item->add_meta_data(mptbm_get_translation('service_times_label', __('Service Times', 'ecab-taxi-booking-manager')), $service_times_value);
				}
				$item->add_meta_data(mptbm_get_translation('date_label', __('Date', 'ecab-taxi-booking-manager')), esc_html(MP_Global_Function::date_format($date)));
				$item->add_meta_data(mptbm_get_translation('time_label', __('Time', 'ecab-taxi-booking-manager')), esc_html(MP_Global_Function::date_format($date, 'time')));
				$item->add_meta_data(mptbm_get_translation('transport_quantity_label', __('Transport Quantity', 'ecab-taxi-booking-manager')), $transport_quantity);

				$item->add_meta_data('_mptbm_id', $post_id);
				$item->add_meta_data('_mptbm_date', $date);
				$item->add_meta_data('_mptbm_start_place', $start_location);
				$item->add_meta_data('_mptbm_end_place', $end_location);
				$item->add_meta_data('_mptbm_distance', $distance);
				$item->add_meta_data('_mptbm_duration', $duration);
				$item->add_meta_data('_mptbm_base_price', $base_price);
				$item->add_meta_data('_mptbm_tp', $price);
				$item->add_meta_data('_mptbm_transport_quantity', $transport_quantity);
				$item->add_meta_data('_mptbm_taxi_return', $return);
				$item->add_meta_data('_mptbm_waiting_time', $waiting_time);
				$item->add_meta_data('_mptbm_fixed_hours', $fixed_time);
				$item->add_meta_data('_mptbm_service_info', $extra_service);
				// Store passengers and bags counts when enabled in pro plugin settings
			$pro_active = class_exists('MPTBM_Dependencies_Pro');
			$search_filter_settings = $pro_active ? get_option('mptbm_search_filter_settings', array()) : array();
			$enable_max_passenger_filter = isset($search_filter_settings['enable_max_passenger_filter']) ? $search_filter_settings['enable_max_passenger_filter'] : 'no';
			$enable_max_bag_filter = isset($search_filter_settings['enable_max_bag_filter']) ? $search_filter_settings['enable_max_bag_filter'] : 'no';
			$enable_max_hand_luggage_filter = isset($search_filter_settings['enable_max_hand_luggage_filter']) ? $search_filter_settings['enable_max_hand_luggage_filter'] : 'no';

			if ($pro_active && $enable_max_passenger_filter === 'yes') {
				$passengers = isset($values['mptbm_passengers']) ? absint($values['mptbm_passengers']) : 1;
				$item->add_meta_data(mptbm_get_translation('number_of_passengers_label', __('Number of Passengers', 'ecab-taxi-booking-manager')), $passengers);
				$item->add_meta_data('_mptbm_passengers', $passengers);
			}

			if ($pro_active && $enable_max_bag_filter === 'yes') {
				$bags = isset($values['mptbm_bags']) ? absint($values['mptbm_bags']) : 0;
				$item->add_meta_data(mptbm_get_translation('number_of_bags_label', __('Number of Bags', 'ecab-taxi-booking-manager')), $bags);
				$item->add_meta_data('_mptbm_bags', $bags);
			}

			if ($pro_active && $enable_max_hand_luggage_filter === 'yes') {
				$hand_luggage = isset($values['mptbm_hand_luggage']) ? absint($values['mptbm_hand_luggage']) : 0;
				$item->add_meta_data(mptbm_get_translation('number_of_hand_luggage_label', __('Number of Hand Luggage', 'ecab-taxi-booking-manager')), $hand_luggage);
				$item->add_meta_data('_mptbm_hand_luggage', $hand_luggage);
			}
			$child_seats = isset($values['mptbm_child_seats']) ? absint($values['mptbm_child_seats']) : 0;
			if ($child_seats > 0) {
				$item->add_meta_data(esc_html__('Child / Booster Seats', 'ecab-taxi-booking-manager'), $child_seats);
				$item->add_meta_data('_mptbm_child_seats', $child_seats);
			}
			$flight_number = isset($values['mptbm_flight_number']) ? MPTBM_Function::plain_text($values['mptbm_flight_number']) : '';
			if ($flight_number !== '') {
				$item->add_meta_data(esc_html__('Flight Number', 'ecab-taxi-booking-manager'), $flight_number);
				$item->add_meta_data('_mptbm_flight_number', $flight_number);
			}
			$airport_terminal = isset($values['mptbm_airport_terminal']) ? MPTBM_Function::plain_text($values['mptbm_airport_terminal']) : '';
			if ($airport_terminal !== '') {
				$item->add_meta_data(esc_html__('Terminal', 'ecab-taxi-booking-manager'), $airport_terminal);
				$item->add_meta_data('_mptbm_airport_terminal', $airport_terminal);
			}
			$nameboard_text = isset($values['mptbm_nameboard_text']) ? MPTBM_Function::plain_text($values['mptbm_nameboard_text']) : '';
			if ($nameboard_text !== '') {
				$item->add_meta_data(esc_html__('Nameboard Sign', 'ecab-taxi-booking-manager'), $nameboard_text);
				$item->add_meta_data('_mptbm_nameboard_text', $nameboard_text);
			}
			$lead_name = isset($values['mptbm_lead_passenger_name']) ? MPTBM_Function::plain_text($values['mptbm_lead_passenger_name']) : '';
			if ($lead_name !== '') {
				$item->add_meta_data(esc_html__('Lead Passenger Name', 'ecab-taxi-booking-manager'), $lead_name);
				$item->add_meta_data('_mptbm_lead_passenger_name', $lead_name);
			}
			$lead_phone = isset($values['mptbm_lead_passenger_phone']) ? MPTBM_Function::plain_text($values['mptbm_lead_passenger_phone']) : '';
			if ($lead_phone !== '') {
				$item->add_meta_data(esc_html__('Lead Passenger Phone', 'ecab-taxi-booking-manager'), $lead_phone);
				$item->add_meta_data('_mptbm_lead_passenger_phone', $lead_phone);
			}
			$airport_fee = isset($values['mptbm_airport_fee']) ? (float) $values['mptbm_airport_fee'] : 0.0;
			if ($airport_fee > 0) {
				$item->add_meta_data(esc_html__('Airport Surcharge', 'ecab-taxi-booking-manager'), wp_strip_all_tags(wc_price($airport_fee)));
				$item->add_meta_data('_mptbm_airport_fee', $airport_fee);
			}
			$rush_fee = isset($values['mptbm_rush_fee']) ? (float) $values['mptbm_rush_fee'] : 0.0;
			if ($rush_fee > 0) {
				$item->add_meta_data(esc_html__('Rush Booking Fee', 'ecab-taxi-booking-manager'), wp_strip_all_tags(wc_price($rush_fee)));
				$item->add_meta_data('_mptbm_rush_fee', $rush_fee);
			}
			$tip_amount = isset($values['mptbm_tip_amount']) ? (float) $values['mptbm_tip_amount'] : 0.0;
			if ($tip_amount > 0) {
				$item->add_meta_data(esc_html__('Chauffeur Tip', 'ecab-taxi-booking-manager'), wp_strip_all_tags(wc_price($tip_amount)));
				$item->add_meta_data('_mptbm_tip_amount', $tip_amount);
			}	

				if ($return && $return > 1) {
					$item->add_meta_data(mptbm_get_translation('transfer_type_label', __('Transfer Type', 'ecab-taxi-booking-manager')), mptbm_get_translation('return_label', __('Return', 'ecab-taxi-booking-manager')));
					if (MP_Global_Function::get_settings('mptbm_general_settings', 'enable_return_in_different_date') == 'yes') {
						$return_date = $values['mptbm_return_target_date'] ?? '';
						$return_time = $values['mptbm_return_target_time'] ?? '';

						// Combine return date and time into datetime string (like mptbm_date)
						$return_datetime = $return_date;
						if (!empty($return_time) && $return_time !== '' && $return_time !== '0') {
							// Format return_time to H:i format if numeric
							if (is_numeric($return_time)) {
								$hours = floor($return_time);
								$minutes = round(($return_time - $hours) * 100);
								$return_time_formatted = sprintf('%02d:%02d', $hours, $minutes);
							} else {
								$return_time_formatted = $return_time;
							}
							$return_datetime = $return_date . ' ' . $return_time_formatted;
						}

						// Format date and time using same function as journey date/time
						if (!empty($return_date) && $return_date !== '' && $return_date !== '0') {
							$formatted_return_date = MP_Global_Function::date_format($return_datetime, 'd M, Y');
							if ($formatted_return_date && $formatted_return_date !== '01 Jan, 1970') {
								$item->add_meta_data(mptbm_get_translation('return_date_label', __('Return Date', 'ecab-taxi-booking-manager')), esc_html($formatted_return_date));
							}
						}
						
						if (!empty($return_time) && $return_time !== '' && $return_time !== '0') {
							$formatted_return_time = MP_Global_Function::date_format($return_datetime, 'time');
							if ($formatted_return_time) {
								$item->add_meta_data(mptbm_get_translation('return_time_label', __('Return Time', 'ecab-taxi-booking-manager')), esc_html($formatted_return_time));
							}
						}
						
						$item->add_meta_data('_mptbm_return_date', $return_date);
						$item->add_meta_data('_mptbm_return_time', $return_time);
					}
					$item->add_meta_data(esc_html__('Transport Quantity', 'ecab-taxi-booking-manager'), $transport_quantity);
				}
				$price_display_type = MP_Global_Function::get_post_info($post_id, 'mptbm_price_display_type');
				if ($price_display_type === 'custom_message') {
					$custom_message = MP_Global_Function::get_post_info($post_id, 'mptbm_custom_price_message');
					$item->add_meta_data(esc_html__('Price ', 'ecab-taxi-booking-manager'), esc_html($custom_message));
				} else {
					$item->add_meta_data(esc_html__('Price ', 'ecab-taxi-booking-manager'), wp_kses_post(wc_price($base_price)));
				}
				if (sizeof($extra_service) > 0) {
					$item->add_meta_data(esc_html__('Optional Service ', 'ecab-taxi-booking-manager'), '');
					foreach ($extra_service as $service) {
						$item->add_meta_data(esc_html__('Services Name ', 'ecab-taxi-booking-manager'), $service['service_name']);
						$item->add_meta_data(esc_html__('Services Quantity ', 'ecab-taxi-booking-manager'), $service['service_quantity']);
						$item->add_meta_data(esc_html__('Price ', 'ecab-taxi-booking-manager'), esc_html(' ( ') . wp_kses_post(wc_price($service['service_price'])) . esc_html(' X ') . esc_html($service['service_quantity']) . esc_html(') = ') . wp_kses_post(wc_price($service['service_price'] * $service['service_quantity'])));
					}
				}
				if (class_exists('MPTBM_Plugin_Ecab_Calendar_Addon')) {
					// Prepare date and time for Google Calendar format
					$formatted_date = MP_Global_Function::date_format($date);
					$formatted_time = MP_Global_Function::date_format($date, 'time');
					// Combine the provided formatted date and time
					$date_time_string = $formatted_date . ' ' . $formatted_time; // Combine date and time as a single string

					// Get the WordPress time zone
					$timezone = new DateTimeZone(wp_timezone_string());

					// Create DateTime object with the combined date and time, and apply WordPress time zone
					$start_date_time = new DateTime($date_time_string, $timezone);

					// Convert to UTC (Google Calendar requires UTC time format)
					$start_date_time->setTimezone(new DateTimeZone('UTC'));

					// Format date and time for Google Calendar
					$formatted_date_time = $start_date_time->format('Ymd\THis\Z'); // Start time in Google Calendar format

					// Default: a 2-hour placeholder block for the pickup leg alone.
					$end_date_time = clone $start_date_time;
					$end_date_time->modify('+2  hour');

					// A return booking with its own captured return date/time (only saved
					// when Settings > General > "Enable Return In Different Date" is on -
					// see checkout_create_order_line_item() above) spans the whole round
					// trip instead, so the calendar event runs from pickup through the
					// actual return rather than always ending 2 hours after pickup
					// regardless of when the vehicle is really expected back.
					$is_return_event = false;
					$return_datetime_string = '';
					if ($return && $return > 1) {
						$calendar_return_date = $values['mptbm_return_target_date'] ?? '';
						$calendar_return_time = $values['mptbm_return_target_time'] ?? '';
						if (!empty($calendar_return_date) && $calendar_return_date !== '0') {
							$return_datetime_string = $calendar_return_date;
							if (!empty($calendar_return_time) && $calendar_return_time !== '0') {
								if (is_numeric($calendar_return_time)) {
									$r_hours = floor($calendar_return_time);
									$r_minutes = round(($calendar_return_time - $r_hours) * 100);
									$return_datetime_string .= ' ' . sprintf('%02d:%02d', $r_hours, $r_minutes);
								} else {
									$return_datetime_string .= ' ' . $calendar_return_time;
								}
							}
							try {
								$return_date_time = new DateTime($return_datetime_string, $timezone);
								$return_date_time->setTimezone(new DateTimeZone('UTC'));
								if ($return_date_time > $start_date_time) {
									$end_date_time = $return_date_time;
									$is_return_event = true;
								}
							} catch (Exception $e) {
								// Unparseable return date/time - fall back to the 2-hour
								// pickup-only block set above rather than breaking checkout.
							}
						}
					}
					$formatted_end_time = $end_date_time->format('Ymd\THis\Z'); // End time in Google Calendar format
					$driver_id = get_post_meta($post_id, 'mptbm_selected_driver', true);
					if ($driver_id) {
						$driver_info = get_userdata($driver_id);
						$driver_name = $driver_info->display_name;
						$driver_email = $driver_info->user_email;
					} else {
						$driver_name = '';
						$driver_email = '';
					}

					// Build the details string conditionally
					$details = "Transport service from " . $start_location . " to " . $end_location;
					if ($is_return_event) {
						$details .= ". Return journey included - back by " . MP_Global_Function::date_format($return_datetime_string);
					}
					if ($driver_email) {
						$details .= ". Driver email: " . $driver_email;
					}
					if ($driver_name) {
						$driver_name = $driver_name;
					}

					// Create Google Calendar link
					$google_calendar_link = "https://www.google.com/calendar/render?action=TEMPLATE&text="
						. urlencode($this->ordered_item_name) // Event title
						. "&dates=" . $formatted_date_time . "/" . $formatted_end_time // Start and end times
						. "&details=" . urlencode($details)
						. "&location=" . urlencode($start_location)
						. "&sf=true&output=xml";

					// Add Google Calendar link as meta data
					$item->add_meta_data(
						esc_html__('Add this event to your Google Calendar', 'ecab-taxi-booking-manager'),
						'<a href="' . esc_url($google_calendar_link) . '" target="_blank">' . esc_html__('Add this event to your Google Calendar', 'ecab-taxi-booking-manager') . '</a>'
					);
				}
				$item->add_meta_data('_mptbm_id', $post_id);
				$item->add_meta_data('_mptbm_date', $date);
				$item->add_meta_data('_mptbm_start_place', $start_location);
				if (!($original_price_based === 'fixed_hourly' && $disable_dropoff_hourly === 'disable')) {
					$item->add_meta_data('_mptbm_end_place', $end_location);
				}
				// Add hidden extra stops meta (ordered array) if any exist
				if (!empty($extra_stop_locations)) {
					$item->add_meta_data('_mptbm_extra_stop_place', $extra_stop_locations);
					$stop_price_per_unit = (float) MP_Global_Function::get_post_info($post_id, 'mptbm_stop_price', 0);
					$stop_total_price = $stop_price_per_unit * count($extra_stop_locations) * $transport_quantity;
					if ($stop_total_price > 0) {
						$item->add_meta_data('_mptbm_stop_price', $stop_total_price);
					}
				}
				$item->add_meta_data('_mptbm_taxi_return', $return);
				$item->add_meta_data('_mptbm_waiting_time', $waiting_time);
				$item->add_meta_data('_mptbm_fixed_hours', $fixed_time);
				$item->add_meta_data('_mptbm_distance', $distance);
				$item->add_meta_data('_mptbm_distance_text', $distance_text);
				$item->add_meta_data('_mptbm_duration', $duration);
				$item->add_meta_data('_mptbm_duration_text', $duration_text);
				$item->add_meta_data('_mptbm_base_price', $base_price);
				$item->add_meta_data('_mptbm_tp', $price);
				$item->add_meta_data('_mptbm_service_info', $extra_service);
				// Raw data counterpart of the human-readable "Stoppage" rows added above -
				// without this, checkout_order_processed() has nothing to copy onto the
				// booking post and mptbm_stoppage_info ends up empty there.
				$item->add_meta_data('_mptbm_stoppage_info', $mptbm_stoppage_selection);
				$item->add_meta_data('_mptbm_transport_quantity', $transport_quantity);
				// The coordinates the fare was measured on (see MPTBM_Function::route_record()).
				foreach ((array) ($values['mptbm_route_record'] ?? array()) as $route_key => $route_value) {
					$item->add_meta_data('_' . $route_key, sanitize_text_field((string) $route_value));
				}

				do_action('mptbm_checkout_create_order_line_item', $item, $values);
			}
		}
		public function checkout_order_processed($order_id)
		{
			$order = is_a($order_id, 'WC_Order') ? $order_id : wc_get_order(absint($order_id));
			$order_id = $order ? $order->get_id() : 0;
			if ( ! $order_id ) {
				return;
			}
			if ($order_id) {
				$order_status = $order->get_status();
				$payment_method = $order->get_payment_method_title();
				$user_id = $order->get_customer_id();

				if ($order_status != 'failed') {
					foreach ($order->get_items() as $item_id => $item) {
						$post_id = MP_Global_Function::get_order_item_meta($item_id, '_mptbm_id');
						if (get_post_type($post_id) == MPTBM_Function::get_cpt()) {
							$date = MP_Global_Function::get_order_item_meta($item_id, '_mptbm_date');
							$date = $date ? MP_Global_Function::data_sanitize($date) : '';
							$start_place = MP_Global_Function::get_order_item_meta($item_id, '_mptbm_start_place');
							$start_place = $start_place ? MP_Global_Function::data_sanitize($start_place) : '';
							$end_place = MP_Global_Function::get_order_item_meta($item_id, '_mptbm_end_place');
							$end_place = $end_place ? MP_Global_Function::data_sanitize($end_place) : '';
							$extra_stop_place = MP_Global_Function::get_order_item_meta($item_id, '_mptbm_extra_stop_place');
							$extra_stop_place = $extra_stop_place ? MP_Global_Function::data_sanitize($extra_stop_place) : '';
							
							$waiting_time = MP_Global_Function::get_order_item_meta($item_id, '_mptbm_waiting_time');
							$waiting_time = $waiting_time ? MP_Global_Function::data_sanitize($waiting_time) : '';
							$return = MP_Global_Function::get_order_item_meta($item_id, '_mptbm_taxi_return');
							$return = $return ? MP_Global_Function::data_sanitize($return) : '';
							$fixed_time = MP_Global_Function::get_order_item_meta($item_id, '_mptbm_fixed_hours');
							$fixed_time = $fixed_time ? MP_Global_Function::data_sanitize($fixed_time) : '';
							$distance = MP_Global_Function::get_order_item_meta($item_id, '_mptbm_distance');
							$distance = $distance ? MP_Global_Function::data_sanitize($distance) : '';
							$duration = MP_Global_Function::get_order_item_meta($item_id, '_mptbm_duration');
							$duration = $duration ? MP_Global_Function::data_sanitize($duration) : '';
							$base_price = MP_Global_Function::get_order_item_meta($item_id, '_mptbm_base_price');
							$base_price = $base_price ? MP_Global_Function::data_sanitize($base_price) : '';
							$threshold_base_price = MP_Global_Function::get_order_item_meta($item_id, '_mptbm_threshold_base_price');
							$threshold_base_price = $threshold_base_price ? MP_Global_Function::data_sanitize($threshold_base_price) : '';
							$service = MP_Global_Function::get_order_item_meta($item_id, '_mptbm_service_info');
							$service_info = $service ? MP_Global_Function::data_sanitize($service) : [];
							$stoppage = MP_Global_Function::get_order_item_meta($item_id, '_mptbm_stoppage_info');
							$stoppage_info = $stoppage ? MP_Global_Function::data_sanitize($stoppage) : [];
							$price = MP_Global_Function::get_order_item_meta($item_id, '_mptbm_tp');
							$price = $price ? MP_Global_Function::data_sanitize($price) : [];
							$transport_quantity = MP_Global_Function::get_order_item_meta($item_id, '_mptbm_transport_quantity');
							$quantity = $transport_quantity ? MP_Global_Function::data_sanitize($transport_quantity) : 1;

							$data = [
								'mptbm_id' => $post_id,
								'mptbm_date' => $date,
								'mptbm_start_place' => $start_place,
								'mptbm_end_place' => $end_place,
								'mptbm_extra_stop_place' => $extra_stop_place,
								'mptbm_waiting_time' => $waiting_time,
								'mptbm_taxi_return' => $return,
								'mptbm_fixed_hours' => $fixed_time,
								'mptbm_distance' => $distance,
								'mptbm_duration' => $duration,
								'mptbm_base_price' => $base_price,
								'mptbm_threshold_base_price' => $threshold_base_price,
								'mptbm_order_id' => $order_id,
								'mptbm_order_item_id' => $item_id,
								'mptbm_order_status' => $order_status,
								'mptbm_payment_method' => $order->get_payment_method_title(),
								'mptbm_user_id' => $user_id,
								'mptbm_tp' => $price,
								'mptbm_service_info' => $service_info,
								'mptbm_stoppage_info' => $stoppage_info,
								'mptbm_billing_name' => $order->get_billing_first_name() . ' ' . $order->get_billing_last_name(),
								'mptbm_billing_email' => $order->get_billing_email(),
								'mptbm_billing_phone' => $order->get_billing_phone(),
								'mptbm_target_pickup_interval_time' => MPTBM_Function::get_general_settings('mptbm_pickup_interval_time', '30'),
								'mptbm_transport_quantity' => $quantity
							];
							foreach (array_keys(MPTBM_Function::route_record(array())) as $route_key) {
								$data[$route_key] = sanitize_text_field(MP_Global_Function::get_order_item_meta($item_id, '_' . $route_key));
							}

							if ($return > 1 && MP_Global_Function::get_settings('mptbm_general_settings', 'enable_return_in_different_date') == 'yes') {
								$data['mptbm_return_target_date'] = MP_Global_Function::get_order_item_meta($item_id, '_mptbm_return_date');
								$data['mptbm_return_target_time'] = MP_Global_Function::get_order_item_meta($item_id, '_mptbm_return_time');
							}
							
							// Add passenger and bag data based on pro plugin settings
				$pro_active = class_exists('MPTBM_Dependencies_Pro');
				$search_filter_settings = $pro_active ? get_option('mptbm_search_filter_settings', array()) : array();
				$enable_max_passenger_filter = isset($search_filter_settings['enable_max_passenger_filter']) ? $search_filter_settings['enable_max_passenger_filter'] : 'no';
				$enable_max_bag_filter = isset($search_filter_settings['enable_max_bag_filter']) ? $search_filter_settings['enable_max_bag_filter'] : 'no';
				$enable_max_hand_luggage_filter = isset($search_filter_settings['enable_max_hand_luggage_filter']) ? $search_filter_settings['enable_max_hand_luggage_filter'] : 'no';

				if ($pro_active && $enable_max_passenger_filter === 'yes') {
					$data['mptbm_passengers'] = MP_Global_Function::get_order_item_meta($item_id, '_mptbm_passengers') ?? 1;
				}

				if ($pro_active && $enable_max_bag_filter === 'yes') {
					$bags_meta = MP_Global_Function::get_order_item_meta($item_id, '_mptbm_bags');
					if ($bags_meta !== '') {
						$data['mptbm_bags'] = absint($bags_meta);
					}
				}

				if ($pro_active && $enable_max_hand_luggage_filter === 'yes') {
					$hand_luggage_meta = MP_Global_Function::get_order_item_meta($item_id, '_mptbm_hand_luggage');
					if ($hand_luggage_meta !== '') {
						$data['mptbm_hand_luggage'] = absint($hand_luggage_meta);
					}
				}
							

							// Keyed by the specific order item, not just the vehicle: an order
							// can legitimately contain the same vehicle more than once (e.g. a
							// recurring series - the same vehicle booked on several different
							// dates within one order). Keying on (order, vehicle) alone treated
							// every item after the first as a duplicate of it and skipped
							// creating its booking entirely, losing that occurrence's own date/price.
							$existing_booking = get_posts(array(
								'post_type'      => 'mptbm_booking',
								'post_status'    => 'any',
								'posts_per_page' => 1,
								'fields'         => 'ids',
								'meta_query'     => array(
									array('key' => 'mptbm_order_id', 'value' => $order_id),
									array('key' => 'mptbm_order_item_id', 'value' => $item_id),
								),
							));
							if ($existing_booking) {
								update_post_meta($existing_booking[0], 'mptbm_order_item_id', $item_id);
								update_post_meta($existing_booking[0], 'mptbm_order_status', $order_status);
								continue;
							}

							$booking_data = apply_filters('add_mptbm_booking_data', $data, $post_id);
								$booking_id = self::add_cpt_data('mptbm_booking', $booking_data['mptbm_billing_name'], $booking_data);
								if (!$booking_id) {
									if (doing_action('woocommerce_store_api_checkout_order_processed')) {
										// The Store API reads any non-payable status set here as "no payment
										// needed" and marks the order paid without charging. Stop the checkout
										// instead: the order stays pending and unpaid, the shopper sees why.
										$order->add_order_note(__('Vehicle inventory changed during checkout; the checkout was stopped before payment.', 'ecab-taxi-booking-manager'));
										$this->refuse_cart_item(new WP_Error('mptbm_vehicle_unavailable', __('The selected vehicle is no longer available for this time. Please choose another vehicle.', 'ecab-taxi-booking-manager')));
									}
									$order->update_status('on-hold', __('Vehicle inventory changed during checkout; manual review is required.', 'ecab-taxi-booking-manager'));
									continue;
								}

							if (sizeof($service_info) > 0) {
								foreach ($service_info as $service) {
									$ex_data = [
										'mptbm_id' => $post_id,
										'mptbm_date' => $date,
										'mptbm_order_id' => $order_id,
										'mptbm_order_status' => $order_status,
										'mptbm_service_name' => $service['service_name'],
										'mptbm_service_quantity' => $service['service_quantity'],
										'mptbm_service_price' => $service['service_price'],
										'mptbm_payment_method' => $payment_method,
										'mptbm_user_id' => $user_id
									];
									self::add_cpt_data('mptbm_service_book', '#' . $order_id . $ex_data['mptbm_service_name'], $ex_data);
								}
							}

							$data['mptbm_item_name'] = $this->ordered_item_name;
							// The booking record this payload belongs to. Listeners (Google
							// Calendar, Sheets) need a stable per-item identity to store sync
							// state against - the order id alone is ambiguous because one order
							// can hold several journeys.
							$data['mptbm_booking_id'] = $booking_id;
							$driver_id = get_post_meta($post_id, 'mptbm_selected_driver', true);
							if ($driver_id) {
								$driver_info = get_userdata($driver_id);
								if ($driver_info) {
									$data['mptbm_item_driver_name'] = $driver_info->display_name;
									$data['mptbm_item_driver_email'] = $driver_info->user_email;
									$data['mptbm_item_driver_phone'] = get_user_meta($driver_id, 'user_phone', true);
								}
							}
							do_action('mptbm_checkout_order_processed', $data);
						}
					}
				}
			}
		}
		public function order_status_changed($order_id)
		{
			$order = wc_get_order($order_id);
			$order_status = $order->get_status();
			foreach ($order->get_items() as $item_id => $item_values) {
				$post_id = MP_Global_Function::get_order_item_meta($item_id, '_mptbm_id');
				if (get_post_type($post_id) == MPTBM_Function::get_cpt()) {
					if ($order->has_status('processing') || $order->has_status('pending') || $order->has_status('on-hold') || $order->has_status('completed') || $order->has_status('cancelled') || $order->has_status('refunded') || $order->has_status('failed') || $order->has_status('requested')) {
						$this->wc_order_status_change($order_status, $post_id, $order_id);
					}
				}
			}
		}
		/**
		 * Keep the booking's account AND contact details in step with the order's customer.
		 *
		 * checkout_order_processed() copies the customer onto the booking once, as
		 * mptbm_user_id plus a one-time snapshot of mptbm_billing_name/_email/_phone. An
		 * operator who books on a customer's behalf and then moves the order to that
		 * customer in WooCommerce would otherwise leave the booking - its account bookings
		 * list, reviews, ride notifications, AND the name/email/phone shown in the ecab
		 * Bookings admin screen and used for "Resend Email" - stuck on the operator's own
		 * details, since nothing previously re-read them after that initial snapshot.
		 */
		public function sync_booking_customer($order_id, $order = null)
		{
			$order = $order instanceof WC_Order ? $order : wc_get_order($order_id);
			if (!$order instanceof WC_Order) {
				return;
			}
			$customer_id = absint($order->get_customer_id());
			$billing_name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
			$billing_email = $order->get_billing_email();
			$billing_phone = $order->get_billing_phone();
			$records = get_posts(array(
				'post_type' => array('mptbm_booking', 'mptbm_service_book'),
				'post_status' => 'any',
				'posts_per_page' => -1,
				'fields' => 'ids',
				'no_found_rows' => true,
				'meta_query' => array(
					array('key' => 'mptbm_order_id', 'value' => $order->get_id()),
				),
			));
			foreach ($records as $record_id) {
				// A non-WooCommerce booking is its own order id; it is never a WC order's.
				if ((int) $record_id === (int) $order->get_id()) {
					continue;
				}
				if (absint(get_post_meta($record_id, 'mptbm_user_id', true)) !== $customer_id) {
					update_post_meta($record_id, 'mptbm_user_id', $customer_id);
				}
				if ('' !== $billing_name && get_post_meta($record_id, 'mptbm_billing_name', true) !== $billing_name) {
					update_post_meta($record_id, 'mptbm_billing_name', $billing_name);
				}
				if ('' !== $billing_email && get_post_meta($record_id, 'mptbm_billing_email', true) !== $billing_email) {
					update_post_meta($record_id, 'mptbm_billing_email', $billing_email);
				}
				if ('' !== $billing_phone && get_post_meta($record_id, 'mptbm_billing_phone', true) !== $billing_phone) {
					update_post_meta($record_id, 'mptbm_billing_phone', $billing_phone);
				}
			}
		}
		//**************************//
		public function show_cart_item($cart_item, $post_id)
		{
			$date = array_key_exists('mptbm_date', $cart_item) ? $cart_item['mptbm_date'] : '';

			$start_location = array_key_exists('mptbm_start_place', $cart_item) ? $cart_item['mptbm_start_place'] : '';
			$end_location = array_key_exists('mptbm_end_place', $cart_item) ? $cart_item['mptbm_end_place'] : '';
			$threshold_base_price = array_key_exists('mptbm_threshold_base_price', $cart_item) ? $cart_item['mptbm_threshold_base_price'] : 0;
			$base_price = array_key_exists('mptbm_base_price', $cart_item) ? $cart_item['mptbm_base_price'] : 0;
			$return = array_key_exists('mptbm_taxi_return', $cart_item) ? $cart_item['mptbm_taxi_return'] : '';
			$waiting_time = array_key_exists('mptbm_waiting_time', $cart_item) ? $cart_item['mptbm_waiting_time'] : '';
			$fixed_time = array_key_exists('mptbm_fixed_hours', $cart_item) ? $cart_item['mptbm_fixed_hours'] : '';
			$original_price_based = array_key_exists('original_price_based', $cart_item) ? $cart_item['original_price_based'] : '';
			$extra_service = array_key_exists('mptbm_extra_service_info', $cart_item) ? $cart_item['mptbm_extra_service_info'] : [];
			$passengers = array_key_exists('mptbm_passengers', $cart_item) ? absint($cart_item['mptbm_passengers']) : '';
			if ($passengers === '' && array_key_exists('mptbm_max_passenger', $cart_item)) {
				$passengers = absint($cart_item['mptbm_max_passenger']);
			}
			$bags = array_key_exists('mptbm_bags', $cart_item) ? $cart_item['mptbm_bags'] : '';
			$hand_luggages = array_key_exists('mptbm_hand_luggage', $cart_item) ? $cart_item['mptbm_hand_luggage'] : '';
			$extra_stop_locations = array_key_exists('mptbm_extra_stop_places', $cart_item) ? (array) $cart_item['mptbm_extra_stop_places'] : [];

			// Check pro plugin settings for displaying features
			$pro_active = class_exists('MPTBM_Dependencies_Pro');
			$search_filter_settings = $pro_active ? get_option('mptbm_search_filter_settings', array()) : array();
			$enable_max_passenger_filter = isset($search_filter_settings['enable_max_passenger_filter']) ? $search_filter_settings['enable_max_passenger_filter'] : 'no';
			$enable_max_bag_filter = isset($search_filter_settings['enable_max_bag_filter']) ? $search_filter_settings['enable_max_bag_filter'] : 'no';
			$enable_max_hand_luggage_filter = isset($search_filter_settings['enable_max_hand_luggage_filter']) ? $search_filter_settings['enable_max_hand_luggage_filter'] : 'no';
			$original_price_based = isset($cart_item['original_price_based']) ? $cart_item['original_price_based'] : '';
			$disable_dropoff_hourly = MP_Global_Function::get_settings('mptbm_general_settings', 'disable_dropoff_hourly', 'enable');
?>
			<div class="mpStyle">
				<?php do_action('mptbm_before_cart_item_display', $cart_item, $post_id); ?>
				<div class="dLayout_xs">
					<ul class="cart_list">
						<li>
							<span class="fas fa-map-marker-alt"></span>
							<h6 class="_mR_xs"><?php echo mptbm_get_translation('pickup_location_label', __('Pickup Location', 'ecab-taxi-booking-manager')); ?> :</h6>
							<span><?php echo esc_html($start_location); ?></span>
						</li>
						<?php if (!($original_price_based === 'fixed_hourly' && $disable_dropoff_hourly === 'disable')): ?>
						<li>
							<span class="fas fa-map-marker-alt"></span>
							<h6 class="_mR_xs"><?php echo mptbm_get_translation('dropoff_location_label', __('Drop-Off Location', 'ecab-taxi-booking-manager')); ?> :</h6>
							<span><?php echo esc_html($end_location); ?></span>
						</li>
						<?php endif; ?>
						<?php if (!empty($threshold_base_price) && $threshold_base_price > 0): ?>
						<li>
							<span class="fas fa-hand-holding-usd"></span>
							<h6 class="_mR_xs"><?php echo mptbm_get_translation('base_price_label', __('Base Distance Price', 'ecab-taxi-booking-manager')); ?> :</h6>
							<span><?php echo wp_kses_post(wc_price($threshold_base_price)); ?></span>
						</li>
						<?php endif; ?>
						<?php
						// Display extra stops (one or more, in order) if the setting is enabled and any exist
						$extra_stop_enabled = MP_Global_Function::get_settings('mptbm_general_settings', 'mptbm_extra_stop_between_pickup_dropoff', 'no');
						if ($extra_stop_enabled === 'yes' && !empty($extra_stop_locations)): ?>
						<li>
							<span class="fas fa-map-marker-alt"></span>
							<h6 class="_mR_xs"><?php echo mptbm_get_translation('extra_stop_location_label', __('Extra Stops', 'ecab-taxi-booking-manager')); ?> :</h6>
							<span><?php echo esc_html(implode(', ', $extra_stop_locations)); ?></span>
						</li>
						<?php
						$stop_price_per_unit = (float) MP_Global_Function::get_post_info($post_id, 'mptbm_stop_price', 0);
						$stop_quantity = array_key_exists('mptbm_transport_quantity', $cart_item) ? (int) $cart_item['mptbm_transport_quantity'] : 1;
						$stop_total_price = $stop_price_per_unit * count($extra_stop_locations) * $stop_quantity;
						if ($stop_total_price > 0): ?>
						<li>
							<span class="fas fa-hand-holding-usd"></span>
							<h6 class="_mR_xs"><?php echo mptbm_get_translation('extra_stop_price_label', __('Extra Stop Charge', 'ecab-taxi-booking-manager')); ?> :</h6>
							<span><?php echo wp_kses_post(wc_price($stop_total_price)); ?></span>
						</li>
						<?php endif; ?>
						<?php endif; ?>
						<?php
						if ($original_price_based !== 'manual') {
						?>
							<li>
								<span class="fas fa-route"></span>
								<h6 class="_mR_xs"><?php echo mptbm_get_translation('approximate_distance_label', __('Approximate Distance', 'ecab-taxi-booking-manager')); ?> :</h6>
								<span><?php echo esc_html($cart_item['mptbm_distance_text']); ?></span>
							</li>
							<li>
								<span class="far fa-clock"></span>
								<h6 class="_mR_xs"><?php echo mptbm_get_translation('approximate_time_label', __('Approximate Time', 'ecab-taxi-booking-manager')); ?> :</h6>
								<span><?php echo esc_html($cart_item['mptbm_duration_text']); ?></span>
							</li>
						<?php } ?>
						<li>
							<span class="far fa-calendar-alt"></span>
							<h6 class="_mR_xs"><?php echo mptbm_get_translation('date_label', __('Date', 'ecab-taxi-booking-manager')); ?> :</h6>
							<span><?php echo esc_html(MP_Global_Function::date_format($date)); ?></span>
						</li>
						<li>
							<span class="far fa-clock"></span>
							<h6 class="_mR_xs"><?php echo mptbm_get_translation('time_label', __('Time', 'ecab-taxi-booking-manager')); ?> :</h6>
							<span><?php echo esc_html(MP_Global_Function::date_format($date, 'time')); ?></span>
						</li>
						<?php if ($return && $return > 1) { ?>
							<li>
								<h6 class="_mR_xs"><?php echo mptbm_get_translation('transfer_type_label', __('Transfer Type', 'ecab-taxi-booking-manager')); ?> :</h6>
								<span><?php echo mptbm_get_translation('return_label', __('Return', 'ecab-taxi-booking-manager')); ?></span>
							</li>

							<?php if (MP_Global_Function::get_settings('mptbm_general_settings', 'enable_return_in_different_date') == 'yes') {

								$return_date = array_key_exists('mptbm_return_target_date', $cart_item) ? $cart_item['mptbm_return_target_date'] : '';
								$return_time = array_key_exists('mptbm_return_target_time', $cart_item) ? $cart_item['mptbm_return_target_time'] : '';
								
								// Combine return date and time into datetime string (like mptbm_date)
								$return_datetime = $return_date;
								if (!empty($return_time) && $return_time !== '' && $return_time !== '0') {
									// Format return_time to H:i format if numeric
									if (is_numeric($return_time)) {
										$hours = floor($return_time);
										$minutes = round(($return_time - $hours) * 100);
										$return_time_formatted = sprintf('%02d:%02d', $hours, $minutes);
									} else {
										$return_time_formatted = $return_time;
									}
									$return_datetime = $return_date . ' ' . $return_time_formatted;
								}

								// Format date and time using same function as journey date/time
								if (!empty($return_date) && $return_date !== '' && $return_date !== '0') {
									$formatted_return_date = MP_Global_Function::date_format($return_datetime, 'd M, Y');
									if ($formatted_return_date && $formatted_return_date !== '01 Jan, 1970') {
							?>
								<li>
									<span class="far fa-calendar-alt"></span>
									<h6 class="_mR_xs"><?php echo mptbm_get_translation('return_date_label', __('Return Date', 'ecab-taxi-booking-manager')); ?> :</h6>
									<span><?php echo esc_html($formatted_return_date); ?></span>
								</li>
							<?php 
									}
								}
								
								if (!empty($return_time) && $return_time !== '' && $return_time !== '0') {
									$formatted_return_time = MP_Global_Function::date_format($return_datetime, 'time');
									if ($formatted_return_time) {
							?>
								<li>
									<span class="far fa-clock"></span>
									<h6 class="_mR_xs"><?php echo mptbm_get_translation('return_time_label', __('Return Time', 'ecab-taxi-booking-manager')); ?> :</h6>
									<span><?php echo esc_html($formatted_return_time); ?></span>
								</li>
							<?php 
									}
								}
							?>
							<?php } ?>
						<?php } ?>
						<?php if ($waiting_time && $waiting_time > 0) { ?>
							<li>
								<h6 class="_mR_xs"><?php echo mptbm_get_translation('extra_waiting_hours_label', __('Extra Waiting Hours', 'ecab-taxi-booking-manager')); ?> :</h6>
								<span><?php echo esc_html($waiting_time); ?><?php echo mptbm_get_translation('hours_in_waiting_label', __('Hours', 'ecab-taxi-booking-manager')); ?></span>
							</li>
						<?php } ?>
						<?php if ($fixed_time && $fixed_time > 0) { ?>
							<li>
								<h6 class="_mR_xs"><?php echo mptbm_get_translation('service_times_label', __('Service Times', 'ecab-taxi-booking-manager')); ?> :</h6>
								<?php if ($original_price_based === 'fixed_daily') { ?>
									<span><?php echo esc_html(sprintf(_n('%d Day', '%d Days', (int) round($fixed_time), 'ecab-taxi-booking-manager'), (int) round($fixed_time))); ?></span>
								<?php } else { ?>
									<span><?php echo esc_html($fixed_time); ?><?php echo mptbm_get_translation('hours_in_waiting_label', __('Hours', 'ecab-taxi-booking-manager')); ?></span>
								<?php } ?>
							</li>
						<?php } ?>
						<?php if ($pro_active && $enable_max_passenger_filter === 'yes') { ?>
							<?php if ($passengers !== '' || $passengers === 0) { ?>
							<li>
								<span class="fas fa-users"></span>
								<h6 class="_mR_xs"><?php esc_html_e('Number of Passengers', 'ecab-taxi-booking-manager'); ?> :</h6>
								<span><?php echo esc_html($passengers); ?></span>
							</li>
							<?php } ?>
						<?php } ?>
						<?php if ($pro_active && $enable_max_bag_filter === 'yes') { ?>
							<?php if ($bags !== '' || $bags === 0 || $bags === '0') { ?>
							<li>
								<span class="fa fa-suitcase-rolling"></span>
								<h6 class="_mR_xs"><?php esc_html_e('Number of Bags', 'ecab-taxi-booking-manager'); ?> :</h6>
								<span><?php echo esc_html($bags); ?></span>
							</li>
							<?php } ?>
						<?php } ?>
						<?php if ($pro_active && $enable_max_hand_luggage_filter === 'yes') { ?>
							<?php if ($hand_luggages !== '' || $hand_luggages === 0 || $hand_luggages === '0') { ?>
							<li>
								<span class="fas fa-briefcase"></span>
								<h6 class="_mR_xs"><?php esc_html_e('Number of Hand Luggage', 'ecab-taxi-booking-manager'); ?> :</h6>
								<span><?php echo esc_html($hand_luggages); ?></span>
							</li>
							<?php } ?>
						<?php } ?>
						<li>
							<span class="fa fa-tag"></span>
							<h6 class="_mR_xs"><?php esc_html_e('Base Price : ', 'ecab-taxi-booking-manager'); ?></h6>
							<?php 
							$price_display_type = MP_Global_Function::get_post_info($post_id, 'mptbm_price_display_type');
							if ($price_display_type === 'custom_message') {
								$custom_message = MP_Global_Function::get_post_info($post_id, 'mptbm_custom_price_message');
								echo esc_html($custom_message);
							} else {
								echo wp_kses_post(wc_price($base_price));
							}
							?>
						</li>
						<?php
						// Display transport quantity
						$transport_quantity = isset($cart_item['mptbm_transport_quantity']) ? absint($cart_item['mptbm_transport_quantity']) : 1;
						?>
						<li>
							<span class="fas fa-car"></span>
							<h6 class="_mR_xs"><?php esc_html_e('Transport Quantity', 'ecab-taxi-booking-manager'); ?> :</h6>
							<span><?php echo esc_html($transport_quantity); ?></span>
						</li>
						<?php do_action('mptbm_cart_item_display', $cart_item, $post_id); ?>
					</ul>
				</div>
				<?php if (sizeof($extra_service) > 0) { ?>
					<h5 class="_mB_xs"><?php esc_html_e('Extra Services', 'ecab-taxi-booking-manager'); ?></h5>
					<?php foreach ($extra_service as $service) { ?>
						<div class="dLayout_xs">
							<ul class="cart_list">
								<li>
									<h6 class="_mR_xs"><?php esc_html_e('Name : ', 'ecab-taxi-booking-manager'); ?></h6>
									<span><?php echo esc_html($service['service_name']); ?></span>
								</li>
								<li>
									<h6 class="_mR_xs"><?php esc_html_e('Quantity : ', 'ecab-taxi-booking-manager'); ?></h6>
									<span><?php echo esc_html($service['service_quantity']); ?></span>
								</li>
								<li>
									<h6 class="_mR_xs"><?php esc_html_e('Price : ', 'ecab-taxi-booking-manager'); ?></h6>
									<span><?php echo esc_html(' ( ') . wp_kses_post(wc_price($service['service_price'])) . esc_html(' X ') . esc_html($service['service_quantity']) . esc_html(' ) =') . wp_kses_post(wc_price($service['service_price'] * $service['service_quantity'])); ?></span>
								</li>
							</ul>
						</div>
					<?php } ?>
				<?php } ?>
				<?php
				$mptbm_stoppage_selection = array_key_exists('mptbm_stoppage_info', $cart_item) ? (array) $cart_item['mptbm_stoppage_info'] : [];
				if (!empty($mptbm_stoppage_selection)) : ?>
					<h5 class="_mB_xs"><?php esc_html_e('Stoppages', 'ecab-taxi-booking-manager'); ?></h5>
					<?php foreach ($mptbm_stoppage_selection as $stoppage) : ?>
						<div class="dLayout_xs">
							<ul class="cart_list">
								<li>
									<h6 class="_mR_xs"><?php esc_html_e('Name : ', 'ecab-taxi-booking-manager'); ?></h6>
									<span><?php echo esc_html($stoppage['stoppage_name']); ?></span>
								</li>
								<?php if (!empty($stoppage['stoppage_duration'])) : ?>
								<li>
									<h6 class="_mR_xs"><?php esc_html_e('Duration : ', 'ecab-taxi-booking-manager'); ?></h6>
									<span><?php echo esc_html($stoppage['stoppage_duration']); ?></span>
								</li>
								<?php endif; ?>
								<li>
									<h6 class="_mR_xs"><?php esc_html_e('Price : ', 'ecab-taxi-booking-manager'); ?></h6>
									<span><?php echo (float) $stoppage['stoppage_price'] > 0 ? wp_kses_post(wc_price($stoppage['stoppage_price'])) : esc_html__('Free', 'ecab-taxi-booking-manager'); ?></span>
								</li>
							</ul>
						</div>
					<?php endforeach; ?>
				<?php endif; ?>
				<?php do_action('mptbm_after_cart_item_display', $cart_item, $post_id); ?>
			</div>
			<?php
		}
		public function wc_order_status_change($order_status, $post_id, $order_id)
		{
			$args = array(
				'post_type' => 'mptbm_booking',
				'posts_per_page' => -1,
				'meta_query' => array(
					'relation' => 'AND',
					array(
						array(
							'key' => 'mptbm_id',
							'value' => $post_id,
							'compare' => '='
						),
						array(
							'key' => 'mptbm_order_id',
							'value' => $order_id,
							'compare' => '='
						)
					)
				)
			);
			$loop = new WP_Query($args);
			foreach ($loop->posts as $user) {
				$user_id = $user->ID;
				update_post_meta($user_id, 'mptbm_order_status', $order_status);
			}
			$args = array(
				'post_type' => 'mptbm_service_book',
				'posts_per_page' => -1,
				'meta_query' => array(
					'relation' => 'AND',
					array(
						array(
							'key' => 'mptbm_id',
							'value' => $post_id,
							'compare' => '='
						),
						array(
							'key' => 'mptbm_order_id',
							'value' => $order_id,
							'compare' => '='
						)
					)
				)
			);
			$loop = new WP_Query($args);
			foreach ($loop->posts as $user) {
				$user_id = $user->ID;
				update_post_meta($user_id, 'mptbm_order_status', $order_status);
			}
		}
		//**********************//
		public static function cart_extra_service_info($post_id): array
		{
			$start_date = isset($_POST['mptbm_date']) ? sanitize_text_field(wp_unslash($_POST['mptbm_date'])) : '';
			$service_name = isset($_POST['mptbm_extra_service']) ? array_values(array_map('sanitize_text_field', (array) wp_unslash($_POST['mptbm_extra_service']))) : [];
			$service_quantity = isset($_POST['mptbm_extra_service_qty']) ? array_values(array_map('absint', (array) wp_unslash($_POST['mptbm_extra_service_qty']))) : [];
			$extra_service = array();
			if (sizeof($service_name) > 0) {
				for ($i = 0; $i < count($service_name); $i++) {
					if ($service_name[$i] && isset($service_quantity[$i]) && $service_quantity[$i] > 0 && $service_quantity[$i] <= 100) {
						$price = MPTBM_Function::get_extra_service_price_by_name($post_id, $service_name[$i]);
				// Send the raw, tax-exclusive price for extra services to avoid double taxation.
				$raw_price = $price;
						$extra_service[$i]['service_name'] = $service_name[$i];
						$extra_service[$i]['service_quantity'] = $service_quantity[$i];
						$extra_service[$i]['service_price'] = $raw_price;
						$extra_service[$i]['mptbm_date'] = $start_date ?? '';
					}
				}
			}
			return $extra_service;
		}
		/**
		 * Add Stoppage selection for the cart - independent of Extra Services.
		 * The client posts only stoppage ids; name/duration/price are always
		 * re-resolved from this vehicle's own assigned stoppages
		 * (MPTBM_Function::get_available_stoppages()), never trusted from $_POST.
		 */
		public static function cart_stoppage_info($post_id): array
		{
			$posted_ids = isset($_POST['mptbm_stoppage_id']) ? array_values(array_filter(array_map('absint', (array) wp_unslash($_POST['mptbm_stoppage_id'])))) : [];
			if (empty($posted_ids)) {
				return [];
			}
			$available = MPTBM_Function::get_available_stoppages($post_id);
			$available_by_id = [];
			foreach ($available as $stoppage) {
				$available_by_id[$stoppage['id']] = $stoppage;
			}
			$selected = [];
			foreach ($posted_ids as $id) {
				if (isset($available_by_id[$id])) {
					$selected[] = [
						'stoppage_id'       => $id,
						'stoppage_name'     => $available_by_id[$id]['name'],
						'stoppage_duration' => $available_by_id[$id]['duration'],
						'stoppage_price'    => $available_by_id[$id]['price'],
					];
				}
			}
			return $selected;
		}
		public function get_cart_total_price($post_id)
		{
			$quoted = MPTBM_Function::get_search_context();
			$context = MPTBM_Function::get_checkout_search_context(
				$quoted['start_place'] ?? '',
				$quoted['end_place'] ?? '',
				$quoted['price_based'] ?? ''
			);
			if (is_wp_error($context)) {
				return 0;
			}
			$geo_fence_coords = null;
			if (($context['price_based'] ?? '') === 'fixed_zone_dropoff') {
				$geo_fence_coords = $context['start_coords'] ?? null;
			} elseif (($context['price_based'] ?? '') === 'fixed_zone') {
				$geo_fence_coords = $context['end_coords'] ?? null;
			}

			$price = MPTBM_Function::get_price(
				$post_id,
				absint($context['distance'] ?? 0),
				absint($context['duration'] ?? 0),
				$context['start_place'] ?? '',
				$context['end_place'] ?? '',
				absint($context['waiting_time'] ?? 0),
				max(1, absint($context['two_way'] ?? 1)),
				(float) ($context['fixed_time'] ?? 0),
				$geo_fence_coords
			);
			$wc_price = MP_Global_Function::wc_price($post_id, $price);
			$raw_price = MP_Global_Function::price_convert_raw($wc_price);
			$service_name = isset($_POST['mptbm_extra_service']) ? array_map('sanitize_text_field', (array) wp_unslash($_POST['mptbm_extra_service'])) : [];
			$service_quantity = isset($_POST['mptbm_extra_service_qty']) ? array_map('absint', (array) wp_unslash($_POST['mptbm_extra_service_qty'])) : [];
			if (sizeof($service_name) > 0) {
				for ($i = 0; $i < count($service_name); $i++) {
					if ($service_name[$i]) {
						if (array_key_exists($i, $service_quantity) && isset($service_quantity[$i])) {
							$raw_price = $raw_price + MPTBM_Function::get_extra_service_price_by_name($post_id, $service_name[$i]) * $service_quantity[$i];
						} else {
							$raw_price = $raw_price + MPTBM_Function::get_extra_service_price_by_name($post_id, $service_name[$i]);
						}
					}
				}
			}
			$raw_price += MPTBM_Function::calculate_base_location_price($post_id, $context);
			$raw_price += (float) MP_Global_Function::get_post_info($post_id, 'mptbm_stop_price', 0) * absint($context['extra_stop_count'] ?? 0);
			$wc_price = MP_Global_Function::wc_price($post_id, $raw_price);
			return MP_Global_Function::price_convert_raw($wc_price);
		}
		public static function add_cpt_data($cpt_name, $title, $meta_data = array(), $status = 'publish', $cat = array())
		{
			$locked_vehicle = 0;
			if ($cpt_name === 'mptbm_booking') {
				$locked_vehicle = absint($meta_data['mptbm_id'] ?? 0);
				if (!MPTBM_Function::acquire_inventory_lock($locked_vehicle)) {
					return 0;
				}
				$force_single = get_post_meta($locked_vehicle, 'mptbm_enable_inventory', true) !== 'yes';
				$trip_duration = max(absint($meta_data['mptbm_duration'] ?? 0), (int) round((float) ($meta_data['mptbm_fixed_hours'] ?? 0) * HOUR_IN_SECONDS));
				$return_datetime = trim((string) ($meta_data['mptbm_return_target_date'] ?? '') . ' ' . (string) ($meta_data['mptbm_return_target_time'] ?? ''));
				$available = MPTBM_Function::get_available_quantity($locked_vehicle, $meta_data['mptbm_date'] ?? '', '', $force_single, $trip_duration, $return_datetime);
				if ($available < absint($meta_data['mptbm_transport_quantity'] ?? 1)) {
					MPTBM_Function::release_inventory_lock($locked_vehicle);
					return 0;
				}
			}
			$new_post = array(
				'post_title' => $title,
				'post_content' => '',
				'post_category' => $cat,
				'tags_input' => array(),
				'post_status' => $status,
				'post_type' => $cpt_name
			);

			$post_id = wp_insert_post($new_post);
			if (is_wp_error($post_id) || !$post_id) {
				if ($locked_vehicle) {
					MPTBM_Function::release_inventory_lock($locked_vehicle);
				}
				return 0;
			}
			if (sizeof($meta_data) > 0) {
				foreach ($meta_data as $key => $value) {
					update_post_meta($post_id, $key, $value);
				}
			}
				if ($cpt_name == 'mptbm_booking') {
					update_post_meta($post_id, 'mptbm_pin', MPTBM_Function::create_booking_reference());
					MPTBM_Pickup_Code::ensure($post_id);
					MPTBM_Function::get_booking_access_token($post_id, true);
					// Invalidate the single-vehicle-page calendar's cached fully-booked-dates
					// list so this new booking is reflected immediately, not after its TTL.
					delete_transient('mptbm_booked_dates_' . $locked_vehicle);
				}
			if ($locked_vehicle) {
				MPTBM_Function::release_inventory_lock($locked_vehicle);
			}
			return $post_id;
		}
		/****************************/
		public function mptbm_add_to_cart()
			{
				// This response carries a freshly-verified nonce and mutates the
				// cart -- a CDN/reverse-proxy or an overly broad caching plugin
				// rule caching it would serve a stale nonce (Book Now failing for
				// everyone after the one visitor who first triggered it) or, worse,
				// replay someone else's cart action.
				nocache_headers();
				if (!MPTBM_Function::verify_add_to_cart_nonce()) {
					wp_send_json_error(
						array('message' => __('Your booking session expired. Please search again.', 'ecab-taxi-booking-manager')),
						403
					);
				}
				// The explicit Booking Mode setting (MPTBM_Booking_Mode) is the single
				// source of truth for which flow owns a booking, so the booking has one
				// deterministic path instead of two handlers racing (which previously
				// left the "Book Now" button stuck).
				$use_wc_payment = class_exists('MPTBM_Booking_Mode') && MPTBM_Booking_Mode::is_woocommerce();

				if (!$use_wc_payment) {
					// WooCommerce payment is unavailable/disabled: hand off to any
					// registered custom payment flow (e.g. the Pro plugin). If
					// nothing handles it, return a visible error instead of an
					// empty response so the frontend doesn't hang on a spinner.
					$response = apply_filters('mptbm_custom_payment_add_to_cart', '', $_POST);
					if ($response === '') {
						ob_start();
						?>
						<div class="dLayout mptbm-cart-error">
							<p class="mptbm-error-message"><?php esc_html_e('No payment method is currently available. Please contact the site admin.', 'ecab-taxi-booking-manager'); ?></p>
						</div>
						<?php
						$response = ob_get_clean();
					}
					echo $response;
					die();
				}

				$quantity = isset($_POST['transport_quantity']) ? max(1, absint($_POST['transport_quantity'])) : 1;
				$link_id = isset($_POST['link_id']) ? absint($_POST['link_id']) : 0;
				if (get_post_type($link_id) !== 'product' && class_exists('MPTBM_Hidden_Product')) {
					// The posted id isn't a real WooCommerce product - most likely stale
					// cached markup (rendered as a vehicle id before WooCommerce/the mirror
					// product existed) or a mirror product that was deleted. Resolve back to
					// the vehicle and self-heal instead of failing the booking.
					$vehicle_id = get_post_type($link_id) === MPTBM_Function::get_cpt()
						? $link_id
						: absint(get_post_meta($link_id, 'link_mptbm_id', true));
					if ($vehicle_id) {
						$link_id = MPTBM_Hidden_Product::get_or_create_wc_product($vehicle_id);
					}
				}
				$product_id = apply_filters('woocommerce_add_to_cart_product_id', $link_id);
				$passed_validation = apply_filters('woocommerce_add_to_cart_validation', true, $product_id, $quantity);
				$product_status = get_post_status($product_id);
				$mptbm_original_price_base = isset($_POST['mptbm_original_price_base']) ? sanitize_text_field($_POST['mptbm_original_price_base']) : '';
				// Remove all previous items from cart
				WC()->cart->empty_cart();

				ob_start();
				if ($passed_validation && WC()->cart->add_to_cart($product_id, $quantity) && 'publish' === $product_status) {
					$checkout_system = MP_Global_Function::get_settings('mptbm_general_settings', 'single_page_checkout', 'yes');
					if ($checkout_system == 'yes') {
						echo wc_get_checkout_url();
					} else {
			?>
						<div class="dLayout woocommerce-page">
							<?php echo do_shortcode('[woocommerce_checkout]'); ?>
						</div>
			<?php
					}
				} else {
					?>
					<div class="dLayout mptbm-cart-error">
						<p class="mptbm-error-message"><?php esc_html_e('Unable to add this booking to the cart. Please try again.', 'ecab-taxi-booking-manager'); ?></p>
					</div>
					<?php
				}
				echo ob_get_clean();
				die();
			}

		/**
		 * Override order-item quantity HTML with transport quantity meta.
		 *
		 * @param string       $quantity_html Original quantity HTML.
		 * @param WC_Order_Item $item Order item instance.
		 * @return string Modified quantity HTML.
		 */
		public function filter_order_item_quantity($quantity_html, $item) {
			$transport_quantity = $item->get_meta('mptbm_transport_quantity', true);
			if ($transport_quantity && absint($transport_quantity) > 0) {
				return ' <strong class="product-quantity">&times;&nbsp;' . absint($transport_quantity) . '</strong>';
			}
			return $quantity_html;
		}

		public function render_custom_checkout_fields($checkout) {
			// Load fields from both admin settings and pro addon
			$settings = get_option('mptbm_checkout_fields_settings', array());
			$fields_admin = isset($settings['fields']) ? $settings['fields'] : array();

			// Pro addon fields
			$fields_pro = array();
			$pro_options = get_option('mptbm_custom_checkout_fields', array());
			if (is_array($pro_options)) {
				foreach ($pro_options as $section => $section_fields) {
					if (is_array($section_fields)) {
						foreach ($section_fields as $key => $field) {
							// Only include if not deleted and not disabled
							if ((empty($field['deleted']) || $field['deleted'] !== 'deleted') && (empty($field['disabled']) || $field['disabled'] !== '1')) {
								$fields_pro[$key] = $field;
							}
						}
					}
				}
			}

			// Merge fields, pro fields override admin if same key
			$fields = array_merge($fields_admin, $fields_pro);

			// Always sort fields by 'order' before rendering (if available)
			uasort($fields, function($a, $b) {
				return ($a['order'] ?? 0) <=> ($b['order'] ?? 0);
			});

			$logic = array();
			foreach ($fields as $key => $field) {
				if (!empty($field['conditional']['field'])) {
					$logic[$key] = $field['conditional'];
				}
			}
			// Output logic as JS variable
			echo '<script>window.mptbmFieldLogic = ' . json_encode($logic) . ';</script>';
			foreach ($fields as $key => $field) {
				if (empty($field['show'])) continue;
				$label = $field['label'];
				$placeholder = $field['placeholder'] ?? '';
				$type = $field['type'];
				$value = $checkout->get_value($key);
				$required = !empty($field['required']);
				$field_id = 'mptbm_field_' . esc_attr($key);
				echo '<p class="form-row form-row-wide mptbm-checkout-field" id="row_' . esc_attr($key) . '" data-field="' . esc_attr($key) . '">';
				echo '<label for="' . esc_attr($field_id) . '">' . esc_html($label);
				if ($required) echo ' <span class="required">*</span>';
				echo '</label>';
				if (in_array($type, array('text','number','email','date','datetime-local'))) {
					echo '<input type="' . esc_attr($type) . '" class="input-text" name="' . esc_attr($key) . '" id="' . esc_attr($field_id) . '" placeholder="' . esc_attr($placeholder) . '" value="' . esc_attr($value) . '" ' . ($required ? 'required' : '') . ' />';
				} elseif ($type === 'textarea') {
					echo '<textarea name="' . esc_attr($key) . '" id="' . esc_attr($field_id) . '" class="input-text" placeholder="' . esc_attr($placeholder) . '" ' . ($required ? 'required' : '') . '>' . esc_textarea($value) . '</textarea>';
				} elseif ($type === 'select') {
					$options = isset($field['options']) ? (is_array($field['options']) ? $field['options'] : array_map('trim', explode(',', $field['options']))) : array();
					echo '<select name="' . esc_attr($key) . '" id="' . esc_attr($field_id) . '" class="input-select" ' . ($required ? 'required' : '') . '>';
					echo '<option value="">' . esc_html__('Select', 'ecab-taxi-booking-manager') . '</option>';
					foreach ($options as $opt_key => $opt_val) {
						$opt = is_array($field['options']) ? $opt_key : $opt_val;
						$opt_label = is_array($field['options']) ? $opt_val : $opt_val;
						echo '<option value="' . esc_attr($opt) . '"' . selected($value, $opt, false) . '>' . esc_html($opt_label) . '</option>';
					}
					echo '</select>';
				} elseif ($type === 'checkbox') {
					$options = isset($field['options']) ? (is_array($field['options']) ? $field['options'] : array_map('trim', explode(',', $field['options']))) : array();
					foreach ($options as $opt_key => $opt_val) {
						$opt = is_array($field['options']) ? $opt_key : $opt_val;
						$opt_label = is_array($field['options']) ? $opt_val : $opt_val;
						echo '<label><input type="checkbox" name="' . esc_attr($key) . '[]" value="' . esc_attr($opt) . '"' . (is_array($value) && in_array($opt, $value) ? ' checked' : '') . '> ' . esc_html($opt_label) . '</label> ';
					}
				} elseif ($type === 'radio') {
					$options = isset($field['options']) ? (is_array($field['options']) ? $field['options'] : array_map('trim', explode(',', $field['options']))) : array();
					foreach ($options as $opt_key => $opt_val) {
						$opt = is_array($field['options']) ? $opt_key : $opt_val;
						$opt_label = is_array($field['options']) ? $opt_val : $opt_val;
						echo '<label><input type="radio" name="' . esc_attr($key) . '" value="' . esc_attr($opt) . '"' . ($value == $opt ? ' checked' : '') . '> ' . esc_html($opt_label) . '</label> ';
					}
				} elseif ($type === 'file') {
					$upload_nonce = wp_create_nonce('mptbm_file_upload');
					echo '<input type="file" class="input-file mptbm-file-upload" data-field="' . esc_attr($key) . '" data-nonce="' . esc_attr($upload_nonce) . '" accept="image/*,application/pdf,.doc,.docx,.jpg,.jpeg,.png">';
					echo '<input type="hidden" name="' . esc_attr($key) . '" id="' . esc_attr($field_id) . '_hidden" value="' . esc_attr($value) . '">';
					echo '<span class="mptbm-file-upload-status"></span>';
				}
				echo '</p>';
			}
			// Enqueue JS for AJAX upload and conditional logic
			add_action('wp_footer', array($this, 'enqueue_checkout_fields_js'));
		}

		public function validate_custom_checkout_fields() {
			$settings = get_option('mptbm_checkout_fields_settings', array());
			$fields = isset($settings['fields']) ? $settings['fields'] : array();
			foreach ($fields as $key => $field) {
				if (empty($field['show'])) continue;
				$required = !empty($field['required']);
				$label = $field['label'];
				$type = $field['type'];
				if ($required) {
					if ($type === 'checkbox') {
						if (empty($_POST[$key]) || !is_array($_POST[$key])) {
							wc_add_notice(sprintf(__('%s is a required field.', 'ecab-taxi-booking-manager'), $label), 'error');
						}
					} else {
						if (empty($_POST[$key])) {
							wc_add_notice(sprintf(__('%s is a required field.', 'ecab-taxi-booking-manager'), $label), 'error');
						}
					}
				}
			}
		}

		public function save_custom_checkout_fields($order_id) {
			$settings = get_option('mptbm_checkout_fields_settings', array());
			$fields = isset($settings['fields']) ? $settings['fields'] : array();
			foreach ($fields as $key => $field) {
				if (empty($field['show'])) continue;
				$type = $field['type'];
				if ($type === 'checkbox') {
					$value = isset($_POST[$key]) ? array_map('sanitize_text_field', (array)$_POST[$key]) : array();
					update_post_meta($order_id, $key, $value);
				} elseif ($type === 'file') {
					// Only a file this site's uploader produced; the hidden input could carry any link.
					$value = isset($_POST[$key]) ? MPTBM_Function::uploaded_file_url(wp_unslash($_POST[$key])) : '';
					update_post_meta($order_id, $key, $value);
				} else {
					$value = isset($_POST[$key]) ? sanitize_text_field($_POST[$key]) : '';
					update_post_meta($order_id, $key, $value);
				}
			}
		}

		/**
		 * Custom fields added via Checkout Fields > Billing Fields (option
		 * 'mptbm_custom_checkout_fields', managed by MPTBM_Wc_Checkout_Fields /
		 * MPTBM_Wc_Checkout_Fields_Helper) are a completely separate registry from
		 * the "Additional Information" fields below (option
		 * 'mptbm_checkout_fields_settings'), which is the only one
		 * display_custom_fields_in_admin_order()/add_custom_fields_to_email() used
		 * to read. A field added through Billing Fields - e.g. a custom "Flight
		 * Number" field - showed correctly on checkout and was saved to the order
		 * (WooCommerce itself persists any injected billing_* field as order meta
		 * '_' . $key - see WC_Checkout::create_order()), but never appeared in the
		 * admin order screen or in order emails, because neither function knew
		 * this second registry existed. This reads it the same way, so both
		 * callers can merge it in.
		 *
		 * @return array<string,array{label:string,value:string}>
		 */
		private function get_billing_fields_custom_entries($order_id) {
			$sections = get_option('mptbm_custom_checkout_fields', array());
			if (!is_array($sections)) {
				return array();
			}
			$entries = array();
			foreach ($sections as $section_fields) {
				if (!is_array($section_fields)) {
					continue;
				}
				foreach ($section_fields as $key => $field) {
					if (!is_array($field) || !empty($field['deleted']) || !empty($field['disabled'])) {
						continue;
					}
					$label = (string) ($field['label'] ?? $key);
					$type = (string) ($field['type'] ?? '');
					$value = get_post_meta($order_id, '_' . $key, true);
					if ($value === '' || $value === null) {
						continue;
					}
					if ($type === 'file') {
						$entries[$key] = array('label' => $label, 'value' => MPTBM_Function::file_link_html($value));
					} elseif (is_array($value)) {
						$entries[$key] = array('label' => $label, 'value' => implode(', ', array_map('esc_html', $value)));
					} else {
						$entries[$key] = array('label' => $label, 'value' => esc_html((string) $value));
					}
				}
			}
			return $entries;
		}

		/**
		 * Counterpart to get_billing_fields_custom_entries() for orders placed
		 * through the WooCommerce Checkout *block* instead of the classic
		 * [woocommerce_checkout] shortcode - see
		 * MPTBM_Wc_Checkout_Fields_Helper::register_block_checkout_fields(),
		 * which registers the same Billing Fields admin entries under
		 * WooCommerce's own block-checkout field API so they're collected at
		 * all on that checkout type. Values for those live in WooCommerce's
		 * own storage (read via its CheckoutFields service, not raw postmeta -
		 * the exact meta key is a WooCommerce implementation detail this
		 * plugin shouldn't hardcode), and that service itself already refuses
		 * to return anything for an order that wasn't actually placed via the
		 * block/Store API, so this is always empty for a classic-checkout
		 * order - safe to call unconditionally alongside the method above.
		 *
		 * @return array<string,array{label:string,value:string}>
		 */
		private function get_block_checkout_custom_entries($order) {
			if (!class_exists('MPTBM_Wc_Checkout_Fields_Helper') || !function_exists('wc_get_container')) {
				return array();
			}
			$checkout_fields_class = 'Automattic\\WooCommerce\\Blocks\\Domain\\Services\\CheckoutFields';
			if (!class_exists($checkout_fields_class)) {
				return array();
			}
			try {
				$service = wc_get_container()->get($checkout_fields_class);
			} catch (Exception $e) {
				return array();
			}
			if (!$service) {
				return array();
			}

			$sections = get_option('mptbm_custom_checkout_fields', array());
			if (!is_array($sections)) {
				return array();
			}
			$values_by_block_id = $service->get_order_additional_fields_with_values($order, 'order', 'other', 'view');

			$entries = array();
			foreach ($sections as $section_fields) {
				if (!is_array($section_fields)) {
					continue;
				}
				foreach ($section_fields as $key => $field) {
					if (!is_array($field) || !empty($field['deleted']) || !empty($field['disabled'])) {
						continue;
					}
					$block_id = MPTBM_Wc_Checkout_Fields_Helper::get_block_checkout_field_id($key);
					if (!isset($values_by_block_id[$block_id]['value'])) {
						continue;
					}
					$value = $values_by_block_id[$block_id]['value'];
					if ($value === '' || $value === null) {
						continue;
					}
					$label = (string) ($field['label'] ?? $key);
					$entries[$key] = array('label' => $label, 'value' => esc_html((string) $value));
				}
			}
			return $entries;
		}

		public function display_custom_fields_in_admin_order($order) {
			$settings = get_option('mptbm_checkout_fields_settings', array());
			$fields = isset($settings['fields']) ? $settings['fields'] : array();
			$custom_fields = array();
			foreach ($fields as $key => $field) {
				if (empty($field['show'])) continue;
				$label = (string)($field['label'] ?? '');
				$type = $field['type'];
				$value = get_post_meta($order->get_id(), $key, true);
				if ($value !== '' && $value !== null) {
					if ($type === 'file') {
						$custom_fields[$key] = array('label' => $label, 'value' => MPTBM_Function::file_link_html($value));
					} else if (is_array($value)) {
						$value = implode(', ', array_map(function($v){ return esc_html((string)$v); }, $value));
						$custom_fields[$key] = array('label' => $label, 'value' => $value);
					} else {
						$value = esc_html((string)$value);
						$custom_fields[$key] = array('label' => $label, 'value' => $value);
					}
				}
			}
			$custom_fields = array_merge($custom_fields, $this->get_billing_fields_custom_entries($order->get_id()), $this->get_block_checkout_custom_entries($order));
			if (!$custom_fields) return;
			echo '<div class="mptbm-custom-fields"><h3>' . esc_html__('Custom Booking Details', 'ecab-taxi-booking-manager') . '</h3><table>';
			foreach ($custom_fields as $entry) {
				echo '<tr><th style="text-align:left;">' . esc_html($entry['label']) . ':</th><td>' . $entry['value'] . '</td></tr>';
			}
			echo '</table></div>';
		}

		/**
		 * Admin order screen: the coordinates and distance the fare was measured on, with the
		 * address check result, so a quote whose route doesn't match its place names is visible.
		 */
		public function display_route_record_in_admin_order($item_id, $item) {
			if (!is_admin() || !is_a($item, 'WC_Order_Item_Product') || !$item->get_meta('_mptbm_id')) {
				return;
			}
			$record = array();
			foreach (array_keys(MPTBM_Function::route_record(array())) as $route_key) {
				$record[$route_key] = (string) $item->get_meta('_' . $route_key);
			}
			if (!$record['mptbm_start_coords'] && !$record['mptbm_end_coords']) {
				return;
			}
			$distance = (float) $item->get_meta('_mptbm_distance');
			$map_url = MPTBM_Function::route_record_map_url($record);
			$check_labels = array(
				'verified'   => __('Addresses verified', 'ecab-taxi-booking-manager'),
				'unverified' => __('Addresses NOT verified - check the route before accepting', 'ecab-taxi-booking-manager'),
			);
			?>
			<div class="mptbm-route-record" style="margin-top:6px;font-size:12px;color:#50575e;">
				<strong><?php esc_html_e('Priced route', 'ecab-taxi-booking-manager'); ?>:</strong>
				<?php echo esc_html($record['mptbm_start_coords'] ?: '—'); ?> &rarr; <?php echo esc_html($record['mptbm_end_coords'] ?: '—'); ?>
				<?php if ($distance > 0) : ?>(<?php echo esc_html(MPTBM_Function::format_distance_text($distance)); ?>)<?php endif; ?>
				<?php if ($map_url) : ?><a href="<?php echo esc_url($map_url); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('View on map', 'ecab-taxi-booking-manager'); ?></a><?php endif; ?>
				<?php if (isset($check_labels[$record['mptbm_address_check']])) : ?>
					<br><span style="<?php echo $record['mptbm_address_check'] === 'verified' ? '' : 'color:#b32d2e;font-weight:600;'; ?>"><?php echo esc_html($check_labels[$record['mptbm_address_check']]); ?></span>
				<?php endif; ?>
			</div>
			<?php
		}

		public function add_custom_fields_to_email($fields, $sent_to_admin, $order) {
			$settings = get_option('mptbm_checkout_fields_settings', array());
			$all_fields = isset($settings['fields']) ? $settings['fields'] : array();
			$custom_fields = array();
			foreach ($all_fields as $key => $field) {
				if (empty($field['show'])) continue;
				$label = (string)($field['label'] ?? '');
				$type = $field['type'];
				$value = get_post_meta($order->get_id(), $key, true);
				if ($value !== '' && $value !== null) {
					if ($type === 'file') {
						$custom_fields[$key] = array('label' => $label, 'value' => MPTBM_Function::file_link_html($value));
					} else if (is_array($value)) {
						$value = implode(', ', array_map(function($v){ return esc_html((string)$v); }, $value));
						$custom_fields[$key] = array('label' => $label, 'value' => $value);
					} else {
						$value = esc_html((string)$value);
						$custom_fields[$key] = array('label' => $label, 'value' => $value);
					}
				}
			}
			$custom_fields = array_merge($custom_fields, $this->get_billing_fields_custom_entries($order->get_id()), $this->get_block_checkout_custom_entries($order));
			return array_merge($fields, $custom_fields);
		}

		public function enqueue_checkout_fields_js() {
			?>
			<script>
			jQuery(function($){
				// Conditional logic
				function checkFieldLogic() {
					var logic = window.mptbmFieldLogic || {};
					$('.mptbm-checkout-field').each(function(){
						var field = $(this).data('field');
						if (logic[field] && logic[field].field) {
							var parentVal = $('[name="'+logic[field].field+'"]').val();
							var show = true;
							switch (logic[field].operator) {
								case 'equals': show = (parentVal == logic[field].value); break;
								case 'not_equals': show = (parentVal != logic[field].value); break;
								case 'empty': show = (!parentVal); break;
								case 'not_empty': show = (!!parentVal); break;
							}
							if (show) { $(this).show().find(':input').prop('disabled', false); }
							else { $(this).hide().find(':input').prop('disabled', true); }
						}
					});
				}
				$(document).on('change', '.mptbm-checkout-field :input', checkFieldLogic);
				checkFieldLogic();

				// File upload
				$(document).on('change', '.mptbm-file-upload', function(){
					var fileInput = this;
					var field = $(this).data('field');
					var nonce = $(this).data('nonce');
					var formData = new FormData();
					formData.append('action', 'mptbm_file_upload');
					formData.append('file', fileInput.files[0]);
					formData.append('field', field);
					formData.append('nonce', nonce);
					var status = $(this).siblings('.mptbm-file-upload-status');
					status.text('Uploading...');
					$.ajax({
						url: '<?php echo admin_url('admin-ajax.php'); ?>',
						type: 'POST',
						data: formData,
						contentType: false,
						processData: false,
						success: function(resp){
							if(resp.success && resp.data.url){
								$('#mptbm_field_'+field+'_hidden').val(resp.data.url);
								var link = $('<a>', {href: resp.data.url, target: '_blank', rel: 'noopener'}).text(resp.data.name);
								status.empty().append(link);
							}else{
								status.text(resp.data && resp.data.message ? resp.data.message : 'Upload failed');
							}
						},
						error: function(){ status.text('Upload error'); }
					});
				});
			});
			</script>
			<?php
		}

		public function ajax_file_upload() {
			check_ajax_referer('mptbm_file_upload', 'nonce');
			if (empty($_FILES['file']) || !is_array($_FILES['file'])) {
				wp_send_json_error(array('message' => __('No file uploaded.', 'ecab-taxi-booking-manager')));
			}

			$file = $_FILES['file'];
			if (UPLOAD_ERR_OK !== (int) $file['error'] || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
				wp_send_json_error(array('message' => __('The uploaded file is invalid.', 'ecab-taxi-booking-manager')));
			}

			// A checkout nonce is intentionally available to guests, so also throttle by client.
			$client_ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : 'unknown';
			$rate_key = 'mptbm_upload_' . md5($client_ip . '|' . wp_get_session_token());
			$upload_count = (int) get_transient($rate_key);
			if ($upload_count >= 5) {
				wp_send_json_error(array('message' => __('Too many uploads. Please wait before trying again.', 'ecab-taxi-booking-manager')), 429);
			}

			$allowed_mimes = array(
				'jpg|jpeg|jpe' => 'image/jpeg',
				'png'          => 'image/png',
				'gif'          => 'image/gif',
				'pdf'          => 'application/pdf',
				'doc'          => 'application/msword',
				'docx'         => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
			);
			$max_size = 5 * 1024 * 1024; // 5MB
			if (empty($file['size']) || (int) $file['size'] > $max_size) {
				wp_send_json_error(array('message' => __('File too large (max 5MB).', 'ecab-taxi-booking-manager')));
			}

			$checked_type = wp_check_filetype_and_ext($file['tmp_name'], $file['name'], $allowed_mimes);
			if (empty($checked_type['ext']) || empty($checked_type['type'])) {
				wp_send_json_error(array('message' => __('Invalid file type.', 'ecab-taxi-booking-manager')));
			}

			$upload = wp_handle_upload($file, array('test_form' => false, 'mimes' => $allowed_mimes));
			if (isset($upload['error'])) {
				wp_send_json_error(array('message' => sanitize_text_field($upload['error'])));
			}

			set_transient($rate_key, $upload_count + 1, 10 * MINUTE_IN_SECONDS);
			// The order only accepts file URLs this uploader produced (MPTBM_Function::uploaded_file_url()).
			MPTBM_Function::remember_uploaded_file_url($upload['url']);
			wp_send_json_success(array(
				'url'  => esc_url_raw($upload['url']),
				'name' => sanitize_file_name(basename($upload['file'])),
			));
		}
	}
	new MPTBM_Woocommerce();
}
