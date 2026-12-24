<?php
	/*
* @Author 		engr.sumonazma@gmail.com
* Copyright: 	mage-people.com
*/
	if (!defined('ABSPATH')) {
		die;
	} // Cannot access pages directly.
	if (!class_exists('MP_Global_Function')) {
		class MP_Global_Function {
			public function __construct() {
				add_action('mp_load_date_picker_js', [$this, 'date_picker_js'], 10, 2);
			}
			public static function query_post_type($post_type, $show = -1, $page = 1): WP_Query {
				$args = array(
					'post_type' => $post_type,
					'posts_per_page' => $show,
					'paged' => $page,
					'post_status' => 'publish'
				);
				return new WP_Query($args);
			}
			public static function get_all_post_id($post_type, $show = -1, $page = 1, $status = 'publish'): array {
				$all_data = get_posts(array(
					'fields' => 'ids',
					'post_type' => $post_type,
					'posts_per_page' => $show,
					'paged' => $page,
					'post_status' => $status
				));
				return array_unique($all_data);
			}
			public static function get_post_info($post_id, $key, $default = '') {
				$data = get_post_meta($post_id, $key, true) ?: $default;
				return self::data_sanitize($data);
			}
			//***********************************//
			public static function get_taxonomy($name) {
				return get_terms(array('taxonomy' => $name, 'hide_empty' => false));
			}
			public static function get_term_meta($meta_id, $meta_key, $default = '') {
				$data = get_term_meta($meta_id, $meta_key, true) ?: $default;
				return self::data_sanitize($data);
			}
			public static function get_all_term_data($term_name, $value = 'name') {
				$all_data = [];
				$taxonomies = self::get_taxonomy($term_name);
				if ($taxonomies && is_array($taxonomies) && sizeof($taxonomies) > 0) {
					foreach ($taxonomies as $taxonomy) {
						$all_data[] = $taxonomy->$value;
					}
				}
				return $all_data;
			}
			//***********************************//
			public static function get_submit_info($key, $default = '') {
				return self::data_sanitize($_POST[$key] ?? $default);
			}
			public static function get_submit_info_get_method($key, $default = '') {
				return self::data_sanitize($_GET[$key] ?? $default);
			}
			public static function data_sanitize($data) {
				if (is_string($data)) {
					// Attempt to unserialize safely
					$unserialized = @unserialize($data, ['allowed_classes' => false]);
					if ($unserialized !== false || $data === 'b:0;') {
						// Recursively sanitize unserialized data
						return self::data_sanitize($unserialized);
					} else {
						// Sanitize string data
						return sanitize_text_field(stripslashes(strip_tags($data)));
					}
				} elseif (is_array($data)) {
					// Recursively sanitize array values
					return array_map([self::class, 'data_sanitize'], $data);
				}
				// Return data as-is for unsupported types
				return $data;
			}
			
			//**************Date related*********************//
			public static function date_picker_format_without_year($key = 'date_format'): string {
				$format = MP_Global_Function::get_settings('mp_global_settings', $key, 'D d M , yy');
				$date_format = 'm-d';
				$date_format = $format == 'yy/mm/dd' ? 'm/d' : $date_format;
				$date_format = $format == 'yy-dd-mm' ? 'd-m' : $date_format;
				$date_format = $format == 'yy/dd/mm' ? 'd/m' : $date_format;
				$date_format = $format == 'dd-mm-yy' ? 'd-m' : $date_format;
				$date_format = $format == 'dd/mm/yy' ? 'd/m' : $date_format;
				$date_format = $format == 'mm-dd-yy' ? 'm-d' : $date_format;
				$date_format = $format == 'mm/dd/yy' ? 'm/d' : $date_format;
				$date_format = $format == 'd M , yy' ? 'j M' : $date_format;
				$date_format = $format == 'D d M , yy' ? 'D j M' : $date_format;
				$date_format = $format == 'M d , yy' ? 'M  j' : $date_format;
				return $format == 'D M d , yy' ? 'D M  j' : $date_format;
			}
			public static function date_picker_format($key = 'date_format'): string {
				$format = MP_Global_Function::get_settings('mp_global_settings', $key, 'D d M , yy');
				$date_format = 'Y-m-d';
				$date_format = $format == 'yy/mm/dd' ? 'Y/m/d' : $date_format;
				$date_format = $format == 'yy-dd-mm' ? 'Y-d-m' : $date_format;
				$date_format = $format == 'yy/dd/mm' ? 'Y/d/m' : $date_format;
				$date_format = $format == 'dd-mm-yy' ? 'd-m-Y' : $date_format;
				$date_format = $format == 'dd/mm/yy' ? 'd/m/Y' : $date_format;
				$date_format = $format == 'mm-dd-yy' ? 'm-d-Y' : $date_format;
				$date_format = $format == 'mm/dd/yy' ? 'm/d/Y' : $date_format;
				$date_format = $format == 'd M , yy' ? 'j M , Y' : $date_format;
				$date_format = $format == 'D d M , yy' ? 'D j M , Y' : $date_format;
				$date_format = $format == 'M d , yy' ? 'M  j, Y' : $date_format;
				return $format == 'D M d , yy' ? 'D M  j, Y' : $date_format;
			}
			public function date_picker_js($selector, $dates) {
				$start_date = $dates[0];
				$end_date = end($dates);
				$fp_format = MP_Global_File_Load::to_flatpickr_format(
					MP_Global_Function::get_settings('mp_global_settings', 'date_format', 'D d M , yy')
				);
				$enable_dates = [];
				foreach ($dates as $date) {
					$enable_dates[] = '"' . date('Y-m-d', strtotime($date)) . '"';
				}
				// flatpickr parses minDate/maxDate/defaultDate strings using the configured
				// dateFormat (e.g. "D j M Y"), not ISO. Passing plain "Y-m-d" strings there
				// makes parsing fail silently and fall back to a bogus January date with every
				// day disabled. JS Date objects skip that parsing step entirely.
				$js_date = function ($date) {
					$ts = strtotime($date);
					return sprintf('new Date(%d, %d, %d)', (int) date('Y', $ts), (int) date('n', $ts) - 1, (int) date('j', $ts));
				};
				?>
				<script>
					jQuery(document).ready(function () {
						function mptbm_try_init_fp() {
							if (typeof jQuery.fn.flatpickr === 'undefined') {
								setTimeout(mptbm_try_init_fp, 100);
								return;
							}
							var availableDates = [<?php echo implode(',', $enable_dates); ?>];
							// Only the plugin's own <input> (an id selector would also match a
							// look-alike element in post content); the options go through
							// mp_flatpickr_safe_options() in mp_script.js so no data-* reaches
							// Flatpickr's innerHTML.
							jQuery("<?php echo esc_attr($selector); ?>").filter('input').each(function () {
								if (this._flatpickr) {
									this._flatpickr.destroy();
								}
								var fpOptions = {
									dateFormat: "<?php echo esc_js($fp_format); ?>",
									minDate: <?php echo $js_date($start_date); ?>,
									maxDate: <?php echo $js_date($end_date); ?>,
									defaultDate: <?php echo $js_date($start_date); ?>,
									appendTo: document.body,
									clickOpens: true,
									disable: [
										function(date) {
											var y = date.getFullYear();
											var m = ('0' + (date.getMonth() + 1)).slice(-2);
											var d = ('0' + date.getDate()).slice(-2);
											var dateStr = y + '-' + m + '-' + d;
											return availableDates.map(function(x){ return x.replace(/"/g,''); }).indexOf(dateStr) === -1;
										}
									],
									enableMonthSelector: true,
									enableYearSelector: true,
									disableMobile: false,
									onChange: mptbm_sync_hidden_date,
									// defaultDate pre-fills the visible field on page load but does NOT
									// fire onChange, so without this the hidden input (what search
									// validation actually reads) stays empty until the user reopens the
									// calendar and reselects -- searching before that silently no-ops.
									// Passed isInitialSync=true (see below) so listeners downstream of
									// the hidden field's "change" event (mptbm_registration.js /
									// mptbm_dual_booking.js) can tell this apart from a real user pick -
									// those also auto-open the pickup-time dropdown as a "guide user to
									// the next field" convenience, which should only happen when the
									// user actually just picked a date, not on every tab load/init.
									onReady: function (selectedDates, dateStr, instance) {
										mptbm_sync_hidden_date(selectedDates, dateStr, instance, true);
									}
								};
								this._flatpickr = flatpickr(this, typeof mp_flatpickr_safe_options === 'function' ? mp_flatpickr_safe_options(this, fpOptions) : fpOptions);
								function mptbm_sync_hidden_date(selectedDates, dateStr, instance, isInitialSync) {
									if (selectedDates.length > 0) {
										var y = selectedDates[0].getFullYear();
										var m = ('0' + (selectedDates[0].getMonth() + 1)).slice(-2);
										var d = ('0' + selectedDates[0].getDate()).slice(-2);
										var isoDate = y + '-' + m + '-' + d;
										jQuery(instance.element).closest('label').find('input[type="hidden"]').val(isoDate).trigger('change', [{ initial: !!isInitialSync }]);
									}
								}
							});
						}
						mptbm_try_init_fp();
					});
				</script>
				<?php
			}
			public static function date_format($date, $format = 'date') {
				$date_format = get_option('date_format');
				$time_format = get_option('time_format');
				$wp_settings = $date_format . '  ' . $time_format;
				//$timezone = wp_timezone_string();
				$timestamp = strtotime($date);
				if ($format == 'date') {
					$date = date_i18n($date_format, $timestamp);
				}
				elseif ($format == 'time') {
					$date = date_i18n($time_format, $timestamp);
				}
				elseif ($format == 'full') {
					$date = date_i18n($wp_settings, $timestamp);
				}
				elseif ($format == 'day') {
					$date = date_i18n('d', $timestamp);
				}
				elseif ($format == 'month') {
					$date = date_i18n('M', $timestamp);
				}
				elseif ($format == 'year') {
					$date = date_i18n('Y', $timestamp);
				}
				else {
					$date = date_i18n($format, $timestamp);
				}
				return $date;
			}
			public static function date_separate_period($start_date, $end_date, $repeat = 1): DatePeriod {
				$repeat = max($repeat, 1);
				$_interval = "P" . $repeat . "D";
				$end_date = date('Y-m-d', strtotime($end_date . ' +1 day'));
				return new DatePeriod(new DateTime($start_date), new DateInterval($_interval), new DateTime($end_date));
			}
			public static function check_time_exit_date($date) {
				if ($date) {
					$parse_date = date_parse($date);
					if (($parse_date['hour'] && $parse_date['hour'] > 0) || ($parse_date['minute'] && $parse_date['minute'] > 0) || ($parse_date['second'] && $parse_date['second'] > 0)) {
						return true;
					}
				}
				return false;
			}
			public static function check_licensee_date($date) {
				if ($date) {
					if ($date == 'lifetime') {
						return esc_html__('Lifetime', 'ecab-taxi-booking-manager');
					}
					else if (strtotime(current_time('Y-m-d H:i')) < strtotime(date('Y-m-d H:i', strtotime($date)))) {
						return MP_Global_Function::date_format($date, 'full');
					}
					else {
						return esc_html__('Expired', 'ecab-taxi-booking-manager');
					}
				}
				return $date;
			}
			public static function sort_date($a, $b) {
				return strtotime($a) - strtotime($b);
			}
			public static function sort_date_array($a, $b) {
				$dateA = strtotime($a['time']);
				$dateB = strtotime($b['time']);
				if ($dateA == $dateB) {
					return 0;
				}
				elseif ($dateA > $dateB) {
					return 1;
				}
				else {
					return -1;
				}
			}
			public static function date_difference($startdate,$enddate) {
				$starttimestamp = strtotime($startdate);
				$endtimestamp = strtotime($enddate);
				$difference = abs($endtimestamp - $starttimestamp)/3600; 
				//return $difference;
				$datetime1 = new DateTime($startdate);
				$datetime2 = new DateTime($enddate);
				$interval = $datetime1->diff($datetime2);
				return $interval->format('%h')."H ".$interval->format('%i')."M";
			}
			//***********************************//
			public static function get_settings( $section, $key, $default = '' ) {
				$options = get_option( $section );
				if ( isset( $options[ $key ] ) ) {
					if ( is_array( $options[ $key ] ) ) {
						if ( ! empty( $options[ $key ] ) ) {
							return $options[ $key ];
						} else {
							return $default;
						}
					} else {
						if ( ! empty( $options[ $key ] ) ) {
							return wp_kses_post( $options[ $key ] );
						} else {
							return $default;
						}
					}
				}
				if ( is_array( $default ) ) {
					return $default;
				} else {
					return wp_kses_post( $default );
				}
			}
			public static function get_style_settings($key, $default = '') {
				return self::get_settings('mp_style_settings', $key, $default);
			}
			public static function get_slider_settings($key, $default = '') {
				return self::get_settings('mp_slider_settings', $key, $default);
			}
			public static function get_licence_settings($key, $default = '') {
				return self::get_settings('mp_basic_license_settings', $key, $default);
			}
			//***********************************//
			public static function price_convert_raw($price) {
				$price = wp_strip_all_tags($price);
				if (!self::use_native_currency_display()) {
					$price = str_replace(get_woocommerce_currency_symbol(), '', $price);
					$price = str_replace(wc_get_price_thousand_separator(), 't_s', $price);
					$price = str_replace(wc_get_price_decimal_separator(), 'd_s', $price);
					$price = str_replace('t_s', '', $price);
					$price = str_replace('d_s', '.', $price);
				} else {
					// Standalone (no WooCommerce): strip the admin-configured symbol +
					// separators (defaults '$', ',', '.') so the raw number parses back
					// out no matter how native_format_amount() rendered it.
					$symbol       = self::native_currency_setting('symbol', '$');
					$thousand_sep = self::native_currency_setting('thousand_separator', ',');
					$decimal_sep  = self::native_currency_setting('decimal_separator', '.');
					$price = str_replace($symbol, '', $price);
					$price = str_replace($thousand_sep, 't_s', $price);
					$price = str_replace($decimal_sep, 'd_s', $price);
					$price = str_replace('t_s', '', $price);
					$price = str_replace('d_s', '.', $price);
				}
				$price = str_replace('&nbsp;', '', $price);
				return max($price, 0);
			}
			//***** Native (non-WooCommerce) currency formatting *****//
			/** Reads a value from the Currency Settings tab (mptbm_currency_settings). */
			public static function native_currency_setting($key, $default = '') {
				return self::get_settings('mptbm_currency_settings', $key, $default);
			}
			/**
			 * Formats a raw amount using the Currency Settings tab (symbol, position,
			 * decimals, separators) -- the standalone counterpart of wc_price(). Falls
			 * back to "$1,234.56" defaults when nothing is configured yet.
			 */
			/**
			 * Resolved native (non-WooCommerce) currency config from the Currency
			 * Settings tab. Read directly from the option rather than via get_settings():
			 * that helper treats a stored 0 / '' as "empty" and returns the default,
			 * which would make 0-decimal currencies (JPY, BDT) and an intentionally
			 * blank thousands separator impossible to set. Shared by both the PHP
			 * formatter and the frontend JS constants so display never drifts.
			 *
			 * @return array{symbol:string,position:string,decimals:int,decimal_separator:string,thousand_separator:string,currency_code:string}
			 */
			public static function native_currency_config(): array {
				$opt = get_option( 'mptbm_currency_settings' );
				$opt = is_array( $opt ) ? $opt : array();
				return array(
					'symbol'             => isset( $opt['symbol'] ) && $opt['symbol'] !== '' ? $opt['symbol'] : '$',
					'position'           => isset( $opt['position'] ) && $opt['position'] !== '' ? $opt['position'] : 'left',
					'decimals'           => isset( $opt['decimals'] ) && $opt['decimals'] !== '' ? max( 0, (int) $opt['decimals'] ) : 2,
					'decimal_separator'  => isset( $opt['decimal_separator'] ) && $opt['decimal_separator'] !== '' ? $opt['decimal_separator'] : '.',
					'thousand_separator' => array_key_exists( 'thousand_separator', $opt ) ? $opt['thousand_separator'] : ',',
					'currency_code'      => isset( $opt['currency_code'] ) && $opt['currency_code'] !== '' ? $opt['currency_code'] : 'USD',
				);
			}
			public static function native_format_amount($amount): string {
				$cfg          = self::native_currency_config();
				$decimals     = $cfg['decimals'];
				$decimal_sep  = $cfg['decimal_separator'];
				$thousand_sep = $cfg['thousand_separator'];
				$symbol       = $cfg['symbol'];
				$position     = $cfg['position'];
				$formatted    = number_format( (float) $amount, $decimals, $decimal_sep, $thousand_sep );
				switch ($position) {
					case 'right':
						return $formatted . $symbol;
					case 'left_space':
						return $symbol . ' ' . $formatted;
					case 'right_space':
						return $formatted . ' ' . $symbol;
					case 'left':
					default:
						return $symbol . $formatted;
				}
			}
			/**
			 * Whether prices should display (and format) through the Custom Payment
			 * Currency Settings tab instead of WooCommerce's own currency.
			 *
			 * WooCommerce being installed/active (check_woocommerce()) is NOT the same
			 * question as which flow is actually taking bookings (MPTBM_Booking_Mode) -
			 * a site can have WooCommerce active (so check_woocommerce() === 1) while
			 * Booking Mode is set to Custom Payment, in which case bookings are charged
			 * in whatever Currency Code that mode is configured with - but prices were
			 * still being displayed in WooCommerce's currency regardless, since both
			 * format_price() and wc_price() below only ever checked WooCommerce's own
			 * active/installed state. Guarded on class_exists() since MP_Global_Function
			 * is shared with other mage-people plugins that don't have this class.
			 */
			private static function use_native_currency_display(): bool {
				if (class_exists('MPTBM_Booking_Mode')) {
					return MPTBM_Booking_Mode::get_mode() === MPTBM_Booking_Mode::CUSTOM;
				}
				return self::check_woocommerce() !== 1;
			}
			/**
			 * WooCommerce-safe price formatter for display.
			 * Uses wc_price() when the WooCommerce flow is actually taking bookings,
			 * otherwise formats through the Currency Settings tab so standalone/Custom
			 * Payment prices carry that mode's configured symbol/position instead of
			 * WooCommerce's own currency.
			 */
			public static function format_price($price) {
				if (!self::use_native_currency_display() && function_exists('wc_price')) {
					return wc_price($price);
				}
				return self::native_format_amount($price);
			}
			public static function wc_price($post_id, $price, $args = array()): string {
				if (self::use_native_currency_display()) {
					// Custom Payment (or no WooCommerce at all): format through the
					// Currency Settings tab so the symbol, position and separators the
					// admin chose there are honoured - WooCommerce's own tax/currency
					// logic below doesn't apply to a booking that flow never processes.
					if ('' === $price) {
						return '';
					}
					return self::native_format_amount($price);
				}
				
				$num_of_decimal = get_option('woocommerce_price_num_decimals', 2);
				$args = wp_parse_args($args, array(
					'qty' => '',
					'price' => '',
				));
				$_product = self::get_post_info($post_id, 'link_wc_product', $post_id);
				$product = wc_get_product($_product);
				$qty = '' !== $args['qty'] ? max(0.0, (float)$args['qty']) : 1;
				$tax_with_price = get_option('woocommerce_tax_display_shop');
				if ('' === $price) {
					return '';
				}
				elseif (empty($qty)) {
					return 0.0;
				}
				$line_price = (float)$price * (int)$qty;
				$return_price = $line_price;
				if ($product) {
					$tax_status = get_post_meta($post_id, '_tax_status', true) ?: 'none';
					$tax_class = get_post_meta($post_id, '_tax_class', true) ?: '';
					if ($tax_class === 'standard') {
						$tax_class = '';
					}
					$product->set_tax_status($tax_status);
					$product->set_tax_class($tax_class);

				}
				if ($product && $product->is_taxable()) {
					if (!wc_prices_include_tax()) {
						$tax_rates = WC_Tax::get_rates($product->get_tax_class());
						$taxes = WC_Tax::calc_tax($line_price, $tax_rates);
						if ('yes' === get_option('woocommerce_tax_round_at_subtotal')) {
							$taxes_total = array_sum($taxes);
						}
						else {
							$taxes_total = array_sum(array_map('wc_round_tax_total', $taxes));
						}
						$return_price = $tax_with_price == 'excl' ? round($line_price, $num_of_decimal) : round($line_price + $taxes_total, $num_of_decimal);
					}
					else {
						$tax_rates = WC_Tax::get_rates($product->get_tax_class());
						$base_tax_rates = WC_Tax::get_base_tax_rates($product->get_tax_class('unfiltered'));
						if (!empty(WC()->customer) && WC()->customer->get_is_vat_exempt()) { // @codingStandardsIgnoreLine.
							$remove_taxes = apply_filters('woocommerce_adjust_non_base_location_prices', true) ? WC_Tax::calc_tax($line_price, $base_tax_rates, true) : WC_Tax::calc_tax($line_price, $tax_rates, true);
							if ('yes' === get_option('woocommerce_tax_round_at_subtotal')) {
								$remove_taxes_total = array_sum($remove_taxes);
							}
							else {
								$remove_taxes_total = array_sum(array_map('wc_round_tax_total', $remove_taxes));
							}
							// $return_price = round( $line_price, $num_of_decimal);
							$return_price = round($line_price - $remove_taxes_total, $num_of_decimal);
						}
						else {
							$base_taxes = WC_Tax::calc_tax($line_price, $base_tax_rates, true);
							$modded_taxes = WC_Tax::calc_tax($line_price - array_sum($base_taxes), $tax_rates);
							if ('yes' === get_option('woocommerce_tax_round_at_subtotal')) {
								$base_taxes_total = array_sum($base_taxes);
								$modded_taxes_total = array_sum($modded_taxes);
							}
							else {
								$base_taxes_total = array_sum(array_map('wc_round_tax_total', $base_taxes));
								$modded_taxes_total = array_sum(array_map('wc_round_tax_total', $modded_taxes));
							}
							$return_price = $tax_with_price == 'excl' ? round($line_price - $base_taxes_total, $num_of_decimal) : round($line_price - $base_taxes_total + $modded_taxes_total, $num_of_decimal);
						}
					}
				}
				$return_price = apply_filters('woocommerce_get_price_including_tax', $return_price, $qty, $product);
				$display_suffix = get_option('woocommerce_price_display_suffix') ? get_option('woocommerce_price_display_suffix') : '';
				return wc_price($return_price) . ' ' . $display_suffix;
			}
			public static function get_wc_raw_price($post_id, $price, $args = array()) {
				$price = self::wc_price($post_id, $price, $args = array());
				return self::price_convert_raw($price);
			}
			//***********************************//
			public static function get_image_url($post_id = '', $image_id = '', $size = 'full') {
				if ($post_id) {
					$image_id = get_post_thumbnail_id($post_id);
					$image_id = $image_id ?: self::get_post_info($post_id, 'mp_thumbnail');
				}
				return wp_get_attachment_image_url($image_id, $size);
			}
			public static function get_page_by_slug($slug) {
				if ($pages = get_pages()) {
					foreach ($pages as $page) {
						if ($slug === $page->post_name) {
							return $page;
						}
					}
				}
				return false;
			}
			public static function get_id_by_slug($page_slug) {
				$page = get_page_by_path($page_slug);
				if ($page) {
					return $page->ID;
				} else {
					return null;
				}
			}
			//***********************************//
			public static function check_plugin($plugin_dir_name, $plugin_file): int {
				include_once ABSPATH . 'wp-admin/includes/plugin.php';
				$plugin_dir = ABSPATH . 'wp-content/plugins/' . $plugin_dir_name;
				if (is_plugin_active($plugin_dir_name . '/' . $plugin_file)) {
					return 1;
				}
				elseif (is_dir($plugin_dir)) {
					return 2;
				}
				else {
					return 0;
				}
			}
			public static function check_woocommerce(): int {
				include_once(ABSPATH . 'wp-admin/includes/plugin.php');
				$plugin_dir = ABSPATH . 'wp-content/plugins/woocommerce';
				if (is_plugin_active('woocommerce/woocommerce.php') && self::plugin_loads('woocommerce/woocommerce.php')) {
					return 1;
				}
				elseif (is_dir($plugin_dir)) {
					return 2;
				}
				else {
					return 0;
				}
			}
			/**
			 * True when WordPress loads this plugin in the current request. The active-plugins
			 * option alone is not enough: it still lists a plugin whose folder is gone (deleted
			 * over FTP, or missing during or after a failed update) or that is paused in
			 * recovery mode. WooCommerce loads after this plugin, so its classes cannot be
			 * checked yet; ask WordPress for the list it is loading instead. Cached per request.
			 *
			 * @param string $plugin_file Plugin basename, e.g. 'woocommerce/woocommerce.php'.
			 * @return bool
			 */
			private static function plugin_loads(string $plugin_file): bool {
				static $loads = array();
				if (!isset($loads[$plugin_file])) {
					$path = WP_PLUGIN_DIR . '/' . $plugin_file;
					$loads[$plugin_file] = in_array($path, wp_get_active_and_valid_plugins(), true)
						|| (is_multisite() && function_exists('wp_get_active_network_plugins') && in_array($path, wp_get_active_network_plugins(), true));
				}
				return $loads[$plugin_file];
			}
			public static function get_order_item_meta($item_id, $key): string {
				// Check if WooCommerce is active before accessing WooCommerce tables
				if (self::check_woocommerce() !== 1) {
					return '';
				}
				
				global $wpdb;
				$table_name = $wpdb->prefix . "woocommerce_order_itemmeta";
				$results = $wpdb->get_results($wpdb->prepare("SELECT meta_value FROM $table_name WHERE order_item_id = %d AND meta_key = %s", $item_id, $key));
				foreach ($results as $result) {
					$value = $result->meta_value;
				}
				return $value ?? '';
			}
			public static function check_product_in_cart($post_id) {
				$status = MP_Global_Function::check_woocommerce();
				if ($status == 1) {
					$product_id = MP_Global_Function::get_post_info($post_id, 'link_wc_product');
					foreach (WC()->cart->get_cart() as $cart_item) {
						if ($cart_item['product_id'] == $product_id) {
							return true;
						}
					}
				}
				return false;
			}
			public static function wc_product_sku($product_id) {
				// Check if WooCommerce is active before using WooCommerce functions
				if (self::check_woocommerce() !== 1) {
					return null;
				}
				
				if ($product_id) {
					return new WC_Product($product_id);
				}
				return null;
			}
			//***********************************//
			public static function all_tax_list(): array {
				// Check if WooCommerce is active before accessing WooCommerce tables
				if (self::check_woocommerce() !== 1) {
					return [];
				}
				
				global $wpdb;
				$table_name = $wpdb->prefix . 'wc_tax_rate_classes';
				$result = $wpdb->get_results("SELECT * FROM $table_name");
				$tax_list = [];
				foreach ($result as $tax) {
					$tax_list[$tax->slug] = $tax->name;
				}
				return $tax_list;
			}
			public static function week_day(): array {
				return [
					'monday' => esc_html__('Monday', 'ecab-taxi-booking-manager'),
					'tuesday' => esc_html__('Tuesday', 'ecab-taxi-booking-manager'),
					'wednesday' => esc_html__('Wednesday', 'ecab-taxi-booking-manager'),
					'thursday' => esc_html__('Thursday', 'ecab-taxi-booking-manager'),
					'friday' => esc_html__('Friday', 'ecab-taxi-booking-manager'),
					'saturday' => esc_html__('Saturday', 'ecab-taxi-booking-manager'),
					'sunday' => esc_html__('Sunday', 'ecab-taxi-booking-manager'),
				];
			}
			public static function get_plugin_data($data) {
				$plugin_data = get_plugin_data(__FILE__);
				return $plugin_data[$data];
			}
			public static function array_to_string($array) {
				$ids = '';
				if (sizeof($array) > 0) {
					foreach ($array as $data) {
						if ($data) {
							$ids = $ids ? $ids . ',' . $data : $data;
						}
					}
				}
				return $ids;
			}
			public static function esc_html($string): string {
				$allow_attr = array(
					'input' => [
						'type' => [],
						'class' => [],
						'id' => [],
						'name' => [],
						'value' => [],
						'size' => [],
						'placeholder' => [],
						'min' => [],
						'max' => [],
						'checked' => [],
						'required' => [],
						'disabled' => [],
						'readonly' => [],
						'step' => [],
						'data-default-color' => [],
						'data-price' => [],
					],
					'p' => ['class' => []],
					'img' => ['class' => [], 'id' => [], 'src' => [], 'alt' => [],],
					'fieldset' => [
						'class' => []
					],
					'label' => [
						'for' => [],
						'class' => []
					],
					'select' => [
						'class' => [],
						'name' => [],
						'id' => [],
						'data-price' => [],
					],
					'option' => [
						'class' => [],
						'value' => [],
						'id' => [],
						'selected' => [],
					],
					'textarea' => [
						'class' => [],
						'rows' => [],
						'id' => [],
						'cols' => [],
						'name' => [],
					],
					'h1' => ['class' => [], 'id' => [],],
					'h2' => ['class' => [], 'id' => [],],
					'h3' => ['class' => [], 'id' => [],],
					'h4' => ['class' => [], 'id' => [],],
					'h5' => ['class' => [], 'id' => [],],
					'h6' => ['class' => [], 'id' => [],],
					'a' => ['class' => [], 'id' => [], 'href' => [],],
					'div' => [
						'class' => [],
						'id' => [],
						'data-ticket-type-name' => [],
					],
					'span' => [
						'class' => [],
						'id' => [],
						'data' => [],
						'data-input-change' => [],
					],
					'i' => [
						'class' => [],
						'id' => [],
						'data' => [],
					],
					'table' => [
						'class' => [],
						'id' => [],
						'data' => [],
					],
					'tr' => [
						'class' => [],
						'id' => [],
						'data' => [],
					],
					'td' => [
						'class' => [],
						'id' => [],
						'data' => [],
					],
					'thead' => [
						'class' => [],
						'id' => [],
						'data' => [],
					],
					'tbody' => [
						'class' => [],
						'id' => [],
						'data' => [],
					],
					'th' => [
						'class' => [],
						'id' => [],
						'data' => [],
					],
					'svg' => [
						'class' => [],
						'id' => [],
						'width' => [],
						'height' => [],
						'viewBox' => [],
						'xmlns' => [],
					],
					'g' => [
						'fill' => [],
					],
					'path' => [
						'd' => [],
					],
					'br' => array(),
					'em' => array(),
					'strong' => array(),
				);
				return wp_kses($string, $allow_attr);
			}
			//***********************************//
			public static function license_error_text($response, $license_data, $plugin_name) {
				if (is_wp_error($response) || 200 !== wp_remote_retrieve_response_code($response)) {
					$message = (is_wp_error($response) && !empty($response->get_error_message())) ? $response->get_error_message() : esc_html__('An error occurred, please try again.', 'ecab-taxi-booking-manager');
				}
				else {
					if (false === $license_data->success) {
						switch ($license_data->error) {
							case 'expired':
								$message = esc_html__('Your license key expired on ') . ' ' . date_i18n(get_option('date_format'), strtotime($license_data->expires, current_time('timestamp')));
								break;
							case 'revoked':
								$message = esc_html__('Your license key has been disabled.', 'ecab-taxi-booking-manager');
								break;
							case 'missing':
								$message = esc_html__('Missing license.', 'ecab-taxi-booking-manager');
								break;
							case 'invalid':
								$message = esc_html__('Invalid license.', 'ecab-taxi-booking-manager');
								break;
							case 'site_inactive':
								$message = esc_html__('Your license is not active for this URL.', 'ecab-taxi-booking-manager');
								break;
							case 'item_name_mismatch':
								$message = esc_html__('This appears to be an invalid license key for .', 'ecab-taxi-booking-manager') . ' ' . $plugin_name;
								break;
							case 'no_activations_left':
								$message = esc_html__('Your license key has reached its activation limit.', 'ecab-taxi-booking-manager');
								break;
							default:
								$message = esc_html__('An error occurred, please try again.', 'ecab-taxi-booking-manager');
								break;
						}
					}
					else {
						$payment_id = $license_data->payment_id;
						$expire = $license_data->expires;
						$message = esc_html__('Success, License Key is valid for the plugin', 'ecab-taxi-booking-manager') . ' ' . $plugin_name . ' ' . esc_html__('Your Order id is', 'ecab-taxi-booking-manager') . ' ' . $payment_id . ' ' . $plugin_name . ' ' . esc_html__('Validity of this licenses is', 'ecab-taxi-booking-manager') . ' ' . MP_Global_Function::check_licensee_date($expire);
					}
				}
				return $message;
			}
			//***********************************//
			public static function get_country_list() {
				return array(
					'AF' => 'Afghanistan',
					'AX' => 'Aland Islands',
					'AL' => 'Albania',
					'DZ' => 'Algeria',
					'AS' => 'American Samoa',
					'AD' => 'Andorra',
					'AO' => 'Angola',
					'AI' => 'Anguilla',
					'AQ' => 'Antarctica',
					'AG' => 'Antigua And Barbuda',
					'AR' => 'Argentina',
					'AM' => 'Armenia',
					'AW' => 'Aruba',
					'AU' => 'Australia',
					'AT' => 'Austria',
					'AZ' => 'Azerbaijan',
					'BS' => 'Bahamas',
					'BH' => 'Bahrain',
					'BD' => 'Bangladesh',
					'BB' => 'Barbados',
					'BY' => 'Belarus',
					'BE' => 'Belgium',
					'BZ' => 'Belize',
					'BJ' => 'Benin',
					'BM' => 'Bermuda',
					'BT' => 'Bhutan',
					'BO' => 'Bolivia',
					'BA' => 'Bosnia And Herzegovina',
					'BW' => 'Botswana',
					'BV' => 'Bouvet Island',
					'BR' => 'Brazil',
					'IO' => 'British Indian Ocean Territory',
					'BN' => 'Brunei Darussalam',
					'BG' => 'Bulgaria',
					'BF' => 'Burkina Faso',
					'BI' => 'Burundi',
					'KH' => 'Cambodia',
					'CM' => 'Cameroon',
					'CA' => 'Canada',
					'CV' => 'Cape Verde',
					'KY' => 'Cayman Islands',
					'CF' => 'Central African Republic',
					'TD' => 'Chad',
					'CL' => 'Chile',
					'CN' => 'China',
					'CX' => 'Christmas Island',
					'CC' => 'Cocos (Keeling) Islands',
					'CO' => 'Colombia',
					'KM' => 'Comoros',
					'CG' => 'Congo',
					'CD' => 'Congo, Democratic Republic',
					'CK' => 'Cook Islands',
					'CR' => 'Costa Rica',
					'CI' => 'Cote D\'Ivoire',
					'HR' => 'Croatia',
					'CU' => 'Cuba',
					'CY' => 'Cyprus',
					'CZ' => 'Czech Republic',
					'DK' => 'Denmark',
					'DJ' => 'Djibouti',
					'DM' => 'Dominica',
					'DO' => 'Dominican Republic',
					'EC' => 'Ecuador',
					'EG' => 'Egypt',
					'SV' => 'El Salvador',
					'GQ' => 'Equatorial Guinea',
					'ER' => 'Eritrea',
					'EE' => 'Estonia',
					'ET' => 'Ethiopia',
					'FK' => 'Falkland Islands (Malvinas)',
					'FO' => 'Faroe Islands',
					'FJ' => 'Fiji',
					'FI' => 'Finland',
					'FR' => 'France',
					'GF' => 'French Guiana',
					'PF' => 'French Polynesia',
					'TF' => 'French Southern Territories',
					'GA' => 'Gabon',
					'GM' => 'Gambia',
					'GE' => 'Georgia',
					'DE' => 'Germany',
					'GH' => 'Ghana',
					'GI' => 'Gibraltar',
					'GR' => 'Greece',
					'GL' => 'Greenland',
					'GD' => 'Grenada',
					'GP' => 'Guadeloupe',
					'GU' => 'Guam',
					'GT' => 'Guatemala',
					'GG' => 'Guernsey',
					'GN' => 'Guinea',
					'GW' => 'Guinea-Bissau',
					'GY' => 'Guyana',
					'HT' => 'Haiti',
					'HM' => 'Heard Island & Mcdonald Islands',
					'VA' => 'Holy See (Vatican City State)',
					'HN' => 'Honduras',
					'HK' => 'Hong Kong',
					'HU' => 'Hungary',
					'IS' => 'Iceland',
					'IN' => 'India',
					'ID' => 'Indonesia',
					'IR' => 'Iran, Islamic Republic Of',
					'IQ' => 'Iraq',
					'IE' => 'Ireland',
					'IM' => 'Isle Of Man',
					'IL' => 'Israel',
					'IT' => 'Italy',
					'JM' => 'Jamaica',
					'JP' => 'Japan',
					'JE' => 'Jersey',
					'JO' => 'Jordan',
					'KZ' => 'Kazakhstan',
					'KE' => 'Kenya',
					'KI' => 'Kiribati',
					'KR' => 'Korea',
					'KW' => 'Kuwait',
					'KG' => 'Kyrgyzstan',
					'LA' => 'Lao People\'s Democratic Republic',
					'LV' => 'Latvia',
					'LB' => 'Lebanon',
					'LS' => 'Lesotho',
					'LR' => 'Liberia',
					'LY' => 'Libyan Arab Jamahiriya',
					'LI' => 'Liechtenstein',
					'LT' => 'Lithuania',
					'LU' => 'Luxembourg',
					'MO' => 'Macao',
					'MK' => 'Macedonia',
					'MG' => 'Madagascar',
					'MW' => 'Malawi',
					'MY' => 'Malaysia',
					'MV' => 'Maldives',
					'ML' => 'Mali',
					'MT' => 'Malta',
					'MH' => 'Marshall Islands',
					'MQ' => 'Martinique',
					'MR' => 'Mauritania',
					'MU' => 'Mauritius',
					'YT' => 'Mayotte',
					'MX' => 'Mexico',
					'FM' => 'Micronesia, Federated States Of',
					'MD' => 'Moldova',
					'MC' => 'Monaco',
					'MN' => 'Mongolia',
					'ME' => 'Montenegro',
					'MS' => 'Montserrat',
					'MA' => 'Morocco',
					'MZ' => 'Mozambique',
					'MM' => 'Myanmar',
					'NA' => 'Namibia',
					'NR' => 'Nauru',
					'NP' => 'Nepal',
					'NL' => 'Netherlands',
					'AN' => 'Netherlands Antilles',
					'NC' => 'New Caledonia',
					'NZ' => 'New Zealand',
					'NI' => 'Nicaragua',
					'NE' => 'Niger',
					'NG' => 'Nigeria',
					'NU' => 'Niue',
					'NF' => 'Norfolk Island',
					'MP' => 'Northern Mariana Islands',
					'NO' => 'Norway',
					'OM' => 'Oman',
					'PK' => 'Pakistan',
					'PW' => 'Palau',
					'PS' => 'Palestinian Territory, Occupied',
					'PA' => 'Panama',
					'PG' => 'Papua New Guinea',
					'PY' => 'Paraguay',
					'PE' => 'Peru',
					'PH' => 'Philippines',
					'PN' => 'Pitcairn',
					'PL' => 'Poland',
					'PT' => 'Portugal',
					'PR' => 'Puerto Rico',
					'QA' => 'Qatar',
					'RE' => 'Reunion',
					'RO' => 'Romania',
					'RU' => 'Russian Federation',
					'RW' => 'Rwanda',
					'BL' => 'Saint Barthelemy',
					'SH' => 'Saint Helena',
					'KN' => 'Saint Kitts And Nevis',
					'LC' => 'Saint Lucia',
					'MF' => 'Saint Martin',
					'PM' => 'Saint Pierre And Miquelon',
					'VC' => 'Saint Vincent And Grenadines',
					'WS' => 'Samoa',
					'SM' => 'San Marino',
					'ST' => 'Sao Tome And Principe',
					'SA' => 'Saudi Arabia',
					'SN' => 'Senegal',
					'RS' => 'Serbia',
					'SC' => 'Seychelles',
					'SL' => 'Sierra Leone',
					'SG' => 'Singapore',
					'SK' => 'Slovakia',
					'SI' => 'Slovenia',
					'SB' => 'Solomon Islands',
					'SO' => 'Somalia',
					'ZA' => 'South Africa',
					'GS' => 'South Georgia And Sandwich Isl.',
					'ES' => 'Spain',
					'LK' => 'Sri Lanka',
					'SD' => 'Sudan',
					'SR' => 'Suriname',
					'SJ' => 'Svalbard And Jan Mayen',
					'SZ' => 'Swaziland',
					'SE' => 'Sweden',
					'CH' => 'Switzerland',
					'SY' => 'Syrian Arab Republic',
					'TW' => 'Taiwan',
					'TJ' => 'Tajikistan',
					'TZ' => 'Tanzania',
					'TH' => 'Thailand',
					'TL' => 'Timor-Leste',
					'TG' => 'Togo',
					'TK' => 'Tokelau',
					'TO' => 'Tonga',
					'TT' => 'Trinidad And Tobago',
					'TN' => 'Tunisia',
					'TR' => 'Turkey',
					'TM' => 'Turkmenistan',
					'TC' => 'Turks And Caicos Islands',
					'TV' => 'Tuvalu',
					'UG' => 'Uganda',
					'UA' => 'Ukraine',
					'AE' => 'United Arab Emirates',
					'GB' => 'United Kingdom',
					'US' => 'United States',
					'UM' => 'United States Outlying Islands',
					'UY' => 'Uruguay',
					'UZ' => 'Uzbekistan',
					'VU' => 'Vanuatu',
					'VE' => 'Venezuela',
					'VN' => 'Viet Nam',
					'VG' => 'Virgin Islands, British',
					'VI' => 'Virgin Islands, U.S.',
					'WF' => 'Wallis And Futuna',
					'EH' => 'Western Sahara',
					'YE' => 'Yemen',
					'ZM' => 'Zambia',
					'ZW' => 'Zimbabwe',
				);
			}
		}
		new MP_Global_Function();
	}