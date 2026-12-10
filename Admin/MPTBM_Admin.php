<?php
	/*
   * @Author 		engr.sumonazma@gmail.com
   * Copyright: 	mage-people.com
   */
	if (!defined('ABSPATH')) {
		die;
	} // Cannot access pages directly.
	if (!class_exists('MPTBM_Admin')) {
		class MPTBM_Admin {
			public function __construct() {
			if (is_admin()) {
				$this->load_file();
				// NOTE: MPTBM_Dummy_Import self-instantiates at the bottom of its own
				// file. Instantiating it again here caused the demo popup to render
				// twice (duplicate element IDs broke the progress bar).
				$this->init_api_documentation();
				add_filter('use_block_editor_for_post_type', [$this, 'disable_gutenberg'], 100, 2);
				add_action('upgrader_process_complete', [$this, 'flush_rewrite'], 10, 2);
			}
			}
			public function flush_rewrite($upgrader, $hook_extra) {
				if (!empty($hook_extra['action']) && 'update' === $hook_extra['action']
					&& !empty($hook_extra['type']) && 'plugin' === $hook_extra['type']
					&& !empty($hook_extra['plugins'])
					&& in_array(plugin_basename(MPTBM_PLUGIN_DIR . '/MPTBM_Plugin.php'), (array) $hook_extra['plugins'], true)) {
					flush_rewrite_rules();
				}
			}
			private function load_file(): void {
			require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_Dummy_Import.php';
			require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_CPT.php';
			require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_Taxonomy_Meta.php';
			require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_Status.php';
			require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_Guideline.php';
			require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_App_Notifications.php';
			// Upgrade teaser menu listing Pro-only features. Self-instantiates; internally
			// stands down (never registers its menu) when the Pro plugin is active.
			require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_Pro_Features_Page.php';
			require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_License.php';
			require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_Analytics_Dashboard.php';
			require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_API_Documentation.php';

			require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_Transportation.php';
			require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_Rent_Custom_Editor.php';
			require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_Admin_Shell.php';
			require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_Service_Status_Manager.php';
			require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_Locations_Manager.php';
			require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_Extra_Services_Manager.php';
			require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_Stoppages_Manager.php';
			require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_Operation_Areas_Manager.php';
			require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_Routes_Manager.php';
			// Limited "Bookings" list (upgrade teaser). Self-instantiates; internally stands
			// down when the Pro plugin is active so the Pro unified list takes over.
			require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_Booking_List_Free.php';

				
				//****************Global settings************************//
				require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_Settings_Global.php';
				//****************Taxi settings************************//
				require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_Settings.php';
				require_once MPTBM_PLUGIN_DIR . '/Admin/settings/MPTBM_General_Settings.php';
				require_once MPTBM_PLUGIN_DIR . '/Admin/settings/MPTBM_Price_Settings.php';
				require_once MPTBM_PLUGIN_DIR . '/Admin/settings/MPTBM_Extra_Service.php';
				require_once MPTBM_PLUGIN_DIR . '/Admin/settings/MPTBM_Stoppage_Assignment.php';
				require_once MPTBM_PLUGIN_DIR . '/Admin/settings/MPTBM_Operation_Areas.php';
				require_once MPTBM_PLUGIN_DIR . '/Admin/settings/MPTBM_Date_Settings.php';
				require_once MPTBM_PLUGIN_DIR . '/Admin/settings/MPTBM_Base_Price_Settings.php';
				require_once MPTBM_PLUGIN_DIR . '/Admin/settings/MPTBM_Tax_Settings.php';
                require_once MPTBM_PLUGIN_DIR . '/Admin/settings/MPTBM_taxi_Date_Advanced_Settings.php';
                require_once MPTBM_PLUGIN_DIR . '/Admin/settings/MPTBM_AJax_Handler.php';
                require_once MPTBM_PLUGIN_DIR . '/Admin/settings/MPTBM_Right_Side_Content_Settings.php';
				//****************Payment settings (WooCommerce / Custom Payment)********** */
				// Self-instantiating; methods guard WooCommerce availability internally so
				// the Payments tab renders in both WC and standalone (no-WC) modes.
				require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_WC_Payment_Manager.php';
				require_once MPTBM_PLUGIN_DIR . '/Admin/settings/MPTBM_Payment_Settings.php';
				//****************Woocommerce Checkout*********************** */
				// WooCommerce checkout integration only loads when WooCommerce is active.
				if (MP_Global_Function::check_woocommerce() == 1) {
					require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_Wc_Checkout_Billing.php';
					require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_Wc_Checkout_Fields.php';
					require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_Wc_Checkout_Order.php';
					require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_Wc_Checkout_Settings.php';
					require_once MPTBM_PLUGIN_DIR . '/Admin/MPTBM_Wc_Checkout_Shipping.php';
				}

			}
		public function init_api_documentation() {
			new MPTBM_API_Documentation();
		}
			//************Disable Gutenberg************************//
			/**
			 * The Transportation edit screen always uses the classic editor.
			 *
			 * Its top bar (Public / Private / Save Draft and the Publish button) and the
			 * tabbed settings panel are built on the classic post.php form. In the block
			 * editor the top bar covers the editor's own header and its save actions find
			 * no form to submit, so a vehicle could never be published. The shared
			 * "Disable Block/Gutenberg Editor" setting (also used by sibling MagePeople
			 * plugins for their own post types) therefore no longer applies here, and the
			 * late priority keeps another plugin from switching this screen back.
			 */
			public function disable_gutenberg($current_status, $post_type) {
				if ($post_type === MPTBM_Function::get_cpt()) {
					return false;
				}
				return $current_status;
			}
		}
		new MPTBM_Admin();
	}
