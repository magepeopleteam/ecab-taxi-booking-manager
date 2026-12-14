<?php
/**
 * eCab staff permissions: one capability per admin area.
 *
 * Every eCab screen, admin AJAX action and settings save asks this class instead of a
 * hard-coded manage_options, so a site can let a manager handle bookings, drivers or
 * vehicles without making them an administrator. Administrators (anyone who can
 * manage_options) always hold every area. On its own the free plugin grants nothing new:
 * only the Vehicles area keeps its long-standing default (administrator and shop
 * manager). E-cab Pro adds a Roles & Permissions screen that grants areas per role.
 *
 * @package ecab-taxi-booking-manager
 */
if (!defined('ABSPATH')) {
	die;
}

if (!class_exists('MPTBM_Permissions')) {
	class MPTBM_Permissions
	{
		/** Areas a role can be given, with the capability each one checks. */
		const BOOKINGS = 'bookings';
		const DRIVERS  = 'drivers';
		const VEHICLES = 'vehicles';
		const REPORTS  = 'reports';
		const PAYOUTS  = 'payouts';
		const SETTINGS = 'settings';

		public static function init(): void
		{
			// Administrators always hold every area, whatever their stored role says.
			add_filter('user_has_cap', array(__CLASS__, 'grant_administrators'), 10, 4);
			add_action('admin_init', array(__CLASS__, 'settings_page_capability'), 1);
			// WooCommerce sends users without edit_posts/manage_woocommerce away from wp-admin;
			// eCab staff need wp-admin for the areas they were given.
			add_filter('woocommerce_prevent_admin_access', array(__CLASS__, 'allow_staff_admin_access'), 20);
		}

		/** Whether the current user (or $user) holds at least one eCab area. */
		public static function is_staff($user = null): bool
		{
			foreach (self::all_caps() as $cap) {
				if (null === $user ? current_user_can($cap) : user_can($user, $cap)) {
					return true;
				}
			}
			return false;
		}

		public static function allow_staff_admin_access($prevent)
		{
			return $prevent && !self::is_staff() ? $prevent : false;
		}

		/**
		 * area => capability. No translated text here: capability checks run on user_has_cap,
		 * which WordPress can call before init, and translating that early loads the text
		 * domain too early. The Vehicles area keeps the free plugin's original capability so
		 * existing role grants keep working.
		 */
		public static function caps_map(): array
		{
			$caps = array(
				self::BOOKINGS => 'mptbm_manage_bookings',
				self::DRIVERS  => 'mptbm_manage_drivers',
				self::VEHICLES => 'manage_mptbm_transportation',
				self::REPORTS  => 'mptbm_view_reports',
				self::PAYOUTS  => 'mptbm_manage_payouts',
				self::SETTINGS => 'mptbm_manage_settings',
			);
			return (array) apply_filters('mptbm_permission_caps', $caps);
		}

		/**
		 * area => array(capability, label, description), for screens. Call at init or later
		 * (it translates).
		 */
		public static function areas(): array
		{
			$caps  = self::caps_map();
			$areas = array(
				self::BOOKINGS => array($caps[self::BOOKINGS] ?? 'mptbm_manage_bookings', __('Bookings & Orders', 'ecab-taxi-booking-manager'), __('Booking lists, booking details and status, driver assignment, calendar, dispatch board, new bookings from the admin, booking PDFs and exports.', 'ecab-taxi-booking-manager')),
				self::DRIVERS  => array($caps[self::DRIVERS] ?? 'mptbm_manage_drivers', __('Drivers', 'ecab-taxi-booking-manager'), __('Add, edit and remove driver accounts, assign vehicles to drivers, driver exports.', 'ecab-taxi-booking-manager')),
				self::VEHICLES => array($caps[self::VEHICLES] ?? 'manage_mptbm_transportation', __('Vehicles & Pricing', 'ecab-taxi-booking-manager'), __('Vehicles and their prices, routes, operation areas, locations, stoppages, extra services and ride statuses.', 'ecab-taxi-booking-manager')),
				self::REPORTS  => array($caps[self::REPORTS] ?? 'mptbm_view_reports', __('Reports', 'ecab-taxi-booking-manager'), __('Analytics dashboard and booking reports.', 'ecab-taxi-booking-manager')),
				self::PAYOUTS  => array($caps[self::PAYOUTS] ?? 'mptbm_manage_payouts', __('Driver Payouts', 'ecab-taxi-booking-manager'), __('Driver payout runs, payout history and payout settings.', 'ecab-taxi-booking-manager')),
				self::SETTINGS => array($caps[self::SETTINGS] ?? 'mptbm_manage_settings', __('eCab Settings', 'ecab-taxi-booking-manager'), __('eCab settings, checkout fields, payment and API settings, app notifications, integrations.', 'ecab-taxi-booking-manager')),
			);
			return (array) apply_filters('mptbm_permission_areas', array_intersect_key($areas, $caps));
		}

		/** The capability an area checks ('manage_options' for an unknown area: fail closed). */
		public static function cap(string $area): string
		{
			$caps = self::caps_map();
			return isset($caps[$area]) && is_string($caps[$area]) && '' !== $caps[$area] ? $caps[$area] : 'manage_options';
		}

		/** Whether the current user (or $user) may work in an area. */
		public static function can(string $area, $user = null): bool
		{
			$cap = self::cap($area);
			return null === $user ? current_user_can($cap) : user_can($user, $cap);
		}

		/** Every area capability, for granting and cleaning up. */
		public static function all_caps(): array
		{
			$caps = array_filter(self::caps_map(), static function ($cap) {
				return is_string($cap) && '' !== $cap && 'manage_options' !== $cap;
			});
			return array_values(array_unique($caps));
		}

		/**
		 * user_has_cap: a user who can manage_options holds every eCab area. Only adds area
		 * capabilities, and only for administrators, so no other capability is widened.
		 */
		public static function grant_administrators($allcaps, $caps, $args, $user)
		{
			if (empty($allcaps['manage_options'])) {
				return $allcaps;
			}
			foreach (self::all_caps() as $cap) {
				$allcaps[$cap] = true;
			}
			return $allcaps;
		}

		/**
		 * options.php saves a settings group only for manage_options unless the group says
		 * otherwise. eCab's settings tabs are registered as groups named after their
		 * sections, so allow each of them for the Settings area.
		 */
		public static function settings_page_capability(): void
		{
			foreach (self::settings_groups() as $group) {
				add_filter('option_page_capability_' . $group, array(__CLASS__, 'settings_cap'));
			}
		}

		public static function settings_cap(): string
		{
			return self::cap(self::SETTINGS);
		}

		/** eCab settings groups (section ids) that options.php may save. */
		public static function settings_groups(): array
		{
			$groups = array();
			foreach ((array) apply_filters('mp_settings_sec_reg', array()) as $section) {
				$id = is_array($section) && isset($section['id']) ? (string) $section['id'] : '';
				// Only eCab's own sections: other MagePeople plugins share this filter. Custom
				// site CSS stays with administrators: it styles the whole website.
				if ('' !== $id && (0 === strpos($id, 'mptbm_') || 'mp_global_settings' === $id || 'mp_style_settings' === $id)) {
					$groups[] = $id;
				}
			}
			return (array) apply_filters('mptbm_permission_settings_groups', array_values(array_unique($groups)));
		}
	}
	MPTBM_Permissions::init();
}
