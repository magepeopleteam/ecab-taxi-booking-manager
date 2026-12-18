<?php
/*
 * @Author 		engr.sumonazma@gmail.com
 * Copyright: 	mage-people.com
 */
if (!defined('ABSPATH')) {
    die;
} // Cannot access pages directly.
if (!class_exists('MPTBM_Dependencies')) {
    class MPTBM_Dependencies
    {
	public function __construct()
	{
		add_action('init', array($this, 'language_load'));
		$this->load_file();
		$this->init_rest_api();
		add_action('admin_enqueue_scripts', array($this, 'admin_enqueue'), 80);
		add_action('wp_enqueue_scripts', array($this, 'frontend_enqueue'), 80);
		// Runs last so every other theme/plugin has already registered its scripts.
		add_action('wp_enqueue_scripts', array($this, 'prevent_duplicate_google_maps_api'), 9999);
		add_action('admin_enqueue_scripts', array($this, 'prevent_duplicate_google_maps_api'), 9999);
		add_action('admin_head', array($this, 'js_constant'), 5);
		add_action('wp_head', array($this, 'js_constant'), 5);
		
		// Add AJAX handler for OpenStreetMap search
		add_action('wp_ajax_mptbm_osm_search', array($this, 'osm_search_proxy'));
		add_action('wp_ajax_nopriv_mptbm_osm_search', array($this, 'osm_search_proxy'));

		// Display-only stop markers on Google Maps still geocode from the
		// browser (a server-side call would silently fail for the common,
		// more secure HTTP-referrer-restricted map key), but caching the
		// result server-side means only the FIRST visitor to ever request a
		// given name+area pays for that Google Geocoding call - everyone
		// after gets a free cache hit, same safety property as OSM's proxy.
		add_action('wp_ajax_mptbm_geocode_cache_get', array($this, 'geocode_cache_get'));
		add_action('wp_ajax_nopriv_mptbm_geocode_cache_get', array($this, 'geocode_cache_get'));
		add_action('wp_ajax_mptbm_geocode_cache_set', array($this, 'geocode_cache_set'));
		add_action('wp_ajax_nopriv_mptbm_geocode_cache_set', array($this, 'geocode_cache_set'));
		
		// Whitelist Google Maps script from CookieAdmin
		add_filter('script_loader_tag', array('MPTBM_Function', 'whitelist_google_maps_script'), 20, 3);
	}
        public function language_load(): void
        {
            $plugin_dir = basename(dirname(__DIR__)) . "/languages/";
            load_plugin_textdomain('ecab-taxi-booking-manager', false, $plugin_dir);
        }
		private function load_file(): void
		{
			require_once MPTBM_PLUGIN_DIR . '/inc/MPTBM_Permissions.php';
			require_once MPTBM_PLUGIN_DIR . '/inc/MPTBM_Function.php';
			require_once MPTBM_PLUGIN_DIR . '/inc/MPTBM_Payment_Status_Checker.php';
			require_once MPTBM_PLUGIN_DIR . '/inc/MPTBM_Booking_Mode.php';
			require_once MPTBM_PLUGIN_DIR . '/inc/MPTBM_Query.php';
			require_once MPTBM_PLUGIN_DIR . '/inc/MPTBM_Layout.php';
			require_once MPTBM_PLUGIN_DIR . '/inc/MPTBM_Rest_Api.php';
			require_once MPTBM_PLUGIN_DIR . '/inc/MPTBM_App_Form.php';
			require_once MPTBM_PLUGIN_DIR . '/inc/MPTBM_App_Quote.php';
			require_once MPTBM_PLUGIN_DIR . '/inc/MPTBM_App_Places.php';
			require_once MPTBM_PLUGIN_DIR . '/inc/MPTBM_Pickup_Code.php';
			require_once MPTBM_PLUGIN_DIR . '/inc/MPTBM_App_Booking.php';
			require_once MPTBM_PLUGIN_DIR . '/inc/MPTBM_App_Push.php';
			require_once MPTBM_PLUGIN_DIR . '/inc/MPTBM_App_Push_Broadcast.php';
			require_once MPTBM_PLUGIN_DIR . '/inc/MPTBM_App_Contact.php';
			require_once MPTBM_PLUGIN_DIR . '/inc/MPTBM_App_Api.php';
			// Post types must be registered on frontend, REST and cron requests too.
			require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_CPT.php';
			// Hidden WooCommerce product mirror is only relevant when WooCommerce is active.
			if (MP_Global_Function::check_woocommerce() == 1) {
				require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_Hidden_Product.php';
			}
			require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_Admin.php';
			require_once MPTBM_PLUGIN_DIR . '/Frontend/MPTBM_Frontend.php';
		}
		
		private function init_rest_api(): void
		{
			// Initialize REST API only if enabled
			$api_enabled = MP_Global_Function::get_settings('mptbm_rest_api_settings', 'enable_rest_api', 'no');
			if ($api_enabled === 'yes') {
				new MPTBM_REST_API();
			}
		}
        /**
         * Cache-busting version for a bundled asset: the file's own mtime, so the
         * browser caches it until it actually changes. Replaces time(), which gave a
         * unique ?ver= every request — the asset was never cached and got re-downloaded
         * on every load, showing as a flash of unstyled content until it arrived.
         *
         * @param string $rel Path relative to the plugin root, e.g. 'assets/admin/x.css'.
         * @return string|int
         */
        private function asset_ver($rel)
        {
            $path = MPTBM_PLUGIN_DIR . '/' . ltrim($rel, '/');
            return file_exists($path) ? filemtime($path) : ( defined('MPTBM_PLUGIN_VERSION') ? MPTBM_PLUGIN_VERSION : '1.0' );
        }

        public function global_enqueue()
        {
            $api_key = MP_Global_Function::get_settings('mptbm_map_api_settings', 'gmap_api_key');
            $map_type = MP_Global_Function::get_settings('mptbm_map_api_settings', 'display_map', 'openstreetmap');
            
            // geolib is required for geo-fence checks in choose_vehicles.php regardless of map type
            wp_enqueue_script('mptbm_geoLib', MPTBM_PLUGIN_URL . '/assets/admin/geolib.js', array(), null, true);

            // Check map type FIRST, then decide what to load
            if ($map_type === 'openstreetmap') {
                // OpenStreetMap is selected - load only the map JS without Google Maps API
                wp_enqueue_script('mptbm_admin_map', MPTBM_PLUGIN_URL . '/assets/admin/mptbm_map.js', array('jquery'), $this->asset_ver('assets/admin/mptbm_map.js'), true);
            } elseif ($map_type === 'enable' && $api_key) {
                // Google Maps is selected and API key exists
//                wp_enqueue_script('mptbm_map_api', 'https://maps.googleapis.com/maps/api/js?libraries=places,drawing&language=en&v=weekly&key=' . $api_key, array(), null, true);
                wp_enqueue_script('mptbm_map_api', 'https://maps.googleapis.com/maps/api/js?libraries=places,drawing,geometry&language=en&v=3.64&key=' . $api_key, array(), null, true);
                wp_enqueue_script('mptbm_admin_map', MPTBM_PLUGIN_URL . '/assets/admin/mptbm_map.js', array('mptbm_map_api'), $this->asset_ver('assets/admin/mptbm_map.js'), true);
            } elseif ($map_type === 'enable' && !$api_key) {
                // Google Maps is selected but no API key
                add_action('admin_notices', [$this, 'map_api_not_active']);
            }
            // If map_type is 'disable', don't load anything
            
            do_action('add_mptbm_common_script');
            wp_enqueue_style('mage-icons', MPTBM_PLUGIN_URL . '/assets/mage-icon/css/mage-icon.css', array(), $this->asset_ver('assets/mage-icon/css/mage-icon.css'));
        }

        /**
         * Google's JS API may only be loaded once per page. Themes and plugins
         * routinely enqueue their own copy - Divi ships a `google-maps-api`
         * handle built from its own Theme Options key, which is blank on most
         * installs and yields `maps/api/js?v=3&key&ver=x`. Two loads on one page
         * trigger Google's "included multiple times" error, and the keyless one
         * raises InvalidKeyMapError against the shared window.google.maps
         * namespace - greying out every map on the page, ours included.
         *
         * Dropping the rival handle outright would break anything declaring it a
         * dependency (Divi's own map module does). So re-register it as a
         * srcless alias of our loader instead: dependents still resolve, no
         * second request goes out, and everyone shares our instance - which
         * carries places+drawing+geometry, a superset of what those modules ask
         * for.
         *
         * Only runs when our own loader is actually on the page, so sites using
         * OpenStreetMap or a disabled map are left completely untouched.
         *
         * @return void
         */
        public function prevent_duplicate_google_maps_api()
        {
            if (!wp_script_is('mptbm_map_api', 'enqueued')) {
                return;
            }
            $scripts = wp_scripts();
            if (!$scripts || empty($scripts->registered)) {
                return;
            }

            // Collect first - re-registering while iterating would mutate the array.
            $duplicates = array();
            foreach ($scripts->registered as $handle => $script) {
                if ('mptbm_map_api' === $handle || empty($script->src)) {
                    continue;
                }
                if (false !== strpos($script->src, 'maps.googleapis.com/maps/api/js')) {
                    $duplicates[$handle] = (array) $script->deps;
                }
            }

            foreach ($duplicates as $handle => $deps) {
                $deps   = array_diff($deps, array($handle, 'mptbm_map_api'));
                $deps[] = 'mptbm_map_api';
                wp_deregister_script($handle);
                // src of false = dependency-only alias; WordPress prints no tag for it.
                wp_register_script($handle, false, array_values($deps), null, true);
            }
        }

        public function admin_enqueue()
        {
            $this->global_enqueue();
            // custom
            wp_enqueue_style('mptbm_admin', MPTBM_PLUGIN_URL . '/assets/admin/mptbm_admin.css', array(), $this->asset_ver('assets/admin/mptbm_admin.css'));
            wp_enqueue_style('admin_style', MPTBM_PLUGIN_URL . '/assets/admin/admin_style.css', array(), $this->asset_ver('assets/admin/admin_style.css'));
            wp_enqueue_style('mptbm_right_side_style', MPTBM_PLUGIN_URL . '/assets/admin/mptbm_right_side_style.css', array(), $this->asset_ver('assets/admin/mptbm_right_side_style.css'));
            wp_enqueue_style('mptbm_taxi_add_edit', MPTBM_PLUGIN_URL . '/assets/admin/mptbm_taxi_add_edit.css', array(), $this->asset_ver('assets/admin/mptbm_taxi_add_edit.css'));
            wp_enqueue_style('mptbm_ex_service', MPTBM_PLUGIN_URL . '/assets/admin/mptbm_ex_service.css', array(), $this->asset_ver('assets/admin/mptbm_ex_service.css'));
            wp_enqueue_style('mptbm_date_and_advanced', MPTBM_PLUGIN_URL . '/assets/admin/mptbm_date_and_advanced.css', array(), $this->asset_ver('assets/admin/mptbm_date_and_advanced.css'));
            // Ensure jQuery UI Sortable is loaded before the add/edit script so drag handles work
            wp_enqueue_script('mptbm_taxi_add_edit', MPTBM_PLUGIN_URL . '/assets/admin/mptbm_taxi_add_edit.js', array('jquery', 'jquery-ui-sortable'), $this->asset_ver('assets/admin/mptbm_taxi_add_edit.js'), true);
            wp_localize_script('mptbm_taxi_add_edit', 'mptbm_editor_l10n', array(
                'ajax_url'                       => admin_url('admin-ajax.php'),
                'required_error'                 => esc_html__('Complete all required driver fields.', 'ecab-taxi-booking-manager'),
                'request_error'                  => esc_html__('The driver could not be added. Please try again.', 'ecab-taxi-booking-manager'),
                'distance_unit'                  => MPTBM_Function::distance_unit_label(),
                'allow_multiple_intercity_areas' => (bool) apply_filters('mptbm_allow_multiple_intercity_areas', false),
            ));
			wp_enqueue_script('mptbm_admin', MPTBM_PLUGIN_URL . '/assets/admin/mptbm_admin.js', array('jquery'), $this->asset_ver('assets/admin/mptbm_admin.js'), true);
			wp_localize_script('mptbm_admin', 'mptbm_admin_security', array(
				'extra_service_nonce' => wp_create_nonce('mptbm_get_extra_service'),
				// The area-pricing save in mptbm_admin.js referenced a global (MPTBM_Ajax)
				// that nothing ever localised, so it threw and the request never left the
				// browser - while the handler itself accepted anything. Both halves are
				// fixed together: the token is issued here and verified in
				// MPTBM_Price_Settings::mptbm_operation_area_price_data_set().
				'operation_area_price_nonce' => wp_create_nonce('mptbm_operation_area_price'),
			));
            wp_enqueue_script('mptbm_tooltip', MPTBM_PLUGIN_URL . '/assets/admin/mptbm_tooltip.js', array('jquery', 'jquery-ui-tooltip'), $this->asset_ver('assets/admin/mptbm_tooltip.js'), true);
            wp_enqueue_script('mptbm_transportation_lists', MPTBM_PLUGIN_URL . '/assets/admin/mptbm_transportation_lists.js', array('jquery'), $this->asset_ver('assets/admin/mptbm_transportation_lists.js'), true);
            wp_enqueue_script('mptbm_right_side_js', MPTBM_PLUGIN_URL . '/assets/admin/mptbm_right_side_js.js', array('jquery'), $this->asset_ver('assets/admin/mptbm_right_side_js.js'), true);
            wp_enqueue_style('mptbm_transportation_lists', MPTBM_PLUGIN_URL . '/assets/admin/mptbm_transportation_lists.css', array(), $this->asset_ver('assets/admin/mptbm_transportation_lists.css'));

            // NOTE: Distance Tier Pricing and Peak Hour Pricing are separate addon
            // plugins (distance-base-tier-pricing-addon-for-taxi-booking,
            // taxi-peak-hour-pricing-addon) that ALREADY enqueue their own
            // admin-*-pricing.css/.js from their own admin_enqueue_scripts hook,
            // correctly scoped to the mptbm_rent post.php/post-new.php screen.
            // This block used to ALSO enqueue bundled duplicate copies of those
            // same files (under different handles, so WordPress had no way to
            // dedupe them) whenever the addon was active — meaning every click
            // handler in either addon's JS was bound twice and fired twice per
            // click, which is what made toggles like "Show Advanced Conditions"
            // appear to switch on and immediately back off again. Removed rather
            // than fixed-in-place since the addons' own enqueue already covers it.

            // No transport templates
            wp_enqueue_script('mptbm-no-transport-templates', MPTBM_PLUGIN_URL . '/assets/admin/js/no-transport-templates.js', array('jquery'), $this->asset_ver('assets/admin/js/no-transport-templates.js'), true);
            
            // Enqueue Leaflet.draw for OpenStreetMap polygon drawing on operation areas page AND settings page
            $screen = get_current_screen();
            $map_type = MP_Global_Function::get_settings('mptbm_map_api_settings', 'display_map', 'openstreetmap');
            
            // Load Leaflet on operation areas edit page OR on settings page where operation areas are selected
            // Also load on mptbm_rent edit pages (which include the ex_opration_setting tab)
            $is_operation_areas_page = ($screen && $screen->post_type === 'mptbm_operate_areas');
            $is_settings_page = ($screen && isset($_GET['page']) && $_GET['page'] === 'mptbm_settings_page');
            $is_rent_page = ($screen && $screen->post_type === 'mptbm_rent');
            $is_locations_screen = ($screen && ($screen->id === 'edit-locations' || $screen->taxonomy === 'locations'));
            $is_routes_page = ($screen && $screen->post_type === 'mptbm_routes');

            if (($is_operation_areas_page || $is_settings_page || $is_rent_page || $is_locations_screen || $is_routes_page)) {
                if ($map_type === 'openstreetmap') {
                    // Leaflet core - must load BEFORE mptbm_admin_map
                    wp_enqueue_style('leaflet', 'https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.css', array(), '1.9.4');
                    wp_enqueue_script('leaflet', 'https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.js', array('jquery'), '1.9.4', false);

                    // Leaflet.draw for polygon drawing - must load AFTER leaflet but BEFORE mptbm_admin_map
                    wp_enqueue_style('leaflet-draw', 'https://cdnjs.cloudflare.com/ajax/libs/leaflet.draw/1.0.4/leaflet.draw.css', array('leaflet'), '1.0.4');
                    wp_enqueue_script('leaflet-draw', 'https://cdnjs.cloudflare.com/ajax/libs/leaflet.draw/1.0.4/leaflet.draw.js', array('leaflet'), '1.0.4', false);

                    // Re-enqueue mptbm_admin_map with Leaflet dependencies
                    wp_deregister_script('mptbm_admin_map');
                    wp_enqueue_script('mptbm_admin_map', MPTBM_PLUGIN_URL . '/assets/admin/mptbm_map.js', array('jquery', 'leaflet', 'leaflet-draw'), $this->asset_ver('assets/admin/mptbm_map.js'), true);
                }
            }

            wp_localize_script('mptbm_admin', 'mptbm_admin_ajax', array(
                'admin_ajax_url' => admin_url('admin-ajax.php'),
                'admin_nonce' => wp_create_nonce('mptbm_osm_search')
            ));
           
            // Trigger the action hook to add additional scripts if needed
            do_action('add_mptbm_admin_script');
        }

        public function frontend_enqueue()
        {
            $this->global_enqueue();
            wp_enqueue_script('wc-checkout');
            //
            wp_enqueue_style('mptbm_style', MPTBM_PLUGIN_URL . '/assets/frontend/mptbm_style.css', array(), time());

            // Single vehicle page (templates/themes/default.php) has its own,
            // fairly large stylesheet - only load it there rather than on every
            // frontend page.
            if (is_singular(MPTBM_Function::get_cpt())) {
                wp_enqueue_style('mptbm_vehicle_page', MPTBM_PLUGIN_URL . '/assets/frontend/mptbm_vehicle_page.css', array('mptbm_style'), time());
            }
            wp_enqueue_script('mptbm_script', MPTBM_PLUGIN_URL . '/assets/frontend/mptbm_script.js', array('jquery'), time(), true);
            wp_enqueue_script('mptbm_registration', MPTBM_PLUGIN_URL . '/assets/frontend/mptbm_registration.js', array('jquery', 'flatpickr'), time(), true);
            wp_enqueue_style('mptbm_registration', MPTBM_PLUGIN_URL . '/assets/frontend/mptbm_registration.css', array(), time());
            // Add Stoppage - kept in its own JS/CSS rather than merged into
            // mptbm_registration.* since it's an independent, separately
            // maintained feature (see Admin/MPTBM_Stoppages_Manager.php).
            wp_enqueue_script('mptbm_stoppages', MPTBM_PLUGIN_URL . '/assets/frontend/mptbm_stoppages.js', array('jquery', 'mptbm_registration'), $this->asset_ver('assets/frontend/mptbm_stoppages.js'), true);
            wp_enqueue_style('mptbm_stoppages', MPTBM_PLUGIN_URL . '/assets/frontend/mptbm_stoppages.css', array(), $this->asset_ver('assets/frontend/mptbm_stoppages.css'));
            wp_localize_script('mptbm_stoppages', 'mptbm_stoppages_i18n', array(
                'add' => esc_html__('Add this stop', 'ecab-taxi-booking-manager'),
                'remove' => esc_html__('Remove this stop', 'ecab-taxi-booking-manager'),
                'free' => esc_html__('Free', 'ecab-taxi-booking-manager'),
                'badges' => array(
                    'most_popular' => esc_html__('Most popular', 'ecab-taxi-booking-manager'),
                    'recommended'  => esc_html__('Recommended', 'ecab-taxi-booking-manager'),
                ),
            ));
			
			// Localize script for AJAX
			wp_localize_script('mptbm_registration', 'mptbm_ajax', array(
				'ajax_url' => admin_url('admin-ajax.php'),
				'osm_nonce' => wp_create_nonce('mptbm_osm_search'),
				'search_nonce' => wp_create_nonce('mptbm_transport_search'),
				'geocode_cache_nonce' => wp_create_nonce('mptbm_geocode_cache'),
				// Strings for the pickup field's "Use my location" link
				// (templates/registration/get_details.php). Kept here rather than
				// hardcoded in the JS so they follow the site's locale like the
				// rest of the booking form.
				'geo_i18n' => array(
					'locating'    => esc_html__('Locating…', 'ecab-taxi-booking-manager'),
					'denied'      => esc_html__('Location permission was denied. Please enter the pickup address manually.', 'ecab-taxi-booking-manager'),
					'unavailable' => esc_html__('Your location could not be determined. Please enter the pickup address manually.', 'ecab-taxi-booking-manager'),
					'not_found'   => esc_html__('No address was found for your current position. Please enter the pickup address manually.', 'ecab-taxi-booking-manager'),
					'outside'     => esc_html__('Your current location is outside the service area.', 'ecab-taxi-booking-manager'),
				),
			));
            
            // Font Awesome for template icons
            wp_enqueue_style('font-awesome', 'https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css', array(), '5.15.4');
            
            // No transport templates styles
            wp_enqueue_style('mptbm-no-transport-templates', MPTBM_PLUGIN_URL . '/assets/frontend/css/no-transport-templates.css', array(), $this->asset_ver('assets/frontend/css/no-transport-templates.css'));
            
            // Enqueue selectWoo (searchable dropdown) if WooCommerce is active
            if (function_exists('WC')) {
                wp_enqueue_script('selectWoo');
                wp_enqueue_style('select2');
            }
            
            do_action('add_mptbm_frontend_script');
        }
        public function js_constant()
        {
?>
            <script type="text/javascript">
                let mp_lat_lng = {
                    lat: <?php echo esc_js(MP_Global_Function::get_settings('mptbm_map_api_settings', 'mp_latitude', '23.81234828905659')); ?>,
                    lng: <?php echo esc_js(MP_Global_Function::get_settings('mptbm_map_api_settings', 'mp_longitude', '90.41069652669002')); ?>
                };
                const mptbm_auto_detect_location = "<?php echo esc_js(MP_Global_Function::get_settings('mptbm_map_api_settings', 'mp_auto_detect_location', 'disable')); ?>";
                const mp_map_options = {
                    componentRestrictions: {
                        country: "<?php echo esc_js(MP_Global_Function::get_settings('mptbm_map_api_settings', 'mp_country', 'BD')); ?>"
                    },
                    fields: ["address_components", "geometry"],
                    types: ["address"],
                }
            </script>
            <?php
        }
		
        public function map_api_not_active()
        {
            // Only show warning if Google Maps is selected (not for OpenStreetMap)
            $display_map = MP_Global_Function::get_settings('mptbm_map_api_settings', 'display_map', 'openstreetmap');
            
            // Only show the warning if Google Maps is specifically enabled
            if ($display_map == 'enable') {
                $gm_api_url = admin_url('edit.php?post_type=mptbm_rent&page=mptbm_settings_page');
                $label = MPTBM_Function::get_name();
            ?>
                <div class="error" style="background:red; color:#fff;">
                    <p>
                        <?php esc_html_e('You Must Add Google Map Api key for E-cab taxi booking manager, Because It is dependent on Google Map. Please enter your Google Maps API key in Plugin Options.', 'ecab-taxi-booking-manager'); ?>
                        <strong style="font-size: 17px;"><?php echo esc_html($label) . '>' . esc_html($label) . ' ' . esc_html__('Settings>Map Api Settings', 'ecab-taxi-booking-manager'); ?></strong>
                        <a class="btn button" href="<?php echo esc_attr($gm_api_url); ?>" target="_blank"><?php esc_html_e('Click Here to get google api key', 'ecab-taxi-booking-manager'); ?></a>
                    </p>
                </div>
<?php
            }
        }
		
		public function osm_search_proxy() {
			
			// Check nonce for security
			check_ajax_referer('mptbm_osm_search', 'nonce');
			
			$query = isset($_REQUEST['q']) ? sanitize_text_field(wp_unslash($_REQUEST['q'])) : '';
			
			if (strlen($query) < 2 || strlen($query) > 120) {
				wp_send_json_error('No search query provided');
				return;
			}

			// Get country restriction settings
			$restrict_to_country = MP_Global_Function::get_settings('mptbm_map_api_settings', 'mp_country_restriction', 'no');
			$country_code = MP_Global_Function::get_settings('mptbm_map_api_settings', 'mp_country', 'BD');

			// Build search parameters
			$search_params = array(
				'q' => $query,
				'limit' => 5,
				'lang' => 'en'
			);
			// Optional proximity bias (e.g. the trip's pickup/dropoff point) so an
			// ambiguous name like "Notre-Dame Cathedral" - which exists in many
			// cities - ranks the one actually near this trip first. Photon treats
			// lat/lon as a soft preference, not a hard filter, so it never causes
			// zero results the way appending a second place name to `q` would.
			if (isset($_REQUEST['lat'], $_REQUEST['lon']) && is_numeric($_REQUEST['lat']) && is_numeric($_REQUEST['lon'])) {
				$bias_lat = (float) $_REQUEST['lat'];
				$bias_lon = (float) $_REQUEST['lon'];
				if ($bias_lat >= -90 && $bias_lat <= 90 && $bias_lon >= -180 && $bias_lon <= 180) {
					$search_params['lat'] = $bias_lat;
					$search_params['lon'] = $bias_lon;
				}
			}
			$cache_key = MPTBM_Function::osm_search_cache_key($search_params, $restrict_to_country, $country_code);
			$cached_results = get_transient($cache_key);
			if (is_array($cached_results)) {
				wp_send_json_success($cached_results);
			}

			// Rate-limit only actual outbound Photon requests (cache hits above
			// never leave the server, so they shouldn't spend this budget) -
			// otherwise re-typing/correcting a query, or another visitor having
			// already searched the same place, silently burns through it.
			$client_ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : 'unknown';
			$rate_key = 'mptbm_osm_rate_' . md5($client_ip);
			$rate = (int) get_transient($rate_key);
			if ($rate >= 60) {
				wp_send_json_error('Too many searches. Please wait and try again.', 429);
			}
			set_transient($rate_key, $rate + 1, 5 * MINUTE_IN_SECONDS);

			// Add country restriction if enabled
			if ($restrict_to_country === 'yes' && !empty($country_code)) {
				// For Bangladesh, we'll rely on server-side filtering since osm_tag might be too restrictive
				// The osm_tag parameter can be too restrictive and block valid results
				// We'll filter results server-side instead
			}
			
			// Use Photon API (OpenStreetMap-based, more lenient)
			$url = 'https://photon.komoot.io/api/?' . http_build_query($search_params);
			
			$response = wp_remote_get($url, array(
				'timeout' => 15,
				'headers' => array(
					'Accept' => 'application/json'
				)
			));
			
			if (is_wp_error($response)) {
				wp_send_json_error($response->get_error_message());
				return;
			}
			
			$status_code = wp_remote_retrieve_response_code($response);
			
			// Check if status is not 200
			if ($status_code !== 200) {
				wp_send_json_error('OpenStreetMap search is temporarily unavailable.');
				return;
			}
			
			$body = wp_remote_retrieve_body($response);
			
			// Check if response looks like HTML (error page)
			if (stripos($body, '<html') !== false || stripos($body, '<!DOCTYPE') !== false) {
				wp_send_json_error('OpenStreetMap returned an error page. Please try again later.');
				return;
			}
			
			$data = json_decode($body, true);
			$json_error = json_last_error();
			
			
			if ($json_error !== JSON_ERROR_NONE) {
				wp_send_json_error('Invalid response from OpenStreetMap: ' . json_last_error_msg());
				return;
			}
			
			if (!is_array($data)) {
				wp_send_json_error('Invalid response format from OpenStreetMap');
				return;
			}
			
			// Convert Photon GeoJSON format to Nominatim-compatible format
			$results = array();
			
			
			if (isset($data['features']) && is_array($data['features'])) {
				foreach ($data['features'] as $feature) {
					$properties = isset($feature['properties']) ? $feature['properties'] : array();
					$coordinates = isset($feature['geometry']['coordinates']) ? $feature['geometry']['coordinates'] : array();
					
					// Additional country filtering if restriction is enabled
					if ($restrict_to_country === 'yes' && !empty($country_code)) {
						$feature_country = isset($properties['countrycode']) ? strtoupper($properties['countrycode']) : '';
						$feature_country_name = isset($properties['country']) ? strtoupper($properties['country']) : '';
						$feature_state = isset($properties['state']) ? strtoupper($properties['state']) : '';
						$feature_city = isset($properties['city']) ? strtoupper($properties['city']) : '';
						
						// Check both country code and country name for better matching
						$country_matches = false;
						
						// Direct country code match
						if (!empty($feature_country) && $feature_country === strtoupper($country_code)) {
							$country_matches = true;
						}
						
						// Country name matching for Bangladesh
						if (!$country_matches && strtoupper($country_code) === 'BD') {
							$bangladesh_names = ['BANGLADESH', 'BD'];
							if (!empty($feature_country_name) && in_array($feature_country_name, $bangladesh_names)) {
								$country_matches = true;
							}
							
							// Also check for Bangladesh cities and states
							$bangladesh_cities = ['DHAKA', 'CHITTAGONG', 'SYLHET', 'RAJSHAHI', 'KHULNA', 'BARISAL', 'RANGPUR', 'COMILLA', 'NARAYANGANJ', 'GAZIPUR'];
							$bangladesh_states = ['DHAKA', 'CHITTAGONG', 'SYLHET', 'RAJSHAHI', 'KHULNA', 'BARISAL', 'RANGPUR', 'DIVISION'];
							
							if (!$country_matches) {
								if (!empty($feature_city) && in_array($feature_city, $bangladesh_cities)) {
									$country_matches = true;
								} elseif (!empty($feature_state) && in_array($feature_state, $bangladesh_states)) {
									$country_matches = true;
								}
							}
						}
						
						// If no country information is available, allow the result for now
						// This helps with cases where the API doesn't provide country info
						if (empty($feature_country) && empty($feature_country_name) && empty($feature_city) && empty($feature_state)) {
							$country_matches = true;
						}
						
						if (!$country_matches) {
							continue; // Skip results from other countries
						}
					}
					
					// Build display name from properties. Name + city is enough to
					// identify a pickup/drop-off for a service operating in one
					// city/country - state and country repeated on every result
					// made addresses needlessly long everywhere they're shown
					// (summary, admin bookings list, order emails, ...). Only
					// fall back to the broader state/country if neither a name
					// nor a city came back, so a legitimately resolvable rural
					// result still shows something instead of "Unknown Location".
					$name_parts = array();
					if (!empty($properties['name'])) $name_parts[] = $properties['name'];
					if (!empty($properties['city'])) $name_parts[] = $properties['city'];
					if (empty($name_parts)) {
						if (!empty($properties['state'])) $name_parts[] = $properties['state'];
						if (!empty($properties['country'])) $name_parts[] = $properties['country'];
					}

					$display_name = !empty($name_parts) ? implode(', ', $name_parts) : 'Unknown Location';
					
					// Photon uses [lon, lat] format, we need to convert to lat/lon
					$results[] = array(
						'display_name' => sanitize_text_field($display_name),
						'lat' => isset($coordinates[1]) ? (float) $coordinates[1] : 0,
						'lon' => isset($coordinates[0]) ? (float) $coordinates[0] : 0,
						'address' => map_deep($properties, 'sanitize_text_field')
					);
				}
			}
			
			set_transient($cache_key, $results, 5 * MINUTE_IN_SECONDS);
			wp_send_json_success($results);
		}

		/**
		 * Shared cache-key builder for the Google geocode cache below - the
		 * bias point is rounded to ~1km precision so nearby searches for the
		 * same trip share one cache entry instead of fragmenting by exact
		 * float coordinates, while still keeping genuinely different cities
		 * (e.g. "Notre-Dame Cathedral" near Paris vs near Montreal) separate.
		 *
		 * 'v2': entries written before geocode_cache_set() verified what it
		 * stores are no longer read, so any wrong one simply expires unused.
		 */
		private function geocode_cache_key($query, $bias_lat, $bias_lon) {
			$rounded_lat = is_numeric($bias_lat) ? round((float) $bias_lat, 2) : '';
			$rounded_lon = is_numeric($bias_lon) ? round((float) $bias_lon, 2) : '';
			return 'mptbm_geocode_v2_' . md5(strtolower($query) . '|' . $rounded_lat . '|' . $rounded_lon);
		}

		/**
		 * Free, no-Google-call lookup a display-only stop marker's client-side
		 * code checks BEFORE calling google.maps.Geocoder() - a cache hit here
		 * means this exact name+area has already been resolved by an earlier
		 * visitor, so this pageview spends no Google Geocoding API quota at all.
		 */
		public function geocode_cache_get() {
			check_ajax_referer('mptbm_geocode_cache', 'nonce');

			$query = isset($_REQUEST['q']) ? sanitize_text_field(wp_unslash($_REQUEST['q'])) : '';
			if (strlen($query) < 2 || strlen($query) > 120) {
				wp_send_json_error('No search query provided');
				return;
			}
			$bias_lat = isset($_REQUEST['lat']) && is_numeric($_REQUEST['lat']) ? (float) $_REQUEST['lat'] : null;
			$bias_lon = isset($_REQUEST['lon']) && is_numeric($_REQUEST['lon']) ? (float) $_REQUEST['lon'] : null;

			$cached = get_transient($this->geocode_cache_key($query, $bias_lat, $bias_lon));
			if (is_array($cached)) {
				wp_send_json_success($cached);
				return;
			}
			wp_send_json_error('Not cached');
		}

		/**
		 * Stores a result the BROWSER already paid for (a real
		 * google.maps.Geocoder() call) so every later visitor asking for the
		 * same name near the same area gets it for free via the cache-get
		 * above instead of triggering another billed Google call.
		 *
		 * The result arrives from an unauthenticated request, and whatever is
		 * stored is served to every later visitor (stop markers, the fixed
		 * route's endpoints, the service-area check), so it is only stored
		 * once the server has matched it to the name itself, searching near
		 * the same bias point the browser used. A result that cannot be
		 * matched - or checked at all - is not stored; that browser keeps
		 * using its own result and the next visitor simply looks it up again.
		 */
		public function geocode_cache_set() {
			check_ajax_referer('mptbm_geocode_cache', 'nonce');

			$query = isset($_REQUEST['q']) ? sanitize_text_field(wp_unslash($_REQUEST['q'])) : '';
			$lat = isset($_REQUEST['result_lat']) ? (float) $_REQUEST['result_lat'] : null;
			$lng = isset($_REQUEST['result_lng']) ? (float) $_REQUEST['result_lng'] : null;
			if (strlen($query) < 2 || strlen($query) > 120 || $lat === null || $lng === null
				|| $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
				wp_send_json_error('Invalid data');
				return;
			}
			$bias_lat = isset($_REQUEST['lat']) && is_numeric($_REQUEST['lat']) ? (float) $_REQUEST['lat'] : null;
			$bias_lon = isset($_REQUEST['lon']) && is_numeric($_REQUEST['lon']) ? (float) $_REQUEST['lon'] : null;
			if (($bias_lat !== null && ($bias_lat < -90 || $bias_lat > 90)) || ($bias_lon !== null && ($bias_lon < -180 || $bias_lon > 180))) {
				wp_send_json_error('Invalid data');
				return;
			}

			$cache_key = $this->geocode_cache_key($query, $bias_lat, $bias_lon);
			// Anyone can call this, so an entry is written once and never replaced: a later
			// visitor cannot move a place another visitor already resolved. The browser only
			// writes after a cache miss, so a hit here means there is nothing to store.
			if (is_array(get_transient($cache_key))) {
				wp_send_json_success(true);
				return;
			}
			// One page view geocodes a handful of stops; cap writes per client so the cache
			// cannot be used to fill the options table.
			$client_ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : 'unknown';
			$rate_key = 'mptbm_geocode_set_' . md5($client_ip);
			$writes = (int) get_transient($rate_key);
			if ($writes >= 30) {
				wp_send_json_error('Too many requests', 429);
				return;
			}
			// Counted before the check below, which may call out to a geocoder: the limit
			// also caps how many of those lookups one client can cause.
			set_transient($rate_key, $writes + 1, HOUR_IN_SECONDS);
			$near = ($bias_lat !== null && $bias_lon !== null) ? array('latitude' => $bias_lat, 'longitude' => $bias_lon) : null;
			$check = MPTBM_Function::verify_place_coordinates($query, array('latitude' => $lat, 'longitude' => $lng), $near);
			if (empty($check['verified'])) {
				wp_send_json_error('Not verified');
				return;
			}
			// Long-lived: a landmark's coordinates don't change, so once one
			// visitor's browser has paid for the lookup there's no reason to
			// make anyone pay for it again for months.
			set_transient($cache_key, array('lat' => $lat, 'lng' => $lng), 90 * DAY_IN_SECONDS);
			wp_send_json_success(true);
		}
    }
    new MPTBM_Dependencies();
}
