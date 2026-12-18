<?php
/*
* @Author 		engr.sumonazma@gmail.com
* Copyright: 	mage-people.com
*/
if (!defined('ABSPATH')) {
	die;
} // Cannot access pages directly.
if (!class_exists('MPTBM_Function')) {
	class MPTBM_Function
	{
		private static $fixed_route_matches = array();

		public static function fixed_route_found($post_id): bool
		{
			return !empty(self::$fixed_route_matches[(int) $post_id]);
		}

		/**
		 * Create a non-sequential customer-facing booking reference.
		 *
		 * The previous reference concatenated user/order/vehicle/post IDs, which made it
		 * predictable and unsuitable as either an identifier or an access credential.
		 */
		public static function create_booking_reference(): string
		{
			return strtoupper(wp_generate_password(16, false, false));
		}

		/**
		 * Return the private capability token for a booking, creating it when requested.
		 */
		public static function get_booking_access_token($booking_id, $create = false): string
		{
			$booking_id = absint($booking_id);
			if (!$booking_id || get_post_type($booking_id) !== 'mptbm_booking') {
				return '';
			}

			$token = (string) get_post_meta($booking_id, 'mptbm_access_token', true);
			if ($token !== '' || !$create) {
				return $token;
			}

			$token = wp_generate_password(48, false, false);
			if (!add_post_meta($booking_id, 'mptbm_access_token', $token, true)) {
				$token = (string) get_post_meta($booking_id, 'mptbm_access_token', true);
			}
			return $token;
		}

		public static function verify_booking_access_token($booking_id, $token): bool
		{
			$stored = self::get_booking_access_token($booking_id, false);
			return $stored !== '' && is_string($token) && hash_equals($stored, $token);
		}

		/**
		 * Verify a Book Now request with the fresh nonce rendered in the vehicle results.
		 *
		 * Guest-facing booking pages are commonly page-cached. Their page-level search
		 * nonce can therefore expire while the vehicle-result AJAX response is fresh.
		 * Prefer that response's purpose-specific nonce, but temporarily accept the
		 * legacy search nonce so cached JavaScript from the previous plugin version does
		 * not break during a rolling deployment.
		 */
		public static function verify_add_to_cart_nonce(): bool
		{
			$nonce = isset($_POST['mptbm_add_to_cart_nonce'])
				? sanitize_text_field(wp_unslash($_POST['mptbm_add_to_cart_nonce']))
				: '';
			if ($nonce !== '' && wp_verify_nonce($nonce, 'mptbm_add_to_cart')) {
				return true;
			}

			$legacy_nonce = isset($_POST['nonce'])
				? sanitize_text_field(wp_unslash($_POST['nonce']))
				: '';
			return $legacy_nonce !== '' && (bool) wp_verify_nonce($legacy_nonce, 'mptbm_transport_search');
		}

		public static function normalize_coordinates($coordinates): array
		{
			if (is_string($coordinates)) {
				$coordinates = json_decode(wp_unslash($coordinates), true);
			}
			if (!is_array($coordinates)) {
				return array();
			}
			$lat = isset($coordinates['latitude']) ? $coordinates['latitude'] : ($coordinates['lat'] ?? null);
			$lng = isset($coordinates['longitude']) ? $coordinates['longitude'] : ($coordinates['lng'] ?? null);
			if (!is_numeric($lat) || !is_numeric($lng) || (float) $lat < -90 || (float) $lat > 90 || (float) $lng < -180 || (float) $lng > 180) {
				return array();
			}
			return array('latitude' => (float) $lat, 'longitude' => (float) $lng);
		}

		public static function set_search_context(array $context): void
		{
			if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent()) {
				session_start();
			}
			if (session_status() !== PHP_SESSION_ACTIVE) {
				return;
			}
			$context['created_at'] = time();
			$_SESSION['mptbm_search_context'] = $context;
			session_write_close();
		}

		public static function get_search_context(): array
		{
			if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent()) {
				session_start();
			}
			$context = session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['mptbm_search_context']) && is_array($_SESSION['mptbm_search_context'])
				? $_SESSION['mptbm_search_context']
				: array();
			if (session_status() === PHP_SESSION_ACTIVE) {
				session_write_close();
			}
			return $context;
		}

		/**
		 * The customer-chosen duration of a fixed-hourly / fixed-daily search, as a whole number.
		 *
		 * The booking form only offers whole hours and days, and the number multiplies the vehicle's
		 * rate, so a fractional value (fixed_time=0.01) can only come from a hand-built request and
		 * would scale the fare towards zero. Anything that is not a whole number is returned as 0, which
		 * every range check below already rejects. Accepts what an earlier version may have left in the
		 * session (an int or a float).
		 *
		 * @param mixed $value Raw posted value or stored context value.
		 * @return int Whole hours/days, or 0 when the value is not a whole number.
		 */
		/**
		 * Whole hours an hourly booking has to cover for a trip: the drive time rounded up (4h 20m -> 5), never below one.
		 * Zero when the trip has no measured duration, so nothing is imposed.
		 */
		public static function required_hourly_hours($seconds): int
		{
			$seconds = is_numeric($seconds) ? (float) $seconds : 0;
			return $seconds > 0 ? max(1, (int) ceil($seconds / 3600)) : 0;
		}

		public static function normalize_fixed_time($value): int
		{
			if (is_int($value) || is_float($value)) {
				$value = (string) $value;
			}
			if (!is_string($value)) {
				return 0;
			}
			$value = trim($value);
			// Whole digits only (a trailing ".0" is tolerated); four digits is far above every limit.
			return preg_match('/^\d{1,4}(\.0+)?$/', $value) ? (int) $value : 0;
		}

		/**
		 * A visitor-typed booking value (place name, flight number, passenger name...) as plain text.
		 *
		 * sanitize_text_field() and wp_strip_all_tags() keep "< div id=...>": PHP's strip_tags() does
		 * not treat "<" followed by a space as a tag, but wp_kses_post() does, and WooCommerce prints
		 * visible order item meta through it, so the text became a real element in wp-admin. None of
		 * these values needs an angle bracket, so every "<" and ">" is dropped. Entities are left as
		 * they are: location names saved by WordPress keep "&amp;", and route/zone prices match on them.
		 *
		 * @param mixed $value Raw (already unslashed) value.
		 * @return string Single-line text without "<" or ">".
		 */
		public static function plain_text($value): string
		{
			if (!is_scalar($value)) {
				return '';
			}
			$text = str_replace(array('<', '>'), '', sanitize_text_field((string) $value));
			return trim((string) preg_replace('/\s+/', ' ', $text));
		}

		/**
		 * Multi-line visitor text (a change request, a reason) for order notes, which WooCommerce also
		 * prints through wp_kses_post(): sanitize_textarea_field() keeps "< div ...>", so no "<" or ">".
		 *
		 * @param mixed $value Raw (already unslashed) value.
		 */
		public static function plain_textarea($value): string
		{
			if (!is_scalar($value)) {
				return '';
			}
			return trim(str_replace(array('<', '>'), '', sanitize_textarea_field((string) $value)));
		}

		/** Lifetime of the record that a URL came from this site's checkout uploader. */
		const UPLOAD_URL_RECORD_TTL = 2 * DAY_IN_SECONDS;

		/**
		 * Remember a URL the checkout uploader (mptbm_file_upload) just returned, so a site whose
		 * uploads are rewritten to a CDN / offload bucket still accepts it on the order.
		 */
		public static function remember_uploaded_file_url($url): void
		{
			$url = is_string($url) ? esc_url_raw(trim($url), array('http', 'https')) : '';
			if ($url !== '') {
				set_transient('mptbm_upl_' . md5($url), 1, self::UPLOAD_URL_RECORD_TTL);
			}
		}

		/**
		 * A checkout "file" field value, only when it is a file this site's uploader produced: inside
		 * the uploads folder, or a URL the uploader returned in the last two days. The field is a
		 * hidden input the browser fills in, so it used to accept any http(s) link, which the order
		 * screen and the emails then showed staff as the customer's uploaded document.
		 *
		 * @param mixed $value Posted or stored value.
		 * @return string The URL, or '' when it is not one of this site's uploads.
		 */
		public static function uploaded_file_url($value): string
		{
			if (is_array($value)) {
				$value = isset($value['url']) ? $value['url'] : reset($value);
			}
			$url = is_string($value) ? esc_url_raw(trim($value), array('http', 'https')) : '';
			if ($url === '' || strpbrk($url, '?#') !== false || false !== strpos((string) wp_parse_url($url, PHP_URL_PATH), '..')) {
				return '';
			}
			$uploads = wp_upload_dir(null, false);
			$base    = isset($uploads['baseurl']) ? (string) $uploads['baseurl'] : '';
			$strip   = static function ($link) {
				return (string) preg_replace('#^https?://#i', '', untrailingslashit((string) $link));
			};
			$inside  = $base !== '' && 0 === stripos($strip($url), $strip($base) . '/');
			$allowed = $inside || (bool) get_transient('mptbm_upl_' . md5($url));
			/**
			 * Whether a checkout file URL is accepted as one of this site's uploads.
			 *
			 * @param bool   $allowed Default decision.
			 * @param string $url     The URL.
			 */
			return apply_filters('mptbm_checkout_file_url_allowed', $allowed, $url) ? $url : '';
		}

		/**
		 * HTML for a checkout file value: a link when it is one of this site's uploads, otherwise the
		 * stored text (orders saved before the check keep showing what the customer sent, not as a link).
		 */
		public static function file_link_html($value): string
		{
			$url = self::uploaded_file_url($value);
			if ($url !== '') {
				return '<a href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">' . esc_html(wp_basename((string) wp_parse_url($url, PHP_URL_PATH))) . '</a>';
			}
			if (is_array($value)) {
				$value = isset($value['url']) ? $value['url'] : reset($value);
			}
			return esc_html(self::plain_text($value));
		}

		/**
		 * Airport areas from the "Airport Locations" setting: one per line, "latitude, longitude" with
		 * an optional radius in km (default 3), e.g. "Heathrow | 51.4700, -0.4543 | 4".
		 *
		 * @return array<int,array{lat:float,lng:float,km:float}>
		 */
		public static function airport_zones(): array
		{
			$raw   = (string) MP_Global_Function::get_settings('mptbm_general_settings', 'mptbm_airport_zones', '');
			$zones = array();
			foreach (preg_split('/\r\n|\r|\n/', $raw) as $line) {
				if (!preg_match('/(-?\d{1,2}(?:\.\d+)?)\s*,\s*(-?\d{1,3}(?:\.\d+)?)(?:\s*[,|]\s*(\d+(?:\.\d+)?))?/', $line, $m)) {
					continue;
				}
				$lat = (float) $m[1];
				$lng = (float) $m[2];
				$km  = isset($m[3]) && $m[3] !== '' ? (float) $m[3] : 3.0;
				if (abs($lat) <= 90 && abs($lng) <= 180 && $km > 0) {
					$zones[] = array('lat' => $lat, 'lng' => $lng, 'km' => min($km, 50.0));
				}
			}
			return $zones;
		}

		/** Whether a point lies inside one of the configured airport areas. */
		public static function in_airport_zone($coords, ?array $zones = null): bool
		{
			$point = self::normalize_coordinates($coords);
			if (!$point) {
				return false;
			}
			$zones = null === $zones ? self::airport_zones() : $zones;
			foreach ($zones as $zone) {
				$d_lat = deg2rad($zone['lat'] - (float) $point['latitude']);
				$d_lng = deg2rad($zone['lng'] - (float) $point['longitude']);
				$a     = sin($d_lat / 2) ** 2 + cos(deg2rad((float) $point['latitude'])) * cos(deg2rad($zone['lat'])) * sin($d_lng / 2) ** 2;
				if (6371.0 * 2 * atan2(sqrt($a), sqrt(1 - $a)) <= $zone['km']) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Whether the quoted trip starts or ends at an airport, for the airport surcharge: the place
		 * name contains an airport word, or the trip's coordinates fall inside an "Airport Locations"
		 * area. Names alone let a customer skip the fee by typing the address another way ("JFK",
		 * "Arrivals Hall"); the areas catch those trips. An area can only add the fee, never remove it.
		 */
		public static function trip_touches_airport(array $context): bool
		{
			if (self::is_airport_location($context['start_place'] ?? '') || self::is_airport_location($context['end_place'] ?? '')) {
				return true;
			}
			$zones = self::airport_zones();
			if (!$zones) {
				return false;
			}
			return self::in_airport_zone($context['start_coords'] ?? array(), $zones) || self::in_airport_zone($context['end_coords'] ?? array(), $zones);
		}

		/**
		 * The display copy of a booking line's item meta value, for wp-admin, emails and the account
		 * pages. WooCommerce runs the stored value through wp_kses_post(), which turns "< div ...>" into
		 * a real element. Values saved before plain_text() existed may still hold that markup, so a "<"
		 * followed by whitespace is shown as text. Real markup this plugin stores (prices, the calendar
		 * link) never has whitespace after "<" and is left unchanged.
		 *
		 * @param mixed $display_value Value WooCommerce prepared.
		 * @param mixed $meta          The WC_Meta_Data-like object ({key, value}).
		 * @param mixed $item          The order item.
		 * @return mixed
		 */
		public static function order_item_meta_display_value($display_value, $meta = null, $item = null)
		{
			$raw = is_object($meta) && isset($meta->value) ? $meta->value : null;
			if (!is_string($raw) || !preg_match('/<\s/', $raw)) {
				return $display_value;
			}
			if (!$item instanceof WC_Order_Item || '' === (string) $item->get_meta('_mptbm_id', true)) {
				return $display_value;
			}
			return wp_kses_post((string) preg_replace('/<(?=\s)/', '&lt;', $raw));
		}

		/**
		 * Which trip endpoints feed the fare through their coordinates, per search mode.
		 *
		 * The fare is measured between coordinates the browser posts, while the order and the
		 * driver only ever see the place names posted next to them. Every endpoint listed here
		 * must have its coordinates matched to its name (verify_place_coordinates()) before the
		 * quote can be booked; otherwise a short route can be priced under a long trip's names.
		 * Select-based endpoints (fixed_zone pickup, fixed_zone_dropoff drop-off) are admin
		 * locations matched by name, so only the free-text side of those modes is listed.
		 *
		 * @return string[] Any of 'start', 'end', 'stops'; empty when coordinates don't affect the fare.
		 */
		public static function coordinate_priced_endpoints($price_based): array
		{
			switch (sanitize_key((string) $price_based)) {
				case 'dynamic':
				case 'fixed_distance':
				case 'fixed_map':
					return array('start', 'end', 'stops');
				case 'fixed_zone':
					return array('end');
				case 'fixed_zone_dropoff':
					return array('start');
			}
			return array();
		}

		/**
		 * 'strict' (default) refuses a search whose address can't be matched to its coordinates;
		 * 'flag' lets it through and marks the booking "not verified" for the operator to check.
		 */
		public static function address_verification_mode(): string
		{
			$mode = MP_Global_Function::get_settings('mptbm_map_api_settings', 'mptbm_address_verification', 'strict');
			return $mode === 'flag' ? 'flag' : 'strict';
		}

		/**
		 * The route the fare was actually measured on, as booking meta.
		 *
		 * Stored next to the place names on the order item and the booking so the operator can
		 * see where the priced route really runs (and whether its addresses were verified).
		 */
		public static function route_record(array $context): array
		{
			$format = static function ($coords): string {
				$coords = self::normalize_coordinates($coords);
				return $coords ? sprintf('%.6F,%.6F', $coords['latitude'], $coords['longitude']) : '';
			};
			$stops = array();
			foreach ((array) ($context['extra_stop_coords'] ?? array()) as $stop) {
				$stops[] = $format($stop);
			}
			$check = '';
			if (!empty($context['location_checked'])) {
				$check = !empty($context['location_verified']) ? 'verified' : 'unverified';
			}
			return array(
				'mptbm_start_coords'      => $format($context['start_coords'] ?? array()),
				'mptbm_end_coords'        => $format($context['end_coords'] ?? array()),
				'mptbm_extra_stop_coords' => implode('|', array_filter($stops)),
				'mptbm_address_check'     => $check,
			);
		}

		/** A Google Maps directions link for a route_record() (empty without both endpoints). */
		public static function route_record_map_url(array $record): string
		{
			$point = static function ($value): string {
				return preg_match('/^-?\d{1,3}\.\d+,-?\d{1,3}\.\d+$/', (string) $value) ? (string) $value : '';
			};
			$start = $point($record['mptbm_start_coords'] ?? '');
			$end = $point($record['mptbm_end_coords'] ?? '');
			if (!$start || !$end) {
				return '';
			}
			$args = array('api' => 1, 'origin' => $start, 'destination' => $end, 'travelmode' => 'driving');
			$stops = array_filter(array_map($point, explode('|', (string) ($record['mptbm_extra_stop_coords'] ?? ''))));
			if ($stops) {
				$args['waypoints'] = implode('|', $stops);
			}
			return 'https://www.google.com/maps/dir/?' . http_build_query($args);
		}

		/**
		 * Validate that checkout is using the server-side search which produced the quote.
		 * Returns the context or a WP_Error suitable for a customer-facing checkout error.
		 */
		public static function get_checkout_search_context($start_place, $end_place, $price_based = '')
		{
			$context = self::get_search_context();
			if (!$context || empty($context['created_at']) || (time() - (int) $context['created_at']) > HOUR_IN_SECONDS) {
				return new WP_Error('mptbm_quote_expired', __('Your fare quote expired. Please search for the trip again.', 'ecab-taxi-booking-manager'));
			}
			if (strcasecmp(self::plain_text($start_place), self::plain_text($context['start_place'] ?? '')) !== 0
				|| strcasecmp(self::plain_text($end_place), self::plain_text($context['end_place'] ?? '')) !== 0) {
				return new WP_Error('mptbm_quote_mismatch', __('Trip details changed. Please search again to receive a verified fare.', 'ecab-taxi-booking-manager'));
			}
			if ($price_based && sanitize_key($price_based) !== sanitize_key($context['price_based'] ?? '')) {
				return new WP_Error('mptbm_quote_mode', __('The pricing mode changed. Please search for the trip again.', 'ecab-taxi-booking-manager'));
			}
			$distance_modes = array('dynamic', 'fixed_distance', 'fixed_map');
			if (in_array(sanitize_key($context['price_based'] ?? ''), $distance_modes, true) && empty($context['distance_verified'])) {
				return new WP_Error('mptbm_quote_unverified', __('The route could not be verified by the server. Please try the search again.', 'ecab-taxi-booking-manager'));
			}
			// The search must also have matched each priced endpoint's coordinates to its name.
			// A quote saved before this check existed carries neither flag and is refused too.
			if (self::coordinate_priced_endpoints($context['price_based'] ?? '')) {
				$accepted = !empty($context['location_verified'])
					|| (!empty($context['location_checked']) && self::address_verification_mode() === 'flag');
				if (!$accepted) {
					return new WP_Error('mptbm_quote_location', __('The pickup or drop-off address could not be matched to its map location. Please search for the trip again.', 'ecab-taxi-booking-manager'));
				}
			}
			if (sanitize_key($context['price_based'] ?? '') === 'fixed_hourly') {
				$hours = self::normalize_fixed_time($context['fixed_time'] ?? 0);
				// Whole hours, and never below the admin's "Minimum Booking Hours" (1 when it is off):
				// the form offers nothing shorter, so a shorter value is a hand-built request.
				$minimum_hours = max(1, (int) MP_Global_Function::get_settings('mptbm_general_settings', 'minimum_booking_hours', '0'));
				if ($hours < $minimum_hours || $hours > 168) {
					return new WP_Error('mptbm_quote_hours', __('Please select a valid hourly booking duration.', 'ecab-taxi-booking-manager'));
				}
				// And long enough for the measured drive, as the form enforces.
				$route_hours = !empty($context['distance_verified']) ? self::required_hourly_hours($context['duration'] ?? 0) : 0;
				if ($route_hours > 0 && $hours < $route_hours) {
					/* translators: %d: number of hours */
					return new WP_Error('mptbm_quote_hours', sprintf(_n('This trip needs at least %d hour. Please search again.', 'This trip needs at least %d hours. Please search again.', $route_hours, 'ecab-taxi-booking-manager'), $route_hours));
				}
			}
			if (sanitize_key($context['price_based'] ?? '') === 'fixed_daily') {
				$days = self::normalize_fixed_time($context['fixed_time'] ?? 0);
				$minimum_days = max(1, (int) MP_Global_Function::get_settings('mptbm_general_settings', 'minimum_booking_days', '1'));
				if ($days <= 0 || $days > 90 || $days < $minimum_days) {
					return new WP_Error('mptbm_quote_days', __('Please select a valid number of booking days.', 'ecab-taxi-booking-manager'));
				}
			}
			return $context;
		}

		/** Validate capacity and extra-service selections shared by every checkout mode. */
		public static function validate_checkout_selections($post_id)
		{
			$limits = array(
				'mptbm_max_passenger'    => 'mptbm_maximum_passenger',
				'mptbm_max_bag'          => 'mptbm_maximum_bag',
				'mptbm_max_hand_luggage' => 'mptbm_maximum_hand_luggage',
			);
			foreach ($limits as $request_key => $meta_key) {
				$requested = isset($_POST[$request_key]) ? absint($_POST[$request_key]) : 0;
				$maximum = absint(get_post_meta($post_id, $meta_key, true));
				if ($maximum && $requested > $maximum) {
					return new WP_Error('mptbm_capacity', __('The selected vehicle does not have enough passenger or luggage capacity.', 'ecab-taxi-booking-manager'));
				}
			}

			$allowed = wp_list_pluck(self::get_available_extra_services($post_id), 'service_name');
			$names = isset($_POST['mptbm_extra_service']) ? array_values(array_map('sanitize_text_field', (array) wp_unslash($_POST['mptbm_extra_service']))) : array();
			$qtys = isset($_POST['mptbm_extra_service_qty']) ? array_values(array_map('absint', (array) wp_unslash($_POST['mptbm_extra_service_qty']))) : array();
			foreach (array_filter($names) as $index => $name) {
				if (!in_array($name, $allowed, true) || (isset($qtys[$index]) && $qtys[$index] > 100)) {
					return new WP_Error('mptbm_extra_service', __('An invalid extra service was selected.', 'ecab-taxi-booking-manager'));
				}
			}

			$allowed_stoppage_ids = wp_list_pluck(self::get_available_stoppages($post_id), 'id');
			$stoppage_ids = isset($_POST['mptbm_stoppage_id']) ? array_values(array_map('absint', (array) wp_unslash($_POST['mptbm_stoppage_id']))) : array();
			foreach (array_filter($stoppage_ids) as $stoppage_id) {
				if (!in_array($stoppage_id, $allowed_stoppage_ids, true)) {
					return new WP_Error('mptbm_stoppage', __('An invalid stoppage was selected.', 'ecab-taxi-booking-manager'));
				}
			}
			return true;
		}

		/** Every pricing mode a search can quote (the allow-list in MPTBM_Transport_Search). */
		public static function search_price_modes(): array
		{
			return array('dynamic', 'manual', 'fixed_hourly', 'fixed_daily', 'fixed_distance', 'fixed_zone', 'fixed_zone_dropoff', 'fixed_map', 'fixed_route');
		}

		/**
		 * Whether the search lists this vehicle for this pricing mode.
		 *
		 * Runs the query the search results are built from (MPTBM_Query::query_transport_list),
		 * scoped to this one vehicle. A vehicle model the mode has no fare formula for (a
		 * distance-priced taxi under an hourly search, a manual-route taxi under a daily one) is
		 * then never accepted just because its id was posted.
		 */
		public static function vehicle_offered_in_mode($post_id, $price_based): bool
		{
			$post_id = absint($post_id);
			$price_based = sanitize_key((string) $price_based);
			if (!$post_id || !in_array($price_based, self::search_price_modes(), true)
				|| get_post_type($post_id) !== self::get_cpt() || get_post_status($post_id) !== 'publish') {
				return false;
			}
			$offered = MPTBM_Query::query_transport_list($price_based, $post_id);
			return in_array($post_id, array_map('absint', wp_list_pluck($offered->posts, 'ID')), true);
		}

		/**
		 * Whether a vehicle can be booked on the quote the server saved for this visitor.
		 *
		 * The search lists a vehicle only after two gates: the pricing-mode query
		 * (vehicle_offered_in_mode()) and, for route- and zone-priced modes, a match of the searched
		 * places against the vehicle's own rows (location_exit()). The vehicle id of a booking
		 * comes from the browser, so every booking path runs both again here.
		 *
		 * @param int   $post_id Vehicle being booked.
		 * @param array $context Verified search context (get_checkout_search_context()).
		 * @return true|WP_Error
		 */
		public static function validate_vehicle_for_quote($post_id, array $context)
		{
			$price_based = sanitize_key((string) ($context['price_based'] ?? ''));
			$refused = new WP_Error('mptbm_vehicle_not_offered', __('This vehicle is not available for the trip you searched. Please search again and choose one of the vehicles shown.', 'ecab-taxi-booking-manager'));
			if (!self::vehicle_offered_in_mode($post_id, $price_based)) {
				return $refused;
			}

			// location_exit() reads the mode through the filter get_price() uses; bind it to the
			// quote's own mode so the rows it checks are the ones this quote is priced from.
			$geo_fence_coords = null;
			if ($price_based === 'fixed_zone' && !empty($context['end_coords'])) {
				$geo_fence_coords = $context['end_coords'];
			} elseif ($price_based === 'fixed_zone_dropoff' && !empty($context['start_coords'])) {
				$geo_fence_coords = $context['start_coords'];
			}
			$bind_mode = static function () use ($price_based) {
				return $price_based;
			};
			add_filter('mptbm_original_price_based', $bind_mode, 99);
			$route_found = self::location_exit($post_id, (string) ($context['start_place'] ?? ''), (string) ($context['end_place'] ?? ''), $geo_fence_coords);
			remove_filter('mptbm_original_price_based', $bind_mode, 99);

			return $route_found ? true : $refused;
		}

		/** Vehicles whose fare is shown as 0.00 or as a custom message: booked at 0 on purpose. */
		public static function zero_priced_by_design($post_id): bool
		{
			return in_array(MP_Global_Function::get_post_info($post_id, 'mptbm_price_display_type', 'normal'), array('zero', 'custom_message'), true);
		}

		/**
		 * Whether a get_price() result can be charged for a booking.
		 *
		 * get_price() returns false when the vehicle has no fare formula for the searched mode.
		 * Zero or less means no fare row matched or discounts used the whole fare up. Only a
		 * vehicle the admin set to show its price as zero or as a custom message is booked at 0.
		 *
		 * @param int   $post_id Vehicle being booked.
		 * @param mixed $price   What get_price() returned for it.
		 * @return true|WP_Error
		 */
		public static function validate_transport_price($post_id, $price)
		{
			if (is_numeric($price) && is_finite((float) $price)) {
				if ((float) $price > 0) {
					return true;
				}
				if ((float) $price == 0.0 && self::zero_priced_by_design($post_id)) {
					return true;
				}
			}
			return new WP_Error('mptbm_price_unavailable', __('This vehicle cannot be priced for the trip you searched. Please search again and choose one of the vehicles shown.', 'ecab-taxi-booking-manager'));
		}

		/** Recalculate the optional base-to-pickup/drop-off charge from server data. */
		public static function calculate_base_location_price($post_id, array $context): float
		{
			$settings = self::get_base_price_settings($post_id);
			$base     = array_map('trim', explode(',', (string) $settings['coords']));
			$pickup   = $context['start_coords'] ?? array();
			$dropoff  = $context['end_coords'] ?? array();
			if (count($base) !== 2 || !is_numeric($base[0]) || !is_numeric($base[1]) || !$pickup || !$dropoff) {
				return 0.0;
			}
			$base = array('latitude' => $base[0], 'longitude' => $base[1]);

			$price = self::base_location_leg_price($settings, $base, $pickup, $dropoff);
			// A return on its own date is a second, separate pickup at the drop-off point:
			// the car drives out from base to it and back to base after dropping the
			// customer at the original pickup. That leg is charged on its own, exactly as
			// booking it as a second one-way trip would be.
			if (absint($context['two_way'] ?? 1) > 1 && MP_Global_Function::get_settings('mptbm_general_settings', 'enable_return_in_different_date') == 'yes') {
				$price += self::base_location_leg_price($settings, $base, $dropoff, $pickup);
			}
			return $price;
		}

		/** Base charge for one leg: base to its pickup and/or its drop-off back to base, less the free threshold. */
		private static function base_location_leg_price(array $settings, array $base, array $pickup, array $dropoff): float
		{
			$runs = array();
			if ('yes' === $settings['charge_pickup']) {
				$runs[] = array($base, $pickup);
			}
			if ('yes' === $settings['charge_dropoff']) {
				$runs[] = array($dropoff, $base);
			}

			$distance = 0.0;
			$duration = 0.0;
			foreach ($runs as $run) {
				$data = self::base_location_run($run[0], $run[1]);
				if (is_array($data)) {
					$distance += (float) ($data['distance'] ?? 0);
					$duration += (float) ($data['duration'] ?? 0);
				}
			}

			// Threshold and price_km are both quoted in the site's distance unit, so
			// the travelled distance has to be measured in that same unit.
			$km = self::distance_in_unit($distance);
			if ($km < (float) $settings['threshold']) {
				return 0.0;
			}
			$charged_km = max(0, $km - (float) $settings['threshold']);
			$charged_hr = $km > 0 ? ($duration / 3600) * ($charged_km / $km) : 0;
			return max(0.0, ($charged_km * (float) $settings['price_km']) + ($charged_hr * (float) $settings['price_hour']));
		}

		/** Route data for one base run, fetched once per request: every vehicle on a results page asks for the same runs. */
		private static function base_location_run(array $from, array $to)
		{
			static $runs = array();
			$key = implode(',', array($from['latitude'], $from['longitude'], $to['latitude'], $to['longitude']));
			if (!array_key_exists($key, $runs)) {
				$runs[$key] = self::get_server_distance($from['latitude'], $from['longitude'], $to['latitude'], $to['longitude']);
			}
			return $runs[$key];
		}

		//**************Support multi Language*********************//
		public static function post_id_multi_language($post_id)
		{
			if (function_exists('wpml_loaded')) {
				global $sitepress;
				$default_language = function_exists('wpml_loaded') ? $sitepress->get_default_language() : get_locale();
				return apply_filters('wpml_object_id', $post_id, MPTBM_Function::get_cpt(), TRUE, $default_language);
			}
			if (function_exists('pll_get_post_translations')) {
				$defaultLanguage = function_exists('pll_default_language') ? pll_default_language() : get_locale();
				$translations = function_exists('pll_get_post_translations') ? pll_get_post_translations($post_id) : [];
				return sizeof($translations) > 0 ? $translations[$defaultLanguage] : $post_id;
			}
			return $post_id;
		}
		//***********Template********************//
		public static function all_details_template()
		{
			$template_path = get_stylesheet_directory() . '/mptbm_templates/themes/';
			$default_path = MPTBM_PLUGIN_DIR . '/templates/themes/';
			$dir = is_dir($template_path) ? glob($template_path . "*") : glob($default_path . "*");
			$names = array();
			foreach ($dir as $filename) {
				if (is_file($filename)) {
					$file = basename($filename);
					$name = str_replace("?>", "", strip_tags(file_get_contents($filename, false, null, 24, 16)));
					$names[$file] = $name;
				}
			}
			$name = [];
			foreach ($names as $key => $value) {
				$name[$key] = $value;
			}
			return apply_filters('filter_mptbm_details_template', $name);
		}

		public static function get_feature_bag($post_id)
		{
			return get_post_meta($post_id, "mptbm_maximum_bag", 0);
		}

		public static function get_feature_passenger($post_id)
		{
			return get_post_meta($post_id, "mptbm_maximum_passenger", 0);
		}

	public static function get_schedule($post_id)
	{
		$days = MP_Global_Function::week_day();
		$days_name = array_keys($days);
		$schedule = [];
		
		// Get default times
		$default_start_time = get_post_meta($post_id, "mptbm_default_start_time", true);
		$default_end_time = get_post_meta($post_id, "mptbm_default_end_time", true);
		
		foreach ($days_name as $name) {
			$start_time = get_post_meta($post_id, "mptbm_" . $name . "_start_time", true);
			$end_time = get_post_meta($post_id, "mptbm_" . $name . "_end_time", true);
			
			// If day-specific times are empty or set to 'default', use default times
			if($start_time == '' || $start_time == 'default'){
				$start_time = $default_start_time;
			}
			if($end_time == '' || $end_time == 'default'){
				$end_time = $default_end_time;
			}
			
			// Only add to schedule if we have valid times
			if ($start_time !== "" && $end_time !== "" && $start_time !== null && $end_time !== null) {
				$schedule[$name] = [floatval($start_time), floatval($end_time)];
			}
		}
		
		// If no day-specific schedules found, add default schedule
		if (empty($schedule) && $default_start_time !== "" && $default_end_time !== "") {
			$schedule['default'] = [floatval($default_start_time), floatval($default_end_time)];
		}
		
		return $schedule;
	}

		public static function details_template_path(): string
		{
			$tour_id = get_the_id();
			$template_name = MP_Global_Function::get_post_info($tour_id, 'mptbm_theme_file', 'default.php');
			// A file name inside templates/themes/ only: never a path out of it.
			$template_name = basename((string) $template_name) ?: 'default.php';
			$file_name = 'themes/' . $template_name;
			$dir = MPTBM_PLUGIN_DIR . '/templates/' . $file_name;
			if (!file_exists($dir)) {
				$file_name = 'themes/default.php';
			}
			return self::template_path($file_name);
		}

		public static function get_taxonomy_name_by_slug($slug, $taxonomy)
		{
			global $wpdb;

			// Prepare the query
			$query = $wpdb->prepare(
				"SELECT t.name 
                 FROM {$wpdb->terms} t
                 INNER JOIN {$wpdb->term_taxonomy} tt ON t.term_id = tt.term_id
                 WHERE t.slug = %s AND tt.taxonomy = %s",
				$slug,
				$taxonomy
			);

			// Execute the query
			$term_name = $wpdb->get_var($query);

			return $term_name;
		}

		public static function template_path($file_name): string
		{
			$template_path = get_stylesheet_directory() . '/mptbm_templates/';
			$default_dir = MPTBM_PLUGIN_DIR . '/templates/';
			$dir = is_dir($template_path) ? $template_path : $default_dir;
			$file_path = $dir . $file_name;
			return locate_template(array('mptbm_templates/' . $file_name)) ? $file_path : $default_dir . $file_name;
		}
		//************************//
		public static function get_general_settings($key, $default = '')
		{
			return MP_Global_Function::get_settings('mptbm_general_settings', $key, $default);
		}
		public static function get_cpt(): string
		{
			return 'mptbm_rent';
		}
		/**
		 * Whether the plugin should run in WooCommerce mode.
		 * WooCommerce is optional: when inactive, the plugin runs in standalone mode
		 * (custom booking + payment flow). Use this for readable mode checks.
		 */
		public static function is_wc_active(): bool
		{
			return MP_Global_Function::check_woocommerce() === 1;
		}
		/**
		 * Whether a booking can actually be completed end-to-end.
		 * Three routes qualify: the WooCommerce cart/checkout, the Pro plugin's custom
		 * (standalone) checkout, or the free built-in Offline method handled by
		 * MPTBM_Offline_Checkout. If none is available there is no way to take payment,
		 * so booking must be blocked rather than left to fail silently at the final step.
		 */
		public static function is_booking_available(): bool
		{
			return self::is_wc_active() || class_exists('MPTBM_Plugin_Pro') || self::offline_payment_enabled();
		}
		/**
		 * Whether the built-in Offline payment method is enabled on the Payments tab.
		 *
		 * Offline is the one custom payment method that is part of the FREE plugin: it
		 * needs no online processor, so it can be configured and enabled without Pro
		 * (PayPal & Stripe configuration stays Pro-only). Stored as
		 * mptbm_payment_settings[mptbm_offline_enable].
		 *
		 * Single source of truth - callers must not read the option key directly.
		 */
		public static function offline_payment_enabled(): bool
		{
			return MP_Global_Function::get_settings('mptbm_payment_settings', 'mptbm_offline_enable', 'off') === 'on';
		}
		public static function get_name()
		{
			return self::get_general_settings('label', esc_html__('Transportation', 'ecab-taxi-booking-manager'));
		}
		public static function get_slug()
		{
			return self::get_general_settings('slug', 'transportation');
		}
		public static function get_icon()
		{
			return self::get_general_settings('icon', 'dashicons-car');
		}
		public static function get_category_label()
		{
			return self::get_general_settings('category_label', esc_html__('Category', 'ecab-taxi-booking-manager'));
		}
		public static function get_category_slug()
		{
			return self::get_general_settings('category_slug', 'transportation-category');
		}
		public static function get_organizer_label()
		{
			return self::get_general_settings('organizer_label', esc_html__('Organizer', 'ecab-taxi-booking-manager'));
		}
		public static function get_organizer_slug()
		{
			return self::get_general_settings('organizer_slug', 'transportation-organizer');
		}
		
		/**
		 * Convert a page slug to a proper WordPress URL
		 * 
		 * @param string $slug_or_url The slug or URL to convert
		 * @return string The proper URL
		 */
		public static function get_page_url_from_slug($slug_or_url)
		{
			// If it's already a full URL, return it as is
			if (filter_var($slug_or_url, FILTER_VALIDATE_URL)) {
				return $slug_or_url;
			}
			
			// If it's empty, return empty
			if (empty($slug_or_url)) {
				return '';
			}
			
			// Try to find the page by slug
			$page = get_page_by_path($slug_or_url, OBJECT, 'page');
			if ($page) {
				return get_permalink($page->ID);
			}
			
			// Fallback to home URL with slug
			return home_url('/' . $slug_or_url . '/');
		}
		//*************************************************************Full Custom Function******************************//
		//*************Date*********************************//
		public static function get_date($post_id, $expire = false)
		{
			$now = current_time('Y-m-d');
			$date_type = MP_Global_Function::get_post_info($post_id, 'mptbm_date_type', 'repeated');
			$all_dates = [];
			$off_days = MP_Global_Function::get_post_info($post_id, 'mptbm_off_days');
			$all_off_days = explode(',', $off_days);
			$all_off_dates = MP_Global_Function::get_post_info($post_id, 'mptbm_off_dates', array());
			$off_dates = [];
			foreach ($all_off_dates as $off_date) {
				$off_dates[] = date('Y-m-d', strtotime($off_date));
			}
			if ($date_type == 'repeated') {
				$start_date = MP_Global_Function::get_post_info($post_id, 'mptbm_repeated_start_date', $now);
				if (strtotime($now) >= strtotime($start_date) && !$expire) {
					$start_date = $now;
				}
				$repeated_after = MP_Global_Function::get_post_info($post_id, 'mptbm_repeated_after', 1);
				$active_days = MP_Global_Function::get_post_info($post_id, 'mptbm_active_days', 60) - 1;
				$end_date = date('Y-m-d', strtotime($start_date . ' +' . $active_days . ' day'));
				$dates = MP_Global_Function::date_separate_period($start_date, $end_date, $repeated_after);
				foreach ($dates as $date) {
					$date = $date->format('Y-m-d');
					$day = strtolower(date('l', strtotime($date)));
					if (!in_array($date, $off_dates) && !in_array($day, $all_off_days)) {
						$all_dates[] = $date;
					}
				}
			} else {
				$particular_date_lists = MP_Global_Function::get_post_info($post_id, 'mptbm_particular_dates', array());
				if (sizeof($particular_date_lists)) {
					foreach ($particular_date_lists as $particular_date) {
						if ($particular_date && ($expire || strtotime($now) <= strtotime($particular_date)) && !in_array($particular_date, $off_dates) && !in_array($particular_date, $all_off_days)) {
							$all_dates[] = $particular_date;
						}
					}
				}
			}
			return apply_filters('mptbm_get_date', $all_dates, $post_id);
		}

		/**
		 * Drops any date from $dates where this vehicle has zero remaining
		 * quantity for the whole day, based on existing bookings - used to grey
		 * these out on the single-vehicle page calendar alongside its normal
		 * off-days. Result is cached briefly per vehicle since it re-checks
		 * every candidate date against the vehicle's full booking history.
		 */
		public static function exclude_fully_booked_dates($post_id, array $dates): array
		{
			if (empty($dates)) {
				return $dates;
			}
			// A whole calendar day only makes sense to grey out as "booked" for
			// day-rental vehicles (fixed_daily), where one booking genuinely occupies
			// the entire day. For point-to-point modes (distance/hourly/manual/etc.)
			// a single short trip earlier that day would otherwise flag the whole
			// date as unavailable even though the vehicle is free the rest of it -
			// that time-of-day granularity is already handled separately by
			// get_unavailable_time_slots() once a date is picked. It would also
			// collapse the calendar's minDate/maxDate range down to almost nothing
			// (see MP_Global_Function::date_picker_js()), breaking month navigation.
			if (MP_Global_Function::get_post_info($post_id, 'mptbm_price_based') !== 'fixed_daily') {
				return $dates;
			}
			$cache_key = 'mptbm_booked_dates_' . absint($post_id);
			$booked_dates = get_transient($cache_key);
			if ($booked_dates === false) {
				$force_single = get_post_meta($post_id, 'mptbm_enable_inventory', true) !== 'yes';
				$booked_dates = [];
				foreach ($dates as $date) {
					$available = self::get_available_quantity($post_id, $date, '00:00', $force_single, DAY_IN_SECONDS);
					if ($available <= 0) {
						$booked_dates[] = $date;
					}
				}
				set_transient($cache_key, $booked_dates, 5 * MINUTE_IN_SECONDS);
			}
			return array_values(array_diff($dates, $booked_dates));
		}

		// Labels for the "Reason" dropdown on the manual Vehicle Availability toggle.
		// Shared by the admin editor, the admin vehicle list column, and the front-end search result.
		public static function get_availability_reason_labels()
		{
			return [
				'maintenance'        => esc_html__('Maintenance', 'ecab-taxi-booking-manager'),
				'booked'             => esc_html__('Booked (external)', 'ecab-taxi-booking-manager'),
				'accident'           => esc_html__('Accident', 'ecab-taxi-booking-manager'),
				'repair'             => esc_html__('Repair', 'ecab-taxi-booking-manager'),
				'cleaning'           => esc_html__('Cleaning', 'ecab-taxi-booking-manager'),
				'driver_unavailable' => esc_html__('Driver Unavailable', 'ecab-taxi-booking-manager'),
				'other'              => esc_html__('Other', 'ecab-taxi-booking-manager'),
			];
		}

		// Human-readable reason a vehicle was manually marked unavailable (custom note for "Other").
		public static function get_availability_reason_text($post_id)
		{
			$reason = get_post_meta($post_id, 'mptbm_availability_reason', true);
			$note = get_post_meta($post_id, 'mptbm_availability_reason_note', true);
			if ($reason === 'other' && $note) {
				return $note;
			}
			$labels = self::get_availability_reason_labels();
			return isset($labels[$reason]) ? $labels[$reason] : esc_html__('Unavailable', 'ecab-taxi-booking-manager');
		}

		// Remaining inventory quantity for a vehicle at a given date/time, based on
		// the "Booking Interval Time (minutes)" setting and overlapping bookings.
		// Used by the "automatic" Availability Check Mode to decide search-result inclusion.
		public static function acquire_inventory_lock($post_id, $timeout = 5): bool
		{
			global $wpdb;
			$key = 'mptbm_inventory_' . absint($post_id);
			return '1' === (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $key, absint($timeout)));
		}

		public static function release_inventory_lock($post_id): void
		{
			global $wpdb;
			$key = 'mptbm_inventory_' . absint($post_id);
			$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $key));
		}

		public static function get_available_quantity($post_id, $start_date, $start_time_formatted = '', $force_single_quantity = false, $trip_duration = 0, $return_datetime = '')
		{
			if (self::is_vehicle_in_maintenance($post_id, $start_date)) {
				return 0;
			}
			$total_quantity = $force_single_quantity ? 1 : (int) MP_Global_Function::get_post_info($post_id, 'mptbm_quantity', 1);
			$available_quantity = $total_quantity;

			if (!$start_date) {
				return $available_quantity;
			}

			$start_datetime = strtotime(trim($start_date . ' ' . (string) $start_time_formatted));
			if (!$start_datetime) {
				return $available_quantity;
			}

			$booking_interval_time = (int) MP_Global_Function::get_post_info($post_id, 'mptbm_booking_interval_time', 0);
			$buffer_seconds = max(0, $booking_interval_time * 60);
			$target_end = $start_datetime + max(60, absint($trip_duration));
			$requested_intervals = array(array($start_datetime, $target_end));
			$return_timestamp = $return_datetime ? strtotime($return_datetime) : false;
			if ($return_timestamp) {
				$requested_intervals[] = array($return_timestamp, $return_timestamp + max(60, absint($trip_duration)));
			}

			foreach (self::get_inventory_booking_windows($post_id) as $booking) {
				if (self::inventory_request_overlaps($requested_intervals, $booking['intervals'], $buffer_seconds)) {
					$available_quantity -= $booking['quantity'];
				}
			}

			return $available_quantity;
		}

		/**
		 * Return pickup-time tokens whose full vehicle quantity is already occupied.
		 * The one-minute requested window intentionally answers "can a trip start here?";
		 * the existing booking's real duration plus Booking Interval Time determines
		 * when the slot becomes selectable again.
		 */
		public static function get_unavailable_time_slots($post_id, $date, array $times, $force_single_quantity = false): array
		{
			$total_quantity = $force_single_quantity ? 1 : (int) MP_Global_Function::get_post_info($post_id, 'mptbm_quantity', 1);
			$buffer_seconds = max(0, (int) MP_Global_Function::get_post_info($post_id, 'mptbm_booking_interval_time', 0) * 60);
			$bookings = self::get_inventory_booking_windows($post_id);
			$unavailable = array();

			foreach (array_slice($times, 0, 288) as $time) {
				$time = trim((string) $time);
				if (!preg_match('/^(\d{1,2})[:.]([0-5]\d)$/', $time, $matches)) {
					continue;
				}
				$hours = (int) $matches[1];
				$minutes = (int) $matches[2];
				if ($hours > 23) {
					continue;
				}

				$canonical_time = sprintf('%02d.%02d', $hours, $minutes);
				$slot_start = strtotime(trim($date . ' ' . sprintf('%02d:%02d', $hours, $minutes)));
				if (!$slot_start) {
					continue;
				}
				$requested = array(array($slot_start, $slot_start + 60));
				$used_quantity = 0;

				foreach ($bookings as $booking) {
					if (self::inventory_request_overlaps($requested, $booking['intervals'], $buffer_seconds)) {
						$used_quantity += $booking['quantity'];
					}
				}

				if (($total_quantity - $used_quantity) <= 0) {
					$unavailable[] = $canonical_time;
				}
			}

			return array_values(array_unique($unavailable));
		}

		private static function inventory_request_overlaps(array $requested_intervals, array $existing_intervals, $buffer_seconds): bool
		{
			foreach ($requested_intervals as $requested) {
				foreach ($existing_intervals as $existing) {
					if ($requested[0] < ($existing[1] + $buffer_seconds) && $requested[1] > ($existing[0] - $buffer_seconds)) {
						return true;
					}
				}
			}

			return false;
		}

		private static function get_inventory_booking_windows($post_id): array
		{
			$posts = get_posts(array(
				'post_type' => 'mptbm_booking',
				'post_status' => array('publish', 'pending', 'private', 'draft'),
				'posts_per_page' => -1,
				'meta_query' => array(
					array(
						'key' => 'mptbm_id',
						'value' => absint($post_id),
						'compare' => '=',
					),
				),
			));
			$bookings = array();

			foreach ($posts as $post) {
				$status = sanitize_key((string) get_post_meta($post->ID, 'mptbm_order_status', true));
				if (in_array($status, array('cancelled', 'refunded', 'failed'), true)) {
					continue;
				}

				$booking_timestamp = strtotime((string) get_post_meta($post->ID, 'mptbm_date', true));
				$booking_duration = absint(get_post_meta($post->ID, 'mptbm_duration', true));
				if (!$booking_duration) {
					$booking_duration = (int) round((float) get_post_meta($post->ID, 'mptbm_fixed_hours', true) * HOUR_IN_SECONDS);
				}
				$intervals = array();
				if ($booking_timestamp) {
					$intervals[] = array($booking_timestamp, $booking_timestamp + max(60, $booking_duration));
				}

				$return_date = (string) get_post_meta($post->ID, 'mptbm_return_target_date', true);
				$return_time = (string) get_post_meta($post->ID, 'mptbm_return_target_time', true);
				$return_timestamp = $return_date ? strtotime(trim($return_date . ' ' . $return_time)) : false;
				if ($return_timestamp) {
					$intervals[] = array($return_timestamp, $return_timestamp + max(60, $booking_duration));
				}

				if ($intervals) {
					$quantity = (int) get_post_meta($post->ID, 'mptbm_transport_quantity', true);
					$bookings[] = array(
						'quantity' => $quantity ?: 1,
						'intervals' => $intervals,
					);
				}
			}

			return $bookings;
		}

		public static function get_all_dates($price_based = 'dynamic', $expire = false)
		{
			$all_posts = MPTBM_Query::query_transport_list($price_based);
			$all_dates = [];
			if ($all_posts->found_posts > 0) {
				$posts = $all_posts->posts;
				foreach ($posts as $post) {
					$post_id = $post->ID;
					$dates = MPTBM_Function::get_date($post_id, $expire);
					$all_dates = array_merge($all_dates, $dates);
				}
			}

			$all_dates = array_unique($all_dates);
			usort($all_dates, "MP_Global_Function::sort_date");
			return $all_dates;
		}

        //*************Price*********************************//

		/**
		 * Whether a Combined-Pricing ('inclusive') vehicle has its "Manual Routes"
		 * toggle switched on. The admin UI only hides the Manual Routes table when
		 * this is off (mptbm_taxi_add_edit.js) - it never clears the saved
		 * mptbm_manual_price_info/mptbm_terms_price_info rows - so every manual-mode
		 * price/availability/location lookup for an 'inclusive' vehicle must check
		 * this flag too, or a vehicle that once had Manual Routes configured keeps
		 * showing up for manual-mode searches after the admin turns it back off.
		 */
		public static function inclusive_manual_enabled($post_id)
		{
			return 'on' === MP_Global_Function::get_post_info($post_id, 'mptbm_inclusive_manual_locations', 'off');
		}

		/**
		 * Fixed price of the manual route a map search matches, for a Combined Pricing
		 * vehicle with Manual Pricing ON; null when no route applies.
		 *
		 * The map form sends coordinates, not location names, so a route matches when
		 * the pickup is near its start Location and the drop-off near its end Location
		 * (each Location's saved coordinates, within the same 1 km is_point_in_fixed_zone()
		 * uses for Location rows elsewhere). Rows are tried in the order the admin sorted
		 * them. Rows without a positive price, Locations without coordinates and searches
		 * without coordinates never match, so they keep the per-km fare.
		 *
		 * @param int        $post_id        Transportation post.
		 * @param array|null $pickup_coords  ['latitude' => , 'longitude' => ] of the pickup.
		 * @param array|null $dropoff_coords Same for the drop-off.
		 * @return float|null
		 */
		public static function inclusive_manual_route_price($post_id, $pickup_coords, $dropoff_coords)
		{
			if (empty($pickup_coords) || empty($dropoff_coords) || !self::inclusive_manual_enabled($post_id)) {
				return null;
			}
			$routes = MP_Global_Function::get_post_info($post_id, 'mptbm_terms_price_info', array());
			if (!is_array($routes) || !$routes) {
				return null;
			}
			$zone_keys = array();
			$zone_key = static function ($slug) use (&$zone_keys) {
				$slug = (string) $slug;
				if (!array_key_exists($slug, $zone_keys)) {
					$term = '' !== $slug ? get_term_by('slug', $slug, 'locations') : false;
					$zone_keys[$slug] = $term ? 'term_' . (int) $term->term_id : '';
				}
				return $zone_keys[$slug];
			};
			foreach ($routes as $route) {
				if (!is_array($route)) {
					continue;
				}
				$route_price = isset($route['price']) ? (float) $route['price'] : 0.0;
				if ($route_price <= 0) {
					continue;
				}
				$start_zone = $zone_key($route['start_location'] ?? '');
				$end_zone = $zone_key($route['end_location'] ?? '');
				if ('' !== $start_zone && '' !== $end_zone
					&& self::is_point_in_fixed_zone($start_zone, $pickup_coords)
					&& self::is_point_in_fixed_zone($end_zone, $dropoff_coords)) {
					return $route_price;
				}
			}
			return null;
		}

		/**
		 * Price of the Fixed Map route override row (Zone To Location or Zone To Zone, whichever the
		 * vehicle uses) that a trip from $pickup_coords to $dropoff_coords matches, or null when no row
		 * matches or a coordinate is missing. Rows are directional: swap the arguments for the way back.
		 *
		 * @param int        $post_id        Transportation post.
		 * @param array|null $pickup_coords  ['latitude' => .., 'longitude' => ..].
		 * @param array|null $dropoff_coords ['latitude' => .., 'longitude' => ..].
		 * @return float|null
		 */
		private static function fixed_map_override_price($post_id, $pickup_coords, $dropoff_coords)
		{
			$pickup_lat  = $pickup_coords['latitude'] ?? null;
			$pickup_lng  = $pickup_coords['longitude'] ?? null;
			$dropoff_lat = $dropoff_coords['latitude'] ?? null;
			$dropoff_lng = $dropoff_coords['longitude'] ?? null;
			if (!$pickup_lat || !$pickup_lng || !$dropoff_lat || !$dropoff_lng) {
				return null;
			}
			$pickup  = array('lat' => $pickup_lat, 'lng' => $pickup_lng);
			$dropoff = array('lat' => $dropoff_lat, 'lng' => $dropoff_lng);

			if ('zone_to_location' === MP_Global_Function::get_post_info($post_id, 'mptbm_operation_area_fixed_map_type', 'zone_to_location')) {
				$rows = MP_Global_Function::get_post_info($post_id, 'mptbm_fixed_map_route_price_info', array());
				if (empty($rows) || !is_array($rows)) {
					return null;
				}
				// Exact Location-to-Location rows take priority over rows involving a broader
				// Operation Area: a location's 1km radius sits inside its own operation area's
				// polygon, so an area-based row earlier in the (arbitrarily ordered) saved list
				// would otherwise win the match before the more specific location row is reached.
				$location_rows = array();
				$area_rows     = array();
				foreach ($rows as $row) {
					$start_location = $row['start_location'] ?? '';
					$end_location   = $row['end_location'] ?? '';
					if (strpos($start_location, 'term_') === 0 && strpos($end_location, 'term_') === 0) {
						$location_rows[] = $row;
					} else {
						$area_rows[] = $row;
					}
				}
				$rows = array_merge($location_rows, $area_rows);
			} else {
				$rows = MP_Global_Function::get_post_info($post_id, 'mptbm_fixed_map_area_to_area_price_info', array());
				if (empty($rows) || !is_array($rows)) {
					return null;
				}
			}

			foreach ($rows as $row) {
				if (self::is_point_in_fixed_zone($row['start_location'] ?? '', $pickup)
					&& self::is_point_in_fixed_zone($row['end_location'] ?? '', $dropoff)) {
					return (float) ($row['price'] ?? 0);
				}
			}
			return null;
		}

		public static function get_price($post_id, $distance = 1000, $duration = 3600, $start_place = '', $destination_place = '', $waiting_time = 0, $two_way = 1, $fixed_time = 0, $end_coords = null, $pickup_coords_hint = null, $dropoff_coords_hint = null)
		{
			$price = 0;
			$search_context = self::get_search_context();
			self::$fixed_route_matches[(int) $post_id] = false;

            $operation_area_type = MP_Global_Function::get_post_info($post_id, 'mptbm_operation_area_type', '' );

			// Get price display type
			$price_display_type = MP_Global_Function::get_post_info($post_id, 'mptbm_price_display_type', 'normal');

			// If price display type is zero, return 0
			if ($price_display_type === 'zero') {
				return 0;
			}

			// If price display type is custom message, store it in a transient and return 0
			if ($price_display_type === 'custom_message') {
				return 0;
			}

			// Get price basis information
			$price_based = MP_Global_Function::get_post_info($post_id, 'mptbm_price_based');
			/**
			 * The price model the customer originally searched with. It normally comes
			 * from a transient the search step sets (MPTBM_Transport_Search), which means
			 * anything recomputing a fare OUTSIDE that flow - e.g. an admin re-pricing an
			 * existing booking - would match no branch below and silently get 0.
			 *
			 * The filter lets such callers supply the booking's own stored base for the
			 * duration of one calculation instead of writing to the shared transient,
			 * which is global and would corrupt a live customer's in-progress search.
			 *
			 * @param string $original_price_based Verified search pricing mode.
			 * @param int    $post_id              Transportation post being priced.
			 */
			$context_price_based = isset($search_context['price_based']) ? sanitize_key($search_context['price_based']) : '';
			$original_price_based = apply_filters('mptbm_original_price_based', $context_price_based ?: 'dynamic', $post_id);

			// A distance-priced vehicle has no hourly fare: an hourly search never lists it, and
			// false tells a booking path to refuse it (MPTBM_Function::validate_transport_price()).
			if ($original_price_based === 'fixed_hourly' && $price_based === 'distance') {
				return false;
			}

			// Check if mptbm_distance_tier_enabled Distance Tier Pricing addon is active and apply tier pricing if available
			$tier_price = false;
			if (class_exists('MPTBM_Distance_Tier_Pricing')) {
				$tier_price = MPTBM_Distance_Tier_Pricing::calculate_tier_price(
					$post_id, $distance, $duration, $start_place, $destination_place, $waiting_time, $two_way, $fixed_time
				);
			}

			$price = 0.0;  // Initialize price as a float
			// Price of the way back when the vehicle prices it from its own directional route row
			// (manual route, Combined Pricing manual route or Fixed Map override, e.g. Heathrow ->
			// Bath). Null keeps the long-standing rule that a return costs the outward leg twice.
			$return_leg_price = null;

			// If tier price is available, use it as the base price
			if ($tier_price !== false) {
				$price = $tier_price;
			} else {
				// Start the session only if it isn't active AND output hasn't started —
				// session_start() sets a cookie header, so calling it after headers are
				// sent emits a warning. If we can't start one, the code below degrades
				// gracefully (the session is only used as a recompute cache here).
				if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent()) {
					session_start();
				}

				$display_taxi_base_fare = MP_Global_Function::get_post_info($post_id, 'mptbm_display_taxi_base_fare_pricing' );
                if( $display_taxi_base_fare === 'on' ){
                    $initial_price = (float) MP_Global_Function::get_post_info($post_id, 'mptbm_initial_price');
                    $min_price = (float) MP_Global_Function::get_post_info($post_id, 'mptbm_min_price');
                    $return_min_price = MP_Global_Function::get_post_info($post_id, 'mptbm_min_price_return');
                    $is_airport_pickup = self::is_airport_location($start_place);
                    $billable_waiting_hours = apply_filters(
                        'mptbm_effective_waiting_hours',
                        self::effective_waiting_hours($waiting_time, $is_airport_pickup),
                        $waiting_time,
                        $is_airport_pickup,
                        $post_id
                    );
                    $waiting_price = (float) MP_Global_Function::get_post_info($post_id, 'mptbm_waiting_price', 0) * (float) $billable_waiting_hours;
                }else{
                    $initial_price = 0;
                    $min_price = 0;
                    $return_min_price = 0;
                    $waiting_price = 0;
                }

				// Combined Pricing with Manual Pricing ON, searched on the map form: a trip
				// whose pickup and drop-off match one of the vehicle's manual routes is
				// charged that route's fixed price; every other trip keeps the per-km/hour
				// fare below ("Routes not covered here fall back to the active pricing model").
				$inclusive_route_price = ($price_based == 'inclusive' && $original_price_based == 'dynamic')
					? self::inclusive_manual_route_price(
						$post_id,
						$pickup_coords_hint ?: ($search_context['start_coords'] ?? null),
						$dropoff_coords_hint ?: ($search_context['end_coords'] ?? null)
					)
					: null;

				if (null !== $inclusive_route_price) {
					$price = $inclusive_route_price;
					self::$fixed_route_matches[(int) $post_id] = true;
					if ($two_way > 1) {
						$return_leg_price = self::inclusive_manual_route_price(
							$post_id,
							$dropoff_coords_hint ?: ($search_context['end_coords'] ?? null),
							$pickup_coords_hint ?: ($search_context['start_coords'] ?? null)
						);
					}
				} elseif ($price_based == 'inclusive' && $original_price_based == 'dynamic') {
					$hour_price = (float) MP_Global_Function::get_post_info($post_id, 'mptbm_hour_price');
					$km_price = (float) MP_Global_Function::get_post_info($post_id, 'mptbm_km_price');

					// Operation Area per-area rate override, scoped to Inclusive only.
					// choose_vehicles.php's wptbm_get_schedule() sets this session key once
					// it PHP-side-matches an Operation Area for an Inclusive vehicle - mirrors
					// the fixed_map/fixed_distance override further below, but limited to
					// per_hour/per_km (Inclusive has no single "flat" figure to override).
					$inclusive_area_match_id = isset($_SESSION['mptbm_operation_area_match_' . $post_id]) ? $_SESSION['mptbm_operation_area_match_' . $post_id] : '';
					if ($inclusive_area_match_id) {
						// get_post_meta()'s 3rd param is $single (bool) - array() is falsy,
						// which would silently ask for the "all values" form (wrapping the
						// unserialized array in another array) instead of the value itself.
						$inclusive_area_pricing = get_post_meta($post_id, 'mptbm_operation_area_pricing', true);
						$inclusive_area_post_id = 'post_' . $inclusive_area_match_id;
						$inclusive_area_price_data = (is_array($inclusive_area_pricing) && !empty($inclusive_area_pricing[0][$inclusive_area_post_id])) ? $inclusive_area_pricing[0][$inclusive_area_post_id] : array();
						if (is_array($inclusive_area_price_data)) {
							if (isset($inclusive_area_price_data['per_hour']) && $inclusive_area_price_data['per_hour'] > 0) {
								$hour_price = (float) $inclusive_area_price_data['per_hour'];
							}
							if (isset($inclusive_area_price_data['per_km']) && $inclusive_area_price_data['per_km'] > 0) {
								$km_price = (float) $inclusive_area_price_data['per_km'];
							}
						}
					}

					// Per-area discounted per-km rate (see get_operation_area_discounted_km_rate()) -
					// the simpler, Operation-Area-side counterpart to the per-vehicle override just
					// above; only ever lowers the rate actually used, never raises it, and applies
					// even without a session match (coordinate-matched directly, like the minimum
					// price floor below) so it isn't limited to whatever choose_vehicles.php happened
					// to already match this request against.
					$area_km_rate = self::get_operation_area_discounted_km_rate(
						$post_id,
						$pickup_coords_hint ?: ($search_context['start_coords'] ?? null),
						$dropoff_coords_hint ?: ($search_context['end_coords'] ?? null)
					);
					if ($area_km_rate > 0 && ($km_price <= 0 || $area_km_rate < $km_price)) {
						$km_price = $area_km_rate;
					}

					$price = $hour_price * ((float) $duration / 3600) + $km_price * self::distance_in_unit($distance);
				} elseif ($price_based == 'distance' && $original_price_based == 'dynamic') {
					$km_price = (float) MP_Global_Function::get_post_info($post_id, 'mptbm_km_price');
					// Per-area discounted per-km rate (see get_operation_area_discounted_km_rate()) -
					// only ever lowers the rate actually used, never raises it.
					$area_km_rate = self::get_operation_area_discounted_km_rate(
						$post_id,
						$pickup_coords_hint ?: ($search_context['start_coords'] ?? null),
						$dropoff_coords_hint ?: ($search_context['end_coords'] ?? null)
					);
					if ($area_km_rate > 0 && ($km_price <= 0 || $area_km_rate < $km_price)) {
						$km_price = $area_km_rate;
					}
					$price = $km_price * self::distance_in_unit($distance);
				} elseif ($price_based == 'duration' && ($original_price_based == 'fixed_hourly' || $original_price_based == 'dynamic')) {
					$hour_price = (float) MP_Global_Function::get_post_info($post_id, 'mptbm_hour_price');
					$price = $hour_price * ((float) $duration / 3600);
				} elseif ($price_based == 'distance_duration' && $original_price_based == 'dynamic') {
					$hour_price = (float) MP_Global_Function::get_post_info($post_id, 'mptbm_hour_price');
					$km_price = (float) MP_Global_Function::get_post_info($post_id, 'mptbm_km_price');
					$area_km_rate = self::get_operation_area_discounted_km_rate(
						$post_id,
						$pickup_coords_hint ?: ($search_context['start_coords'] ?? null),
						$dropoff_coords_hint ?: ($search_context['end_coords'] ?? null)
					);
					if ($area_km_rate > 0 && ($km_price <= 0 || $area_km_rate < $km_price)) {
						$km_price = $area_km_rate;
					}
					$price = $hour_price * ((float) $duration / 3600) + $km_price * self::distance_in_unit($distance);
				} elseif (($price_based == 'inclusive' || $price_based == 'fixed_hourly') && $original_price_based == 'fixed_hourly') {
					$hour_price = (float) MP_Global_Function::get_post_info($post_id, 'mptbm_hour_price');
					$price = $hour_price * (float) $fixed_time;
				} elseif ($price_based == 'distance' && $original_price_based == 'fixed_hourly') {
					$km_price = (float) MP_Global_Function::get_post_info($post_id, 'mptbm_km_price');
					$price = $km_price * self::distance_in_unit($distance);
				} elseif (($price_based == 'inclusive' || $price_based == 'fixed_daily') && $original_price_based == 'fixed_daily') {
					// $fixed_time carries the customer-selected day count for this mode
					// (reuses the same "fixed_time" wire format as fixed_hourly's hour count).
					$day_price = (float) MP_Global_Function::get_post_info($post_id, 'mptbm_day_price');
					$price = $day_price * (float) $fixed_time;
				} elseif ($price_based == 'distance' && $original_price_based == 'fixed_daily') {
					$km_price = (float) MP_Global_Function::get_post_info($post_id, 'mptbm_km_price');
					$price = $km_price * self::distance_in_unit($distance);
				} elseif (($price_based == 'inclusive' || $price_based == 'fixed_distance' || $price_based == 'fixed_map') && ($original_price_based == 'fixed_distance' || $original_price_based == 'fixed_map')) {
					$found_zone_price = false;

					// Prefer coordinates handed straight from the current request
					// ($pickup_coords_hint/$dropoff_coords_hint, populated by the caller from
					// $_POST) over the session-stored search context: the session isn't
					// guaranteed to be readable on every host/cache setup, and when it silently
					// comes back empty here, Location-to-Location/Area-to-Location matching
					// below gets skipped entirely and pricing falls straight through to the
					// flat "Fixed with map price" or distance+duration fallback further down -
					// even though the searched route does have a matching row.
					$effective_start_coords = $pickup_coords_hint ?: ($search_context['start_coords'] ?? null);
					$effective_end_coords = $dropoff_coords_hint ?: ($search_context['end_coords'] ?? null);

					$override_price = self::fixed_map_override_price($post_id, $effective_start_coords, $effective_end_coords);
					if (null !== $override_price) {
						$price = $override_price;
						$found_zone_price = true;
						self::$fixed_route_matches[(int) $post_id] = true;
						if ($two_way > 1) {
							// The way back is its own override row (e.g. Heathrow -> Bath).
							$return_leg_price = self::fixed_map_override_price($post_id, $effective_end_coords, $effective_start_coords);
						}
					}


					if (!$found_zone_price) {

                        $area_based_pricing = get_post_meta( $post_id, 'mptbm_operation_area_pricing', array() );

						$match_type = isset($_SESSION['mptbm_fixed_distance_match_' . $post_id]) ? $_SESSION['mptbm_fixed_distance_match_' . $post_id] : 'partial';

                        $match_operation_area_id = isset($_SESSION['mptbm_operation_area_match_' . $post_id]) ? $_SESSION['mptbm_operation_area_match_' . $post_id] : '';


                        $area_price_data = [];
                        if( $match_operation_area_id && is_array( $area_based_pricing ) && !empty( $area_based_pricing[0] ) ){
                            $area_post_id = 'post_'.$match_operation_area_id;
                            $area_price_data = isset( $area_based_pricing[0][$area_post_id] ) ? $area_based_pricing[0][$area_post_id] : [];
                        }


                        $km_price = (float) MP_Global_Function::get_post_info($post_id, 'mptbm_km_price');
						$fixed_map_price = MP_Global_Function::get_post_info($post_id, 'mptbm_fixed_map_price');
                        $hour_price = (float) MP_Global_Function::get_post_info($post_id, 'mptbm_hour_price');

                        if( is_array( $area_price_data ) && !empty( $area_price_data ) ){
                            if(isset( $area_price_data['fixed'] ) &&  $area_price_data['fixed'] > 0){
                                $fixed_map_price = $area_price_data['fixed'];
                            }

                            if(isset( $area_price_data['per_km'] ) &&  $area_price_data['per_km'] > 0){
                                $km_price = $area_price_data['per_km'];
                            }

                            if(isset( $area_price_data['per_hour'] ) &&  $area_price_data['per_hour'] > 0){
                                $hour_price = $area_price_data['per_hour'];
                            }

                        }

						if ($match_type === 'full' && (float)$fixed_map_price > 0) {
							$price = (float) $fixed_map_price;
						} else {
							// Fallback to Distance + Duration
							$price = ($hour_price * ((float) $duration / 3600)) + ($km_price * self::distance_in_unit($distance));
						}
					}
				}
				elseif (($price_based == 'inclusive' || $price_based == 'fixed_zone' || $price_based == 'fixed_zone_dropoff') && ($original_price_based == 'fixed_zone' || $original_price_based == 'fixed_zone_dropoff')) {
					$fixed_zone_prices = MP_Global_Function::get_post_info($post_id, 'mptbm_fixed_zone_price_info', []);

					if (!empty($fixed_zone_prices) && is_array($fixed_zone_prices)) {
						// Use original_price_based to determine the mode (pickup vs dropoff)
						$mode = $original_price_based ?: $price_based;

						foreach ($fixed_zone_prices as $index => $fixed_zone_price) {
							$start_location = $fixed_zone_price['start_location'] ?? '';
							$end_location = $fixed_zone_price['end_location'] ?? '';

							if ($mode === 'fixed_zone_dropoff') {
								// For dropoff: destination_place must match end_location exactly
								if ($destination_place !== $end_location) {
									continue;
								}
								// Check if start (pickup) is in the zone using geo-fence
								// In dropoff mode, end_coords parameter contains the searched pickup coordinates
								if (!empty($end_coords)) {
									$is_in_zone = self::is_point_in_fixed_zone($start_location, $end_coords);
									if ($is_in_zone) {
										$price = (float) ($fixed_zone_price['price'] ?? 0);
										break;
									}
								}
							} else {
								// For pickup (fixed_zone): start_place must match start_location exactly
								if ($start_place !== $start_location) {
									continue;
								}
								// Check if destination is in the end zone using geo-fence
								if (!empty($end_coords)) {
									$is_in_zone = self::is_point_in_fixed_zone($end_location, $end_coords);
									if ($is_in_zone) {
										$price = (float) ($fixed_zone_price['price'] ?? 0);
										break;
									}
								} else {
									if ($destination_place === $end_location) {
										$price = (float) ($fixed_zone_price['price'] ?? 0);
										break;
									}
								}
							}
						}
					}
				}
				elseif ((trim($price_based) == 'inclusive' || trim($price_based) == 'manual') && trim($original_price_based) == 'manual'
					&& (trim($price_based) == 'manual' || self::inclusive_manual_enabled($post_id))) {
					$manual_prices = MP_Global_Function::get_post_info($post_id, 'mptbm_manual_price_info', []);
					$term_prices = MP_Global_Function::get_post_info($post_id, 'mptbm_terms_price_info', []);
					$manual_prices = array_merge($manual_prices, $term_prices);

					$manual_route_found = false;
					if (sizeof($manual_prices) > 0) {
						foreach ($manual_prices as $manual_price) {
							$start_location = array_key_exists('start_location', $manual_price) ? $manual_price['start_location'] : '';
							$end_location = array_key_exists('end_location', $manual_price) ? $manual_price['end_location'] : '';
							if ($start_place == $start_location && $destination_place == $end_location) {
								$price = (float) ($manual_price['price'] ?? 0);
								$manual_route_found = true;
							}
							// The way back of a return trip is the reverse route row, when one is set.
							if ($two_way > 1 && $start_place == $end_location && $destination_place == $start_location) {
								$return_leg_price = (float) ($manual_price['price'] ?? 0);
							}
						}
					}
					if (!$manual_route_found) {
						// No outward route: never price a trip from its way back alone.
						$return_leg_price = null;
					}
				}
				elseif (trim($price_based) == 'fixed_route') {
					// A predefined named route (e.g. "Paris City Tour"): the
					// customer just picks it by name from a dropdown, so the
					// selected route name arrives the same way a plain start
					// location would - matched here against this vehicle's own
					// price for that route (mptbm_assigned_routes), with no live
					// distance/duration calculation. The route's name/waypoints
					// themselves live once on the global mptbm_routes CPT post.
					$assigned_route = self::match_fixed_route($post_id, $start_place);
					if (null === $assigned_route) {
						// No route of this vehicle has that name (wrong capitalisation, a
						// made-up or unpublished route). Pricing it at 0 plus the base fare
						// would sell the trip for the base fare alone; false means "not
						// bookable" to every booking path (validate_transport_price()).
						session_write_close();
						return false;
					}
					$price = (float) ($assigned_route['price'] ?? 0);
				}
				else {
					// No fare formula exists for this vehicle model under this search mode (e.g. a
					// manual-route vehicle under a daily search). Pricing it at 0 plus base fares
					// would let it be booked for nothing; false means "not bookable in this mode".
					session_write_close();
					return false;
				}

				// A reverse route row without a price never makes the way back free: charge the
				// outward leg twice as before.
				if (null !== $return_leg_price && ($two_way <= 1 || $return_leg_price <= 0)) {
					$return_leg_price = null;
				}

				if ($initial_price > 0) {
					$price += $initial_price;
					if (null !== $return_leg_price) {
						$return_leg_price += $initial_price;
					}
				}

				if (null !== $return_leg_price) {
					// Return trip on a directional fixed route: each leg is its own route price, each
					// with its own floor (Minimum Price out, Return Minimum Price back - or Minimum
					// Price when no return minimum is set).
					if ($min_price > 0 && $min_price > $price) {
						$price = $min_price;
					}
					$return_floor = (is_numeric($return_min_price) && (float) $return_min_price > 0) ? (float) $return_min_price : $min_price;
					if ($return_floor > 0 && $return_floor > $return_leg_price) {
						$return_leg_price = $return_floor;
					}
					$price += $return_leg_price;
				}
				// Only apply minimum price if we're not in a fixed_hourly to distance conversion
				elseif ($min_price > 0 && $min_price > $price && !($original_price_based == 'fixed_hourly' && $price_based == 'distance')) {
					$price = $min_price;

					if ($return_min_price > 0 && $two_way > 1) {
						$price = $price + $return_min_price;
					} elseif ($return_min_price == '' && $two_way > 1) {
						$price = $price * 2;
					}
				} elseif ($two_way > 1) {
					$price = $price * 2;
				}

				if ($waiting_time > 0) {
					$price += $waiting_price;
				}

				if ($two_way > 1) {
					$return_discount = MP_Global_Function::get_post_info($post_id, 'mptbm_return_discount', 0);

					if (is_string($return_discount) && strpos($return_discount, '%') !== false) {
						$percentage = floatval(rtrim($return_discount, '%'));
						$discount_amounts = ($percentage / 100) * $price;
						$price -= $discount_amounts;
					} elseif (is_numeric($return_discount)) {
						$price -= (float)$return_discount;
					}
				}
			}

			// Now apply datewise discount if addon is active
			if (class_exists('MPTBM_Datewise_Discount_Addon')) {
				$selected_start_date = $search_context['start_date'] ?? '';
				$selected_start_time = $search_context['start_time'] ?? '';
				$datetime_discount_applied = false;
				$day_discount_applied = false;
				$date_range_matched = false;
				$original_price = $price;

				// Get toggle states for both discount types
				$datetime_discount_enabled = get_post_meta($post_id, 'mptbm_datetime_discount_enabled', true);
				$day_discount_enabled = get_post_meta($post_id, 'mptbm_day_discount_enabled', true);

				if (strpos($selected_start_time, ':') !== false) {
					// Already formatted as H:i (or H:i:s) by the search form's data-time attribute; keep the real minutes.
					$time_parts = explode(':', $selected_start_time);
					$selected_start_time = sprintf('%02d:%02d', (int) $time_parts[0], (int) ($time_parts[1] ?? 0));
				} elseif (strpos($selected_start_time, '.') !== false) {
					$selected_start_time = sprintf('%02d:%02d', floor($selected_start_time), ($selected_start_time - floor($selected_start_time)) * 60);
				} else {
					$selected_start_time = sprintf('%02d:00', $selected_start_time);
				}

				// Apply Date and Time Wise Discount if enabled
				if ($datetime_discount_enabled === 'on') {
					$discounts = MP_Global_Function::get_post_info($post_id, 'mptbm_discounts', []);
					if (!empty($discounts)) {
						foreach ($discounts as $discount) {
							$start_date = isset($discount['start_date']) ? date('Y-m-d', strtotime($discount['start_date'])) : '';
							$end_date = isset($discount['end_date']) ? date('Y-m-d', strtotime($discount['end_date'])) : '';
							$time_slots = isset($discount['time_slots']) ? $discount['time_slots'] : [];

							if (strtotime($selected_start_date) >= strtotime($start_date) &&
								strtotime($selected_start_date) <= strtotime($end_date)) {

								$date_range_matched = true;

								$time_slot_matched = false;
								foreach ($time_slots as $slot) {
									$start_time = isset($slot['start_time']) ? sanitize_text_field($slot['start_time']) : '';
									$end_time = isset($slot['end_time']) ? sanitize_text_field($slot['end_time']) : '';

									if (strpos($start_time, '.') !== false) {
										$start_time = sprintf('%02d:%02d', floor($start_time), ($start_time - floor($start_time)) * 60);
									}
									if (strpos($end_time, '.') !== false) {
										$end_time = sprintf('%02d:%02d', floor($end_time), ($end_time - floor($end_time)) * 60);
									}

									if (strtotime($start_time) > strtotime($end_time)) {
										if (strtotime($selected_start_time) >= strtotime($start_time) ||
											strtotime($selected_start_time) <= strtotime($end_time)) {

											$percentage = floatval(rtrim($slot['percentage'], '%'));
											$type = isset($slot['type']) ? $slot['type'] : 'increase';

											$discount_amount = ($percentage / 100) * $original_price;

											if ($type === 'decrease') {
												$price -= abs($discount_amount);
											} else {
												$price += $discount_amount;
											}
											$datetime_discount_applied = true;
											$time_slot_matched = true;
										}
									} else {
										if (strtotime($selected_start_time) >= strtotime($start_time) &&
											strtotime($selected_start_time) <= strtotime($end_time)) {

											$percentage = floatval(rtrim($slot['percentage'], '%'));
											$type = isset($slot['type']) ? $slot['type'] : 'increase';

											$discount_amount = ($percentage / 100) * $original_price;

											if ($type === 'decrease') {
												$price -= abs($discount_amount);
											} else {
												$price += $discount_amount;
											}
											$datetime_discount_applied = true;
											$time_slot_matched = true;
										}
									}
								}

								if (!empty($time_slots) && !$time_slot_matched) {
									continue;
								}
							}
						}
					}
				}

				// Apply Day-based discount if enabled and no date-range discount was applied
				// Check if addon is handling both date-time and day-based discounts
				$skip_day_discount = apply_filters('mptbm_skip_day_discount_when_both_enabled', false, $post_id);

				if ($day_discount_enabled === 'on' && !empty($selected_start_date) && !$date_range_matched && !$skip_day_discount) {
					$day_of_week = strtolower(date('l', strtotime($selected_start_date)));

					// Get day-based discounts
					$day_discounts = get_post_meta($post_id, 'mptbm_day_discounts', true);
					if (is_array($day_discounts) && isset($day_discounts[$day_of_week]) &&
						$day_discounts[$day_of_week]['status'] === 'active') {

						$day_data = $day_discounts[$day_of_week];
						$amount = floatval($day_data['amount']);

						if ($amount > 0) {
							if ($day_data['amount_type'] === 'percentage') {
								$discount_amount = ($amount / 100) * $original_price;
							} else {
								$discount_amount = $amount;
							}

							if ($day_data['type'] === 'decrease') {
								$price -= $discount_amount;
							} else {
								$price += $discount_amount;
							}
							$day_discount_applied = true;
						}
					}
				}

				// Weather and Traffic pricing is now handled by the filter below to avoid double application
			}

            if( !empty( $operation_area_type ) && $operation_area_type === 'geo-fence-operation-area-type' ){
                $geo_fence_matches = isset($_SESSION['geo_fence_matches_' . $post_id]) && is_array($_SESSION['geo_fence_matches_' . $post_id])
                    ? $_SESSION['geo_fence_matches_' . $post_id]
                    : array();
                $custom_uplift_price = apply_filters('mptbm_apply_geo_fence_uplift_price', null, (float) $price, $post_id, $geo_fence_matches, $search_context);
                if (null !== $custom_uplift_price) {
                    $price = (float) $custom_uplift_price;
                } elseif (isset($_SESSION['geo_fence_post_' . $post_id])) {
                    $session_data = $_SESSION['geo_fence_post_' . $post_id];
                    if (isset($session_data[0])) {
                        if (isset($session_data[1]) && $session_data[1] == 'geo-fence-fixed-price') {
                            $price += (float) $session_data[0];
                        } else {
                            $price += ((float) $session_data[0] / 100) * $price;
                        }
                    }
                }
            }


			session_write_close();

			// Apply filters for dynamic pricing (weather, traffic, etc.) if addons are available
			if (has_filter('mptbm_calculate_price')) {
				$extra_data = array();

				// Try to get coordinates from various sources for weather/traffic pricing
				$pickup_lat = $search_context['start_coords']['latitude'] ?? null;
				$pickup_lng = $search_context['start_coords']['longitude'] ?? null;
				$drop_lat = $search_context['end_coords']['latitude'] ?? null;
				$drop_lng = $search_context['end_coords']['longitude'] ?? null;

				// Fallback to session data
				if (empty($pickup_lat) || empty($pickup_lng)) {
					$pickup_lat = isset($_SESSION['pickup_lat']) ? $_SESSION['pickup_lat'] : '';
					$pickup_lng = isset($_SESSION['pickup_lng']) ? $_SESSION['pickup_lng'] : '';
				}
				if (empty($drop_lat) || empty($drop_lng)) {
					$drop_lat = isset($_SESSION['drop_lat']) ? $_SESSION['drop_lat'] : '';
					$drop_lng = isset($_SESSION['drop_lng']) ? $_SESSION['drop_lng'] : '';
				}

				// Final fallback to POST data (for AJAX requests)
				if (empty($pickup_lat) || empty($pickup_lng)) {
					$pickup_lat = isset($_POST['origin_lat']) ? $_POST['origin_lat'] : (isset($_POST['pickup_lat']) ? $_POST['pickup_lat'] : '');
					$pickup_lng = isset($_POST['origin_lng']) ? $_POST['origin_lng'] : (isset($_POST['pickup_lng']) ? $_POST['pickup_lng'] : '');
				}
				if (empty($drop_lat) || empty($drop_lng)) {
					$drop_lat = isset($_POST['dest_lat']) ? $_POST['dest_lat'] : (isset($_POST['drop_lat']) ? $_POST['drop_lat'] : '');
					$drop_lng = isset($_POST['dest_lng']) ? $_POST['dest_lng'] : (isset($_POST['drop_lng']) ? $_POST['drop_lng'] : '');
				}

				if (!empty($pickup_lat) && !empty($pickup_lng)) {
					$extra_data['origin_lat'] = floatval($pickup_lat);
					$extra_data['origin_lng'] = floatval($pickup_lng);
				}
				if (!empty($drop_lat) && !empty($drop_lng)) {
					$extra_data['dest_lat'] = floatval($drop_lat);
					$extra_data['dest_lng'] = floatval($drop_lng);
				}

				$selected_start_date = $search_context['start_date'] ?? '';
				$selected_start_time = $search_context['start_time'] ?? '';

				$price = apply_filters('mptbm_calculate_price', $price, $post_id, $selected_start_date, $selected_start_time, $extra_data);
			}

			// Per-area minimum fare (see get_operation_area_minimum_price()) -
			// applied last, after every other pricing branch/filter above, so it
			// floors the actual final price rather than an intermediate one.
			$area_min_price = self::get_operation_area_minimum_price(
				$post_id,
				$pickup_coords_hint ?: ($search_context['start_coords'] ?? null),
				$dropoff_coords_hint ?: ($search_context['end_coords'] ?? null)
			);
			if ($area_min_price > 0 && $area_min_price > $price) {
				$price = $area_min_price;
			}

			return (float) $price;

		}

		/**
		 * Every extra service a transportation offers, as name => price rows.
		 *
		 * Resolves the same way the booking form does: services can live on the vehicle
		 * itself or on a shared service post referenced by mptbm_extra_services_id, and
		 * an empty array is returned when the vehicle has them switched off.
		 *
		 * @return array<int,array{service_name:string,service_price:float}>
		 */
		public static function get_available_extra_services($post_id): array
		{
			$display_extra_services = MP_Global_Function::get_post_info($post_id, 'display_mptbm_extra_services', 'on');
			if ($display_extra_services != 'on') {
				return [];
			}
			$service_id = MP_Global_Function::get_post_info($post_id, 'mptbm_extra_services_id', $post_id);
			$extra_services = MP_Global_Function::get_post_info($service_id, 'mptbm_extra_service_infos', []);
			if (!is_array($extra_services)) {
				return [];
			}
			$services = [];
			foreach ($extra_services as $service) {
				$name = array_key_exists('service_name', $service) ? $service['service_name'] : '';
				if ($name === '') {
					continue;
				}
				$services[] = [
					'service_name'  => $name,
					'service_price' => (float) (array_key_exists('service_price', $service) ? $service['service_price'] : 0),
				];
			}
			return $services;
		}
		public static function get_extra_service_price_by_name($post_id, $service_name)
		{
			foreach (self::get_available_extra_services($post_id) as $service) {
				if ($service['service_name'] == $service_name) {
					return $service['service_price'];
				}
			}
			return 0;
		}

		/**
		 * Short "starting price" headline for a vehicle card (e.g. taxi list/
		 * grid views) - same admin-filled Price Settings meta and per-mode
		 * logic as the single vehicle page's price card, condensed to just the
		 * headline + unit (no route table, no notes). Only fields that are
		 * actually set are shown; an unconfigured price model returns empty
		 * strings rather than a fabricated number.
		 *
		 * @return array{headline:string,unit:string}
		 */
		public static function get_price_headline_info($post_id): array
		{
			$price_based          = MP_Global_Function::get_post_info($post_id, 'mptbm_price_based', 'distance');
			$price_display_type   = MP_Global_Function::get_post_info($post_id, 'mptbm_price_display_type', 'normal');
			$custom_price_message = trim((string) MP_Global_Function::get_post_info($post_id, 'mptbm_custom_price_message', ''));

			$km_price   = MP_Global_Function::get_post_info($post_id, 'mptbm_km_price', '');
			$hour_price = MP_Global_Function::get_post_info($post_id, 'mptbm_hour_price', '');

			$headline = '';
			$unit     = '';

			switch ($price_based) {
				case 'distance':
					if ('' !== $km_price) {
						$headline = MP_Global_Function::format_price($km_price);
						$unit     = esc_html__('per km', 'ecab-taxi-booking-manager');
					}
					break;
				case 'duration':
				case 'fixed_hourly':
					if ('' !== $hour_price) {
						$headline = MP_Global_Function::format_price($hour_price);
						$unit     = esc_html__('per hour', 'ecab-taxi-booking-manager');
					}
					break;
				case 'distance_duration':
					if ('' !== $km_price) {
						$headline = MP_Global_Function::format_price($km_price);
						$unit     = esc_html__('per km', 'ecab-taxi-booking-manager');
					}
					break;
				case 'inclusive':
					if ('' !== $km_price) {
						$headline = MP_Global_Function::format_price($km_price);
						$unit     = esc_html__('per km', 'ecab-taxi-booking-manager');
					} elseif ('' !== $hour_price) {
						$headline = MP_Global_Function::format_price($hour_price);
						$unit     = esc_html__('per hour', 'ecab-taxi-booking-manager');
					}
					break;
				case 'fixed_distance':
					$fixed_map_price = MP_Global_Function::get_post_info($post_id, 'mptbm_fixed_map_price', '');
					if ('' !== $fixed_map_price) {
						$headline = MP_Global_Function::format_price($fixed_map_price);
						$unit     = esc_html__('fixed fare', 'ecab-taxi-booking-manager');
					}
					break;
				case 'manual':
				case 'fixed_zone':
					// Only the route table belonging to this vehicle's *currently
					// active* pricing model - a vehicle previously switched away
					// from manual/fixed zone can still have old rows sitting in
					// the other meta, and reading both would risk resurrecting a
					// stale fare.
					if ('manual' === $price_based) {
						$rows = array_merge(
							(array) MP_Global_Function::get_post_info($post_id, 'mptbm_manual_price_info', array()),
							(array) MP_Global_Function::get_post_info($post_id, 'mptbm_terms_price_info', array())
						);
					} else {
						$rows = (array) MP_Global_Function::get_post_info($post_id, 'mptbm_fixed_zone_price_info', array());
					}
					$lowest = null;
					foreach ($rows as $row) {
						if (isset($row['price']) && '' !== $row['price']) {
							$row_price = (float) $row['price'];
							$lowest    = (null === $lowest) ? $row_price : min($lowest, $row_price);
						}
					}
					if (null !== $lowest) {
						$headline = MP_Global_Function::format_price($lowest);
						$unit     = esc_html__('starting fare', 'ecab-taxi-booking-manager');
					}
					break;
			}

			if ('zero' === $price_display_type) {
				$headline = MP_Global_Function::format_price(0);
				$unit     = '';
			} elseif ('custom_message' === $price_display_type && '' !== $custom_price_message) {
				$headline = esc_html($custom_price_message);
				$unit     = '';
			}

			return array('headline' => $headline, 'unit' => $unit);
		}

		/**
		 * A stoppage's duration is stored as a plain number of minutes
		 * (mptbm_stoppage_duration) - this turns 90 into "1 h 30 min", 120 into
		 * "2 h", and 45 into "45 min" for every place it's displayed.
		 */
		public static function format_duration_minutes($minutes): string
		{
			$minutes = absint($minutes);
			if ($minutes <= 0) {
				return '';
			}
			$hours = intdiv($minutes, 60);
			$remaining_minutes = $minutes % 60;

			if ($hours > 0 && $remaining_minutes > 0) {
				return sprintf('%d h %d min', $hours, $remaining_minutes);
			}
			if ($hours > 0) {
				return sprintf('%d h', $hours);
			}
			return sprintf('%d min', $remaining_minutes);
		}

		/**
		 * Every stoppage a vehicle offers, resolved server-side from its own
		 * assignment (mptbm_stoppage_ids) - never from anything the client posts.
		 * Empty when the vehicle has stoppages switched off or none assigned.
		 *
		 * @return array<int,array{id:int,name:string,description:string,duration:string,price:float,image_url:string,badge:string,gallery:array<int,string>}>
		 */
		public static function get_available_stoppages($post_id): array
		{
			$display = MP_Global_Function::get_post_info($post_id, 'display_mptbm_stoppages', 'off');
			if ($display !== 'on') {
				return [];
			}
			$ids = get_post_meta($post_id, 'mptbm_stoppage_ids', true);
			$ids = is_array($ids) ? array_map('absint', $ids) : [];
			if (empty($ids)) {
				return [];
			}

			$stoppages = [];
			foreach ($ids as $id) {
				$post = get_post($id);
				if (!$post || $post->post_type !== 'mptbm_stoppages' || $post->post_status !== 'publish') {
					continue;
				}
				$image_id = (int) get_post_meta($id, 'mptbm_stoppage_image', true);
				$price = get_post_meta($id, 'mptbm_stoppage_price', true);
				$gallery_ids = get_post_meta($id, 'mptbm_stoppage_gallery', true);
				$gallery_ids = is_array($gallery_ids) ? array_map('absint', $gallery_ids) : [];
				$gallery = array_values(array_filter(array_map(function ($gallery_id) {
					return (string) wp_get_attachment_image_url($gallery_id, 'medium');
				}, $gallery_ids)));
				$stoppages[] = [
					'id'          => (int) $id,
					'name'        => $post->post_title,
					'description' => (string) get_post_meta($id, 'mptbm_stoppage_description', true),
					'duration'    => self::format_duration_minutes(get_post_meta($id, 'mptbm_stoppage_duration', true)),
					'price'       => ($price !== '' && $price !== false) ? (float) $price : 0.0,
					'image_url'   => $image_id ? (string) wp_get_attachment_image_url($image_id, 'medium') : '',
					'badge'       => (string) get_post_meta($id, 'mptbm_stoppage_badge', true),
					'gallery'     => $gallery,
				];
			}
			return $stoppages;
		}

		/**
		 * Check if coordinates fall within a fixed_zone end location (operation area polygon or location term radius)
		 * 
		 * @param string $end_location The end_location from fixed_zone config (post_XX or term_XX)
		 * @param array $end_coords Array with 'latitude' and 'longitude' keys
		 * @return bool True if coordinates are within the zone
		 */
		public static function is_point_in_fixed_zone($end_location, $end_coords) {
			if (empty($end_location) || empty($end_coords)) {
				return false;
			}
			
			// Normalize coordinates format
			$lat = isset($end_coords['latitude']) ? floatval($end_coords['latitude']) : (isset($end_coords['lat']) ? floatval($end_coords['lat']) : 0);
			$lng = isset($end_coords['longitude']) ? floatval($end_coords['longitude']) : (isset($end_coords['lng']) ? floatval($end_coords['lng']) : 0);
			
			if ($lat == 0 && $lng == 0) {
				return false;
			}
			
			// Check if end_location is an operation area (post_XX)
			if (strpos($end_location, 'post_') === 0) {
				$area_id = absint(str_replace('post_', '', $end_location));
				$operation_area_type = get_post_meta($area_id, 'mptbm-operation-type', true);
				
				// Get polygon coordinates
				$coord_key = 'mptbm-coordinates-three';
				if ($operation_area_type === 'geo-matched-operation-area-type') {
					$coord_key = 'mptbm-coordinates-four';
				} elseif ($operation_area_type === 'geo-fence-operation-area-type') {
					$coord_key = 'mptbm-coordinates-one';
				}
				
				$flat_coords = get_post_meta($area_id, $coord_key, true);
				
				if (!is_array($flat_coords) || count($flat_coords) < 6) {
					return false;
				}
				
				// Convert flat array to polygon format
				$polygon = [];
				for ($i = 0; $i < count($flat_coords); $i += 2) {
					$polygon[] = [
						'latitude' => floatval($flat_coords[$i]),
						'longitude' => floatval($flat_coords[$i + 1])
					];
				}
				
				// Point in polygon check
				return self::point_in_polygon($lat, $lng, $polygon);
			}
			// Check if end_location is a location term (term_XX)
			elseif (strpos($end_location, 'term_') === 0) {
				$term_id = absint(str_replace('term_', '', $end_location));
				$geo_location = get_term_meta($term_id, 'mptbm_geo_location', true);
				
				if (empty($geo_location)) {
					return false;
				}
				
				// Parse term geo location (format: "lat,lng")
				$term_coords = explode(',', $geo_location);
				if (count($term_coords) !== 2) {
					return false;
				}
				
				$term_lat = floatval(trim($term_coords[0]));
				$term_lng = floatval(trim($term_coords[1]));
				
				// Calculate distance between points (in km)
				$distance = self::haversine_distance($lat, $lng, $term_lat, $term_lng);

				// Consider within 1km radius as "within zone" for location terms
				$radius_km = 1;
				return $distance <= $radius_km;
			}
			
			return false;
		}

		/**
		 * Optional site-wide gate: restrict online booking to a drawn service
		 * area (e.g. a ring road) plus a short list of named exception points
		 * (e.g. airports) that are bookable to/from the area but never to each
		 * other. Off by default (Settings > General Settings) and a no-op for
		 * every existing site unless an admin explicitly configures it - reuses
		 * is_point_in_fixed_zone()/get_search_context() rather than adding any
		 * new geometry code, and only trims the already-computed result list
		 * (mptbm_search_result_items), so it never touches get_price(),
		 * location_exit(), or the vehicle query itself.
		 */
		public static function apply_service_area_restriction($items) {
			$enabled = MP_Global_Function::get_settings('mptbm_general_settings', 'mptbm_service_area_restriction', 'disable');
			if ($enabled !== 'enable') {
				return $items;
			}

			$area_ids = (array) MP_Global_Function::get_settings('mptbm_general_settings', 'mptbm_service_area_operation_area', array());
			$area_ids = array_filter(array_map('absint', array_keys($area_ids)));
			if (empty($area_ids)) {
				// Not configured yet - fail open rather than blocking every search.
				return $items;
			}

			// Read straight off this same request's POST rather than the
			// session context: set_search_context() closes the session
			// (session_write_close()) right after writing it, and by the time
			// this filter runs, choose_vehicles.php has already echoed markup
			// - so get_search_context()'s own session_start() sees
			// headers_sent() and quietly skips, leaving the context empty.
			// Whether that skip actually happens depends on the host's output
			// buffering config, which is why this worked on some sites and
			// silently failed open (no blocking at all) on others. The
			// coordinates are already sitting in $_POST for this exact
			// request, so there's no need to round-trip them through the
			// session at all.
			$start_coords = self::normalize_coordinates($_POST['start_place_coordinates'] ?? '');
			$end_coords = self::normalize_coordinates($_POST['end_place_coordinates'] ?? '');
			if (empty($start_coords) || empty($end_coords)) {
				// Fallback for any caller that reaches this filter outside the
				// normal AJAX search POST (e.g. a redirect flow re-rendering
				// the last search from session).
				$context = self::get_search_context();
				$start_coords = $start_coords ?: (isset($context['start_coords']) ? $context['start_coords'] : array());
				$end_coords = $end_coords ?: (isset($context['end_coords']) ? $context['end_coords'] : array());
			}
			if (empty($start_coords) || empty($end_coords)) {
				// No verified coordinates for this search (e.g. manual/fixed_zone
				// modes, which already have their own location_exit() gate) -
				// nothing to evaluate, so don't block.
				return $items;
			}

			// "In the service area" means inside ANY of the checked areas, not
			// all of them - e.g. two separate cities served independently.
			$start_in_area = false;
			$end_in_area = false;
			foreach ($area_ids as $area_id) {
				$area_location = 'post_' . $area_id;
				if (!$start_in_area) {
					$start_in_area = self::is_point_in_fixed_zone($area_location, $start_coords);
				}
				if (!$end_in_area) {
					$end_in_area = self::is_point_in_fixed_zone($area_location, $end_coords);
				}
			}

			$exception_terms = (array) MP_Global_Function::get_settings('mptbm_general_settings', 'mptbm_service_area_exception_locations', array());
			$start_is_exception = false;
			$end_is_exception = false;
			foreach (array_keys($exception_terms) as $term_id) {
				$term_id = absint($term_id);
				if (!$term_id) {
					continue;
				}
				$term_location = 'term_' . $term_id;
				if (!$start_is_exception) {
					$start_is_exception = self::is_point_in_fixed_zone($term_location, $start_coords);
				}
				if (!$end_is_exception) {
					$end_is_exception = self::is_point_in_fixed_zone($term_location, $end_coords);
				}
			}

			$start_allowed = $start_in_area || $start_is_exception;
			$end_allowed = $end_in_area || $end_is_exception;

			// A location marked as an exception is treated as an exception
			// unconditionally - whether or not it also happens to fall inside
			// the drawn service area - so two exception-marked locations are
			// always blocked from being paired together. Admins should only
			// mark genuinely special/outside-the-area locations as exceptions;
			// marking an ordinary inside-area location this way will block its
			// routes to other exception locations even though both are inside.
			$both_exceptions = $start_is_exception && $end_is_exception;

			if (!$start_allowed || !$end_allowed || $both_exceptions) {
				return array();
			}

			return $items;
		}

		/**
		 * Per-request cache of Operation Areas that have a Minimum Price
		 * configured - populated once per get_operation_area_minimum_price()
		 * call chain (a search prices several vehicles, one query is enough).
		 */
		private static $operation_area_min_price_zones = null;

		/**
		 * Optional per-area minimum fare: when a Single Operation Area has a
		 * "Minimum Price" set (Operation Areas screen), a trip whose pickup or
		 * dropoff falls inside it is floored to at least that price - but only
		 * for a vehicle that has that Operation Area selected (its own
		 * mptbm_selected_operation_areas), the same opt-in every other
		 * area-based pricing feature in this plugin (surcharge, fixed price
		 * override) already requires. It does NOT apply to a vehicle with no
		 * Operation Area selected, or one scoped to a different area - confirmed
		 * with the user after an initial version floored every vehicle
		 * unconditionally, including ones with nothing selected, which
		 * surprised them. A no-op for every existing site unless an admin
		 * explicitly sets this on an Operation Area AND assigns that area to a
		 * vehicle (the meta query below then returns nothing and this function
		 * short-circuits to 0 every time).
		 *
		 * Reuses is_point_in_fixed_zone() (same matching already used for
		 * Fixed Zone pricing and the service-area restriction above) rather
		 * than adding new polygon-matching code.
		 *
		 * @param int        $post_id      The vehicle being priced.
		 * @param array|null $start_coords ['latitude'=>, 'longitude'=>] or ['lat'=>, 'lng'=>]
		 * @param array|null $end_coords   Same shape as $start_coords.
		 * @return float The highest matching area minimum, or 0 if none matched.
		 */
		public static function get_operation_area_minimum_price($post_id, $start_coords, $end_coords) {
			if (empty($start_coords) && empty($end_coords)) {
				return 0;
			}

			$selected_areas = get_post_meta($post_id, 'mptbm_selected_operation_areas', true);
			if (empty($selected_areas) || !is_array($selected_areas)) {
				return 0;
			}

			if (self::$operation_area_min_price_zones === null) {
				self::$operation_area_min_price_zones = get_posts(array(
					'post_type'      => 'mptbm_operate_areas',
					'post_status'    => 'publish',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'meta_query'     => array(
						array(
							'key'     => 'mptbm-operation-area-min-price',
							'value'   => 0,
							'compare' => '>',
							'type'    => 'NUMERIC',
						),
					),
				));
			}

			if (empty(self::$operation_area_min_price_zones)) {
				return 0;
			}

			$matched_min = 0;
			foreach (self::$operation_area_min_price_zones as $area_id) {
				if (!in_array((int) $area_id, array_map('intval', $selected_areas), true)) {
					continue;
				}
				$area_min_price = (float) get_post_meta($area_id, 'mptbm-operation-area-min-price', true);
				if ($area_min_price <= 0 || $area_min_price <= $matched_min) {
					continue;
				}
				$area_location = 'post_' . $area_id;
				$in_area = (!empty($start_coords) && self::is_point_in_fixed_zone($area_location, $start_coords))
					|| (!empty($end_coords) && self::is_point_in_fixed_zone($area_location, $end_coords));
				if ($in_area) {
					$matched_min = $area_min_price;
				}
			}

			return $matched_min;
		}

		/**
		 * Per-request cache of Operation Areas that have a Discounted Per KM
		 * Rate configured - same pattern as $operation_area_min_price_zones
		 * above, populated once per get_operation_area_discounted_km_rate()
		 * call chain.
		 */
		private static $operation_area_discount_km_zones = null;

		/**
		 * Optional per-area discounted per-km rate: when a Single Operation
		 * Area has a "Discounted Per KM Rate" set (Operation Areas screen), a
		 * Dynamic (per-km) trip whose pickup or dropoff falls inside it is
		 * priced at that rate instead of the vehicle's own per-km rate - but
		 * only when it's actually lower, and only for a vehicle that has that
		 * Operation Area selected (its own mptbm_selected_operation_areas),
		 * the same opt-in get_operation_area_minimum_price() above already
		 * uses. It does NOT touch which vehicles are shown for a search -
		 * unlike mptbm_selected_operation_areas' other use in
		 * choose_vehicles.php (the client-side visibility/geo-fence check),
		 * this is applied purely inside get_price() via coordinate math, so a
		 * vehicle stays visible/bookable for every trip exactly as before;
		 * only the price for a matching trip changes. A no-op for every
		 * existing site unless an admin explicitly sets this on an Operation
		 * Area AND assigns that area to a vehicle.
		 *
		 * Reuses is_point_in_fixed_zone(), same as the minimum-price feature.
		 *
		 * @param int        $post_id      The vehicle being priced.
		 * @param array|null $start_coords ['latitude'=>, 'longitude'=>] or ['lat'=>, 'lng'=>]
		 * @param array|null $end_coords   Same shape as $start_coords.
		 * @return float The lowest matching area rate, or 0 if none matched.
		 */
		public static function get_operation_area_discounted_km_rate($post_id, $start_coords, $end_coords) {
			if (empty($start_coords) && empty($end_coords)) {
				return 0;
			}

			$selected_areas = get_post_meta($post_id, 'mptbm_selected_operation_areas', true);
			if (empty($selected_areas) || !is_array($selected_areas)) {
				return 0;
			}

			if (self::$operation_area_discount_km_zones === null) {
				self::$operation_area_discount_km_zones = get_posts(array(
					'post_type'      => 'mptbm_operate_areas',
					'post_status'    => 'publish',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'meta_query'     => array(
						array(
							'key'     => 'mptbm-operation-area-discount-per-km',
							'value'   => 0,
							'compare' => '>',
							'type'    => 'NUMERIC',
						),
					),
				));
			}

			if (empty(self::$operation_area_discount_km_zones)) {
				return 0;
			}

			$matched_rate = 0;
			foreach (self::$operation_area_discount_km_zones as $area_id) {
				if (!in_array((int) $area_id, array_map('intval', $selected_areas), true)) {
					continue;
				}
				$area_rate = (float) get_post_meta($area_id, 'mptbm-operation-area-discount-per-km', true);
				if ($area_rate <= 0 || ($matched_rate > 0 && $area_rate >= $matched_rate)) {
					continue;
				}
				$area_location = 'post_' . $area_id;
				$in_area = (!empty($start_coords) && self::is_point_in_fixed_zone($area_location, $start_coords))
					|| (!empty($end_coords) && self::is_point_in_fixed_zone($area_location, $end_coords));
				if ($in_area) {
					$matched_rate = $area_rate;
				}
			}

			return $matched_rate;
		}

		public static function get_base_price_settings($post_id) {

            $taxi_base_location_pricing = MP_Global_Function::get_post_info( $post_id, 'mptbm_display_taxi_base_location_pricing', 'off' );
            $settings = [
                'location_id'    => '',
                'coords'         => '',
                'price_km'       => 0,
                'price_hour'     => 0,
                'threshold'      => 0,
                'charge_pickup'  => 'no',
                'charge_dropoff' => 'no',
            ];

            if( $taxi_base_location_pricing === 'on' ){
                $location_id = MP_Global_Function::get_post_info($post_id, 'mptbm_base_price_location');
                $coords = '';
                if ($location_id) {
                    $coords = get_term_meta($location_id, 'mptbm_geo_location', true);
                }

                $settings = [
                    'location_id' => $location_id,
                    'coords'      => $coords,
                    'price_km'    => (float)MP_Global_Function::get_post_info($post_id, 'mptbm_base_price_km', 0),
                    'price_hour'  => (float)MP_Global_Function::get_post_info($post_id, 'mptbm_base_price_hour', 0),
                    'threshold'   => (float)MP_Global_Function::get_post_info($post_id, 'mptbm_base_min_threshold', 0),
                    'charge_pickup' => MP_Global_Function::get_post_info($post_id, 'mptbm_charge_base_pickup', 'no'),
                    'charge_dropoff' => MP_Global_Function::get_post_info($post_id, 'mptbm_charge_base_dropoff', 'no'),
                ];
            }

			return $settings;
		}
		
		/**
		 * Point in polygon algorithm (ray casting)
		 */
		private static function point_in_polygon($lat, $lng, $polygon) {
			$inside = false;
			$n = count($polygon);
			
			for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
				$xi = $polygon[$i]['latitude'];
				$yi = $polygon[$i]['longitude'];
				$xj = $polygon[$j]['latitude'];
				$yj = $polygon[$j]['longitude'];
				
				$intersect = (($yi > $lng) != ($yj > $lng)) &&
					($lat < ($xj - $xi) * ($lng - $yi) / ($yj - $yi + 0.0000001) + $xi);
				
				if ($intersect) {
					$inside = !$inside;
				}
			}
			
			return $inside;
		}

		/**
		 * Evaluate a single Intercity (geo-fence) Operation Area against pickup/dropoff coordinates.
		 *
		 * @param int          $operation_area_id       Operation area post ID.
		 * @param array|string $start_place_coordinates Pickup coordinates.
		 * @param array|string $end_place_coordinates   Drop-off coordinates.
		 * @return array{area_id:int,covers_trip:bool,is_surcharge:bool,amount:float,price_type:string}
		 */
		public static function evaluate_geo_fence_area($operation_area_id, $start_place_coordinates, $end_place_coordinates) {
			$area_id = absint($operation_area_id);
			$result  = array(
				'area_id'      => $area_id,
				'covers_trip'  => false,
				'is_surcharge' => false,
				'amount'       => 0.0,
				'price_type'   => 'geo-fence-fixed-price',
			);

			if (!$area_id) {
				return $result;
			}

			$flat_one  = get_post_meta($area_id, 'mptbm-coordinates-one', true);
			$flat_two  = get_post_meta($area_id, 'mptbm-coordinates-two', true);
			$direction = get_post_meta($area_id, 'mptbm-geo-fence-direction', true);

			if (!is_array($flat_one) || !is_array($flat_two) || count($flat_one) < 6 || count($flat_two) < 6) {
				return $result;
			}

			$poly_one = array();
			for ($i = 0; $i + 1 < count($flat_one); $i += 2) {
				$poly_one[] = array('latitude' => floatval($flat_one[$i]), 'longitude' => floatval($flat_one[$i + 1]));
			}
			$poly_two = array();
			for ($i = 0; $i + 1 < count($flat_two); $i += 2) {
				$poly_two[] = array('latitude' => floatval($flat_two[$i]), 'longitude' => floatval($flat_two[$i + 1]));
			}

			$start_coords = is_array($start_place_coordinates) ? $start_place_coordinates : json_decode(stripslashes((string) $start_place_coordinates), true);
			$end_coords   = is_array($end_place_coordinates) ? $end_place_coordinates : json_decode(stripslashes((string) $end_place_coordinates), true);

			$start_lat = is_array($start_coords) ? ($start_coords['latitude'] ?? $start_coords['lat'] ?? null) : null;
			$start_lng = is_array($start_coords) ? ($start_coords['longitude'] ?? $start_coords['lng'] ?? null) : null;
			$end_lat   = is_array($end_coords) ? ($end_coords['latitude'] ?? $end_coords['lat'] ?? null) : null;
			$end_lng   = is_array($end_coords) ? ($end_coords['longitude'] ?? $end_coords['lng'] ?? null) : null;

			if ($start_lat === null || $start_lng === null || $end_lat === null || $end_lng === null) {
				return $result;
			}

			$s_lat = floatval($start_lat);
			$s_lng = floatval($start_lng);
			$e_lat = floatval($end_lat);
			$e_lng = floatval($end_lng);

			$s_in_one = self::point_in_polygon($s_lat, $s_lng, $poly_one);
			$e_in_one = self::point_in_polygon($e_lat, $e_lng, $poly_one);
			$s_in_two = self::point_in_polygon($s_lat, $s_lng, $poly_two);
			$e_in_two = self::point_in_polygon($e_lat, $e_lng, $poly_two);

			$is_surcharge = false;
			$covers_trip  = false;

			if ($direction === 'geo-fence-one-direction') {
				if ($s_in_one && $e_in_two) {
					$is_surcharge = true;
					$covers_trip  = true;
				} elseif ($s_in_one && $e_in_one) {
					$covers_trip = true;
				}
			} else {
				if (($s_in_one && $e_in_two) || ($s_in_two && $e_in_one)) {
					$is_surcharge = true;
					$covers_trip  = true;
				} elseif (($s_in_one && $e_in_one) || ($s_in_two && $e_in_two)) {
					$covers_trip = true;
				}
			}

			$increase_by = get_post_meta($area_id, 'mptbm-geo-fence-increase-price-by', true);
			if ($increase_by === 'geo-fence-percentage-price') {
				$amount     = (float) get_post_meta($area_id, 'mptbm-geo-fence-percentage-amount', true);
				$price_type = 'geo-fence-percentage-price';
			} else {
				$amount     = (float) get_post_meta($area_id, 'mptbm-geo-fence-fixed-price-amount', true);
				$price_type = 'geo-fence-fixed-price';
			}

			$result['covers_trip']  = $covers_trip;
			$result['is_surcharge'] = $is_surcharge;
			$result['amount']       = max(0.0, $amount);
			$result['price_type']   = $price_type;

			return $result;
		}
		
		/**
		 * Calculate distance between two points using Haversine formula
		 */
		private static function haversine_distance($lat1, $lng1, $lat2, $lng2) {
			$earth_radius = 6371; // km
			
			$lat1_rad = deg2rad($lat1);
			$lat2_rad = deg2rad($lat2);
			$delta_lat = deg2rad($lat2 - $lat1);
			$delta_lng = deg2rad($lng2 - $lng1);
			
			$a = sin($delta_lat / 2) * sin($delta_lat / 2) +
				cos($lat1_rad) * cos($lat2_rad) *
				sin($delta_lng / 2) * sin($delta_lng / 2);
			
			$c = 2 * atan2(sqrt($a), sqrt(1 - $a));
			
			return $earth_radius * $c;
		}
		
		//************Location*******************//
		public static function location_exit($post_id, $start_place, $destination_place, $end_coords = null)
		{
			// Trimmed like get_price() reads it, so both see the same pricing model.
			$price_based = trim((string) MP_Global_Function::get_post_info($post_id, 'mptbm_price_based'));
			$search_context = self::get_search_context();
			// Same fallback chain as get_price(): trust the request-scoped
			// mptbm_original_price_based filter (set by MPTBM_Transport_Search for the
			// exact request being served) over the session-based search context, which
			// depends on PHP sessions persisting - something that isn't guaranteed on
			// every host/cache setup. Without this, a host where the session context
			// isn't readable here silently falls back to 'dynamic', which mismatches
			// every fixed_zone/fixed_zone_dropoff row below and drops all vehicles from
			// the results even though get_price() (which does apply this filter) would
			// have priced them correctly.
			$context_price_based = isset($search_context['price_based']) ? sanitize_key($search_context['price_based']) : '';
			$original_price_based = apply_filters('mptbm_original_price_based', $context_price_based ?: 'dynamic', $post_id);

			// A true 'manual' vehicle always needs an exact route match here. An
			// 'inclusive' (Combined Pricing) vehicle only needs the same check when
			// THIS search is specifically in 'manual' mode - matching the identical
			// condition get_price() uses for its inclusive+manual route-price lookup,
			// so a Combined-Pricing vehicle with Manual Pricing routes configured
			// shows up (and prices correctly) only for the routes it actually has,
			// not for every pickup/dropoff shown at $0 just because manual mode
			// started including inclusive vehicles as candidates.
			if ($price_based == 'inclusive' && $original_price_based == 'manual' && !self::inclusive_manual_enabled($post_id)) {
				// Combined-Pricing vehicle searched in manual mode, but its Manual
				// Routes toggle is off: it must not fall through to the generic
				// "other pricing modes" true below just because none of the
				// specific branches matched.
				return false;
			} elseif ($price_based == 'manual' || ($price_based == 'inclusive' && $original_price_based == 'manual')) {
				$manual_prices = MP_Global_Function::get_post_info($post_id, 'mptbm_manual_price_info', []);
				$terms_prices = MP_Global_Function::get_post_info($post_id, 'mptbm_terms_price_info', []);
				$manual_prices = array_merge($manual_prices, $terms_prices);
				if (sizeof($manual_prices) > 0) {
					$exit = 0;
					foreach ($manual_prices as $manual_price) {
						$start_location = array_key_exists('start_location', $manual_price) ? $manual_price['start_location'] : '';
						$end_location = array_key_exists('end_location', $manual_price) ? $manual_price['end_location'] : '';
						if ($start_place == $start_location && $destination_place == $end_location) {
							$exit = 1;
						}
					}
					return $exit > 0;
				}
				return false;
			} elseif (
				$price_based == 'fixed_zone' || $price_based == 'fixed_zone_dropoff'
				|| ($price_based == 'inclusive' && ($original_price_based == 'fixed_zone' || $original_price_based == 'fixed_zone_dropoff'))
			) {
				// 'inclusive' vehicles adapt to whatever mode they're searched under (see the
				// matching condition in get_price()) - they must clear the same zone-match gate
				// as a real fixed_zone/fixed_zone_dropoff vehicle here too, or one with no
				// mptbm_fixed_zone_price_info rows configured (e.g. Ford Tourneo) always passed
				// this check and showed up in every zone search priced on nothing but its flat
				// mptbm_initial_price, regardless of pickup/drop-off ever matching a saved zone.
				$fixed_zone_prices = MP_Global_Function::get_post_info($post_id, 'mptbm_fixed_zone_price_info', []);
				
				// Use original_price_based to determine the mode (pickup vs dropoff)
				$mode = $original_price_based ?: $price_based;
				
				if (!empty($fixed_zone_prices) && is_array($fixed_zone_prices)) {
					foreach ($fixed_zone_prices as $index => $fixed_zone_price) {
						$start_location = $fixed_zone_price['start_location'] ?? '';
						$end_location = $fixed_zone_price['end_location'] ?? '';
						
						if ($mode === 'fixed_zone_dropoff') {
							// Destination must match end_location
							if ($destination_place !== $end_location) {
								continue;
							}
							// Start must be in zone
							if (!empty($end_coords)) {
								$is_in_zone = self::is_point_in_fixed_zone($start_location, $end_coords);
								if ($is_in_zone) {
									return true;
								}
							}
						} else {
							// Start location must match exactly
							if ($start_place !== $start_location) {
								continue;
							}
							
							// For end_location, we need to check if destination coordinates fall within the zone
							if (!empty($end_coords)) {
								$is_in_zone = self::is_point_in_fixed_zone($end_location, $end_coords);
								if ($is_in_zone) {
									return true;
								}
							} else {
								if ($destination_place === $end_location) {
									return true;
								}
							}
						}
					}
				}
				return false; // No matching fixed zone price found
			} elseif ($price_based == 'fixed_route') {
				// The picked route must be one this vehicle is assigned, by its exact name.
				return null !== self::match_fixed_route($post_id, $start_place);
			}
			// Models priced from the map, the clock or the vehicle's own rates need no place
			// match here (distance quotes are verified by the search itself). Any other model,
			// including one added later, is refused until it gets its own check above.
			return in_array($price_based, array('inclusive', 'distance', 'duration', 'distance_duration', 'fixed_hourly', 'fixed_daily', 'fixed_distance', 'fixed_map'), true);
		}
		public static function get_all_start_location($post_id = '', $price_based = 'manual')
		{
			$all_location = [];
			
			$should_include_manual = ($price_based === 'manual' || $price_based === '');
			$should_include_fixed_zone = ($price_based === 'fixed_zone' || $price_based === 'fixed_zone_dropoff');

			$collect_locations = function($prices) use (&$all_location, $price_based) {
				if (sizeof($prices) > 0) {
					foreach ($prices as $price_row) {
						$location = ($price_based === 'fixed_zone_dropoff') ? ($price_row['end_location'] ?? '') : ($price_row['start_location'] ?? '');
						
						if (!$location) {
							continue;
						}

						if ($price_based === 'fixed_zone' || $price_based === 'fixed_zone_dropoff') {
							// Only allow taxonomy locations with geo-location flag; skip operation areas
							if (strpos($location, 'term_') !== 0) {
								continue;
							}
							$term_id = absint(str_replace('term_', '', $location));
							$has_geo = get_term_meta($term_id, 'mptbm_geo_location', true);
							if (!$has_geo) {
								continue;
							}
						}

						$all_location[] = $location;
					}
				}
			};

			if ($post_id && $post_id > 0) {
				// A specific vehicle only actually has manual routes when its own
				// pricing is 'manual', or it's Combined Pricing with the Manual
				// Routes toggle on - not just because the caller asked for 'manual'
				// mode and this vehicle happens to have leftover rows saved.
				$vehicle_price_based = MP_Global_Function::get_post_info($post_id, 'mptbm_price_based');
				$vehicle_manual_eligible = $vehicle_price_based === 'manual'
					|| ($vehicle_price_based === 'inclusive' && self::inclusive_manual_enabled($post_id));
				if ($should_include_manual && $vehicle_manual_eligible) {
				$manual_prices = MP_Global_Function::get_post_info($post_id, 'mptbm_manual_price_info', []);
					$terms_location_prices = MP_Global_Function::get_post_info($post_id, 'mptbm_terms_price_info', []);
					$collect_locations($manual_prices);
					$collect_locations($terms_location_prices);
				}
				if ($should_include_fixed_zone) {
					$fixed_zone_prices = MP_Global_Function::get_post_info($post_id, 'mptbm_fixed_zone_price_info', []);
					$collect_locations($fixed_zone_prices);
				}
			} else {
				$query_price_based = $price_based ? $price_based : 'manual';
				$all_posts = MPTBM_Query::query_transport_list($query_price_based);
				if ($all_posts->found_posts > 0) {
					$posts = $all_posts->posts;
					foreach ($posts as $post) {
						$post_id = $post->ID;
						if ($should_include_manual) {
						$manual_prices = MP_Global_Function::get_post_info($post_id, 'mptbm_manual_price_info', []);
						$terms_location_prices = MP_Global_Function::get_post_info($post_id, 'mptbm_terms_price_info', []);
							$collect_locations($manual_prices);
							$collect_locations($terms_location_prices);
						}
						if ($should_include_fixed_zone) {
							$fixed_zone_prices = MP_Global_Function::get_post_info($post_id, 'mptbm_fixed_zone_price_info', []);
							$collect_locations($fixed_zone_prices);
						}
					}
				}
			}
			return array_unique($all_location);
		}
		// Route names for the "fixed_route" mode's single dropdown - the
		// customer picks the whole named route in one field, so (unlike
		// get_all_start_location()) there's no separate start/end list.
		public static function get_all_routes($post_id = '')
		{
			$route_names = [];
			$collect = function ($assigned_routes) use (&$route_names) {
				foreach ($assigned_routes as $assigned_route) {
					$route_id = absint($assigned_route['route_id'] ?? 0);
					// Skip routes trashed/deleted after being assigned to this
					// vehicle - a stale ID shouldn't keep showing up to customers.
					// get_the_title() can come back with a literal HTML entity
					// baked into the string (e.g. a route named with " - "
					// gets wptexturize'd into "&#8211;" instead of a real
					// dash character) - harmless printed inside HTML (the
					// browser decodes it when parsing the <option> tag), but
					// get_route_waypoints_map() below embeds the same name
					// as a JSON object key inside a <script> block, where
					// entities are NOT decoded - the two ended up as
					// different strings in the browser, so selecting the
					// route could never find its own waypoints. Decoding
					// here keeps both call sites using the identical string.
					$name = ($route_id && get_post_status($route_id) === 'publish') ? html_entity_decode(get_the_title($route_id), ENT_QUOTES, 'UTF-8') : '';
					if ($name) {
						$route_names[] = $name;
					}
				}
			};

			if ($post_id && $post_id > 0) {
				$collect(MP_Global_Function::get_post_info($post_id, 'mptbm_assigned_routes', []));
			} else {
				$all_posts = MPTBM_Query::query_transport_list('fixed_route');
				if ($all_posts->found_posts > 0) {
					foreach ($all_posts->posts as $post) {
						$collect(MP_Global_Function::get_post_info($post->ID, 'mptbm_assigned_routes', []));
					}
				}
			}
			return array_unique($route_names);
		}

		/**
		 * The vehicle's assigned route the customer picked by name, or null.
		 *
		 * The name comes from the browser, so it must be the exact title of a published route
		 * in this vehicle's mptbm_assigned_routes, decoded the way get_all_routes() offers it.
		 * Case is never folded: "real route" does not match "Real Route". location_exit() and
		 * get_price() both use this one match, so the vehicle listed and the fare charged agree.
		 *
		 * @param int    $post_id    Vehicle.
		 * @param string $route_name Route name from the search request.
		 * @return array|null The assigned route row (route_id, price), or null if none matches.
		 */
		public static function match_fixed_route($post_id, $route_name)
		{
			$route_name = (string) $route_name;
			$assigned_routes = MP_Global_Function::get_post_info($post_id, 'mptbm_assigned_routes', []);
			if ('' === $route_name || !is_array($assigned_routes)) {
				return null;
			}
			$match = null;
			foreach ($assigned_routes as $assigned_route) {
				$route_id = is_array($assigned_route) ? absint($assigned_route['route_id'] ?? 0) : 0;
				if (!$route_id || get_post_status($route_id) !== 'publish') {
					continue;
				}
				// Decoded like get_all_routes(): get_the_title() can return entities ("&#8211;").
				$title = html_entity_decode(get_the_title($route_id), ENT_QUOTES, 'UTF-8');
				// The search passes the name through sanitize_text_field(), which folds runs of
				// spaces, so the title is also compared in that form.
				if ('' !== $title && ($route_name === $title || $route_name === sanitize_text_field($title))) {
					$match = $assigned_route; // The last matching row wins, as before.
				}
			}
			return $match;
		}
		// route_name => comma-separated waypoints, for the browser to geocode
		// and pin on the map as a preview once a route is picked - display
		// only, same as the `stops` shortcode attribute; never affects price.
		// Waypoints live once on the global mptbm_routes CPT post; this vehicle
		// only stores which route IDs (mptbm_assigned_routes) it offers.
		public static function get_route_waypoints_map($post_id = '')
		{
			$map = [];
			$collect = function ($assigned_routes) use (&$map) {
				foreach ($assigned_routes as $assigned_route) {
					$route_id = absint($assigned_route['route_id'] ?? 0);
					if (!$route_id || get_post_status($route_id) !== 'publish') {
						continue;
					}
					// See the identical comment in get_all_routes() just above -
					// this map's keys must match that function's route name
					// strings exactly, or the frontend's lookup silently misses.
					$name = html_entity_decode(get_the_title($route_id), ENT_QUOTES, 'UTF-8');
					$waypoints = get_post_meta($route_id, 'mptbm_route_waypoints', true);
					if ($name && $waypoints) {
						$map[$name] = $waypoints;
					}
				}
			};

			if ($post_id && $post_id > 0) {
				$collect(MP_Global_Function::get_post_info($post_id, 'mptbm_assigned_routes', []));
			} else {
				$all_posts = MPTBM_Query::query_transport_list('fixed_route');
				if ($all_posts->found_posts > 0) {
					foreach ($all_posts->posts as $post) {
						$collect(MP_Global_Function::get_post_info($post->ID, 'mptbm_assigned_routes', []));
					}
				}
			}
			return $map;
		}
		public static function get_end_location($start_place, $post_id = '', $price_based = 'manual')
		{
			$all_location = [];
			$should_include_manual = ($price_based === 'manual' || $price_based === '');
			$should_include_fixed_zone = ($price_based === 'fixed_zone');

			$collect_locations = function($prices) use (&$all_location, $start_place, $price_based) {
				if (sizeof($prices) > 0) {
					foreach ($prices as $price_row) {
						$start_location = array_key_exists('start_location', $price_row) ? $price_row['start_location'] : '';
						$end_location = array_key_exists('end_location', $price_row) ? $price_row['end_location'] : '';
						if ($start_location && $end_location && $start_location == $start_place) {
							if ($price_based === 'fixed_zone') {
								// Only allow taxonomy locations with geo-location flag; skip operation areas
								if (strpos($end_location, 'term_') !== 0) {
									continue;
								}
								$term_id = absint(str_replace('term_', '', $end_location));
								$has_geo = get_term_meta($term_id, 'mptbm_geo_location', true);
								if (!$has_geo) {
									continue;
								}
							}
							$all_location[] = $end_location;
						}
					}
				}
			};

			if ($post_id && $post_id > 0) {
				// See get_all_start_location(): only treat this vehicle's own rows as
				// real manual routes when its pricing mode actually makes them live.
				$vehicle_price_based = MP_Global_Function::get_post_info($post_id, 'mptbm_price_based');
				$vehicle_manual_eligible = $vehicle_price_based === 'manual'
					|| ($vehicle_price_based === 'inclusive' && self::inclusive_manual_enabled($post_id));
				if ($should_include_manual && $vehicle_manual_eligible) {
					$manual_prices = MP_Global_Function::get_post_info($post_id, 'mptbm_manual_price_info', []);
					$terms_location_prices = MP_Global_Function::get_post_info($post_id, 'mptbm_terms_price_info', []);
					$collect_locations($manual_prices);
					$collect_locations($terms_location_prices);
				}
				if ($should_include_fixed_zone) {
					$fixed_zone_prices = MP_Global_Function::get_post_info($post_id, 'mptbm_fixed_zone_price_info', []);
					$collect_locations($fixed_zone_prices);
				}
			} else {
				$query_price_based = $price_based ? $price_based : 'manual';
				$all_posts = MPTBM_Query::query_transport_list($query_price_based);
				if ($all_posts->found_posts > 0) {
					$posts = $all_posts->posts;
					foreach ($posts as $post) {
						$post_id = $post->ID;
						if ($should_include_manual) {
						$manual_prices = MP_Global_Function::get_post_info($post_id, 'mptbm_manual_price_info', []);
						$terms_location_prices = MP_Global_Function::get_post_info($post_id, 'mptbm_terms_price_info', []);
							$collect_locations($manual_prices);
							$collect_locations($terms_location_prices);
						}
						if ($should_include_fixed_zone) {
							$fixed_zone_prices = MP_Global_Function::get_post_info($post_id, 'mptbm_fixed_zone_price_info', []);
							$collect_locations($fixed_zone_prices);
						}
					}
				}
			}
			return array_unique($all_location);
		}
		// Default ECAB Taxi Booking checkout fields
		public static function get_default_checkout_fields() {
			return [
				'flight_no' => [
					'label' => __('Flight No', 'ecab-taxi-booking-manager'),
					'type' => 'text',
					'required' => false,
					'show' => true,
					'placeholder' => __('Enter your flight number', 'ecab-taxi-booking-manager'),
				],
				'passport_no' => [
					'label' => __('Passport No', 'ecab-taxi-booking-manager'),
					'type' => 'text',
					'required' => false,
					'show' => true,
					'placeholder' => __('Enter your passport number', 'ecab-taxi-booking-manager'),
				],
				'pickup_location' => [
					'label' => __('Pickup Location', 'ecab-taxi-booking-manager'),
					'type' => 'text',
					'required' => true,
					'show' => true,
					'placeholder' => __('Enter pickup location', 'ecab-taxi-booking-manager'),
				],
				'dropoff_location' => [
					'label' => __('Drop-off Location', 'ecab-taxi-booking-manager'),
					'type' => 'text',
					'required' => true,
					'show' => true,
					'placeholder' => __('Enter drop-off location', 'ecab-taxi-booking-manager'),
				],
				'pickup_datetime' => [
					'label' => __('Pickup Date & Time', 'ecab-taxi-booking-manager'),
					'type' => 'datetime-local',
					'required' => true,
					'show' => true,
					'placeholder' => __('Select pickup date and time', 'ecab-taxi-booking-manager'),
				],
				'num_passengers' => [
					'label' => __('Number of Passengers', 'ecab-taxi-booking-manager'),
					'type' => 'number',
					'required' => true,
					'show' => true,
					'placeholder' => __('Enter number of passengers', 'ecab-taxi-booking-manager'),
				],
				'luggage_details' => [
					'label' => __('Luggage Details', 'ecab-taxi-booking-manager'),
					'type' => 'text',
					'required' => false,
					'show' => true,
					'placeholder' => __('Enter luggage details', 'ecab-taxi-booking-manager'),
				],
				'contact_phone' => [
					'label' => __('Contact Phone', 'ecab-taxi-booking-manager'),
					'type' => 'text',
					'required' => true,
					'show' => true,
					'placeholder' => __('Enter contact phone', 'ecab-taxi-booking-manager'),
				],
				'special_instructions' => [
					'label' => __('Special Instructions', 'ecab-taxi-booking-manager'),
					'type' => 'textarea',
					'required' => false,
					'show' => true,
					'placeholder' => __('Any special instructions?', 'ecab-taxi-booking-manager'),
				],
				'email_address' => [
					'label' => __('Email Address', 'ecab-taxi-booking-manager'),
					'type' => 'email',
					'required' => true,
					'show' => true,
					'placeholder' => __('Enter your email address', 'ecab-taxi-booking-manager'),
				],
			];
		}

		/**
		 * Get current weather condition for pricing calculation
		 *
		 * @param float $lat Latitude
		 * @param float $lng Longitude
		 * @param string $api_key OpenWeatherMap API key
		 * @return string Weather condition key
		 */
		public static function get_weather_condition_for_pricing($lat, $lng, $api_key) {
			if (empty($api_key) || empty($lat) || empty($lng)) {
				return '';
			}
			
			// Check cache first (cache for 15 minutes)
			$cache_key = 'weather_pricing_' . md5($lat . '_' . $lng);
			$cached_weather = get_transient($cache_key);
			if ($cached_weather !== false) {
				return $cached_weather;
			}
			
			$url = "https://api.openweathermap.org/data/2.5/weather?lat={$lat}&lon={$lng}&appid={$api_key}&units=metric";
			
			$response = wp_remote_get($url, array(
				'timeout' => 10,
				'headers' => array(
					'User-Agent' => 'WordPress Taxi Pricing Plugin'
				)
			));
			
			if (is_wp_error($response)) {
				return '';
			}
			
			$body = wp_remote_retrieve_body($response);
			$data = json_decode($body, true);
			
			if (empty($data) || !isset($data['weather'][0]['main'])) {
				return '';
			}
			
			$weather_main = strtolower($data['weather'][0]['main']);
			$weather_desc = strtolower($data['weather'][0]['description']);
			$temp = isset($data['main']['temp']) ? $data['main']['temp'] : 20;
			$wind_speed = isset($data['wind']['speed']) ? $data['wind']['speed'] * 3.6 : 0; // Convert m/s to km/h
			
			$condition = '';
			
			// Determine weather condition based on API response
			switch ($weather_main) {
				case 'rain':
					$condition = (strpos($weather_desc, 'heavy') !== false) ? 'heavy_rain' : 'rain';
					break;
				case 'drizzle':
					$condition = 'rain';
					break;
				case 'snow':
					$condition = 'snow';
					break;
				case 'fog':
				case 'mist':
				case 'haze':
					$condition = 'fog';
					break;
				case 'thunderstorm':
					$condition = 'storm';
					break;
				case 'clear':
				case 'clouds':
					// Check for extreme temperatures
					if ($temp < 0) {
						$condition = 'extreme_cold';
					} elseif ($temp > 35) {
						$condition = 'extreme_heat';
					}
					break;
			}
			
			// Check for high wind regardless of other conditions
			if ($wind_speed > 25) {
				$condition = 'high_wind';
			}
			
			// Cache the result for 15 minutes
			set_transient($cache_key, $condition, 15 * MINUTE_IN_SECONDS);
			
			return $condition;
		}

		/**
		 * Get traffic condition based on route duration for pricing calculation
		 *
		 * @param float $origin_lat Origin latitude
		 * @param float $origin_lng Origin longitude
		 * @param float $dest_lat Destination latitude
		 * @param float $dest_lng Destination longitude
		 * @param string $google_api_key Google Maps API key
		 * @return array Traffic condition data
		 */
		public static function get_traffic_condition_for_pricing($origin_lat, $origin_lng, $dest_lat, $dest_lng, $google_api_key) {
						
			if (empty($google_api_key) || empty($origin_lat) || empty($origin_lng) || empty($dest_lat) || empty($dest_lng)) {
				return array('condition' => '', 'multiplier' => 1.0);
			}
			
			// Check cache first (cache for 5 minutes)
			$cache_key = 'traffic_data_' . md5($origin_lat . $origin_lng . $dest_lat . $dest_lng);
			$cached_data = get_transient($cache_key);
			if ($cached_data !== false) {
				return $cached_data;
			}
			
			// Build Google Maps API URLs
			$base_params = "origin={$origin_lat},{$origin_lng}&destination={$dest_lat},{$dest_lng}&key={$google_api_key}";
			$url_with_traffic = "https://maps.googleapis.com/maps/api/directions/json?{$base_params}&departure_time=now&traffic_model=best_guess";
			$url_without_traffic = "https://maps.googleapis.com/maps/api/directions/json?{$base_params}";
			
			
			
			// Get both responses
			$response_with_traffic = wp_remote_get($url_with_traffic);
			$response_without_traffic = wp_remote_get($url_without_traffic);
			
			if (is_wp_error($response_with_traffic)) {
				return array('condition' => '', 'multiplier' => 1.0);
			}
			
			if (is_wp_error($response_without_traffic)) {
				return array('condition' => '', 'multiplier' => 1.0);
			}
			
			$body_with_traffic = wp_remote_retrieve_body($response_with_traffic);
			$body_without_traffic = wp_remote_retrieve_body($response_without_traffic);
			
			
			
			$data_with_traffic = json_decode($body_with_traffic, true);
			$data_without_traffic = json_decode($body_without_traffic, true);
			
			if (!isset($data_with_traffic['routes'][0]['legs'][0]) || !isset($data_without_traffic['routes'][0]['legs'][0])) {
				return array('condition' => '', 'multiplier' => 1.0);
			}
			
			// Get durations
			$duration_with_traffic = $data_with_traffic['routes'][0]['legs'][0]['duration_in_traffic']['value'] ?? 
									$data_with_traffic['routes'][0]['legs'][0]['duration']['value'];
			$duration_without_traffic = $data_without_traffic['routes'][0]['legs'][0]['duration']['value'];
			
			
			
			// Calculate traffic multiplier
			$traffic_multiplier = $duration_with_traffic / $duration_without_traffic;
			
			// Determine traffic condition
			$condition = '';
			if ($traffic_multiplier >= 2.0) {
				$condition = 'severe';
			} elseif ($traffic_multiplier >= 1.5) {
				$condition = 'heavy';
			} elseif ($traffic_multiplier >= 1.2) {
				$condition = 'moderate';
			} else {
				$condition = 'light';
			}
			
			$result = array(
				'condition' => $condition,
				'multiplier' => $traffic_multiplier
			);
			
			
			// Cache the result for 5 minutes
			set_transient($cache_key, $result, 300);
			
			return $result;
		}

		/**
		 * Whitelist Google Maps API script from CookieAdmin blocking
		 * 
		 * @param string $tag The script tag
		 * @param string $handle The script handle
		 * @param string $src The script source
		 * @return string The modified script tag
		 */
		public static function whitelist_google_maps_script($tag, $handle, $src) {
			if ($handle === 'mptbm_map_api') {
				// Restore the script type to text/javascript if it was changed to text/plain
				$tag = str_replace('type="text/plain"', 'type="text/javascript"', $tag);
				
				// Remove CookieAdmin category attributes that cause blocking
				$tag = preg_replace('/data-cookieadmin-category="[^"]*"/', '', $tag);
			}
			return $tag;
		}

		
		/**
		 * The key used for SERVER-side Google calls (Distance Matrix / Directions).
		 *
		 * Those are Web Service APIs, a different product family from the Maps
		 * JavaScript API the booking form loads in the browser, and Google refuses
		 * any key carrying an HTTP-referrer restriction on them:
		 *
		 *     REQUEST_DENIED - "API keys with referer restrictions cannot be used
		 *     with this API."
		 *
		 * A referrer-restricted key is exactly what most sites paste into
		 * 'gmap_api_key', because that IS the correct restriction for a browser key.
		 * Reusing it here meant every server-side lookup was denied, the code below
		 * silently fell through to OSRM, and the customer got quoted a fare built on
		 * OpenStreetMap's road graph while the map in front of them showed Google's
		 * distance - two different numbers, with only the second one visible.
		 *
		 * Hence the separate optional 'gmap_server_api_key' field (Map API Settings)
		 * for an IP-restricted/unrestricted key. It falls back to the browser key, so
		 * sites already using a single unrestricted key keep working untouched.
		 */
		private static function map_server_api_key() {
			$server_key = MP_Global_Function::get_settings('mptbm_map_api_settings', 'gmap_server_api_key');
			if ($server_key) {
				return $server_key;
			}
			return MP_Global_Function::get_settings('mptbm_map_api_settings', 'gmap_api_key');
		}

		/**
		 * Remember why a server-side Google lookup failed.
		 *
		 * The OSRM fallback below keeps the booking form working when Google is
		 * unreachable, but it prices trips off a different road network - so a
		 * permanently failing Google key is a silent mispricing, not a cosmetic
		 * problem. Recording the reason is what turns it back into something an
		 * admin can see (MPTBM_Plugin::show_map_api_failure_notice()).
		 */
		private static function record_map_api_failure($reason) {
			$reason = trim((string) $reason);
			if ($reason === '') {
				$reason = 'Unknown error';
			}
			set_transient('mptbm_map_api_failure', array(
				'reason' => $reason,
				'time'   => time(),
			), DAY_IN_SECONDS);
		}

		public static function get_map_api_failure(): array {
			$failure = get_transient('mptbm_map_api_failure');
			return is_array($failure) ? $failure : array();
		}

		// Called on every successful Google lookup so the warning self-clears as
		// soon as the key is fixed, instead of sticking around for its full TTL.
		private static function clear_map_api_failure(): void {
			if (get_transient('mptbm_map_api_failure') !== false) {
				delete_transient('mptbm_map_api_failure');
			}
		}

		/**
		 * One Google Web Service GET with the failure surfaced instead of swallowed.
		 *
		 * @return array|false Decoded body when Google answered OK, false otherwise
		 *                     (the reason is recorded before returning).
		 */
		private static function google_maps_request($url) {
			$response = wp_remote_get($url, array('timeout' => 15));
			if (is_wp_error($response)) {
				self::record_map_api_failure($response->get_error_message());
				return false;
			}
			$code = (int) wp_remote_retrieve_response_code($response);
			if ($code !== 200) {
				self::record_map_api_failure(sprintf('HTTP %d from Google Maps', $code));
				return false;
			}
			$data = json_decode(wp_remote_retrieve_body($response), true);
			if (!is_array($data)) {
				self::record_map_api_failure('Unreadable response from Google Maps');
				return false;
			}
			// Google reports its own errors in a 200 body: REQUEST_DENIED,
			// OVER_QUERY_LIMIT, ZERO_RESULTS, ... error_message carries the detail
			// (e.g. the referrer-restriction text quoted in map_server_api_key()).
			$status = isset($data['status']) ? (string) $data['status'] : '';
			if ($status !== 'OK') {
				self::record_map_api_failure(trim($status . ' ' . (isset($data['error_message']) ? $data['error_message'] : '')));
				return false;
			}
			return $data;
		}

		/**
		 * The distance unit this site works in: 'km' or 'mile'.
		 *
		 * Set once, globally, under Settings -> Global Settings -> "Duration By
		 * Kilometer or Mile". Everything that measures a journey - the fare, the
		 * tier bands, the labels on the rate fields, the summary line - reads it
		 * from here so they can never disagree with each other.
		 */
		public static function get_distance_unit(): string {
			$unit = MP_Global_Function::get_settings('mp_global_settings', 'km_or_mile', 'km');
			return $unit === 'mile' ? 'mile' : 'km';
		}

		/**
		 * Metres converted into the unit the per-unit rates are quoted in.
		 *
		 * Map providers always report metres. A site set to Mile quotes its rates
		 * per mile, so dividing those metres by 1000 charges the mile rate for every
		 * kilometre travelled - about 61% over the intended fare. Any fare that
		 * multiplies a distance rate by a travelled distance must convert here.
		 */
		public static function distance_in_unit($meters): float {
			$meters = (float) $meters;
			return self::get_distance_unit() === 'mile'
				? $meters * 0.000621371
				: $meters / 1000;
		}

		/**
		 * Unit suffix for admin labels and price previews: 'KM' or 'Mile'.
		 * Keeps a rate field from reading "Price per KM" on a site billing per mile.
		 */
		public static function distance_unit_label(): string {
			return self::get_distance_unit() === 'mile'
				? __('Mile', 'ecab-taxi-booking-manager')
				: __('KM', 'ecab-taxi-booking-manager');
		}

		/**
		 * Format a metre value the way the trip summary shows it, honouring the
		 * global km/mile setting. Shared so the distance the fare was calculated
		 * from and the distance printed next to it can never drift apart.
		 */
		public static function format_distance_text($meters): string {
			$meters = (float) $meters;
			if ($meters <= 0) {
				return '';
			}
			if (self::get_distance_unit() === 'mile') {
				return round(self::distance_in_unit($meters), 1) . ' miles';
			}
			return round(self::distance_in_unit($meters), 1) . ' km';
		}

		// Counterpart of format_distance_text() for the Total Time line.
		public static function format_duration_text($seconds): string {
			$seconds = (int) $seconds;
			if ($seconds <= 0) {
				return '';
			}
			$hours = (int) floor($seconds / 3600);
			$minutes = (int) round(($seconds % 3600) / 60);
			if ($hours > 0) {
				return sprintf(__('%d Hour %d Min', 'ecab-taxi-booking-manager'), $hours, $minutes);
			}
			return sprintf(__('%d Min', 'ecab-taxi-booking-manager'), $minutes);
		}

		/**
		 * Route an ordered waypoint list with TomTom's Routing API.
		 *
		 * Exists because the OSRM/OpenStreetMap fallback is only ever as good as OSM's
		 * road data, and where that data is incomplete the detour it invents is charged
		 * to the customer as real distance. TomTom runs its own road network rather than
		 * OSM's, so it answers correctly on roads OSM has not mapped yet - and unlike
		 * Google's web services, a TomTom key is issued without a billing account, which
		 * is usually the actual obstacle to configuring a server-side key at all.
		 *
		 * Endpoint shape: /routing/1/calculateRoute/{lat},{lon}:{lat},{lon}[:...]/json
		 * Waypoints are colon-separated in the path, so one call covers every stop.
		 *
		 * @param array $waypoints Ordered [['lat'=>..,'lng'=>..], ...].
		 * @return array|false
		 */
		private static function tomtom_route(array $waypoints) {
			$api_key = MP_Global_Function::get_settings('mptbm_map_api_settings', 'tomtom_api_key');
			if (!$api_key || count($waypoints) < 2) {
				return false;
			}

			$path = implode(':', array_map(function ($p) {
				return $p['lat'] . ',' . $p['lng'];
			}, $waypoints));

			// TomTom exposes shortest-distance routing as a first-class route type, so
			// the 'use_shortest_route' setting maps straight onto it - no need to fetch
			// alternatives and compare them the way the Google/OSRM paths have to.
			$route_type = MP_Global_Function::get_settings('mptbm_map_api_settings', 'use_shortest_route', 'no') === 'yes' ? 'shortest' : 'fastest';

			$url = add_query_arg(
				array(
					'key'        => rawurlencode($api_key),
					'travelMode' => 'car',
					'routeType'  => $route_type,
				),
				'https://api.tomtom.com/routing/1/calculateRoute/' . rawurlencode($path) . '/json'
			);

			$response = wp_remote_get($url, array('timeout' => 15));
			if (is_wp_error($response)) {
				self::record_map_api_failure('TomTom: ' . $response->get_error_message());
				return false;
			}
			$code = (int) wp_remote_retrieve_response_code($response);
			$data = json_decode(wp_remote_retrieve_body($response), true);
			if ($code !== 200 || !is_array($data)) {
				$detail = isset($data['error']['description']) ? $data['error']['description'] : ('HTTP ' . $code);
				self::record_map_api_failure('TomTom: ' . $detail);
				return false;
			}
			if (!isset($data['routes'][0]['summary']['lengthInMeters'])) {
				self::record_map_api_failure('TomTom returned no route for this trip');
				return false;
			}

			$summary = $data['routes'][0]['summary'];
			return array(
				'distance' => (float) $summary['lengthInMeters'],
				'duration' => (float) ($summary['travelTimeInSeconds'] ?? 0),
				'provider' => 'tomtom',
			);
		}

		/**
		 * The non-Google routing service to try before falling back to OSRM.
		 * Returns false when none is configured, so the OSRM path runs unchanged.
		 */
		private static function fallback_route(array $waypoints) {
			$provider = MP_Global_Function::get_settings('mptbm_map_api_settings', 'fallback_routing_provider', 'osrm');
			if ($provider === 'tomtom') {
				return self::tomtom_route($waypoints);
			}
			return false;
		}

		/**
		 * Straight-line (great-circle) length of an ordered waypoint list, in metres.
		 *
		 * This is the one distance that needs no map provider at all, and it is a hard
		 * physical floor: no road between two points can ever be shorter than the line
		 * between them. That property is what makes it usable as a cheat-check on a
		 * distance the browser reports - see validate_client_trip().
		 *
		 * @param array $waypoints Ordered [['lat'=>..,'lng'=>..], ...], pickup first.
		 */
		public static function great_circle_meters(array $waypoints): float {
			$points = array_values(array_filter($waypoints, function ($p) {
				return isset($p['lat'], $p['lng']) && is_numeric($p['lat']) && is_numeric($p['lng']);
			}));
			if (count($points) < 2) {
				return 0.0;
			}
			$meters = 0.0;
			for ($i = 1; $i < count($points); $i++) {
				$meters += self::haversine_distance(
					(float) $points[$i - 1]['lat'], (float) $points[$i - 1]['lng'],
					(float) $points[$i]['lat'], (float) $points[$i]['lng']
				) * 1000;
			}
			return $meters;
		}

		/**
		 * Sanity-check a distance/duration the customer's browser calculated.
		 *
		 * Used only when 'fare_distance_source' is set to 'browser'. The point of that
		 * mode is that the browser's Google Maps result is often the only *accurate*
		 * road distance available: the browser key is allowed to call Google, while a
		 * referrer-restricted key is refused server-side, leaving the server with the
		 * OpenStreetMap fallback - which in areas where OSM is missing a road quotes a
		 * long detour and overcharges the customer.
		 *
		 * Browser-supplied numbers can't simply be trusted, though, or a customer could
		 * post distance=1 and pay the minimum fare for a long trip. So the value is
		 * bounded here against the great-circle distance between the same coordinates:
		 *
		 *  - It can never be shorter than the straight line (minus a small tolerance for
		 *    coordinate rounding and the way routers snap to the nearest road).
		 *  - It can't be absurdly longer either, which catches a broken or garbage
		 *    reading rather than an attack - inflating the distance only overcharges the
		 *    person sending it.
		 *
		 * Anything outside those bounds is rejected and the caller falls back to the
		 * ordinary server-side lookup, so a failed check is never a cheaper fare.
		 *
		 * The coordinates themselves are browser-supplied in both modes; they are tied to
		 * the place names the booking shows by verify_place_coordinates(), which the
		 * search runs before either distance source is consulted.
		 *
		 * @return array|false Trip data on success, false when the reading is rejected.
		 */
		public static function validate_client_trip($distance, $duration, array $waypoints) {
			$distance = (float) $distance;
			$duration = (float) $duration;
			if ($distance <= 0 || $duration <= 0 || $duration > DAY_IN_SECONDS) {
				return false;
			}

			$straight_line = self::great_circle_meters($waypoints);
			if ($straight_line <= 0) {
				// No usable coordinates, so nothing to check the claim against.
				return false;
			}

			// 5% under the straight line absorbs coordinate rounding and road snapping;
			// anything below that is claiming a road shorter than the crow flies.
			if ($distance < $straight_line * 0.95) {
				return false;
			}

			// A real road route wanders, but not without limit. Whichever of the two is
			// larger keeps short in-town trips (where a 10km allowance dominates) and
			// long trips (where the multiple does) both sensible.
			$ceiling = max($straight_line * 4, $straight_line + 10000);
			if ($distance > $ceiling) {
				return false;
			}

			// Implied average speed, as a cross-check that distance and duration came
			// from the same journey rather than being edited independently.
			$kmh = ($distance / 1000) / ($duration / 3600);
			if ($kmh < 5 || $kmh > 130) {
				return false;
			}

			return array(
				'distance' => $distance,
				'duration' => $duration,
				'provider' => 'browser',
			);
		}

		/**
		 * Check that posted coordinates really are the place the posted name describes.
		 *
		 * The fare is routed between coordinates the browser sends, but the order, the booking
		 * and the driver only see the place names sent next to them. Nothing tied the two
		 * together, so "Downtown -> Airport" could be priced on two points 100 m apart. The
		 * browser obtains its coordinates by geocoding the name (Google's geocoder, or Photon
		 * in OpenStreetMap mode), so the server geocodes the same name itself, biased towards
		 * the posted point, and accepts the pair only when one of the results lies within
		 * address_match_tolerance() of that point (or the point is inside a result's own area,
		 * e.g. an airport or a district).
		 *
		 * By default the geocoders are biased towards the posted point itself and any of their
		 * results may match. Pass $near - the area the name was looked up in - to search near that
		 * point instead and accept only each geocoder's best answer there, so that a name shared
		 * by several places (two "Victoria Station"s) matches the one that area finds, not
		 * whichever one the posted point happens to sit on.
		 *
		 * @param string     $label  The place name the booking will show.
		 * @param mixed      $coords Coordinates in any shape normalize_coordinates() accepts.
		 * @param mixed|null $near   Optional point to search near, in the same shapes.
		 * @return array{verified: bool, reason: string, provider: string} reason is 'match',
		 *         'no_match' (geocoded, but nowhere near), 'unavailable' (no geocoder answered),
		 *         'no_label' or 'no_coords'.
		 */
		public static function verify_place_coordinates($label, $coords, $near = null): array
		{
			// The same text the quote stores, so the name that is checked is the name that is booked.
			$label  = self::plain_text($label);
			$coords = self::normalize_coordinates($coords);
			$near   = $near === null ? array() : self::normalize_coordinates($near);
			if ($label === '') {
				$result = array('verified' => false, 'reason' => 'no_label', 'provider' => '');
			} elseif (!$coords) {
				$result = array('verified' => false, 'reason' => 'no_coords', 'provider' => '');
			} else {
				$result = self::geocode_place_near($label, $coords, $near);
			}

			/**
			 * Lets a site plug in its own geocoder, or override the verdict for a known place.
			 *
			 * @param array  $result Keys 'verified' (bool), 'reason', 'provider'.
			 * @param string $label  Place name.
			 * @param array  $coords Normalised coordinates (empty when none were posted).
			 * @param array  $near   Normalised point the name was searched near (empty when none).
			 */
			$result = apply_filters('mptbm_verify_place_coordinates', $result, $label, $coords, $near);
			return array(
				'verified' => !empty($result['verified']),
				'reason'   => isset($result['reason']) ? (string) $result['reason'] : '',
				'provider' => isset($result['provider']) ? (string) $result['provider'] : '',
			);
		}

		/**
		 * Transient key of a cached mptbm_osm_search (server-side Photon) answer. Shared with
		 * MPTBM_Dependencies::osm_search_proxy() so the address check can reuse what the
		 * server itself fetched for the browser moments earlier.
		 */
		public static function osm_search_cache_key(array $search_params, $restrict_to_country, $country_code): string
		{
			return 'mptbm_osm_' . md5(wp_json_encode(array($search_params, $restrict_to_country, $country_code)));
		}

		/** How far (metres) a geocoded result may be from the posted point and still count. */
		public static function address_match_tolerance(): float
		{
			return max(100.0, (float) apply_filters('mptbm_address_match_tolerance', 1500));
		}

		private static function geocode_place_near(string $label, array $coords, array $near = array()): array
		{
			$cache_key = 'mptbm_addr_' . md5(strtolower($label) . '|' . round($coords['latitude'], 4) . ',' . round($coords['longitude'], 4)
				. ($near ? '|' . round($near['latitude'], 2) . ',' . round($near['longitude'], 2) : ''));
			// Where the geocoders are asked to look: the posted point unless the caller named an area.
			$bias = $near ?: $coords;
			$cached = get_transient($cache_key);
			if (is_array($cached) && isset($cached['verified'], $cached['reason'])) {
				return $cached;
			}

			// Ask the geocoder that produced the name: Google in Google map mode (Photon as a
			// free second opinion), Photon only in OpenStreetMap mode - a Google key left over
			// from before a switch to OpenStreetMap must not start running up Geocoding bills.
			// First of all, the answer the server's own Photon proxy gave the browser for this
			// exact text (typed addresses are geocoded through it), which costs no request at
			// all - the public Photon instance throttles servers that ask it too often.
			$google_mode = MP_Global_Function::get_settings('mptbm_map_api_settings', 'display_map', 'openstreetmap') === 'enable';
			$providers = $google_mode ? array('photon-cache', 'google', 'photon') : array('photon-cache', 'photon');
			$tolerance = self::address_match_tolerance();
			$answered = false;
			foreach ($providers as $provider) {
				if ($provider === 'photon-cache') {
					$candidates = self::proxy_cached_candidates($label);
				} else {
					$candidates = $provider === 'google' ? self::google_geocode_candidates($label, $bias) : self::photon_geocode_candidates($label, $bias);
				}
				if ($candidates === null) {
					continue;
				}
				$answered = $answered || $provider !== 'photon-cache';
				if ($near) {
					// Searching near an area: only the answer the geocoder ranks first there counts.
					$candidates = array_slice($candidates, 0, 1);
				}
				foreach ($candidates as $candidate) {
					if (self::point_matches_candidate($coords, $candidate, $tolerance)) {
						$result = array('verified' => true, 'reason' => 'match', 'provider' => $provider);
						set_transient($cache_key, $result, WEEK_IN_SECONDS);
						return $result;
					}
				}
			}

			if (!$answered) {
				// Not cached: the geocoders may be back on the next search. Recorded so the
				// admin learns why searches are being refused (MPTBM_Plugin notice).
				set_transient('mptbm_geocode_failure', array(
					'type'   => 'unreachable',
					'reason' => __('No geocoding service could be reached (photon.komoot.io / Google Geocoding).', 'ecab-taxi-booking-manager'),
					'time'   => time(),
				), DAY_IN_SECONDS);
				return array('verified' => false, 'reason' => 'unavailable', 'provider' => '');
			}
			$result = array('verified' => false, 'reason' => 'no_match', 'provider' => '');
			set_transient($cache_key, $result, HOUR_IN_SECONDS);
			return $result;
		}

		/**
		 * A match is the result's own point within tolerance, or - for a result that covers an
		 * area (airport, district, park) - the posted point within tolerance of that area. Very
		 * large areas (a state, a country) are ignored: a name that vague says nothing about
		 * where the car has to go.
		 */
		private static function point_matches_candidate(array $coords, array $candidate, float $tolerance): bool
		{
			$lat = $coords['latitude'];
			$lng = $coords['longitude'];
			if (self::haversine_distance($lat, $lng, $candidate['lat'], $candidate['lng']) * 1000 <= $tolerance) {
				return true;
			}
			if (empty($candidate['bbox'])) {
				return false;
			}
			list($south, $west, $north, $east) = $candidate['bbox'];
			if ($south > $north || $west > $east || self::haversine_distance($south, $west, $north, $east) > 60) {
				return false;
			}
			$nearest_lat = min(max($lat, $south), $north);
			$nearest_lng = min(max($lng, $west), $east);
			return self::haversine_distance($lat, $lng, $nearest_lat, $nearest_lng) * 1000 <= $tolerance;
		}

		/**
		 * Photon (OpenStreetMap) results for $label, ranked towards $coords.
		 *
		 * @return array|null Candidates [['lat','lng','bbox'=>[s,w,n,e]|null], ...], or null
		 *                    when Photon could not be reached / gave no usable answer.
		 */
		private static function photon_geocode_candidates(string $label, array $coords)
		{
			$url = 'https://photon.komoot.io/api/?' . http_build_query(array(
				'q'     => $label,
				'lat'   => $coords['latitude'],
				'lon'   => $coords['longitude'],
				'limit' => 10,
				'lang'  => 'en',
			));
			$response = wp_remote_get($url, array('timeout' => 8, 'headers' => array('Accept' => 'application/json')));
			if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
				return null;
			}
			$data = json_decode(wp_remote_retrieve_body($response), true);
			if (!is_array($data) || !isset($data['features']) || !is_array($data['features'])) {
				return null;
			}
			$candidates = array();
			foreach ($data['features'] as $feature) {
				$point = $feature['geometry']['coordinates'] ?? null;
				if (!is_array($point) || !isset($point[0], $point[1]) || !is_numeric($point[0]) || !is_numeric($point[1])) {
					continue;
				}
				// Photon's extent is [west, north, east, south].
				$extent = $feature['properties']['extent'] ?? null;
				$bbox = is_array($extent) && count($extent) === 4 && count(array_filter($extent, 'is_numeric')) === 4
					? array((float) min($extent[1], $extent[3]), (float) $extent[0], (float) max($extent[1], $extent[3]), (float) $extent[2])
					: null;
				$candidates[] = array('lat' => (float) $point[1], 'lng' => (float) $point[0], 'bbox' => $bbox);
			}
			$failure = get_transient('mptbm_geocode_failure');
			if (is_array($failure) && ($failure['type'] ?? '') === 'unreachable') {
				delete_transient('mptbm_geocode_failure');
			}
			return $candidates;
		}

		/**
		 * What mptbm_osm_search fetched from Photon for exactly this text, if still cached.
		 * Only the server writes that cache, so it is as trustworthy as a fresh request.
		 *
		 * @return array|null Candidates (no areas), or null when nothing is cached.
		 */
		private static function proxy_cached_candidates(string $label)
		{
			$key = self::osm_search_cache_key(
				array('q' => $label, 'limit' => 5, 'lang' => 'en'),
				MP_Global_Function::get_settings('mptbm_map_api_settings', 'mp_country_restriction', 'no'),
				MP_Global_Function::get_settings('mptbm_map_api_settings', 'mp_country', 'BD')
			);
			$cached = get_transient($key);
			if (!is_array($cached)) {
				return null;
			}
			$candidates = array();
			foreach ($cached as $row) {
				if (isset($row['lat'], $row['lon']) && is_numeric($row['lat']) && is_numeric($row['lon'])) {
					$candidates[] = array('lat' => (float) $row['lat'], 'lng' => (float) $row['lon'], 'bbox' => null);
				}
			}
			return $candidates;
		}

		/**
		 * Google Geocoding results for $label, biased towards $coords.
		 *
		 * @return array|null Candidates as photon_geocode_candidates(), or null when no key is
		 *                    configured or Google refused/failed the request.
		 */
		private static function google_geocode_candidates(string $label, array $coords)
		{
			$api_key = self::map_server_api_key();
			if (!$api_key || get_transient('mptbm_geocode_google_denied')) {
				return null;
			}
			$url = 'https://maps.googleapis.com/maps/api/geocode/json?' . http_build_query(array(
				'address' => $label,
				'bounds'  => sprintf('%.6F,%.6F|%.6F,%.6F', $coords['latitude'] - 0.25, $coords['longitude'] - 0.25, $coords['latitude'] + 0.25, $coords['longitude'] + 0.25),
				'key'     => $api_key,
			));
			$response = wp_remote_get($url, array('timeout' => 8));
			if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
				return null;
			}
			$data = json_decode(wp_remote_retrieve_body($response), true);
			$status = is_array($data) && isset($data['status']) ? (string) $data['status'] : '';
			if ($status === 'ZERO_RESULTS') {
				return array();
			}
			if ($status !== 'OK' || empty($data['results']) || !is_array($data['results'])) {
				if (in_array($status, array('REQUEST_DENIED', 'OVER_DAILY_LIMIT'), true)) {
					// Typically a referrer-restricted key, or a key without the Geocoding API.
					// Stop asking for an hour, and tell the admin (MPTBM_Plugin notice).
					set_transient('mptbm_geocode_google_denied', 1, HOUR_IN_SECONDS);
					set_transient('mptbm_geocode_failure', array(
						'type'   => 'google_denied',
						'reason' => trim($status . ' ' . ($data['error_message'] ?? '')),
						'time'   => time(),
					), DAY_IN_SECONDS);
				}
				return null;
			}
			delete_transient('mptbm_geocode_failure');
			$candidates = array();
			foreach ($data['results'] as $result) {
				$location = $result['geometry']['location'] ?? null;
				if (!isset($location['lat'], $location['lng']) || !is_numeric($location['lat']) || !is_numeric($location['lng'])) {
					continue;
				}
				$box = $result['geometry']['bounds'] ?? ($result['geometry']['viewport'] ?? null);
				$bbox = isset($box['southwest']['lat'], $box['southwest']['lng'], $box['northeast']['lat'], $box['northeast']['lng'])
					? array((float) $box['southwest']['lat'], (float) $box['southwest']['lng'], (float) $box['northeast']['lat'], (float) $box['northeast']['lng'])
					: null;
				$candidates[] = array('lat' => (float) $location['lat'], 'lng' => (float) $location['lng'], 'bbox' => $bbox);
			}
			return $candidates;
		}

		// Helper to calculate distance server-side
		public static function get_server_distance($start_lat, $start_lng, $end_lat, $end_lng) {
			if (!$start_lat || !$start_lng || !$end_lat || !$end_lng) {
				return false;
			}

			// Off by default: Google/OSRM's own recommended route balances time and
			// distance (and, for Google, live traffic) - generally the route a driver
			// actually navigates. Switching this on instead compares every route
			// alternative and always prices the smallest-distance one, which can quote
			// a lower fare than what the driver ends up actually driving. See
			// Admin/MPTBM_Settings_Global.php's 'use_shortest_route' field description.
			$use_shortest = MP_Global_Function::get_settings('mptbm_map_api_settings', 'use_shortest_route', 'no') === 'yes';

			// Try Google Maps first if Key exists
			// (settings field is 'gmap_api_key', with an optional server-only override -
			// see map_server_api_key(), Admin/MPTBM_Settings_Global.php and
			// MPTBM_Rest_Api.php/MPTBM_Dependencies.php, which all read the same names;
			// this used to read 'map_api_key', a name nothing ever saves, so the option
			// lookup was always empty and this branch could never run.)
			$api_key = self::map_server_api_key();
			if ($api_key) {
				if ($use_shortest) {
					// Directions API (not Distance Matrix) because it's the only one of
					// the two that supports alternatives=true.
					$url = "https://maps.googleapis.com/maps/api/directions/json?origin={$start_lat},{$start_lng}&destination={$end_lat},{$end_lng}&mode=driving&alternatives=true&key={$api_key}";
					$data = self::google_maps_request($url);
					if ($data && !empty($data['routes'])) {
						$route = self::shortest_route_leg($data['routes']);
						if ($route) {
							self::clear_map_api_failure();
							return $route;
						}
					}
				} else {
					$url = "https://maps.googleapis.com/maps/api/distancematrix/json?origins={$start_lat},{$start_lng}&destinations={$end_lat},{$end_lng}&mode=driving&key={$api_key}";
					$data = self::google_maps_request($url);
					if ($data) {
						// Distance Matrix answers OK at the top level and reports the
						// per-pair outcome inside the element, so that has to be checked
						// separately from google_maps_request()'s own status check.
						$element_status = isset($data['rows'][0]['elements'][0]['status']) ? (string) $data['rows'][0]['elements'][0]['status'] : 'UNKNOWN';
						if ($element_status === 'OK') {
							self::clear_map_api_failure();
							return [
								'distance' => $data['rows'][0]['elements'][0]['distance']['value'], // meters
								'duration' => $data['rows'][0]['elements'][0]['duration']['value'], // seconds
								'provider' => 'google',
							];
						}
						self::record_map_api_failure('Distance Matrix returned ' . $element_status . ' for this route');
					}
				}
			}

			// A configured non-Google provider (TomTom) is tried before OSRM, because it
			// is the one that can answer correctly where OSM's road data has gaps.
			$fallback = self::fallback_route(array(
				array('lat' => $start_lat, 'lng' => $start_lng),
				array('lat' => $end_lat, 'lng' => $end_lng),
			));
			if ($fallback) {
				return $fallback;
			}

			// Fallback to OSRM (Open Source Routing Machine)
			// Note: OSRM uses {lng},{lat} order
			$osrm_url = "http://router.project-osrm.org/route/v1/driving/{$start_lng},{$start_lat};{$end_lng},{$end_lat}?" . ($use_shortest ? 'alternatives=true&' : '') . "overview=false";
			$response = wp_remote_get($osrm_url);
			if (!is_wp_error($response)) {
				$body = wp_remote_retrieve_body($response);
				$data = json_decode($body, true);
				if (isset($data['code']) && $data['code'] === 'Ok' && !empty($data['routes'])) {
					if ($use_shortest) {
						return self::shortest_osrm_route($data['routes']);
					}
					return [
						'distance' => $data['routes'][0]['distance'], // meters
						'duration' => $data['routes'][0]['duration'], // seconds
						'provider' => 'osrm',
					];
				}
			}

			return false;
		}

		// Given Google Directions API routes (each with one leg, since this plugin only
		// calls it point-to-point or via get_server_distance_multi's own waypoint
		// handling), pick the one with the smallest total distance. Only used when the
		// 'use_shortest_route' setting is enabled - see get_server_distance() above.
		private static function shortest_route_leg($routes) {
			$best = null;
			foreach ($routes as $route) {
				if (empty($route['legs'])) {
					continue;
				}
				$distance = 0;
				$duration = 0;
				foreach ($route['legs'] as $leg) {
					$distance += $leg['distance']['value'];
					$duration += $leg['duration']['value'];
				}
				if ($best === null || $distance < $best['distance']) {
					$best = ['distance' => $distance, 'duration' => $duration, 'provider' => 'google'];
				}
			}
			return $best;
		}

		// Same idea as shortest_route_leg() but for OSRM's flatter route shape
		// (top-level distance/duration, no legs array to sum for a simple 2-point trip).
		private static function shortest_osrm_route($routes) {
			$best = null;
			foreach ($routes as $route) {
				if (!isset($route['distance'])) {
					continue;
				}
				if ($best === null || $route['distance'] < $best['distance']) {
					$best = ['distance' => $route['distance'], 'duration' => $route['duration'], 'provider' => 'osrm'];
				}
			}
			return $best;
		}

		// Multi-stop version of get_server_distance(): $waypoints is an ordered array of
		// ['lat' => .., 'lng' => ..] pairs - pickup first, dropoff last, any extra stops in between.
		// Returns the total distance/duration across the whole route (all legs combined).
		// With exactly 2 waypoints this is equivalent to get_server_distance().
		public static function get_server_distance_multi($waypoints) {
			$waypoints = array_values(array_filter($waypoints, function ($p) {
				return isset($p['lat'], $p['lng']) && $p['lat'] !== '' && $p['lng'] !== '';
			}));

			if (count($waypoints) < 2) {
				return false;
			}

			if (count($waypoints) === 2) {
				return self::get_server_distance($waypoints[0]['lat'], $waypoints[0]['lng'], $waypoints[1]['lat'], $waypoints[1]['lng']);
			}

			$use_shortest = MP_Global_Function::get_settings('mptbm_map_api_settings', 'use_shortest_route', 'no') === 'yes';

			// Google Directions API supports intermediate waypoints in one call.
			$api_key = self::map_server_api_key();
			if ($api_key) {
				$origin = $waypoints[0]['lat'] . ',' . $waypoints[0]['lng'];
				$destination = end($waypoints)['lat'] . ',' . end($waypoints)['lng'];
				$middle = array_slice($waypoints, 1, -1);
				$waypoints_param = implode('|', array_map(function ($p) {
					return $p['lat'] . ',' . $p['lng'];
				}, $middle));

				$url = "https://maps.googleapis.com/maps/api/directions/json?origin={$origin}&destination={$destination}&mode=driving&key={$api_key}";
				if ($waypoints_param) {
					$url .= '&waypoints=' . rawurlencode($waypoints_param);
				}
				if ($use_shortest) {
					$url .= '&alternatives=true';
				}
				$data = self::google_maps_request($url);
				if ($data && !empty($data['routes'])) {
					if ($use_shortest) {
						$route = self::shortest_route_leg($data['routes']);
						if ($route) {
							self::clear_map_api_failure();
							return $route;
						}
					}
					if (!empty($data['routes'][0]['legs'])) {
						$distance = 0;
						$duration = 0;
						foreach ($data['routes'][0]['legs'] as $leg) {
							$distance += $leg['distance']['value'];
							$duration += $leg['duration']['value'];
						}
						self::clear_map_api_failure();
						return ['distance' => $distance, 'duration' => $duration, 'provider' => 'google'];
					}
				}
			}

			// As in get_server_distance(): a configured non-Google provider gets first
			// refusal, since OSRM is only as accurate as OSM's road coverage.
			$fallback = self::fallback_route($waypoints);
			if ($fallback) {
				return $fallback;
			}

			// Fallback to OSRM - its route endpoint natively accepts more than 2 coordinates
			// and returns one combined distance/duration for the whole ordered route.
			$coords = implode(';', array_map(function ($p) {
				return $p['lng'] . ',' . $p['lat']; // OSRM uses {lng},{lat} order
			}, $waypoints));
			$osrm_url = "http://router.project-osrm.org/route/v1/driving/{$coords}?" . ($use_shortest ? 'alternatives=true&' : '') . "overview=false";
			$response = wp_remote_get($osrm_url);
			if (!is_wp_error($response)) {
				$body = wp_remote_retrieve_body($response);
				$data = json_decode($body, true);
				if (isset($data['code']) && $data['code'] === 'Ok' && !empty($data['routes'])) {
					if ($use_shortest) {
						return self::shortest_osrm_route($data['routes']);
					}
					return [
						'distance' => $data['routes'][0]['distance'],
						'duration' => $data['routes'][0]['duration'],
						'provider' => 'osrm',
					];
				}
			}

			return false;
		}

		/**
		 * Detect whether a pickup location looks like an airport or terminal.
		 *
		 * @param string $place Raw pickup address or location label.
		 * @return bool
		 */
		public static function is_airport_location($place) {
			$place = strtolower(trim((string) $place));
			if ($place === '') {
				return false;
			}
			$keywords = apply_filters('mptbm_airport_location_keywords', array(
				'airport',
				'airfield',
				'aerodrome',
				'aeroport',
				'aeropuerto',
				'flughafen',
				'aeroporto',
				'terminal',
			));
			foreach ((array) $keywords as $kw) {
				if ($kw !== '' && strpos($place, strtolower((string) $kw)) !== false) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Deduct configured free waiting grace period (airport or city) from requested waiting hours.
		 *
		 * @param float|int $waiting_hours Requested waiting hours.
		 * @param bool      $is_airport    Whether pickup is at an airport.
		 * @return float Billable waiting hours (>= 0).
		 */
		public static function effective_waiting_hours($waiting_hours, $is_airport = false) {
			$waiting_hours = max(0.0, (float) $waiting_hours);
			if ($waiting_hours <= 0.0) {
				return 0.0;
			}
			$key = $is_airport ? 'free_airport_waiting_minutes' : 'free_city_waiting_minutes';
			$grace_minutes = absint(MP_Global_Function::get_settings('mptbm_general_settings', $key, 0));
			if ($grace_minutes <= 0) {
				return $waiting_hours;
			}
			return max(0.0, $waiting_hours - ($grace_minutes / 60.0));
		}

		/**
		 * Calculate server-authoritative airport & rush booking surcharges.
		 *
		 * @param int   $post_id Vehicle ID.
		 * @param array $context Quote context.
		 * @return array{airport_fee:float,rush_fee:float,total:float}
		 */
		public static function calculate_surcharges($post_id, array $context) {
			$start = (string) ($context['start_place'] ?? '');
			$end   = (string) ($context['end_place'] ?? '');

			$airport_fee = 0.0;
			$cfg_airport = (float) MP_Global_Function::get_settings('mptbm_general_settings', 'airport_pickup_fee', 0);
			if ($cfg_airport > 0 && self::trip_touches_airport($context)) {
				$is_return   = max(1, absint($context['two_way'] ?? 1)) > 1;
				$airport_fee = round($cfg_airport * ($is_return ? 2 : 1), 2);
			}

			$rush_fee   = 0.0;
			$rush_hours = (float) MP_Global_Function::get_settings('mptbm_general_settings', 'rush_booking_hours', 0);
			$cfg_rush   = (float) MP_Global_Function::get_settings('mptbm_general_settings', 'rush_booking_fee', 0);
			if ($rush_hours > 0 && $cfg_rush > 0) {
				$pickup_raw = trim((string) ($context['booking_datetime'] ?? ($context['start_date'] ?? '')));
				// Site-local time: strtotime() read it as UTC (WordPress pins PHP to UTC), so east of
				// UTC the rush window shrank by the site's offset and those bookings paid no rush fee.
				$pickup_at  = $pickup_raw !== '' ? date_create_immutable($pickup_raw, wp_timezone()) : false;
				$pickup_ts  = $pickup_at ? $pickup_at->getTimestamp() : 0;
				if ($pickup_ts > 0 && ($pickup_ts - time()) <= ($rush_hours * HOUR_IN_SECONDS)) {
					$rush_fee = round($cfg_rush, 2);
				}
			}

			$result = array(
				'airport_fee' => $airport_fee,
				'rush_fee'    => $rush_fee,
				'total'       => round($airport_fee + $rush_fee, 2),
			);
			return apply_filters('mptbm_booking_surcharges', $result, $post_id, $context);
		}

		/**
		 * Enforce optional minimum/maximum trip distance on distance-based bookings.
		 *
		 * @param int    $distance_meters Distance in meters.
		 * @param string $price_based     Pricing mode.
		 * @return true|WP_Error
		 */
		public static function validate_distance_bounds($distance_meters, $price_based = '') {
			$price_based = sanitize_key((string) $price_based);
			if (in_array($price_based, array('manual', 'fixed_zone', 'fixed_zone_dropoff', 'fixed_route', 'fixed_hourly', 'fixed_daily'), true)) {
				return true;
			}
			$min_dist = (float) MP_Global_Function::get_settings('mptbm_general_settings', 'min_trip_distance_km', 0);
			$max_dist = (float) MP_Global_Function::get_settings('mptbm_general_settings', 'max_trip_distance_km', 0);
			if ($min_dist <= 0 && $max_dist <= 0) {
				return true;
			}
			$dist_unit = (float) self::distance_in_unit($distance_meters);
			$unit_lbl  = strtolower(self::distance_unit_label());
			if ($min_dist > 0 && $dist_unit < $min_dist) {
				return new WP_Error(
					'mptbm_distance_too_short',
					sprintf(esc_html__('Minimum trip distance is %1$s %2$s.', 'ecab-taxi-booking-manager'), $min_dist, $unit_lbl)
				);
			}
			if ($max_dist > 0 && $dist_unit > $max_dist) {
				return new WP_Error(
					'mptbm_distance_too_long',
					sprintf(esc_html__('Maximum online booking distance is %1$s %2$s. Please contact us for a custom quote.', 'ecab-taxi-booking-manager'), $max_dist, $unit_lbl)
				);
			}
			return true;
		}

		/** Clamp client-provided tip amount to a safe non-negative float. */
		public static function sanitize_tip_amount($raw) {
			return round(max(0.0, min(10000.0, (float) $raw)), 2);
		}

		/**
		 * Check whether a vehicle is blocked for maintenance / MOT on a given date.
		 *
		 * @param int    $post_id  Vehicle ID.
		 * @param string $date_str Date string (any strtotime-parseable format).
		 * @return bool
		 */
		public static function is_vehicle_in_maintenance($post_id, $date_str) {
			$post_id = absint($post_id);
			$ts      = $date_str ? strtotime((string) $date_str) : 0;
			if (!$post_id || !$ts) {
				return false;
			}
			$day    = gmdate('Y-m-d', $ts);
			$blocks = get_post_meta($post_id, 'mptbm_maintenance_blocks', true);
			if (!is_array($blocks)) {
				return false;
			}
			foreach ($blocks as $block) {
				if (!is_array($block) || empty($block['from'])) {
					continue;
				}
				$from = (string) $block['from'];
				$to   = !empty($block['to']) ? (string) $block['to'] : $from;
				if ($day >= $from && $day <= $to) {
					return true;
				}
			}
			return false;
		}
	}
	new MPTBM_Function();
	add_filter('mptbm_search_result_items', array('MPTBM_Function', 'apply_service_area_restriction'), 10, 1);
}
