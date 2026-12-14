<?php
/**
 * eCab staff permission areas (MPTBM_Permissions).
 *
 * The free plugin's screens and admin actions ask MPTBM_Permissions instead of a hard-coded
 * manage_options. On its own the free plugin changes nobody's access: administrators hold every
 * area, shop managers keep Vehicles & Pricing, nobody else gets anything. E-cab Pro's Roles &
 * Permissions screen grants areas per role.
 *
 * Creates a throwaway role and user and removes them.
 *
 * Run with: wp --path=/var/www/html/magepeople eval-file wp-content/plugins/ecab-taxi-booking-manager/tests/permissions.php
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

if (!class_exists('MPTBM_Permissions')) {
	WP_CLI::error('MPTBM_Permissions is not loaded.');
}

$role_slug = 'zz_mptbm_perm_' . strtolower(wp_generate_password(5, false));
$users     = array();

try {
	/* 1. Areas and capabilities. */
	$areas = MPTBM_Permissions::areas();
	$check(6 === count($areas), 'Expected six areas, got ' . count($areas));
	$check('manage_mptbm_transportation' === MPTBM_Permissions::cap('vehicles'), 'Vehicles must keep manage_mptbm_transportation (existing grants).');
	$check('mptbm_manage_bookings' === MPTBM_Permissions::cap('bookings'), 'Bookings capability changed.');
	$check('manage_options' === MPTBM_Permissions::cap('nope'), 'An unknown area does not fail closed to manage_options.');
	$check(count(MPTBM_Permissions::all_caps()) === count($areas), 'all_caps() does not list one capability per area.');
	foreach ($areas as $area => $def) {
		$check(is_string($def[1] ?? null) && '' !== $def[1] && is_string($def[2] ?? null), "Area {$area} has no label or description.");
	}

	/* 2. Defaults: nobody gains anything from the free plugin. */
	$admin = (int) (get_users(array('role' => 'administrator', 'number' => 1, 'fields' => 'ID'))[0] ?? 0);
	$check($admin > 0, 'No administrator (test setup).');
	foreach (array_keys($areas) as $area) {
		$check(MPTBM_Permissions::can($area, $admin), "Administrators lack the {$area} area.");
	}
	if (get_role('shop_manager')) {
		$shop = (int) wp_insert_user(array('user_login' => 'zzperm_shop_' . wp_generate_password(5, false), 'user_pass' => wp_generate_password(24), 'user_email' => 'zzperm-shop-' . wp_generate_password(5, false) . '@example.test', 'role' => 'shop_manager'));
		$users[] = $shop;
		$check(MPTBM_Permissions::can('vehicles', $shop), 'Shop managers lost Vehicles & Pricing.');
		foreach (array('bookings', 'drivers', 'reports', 'payouts', 'settings') as $area) {
			$check(!MPTBM_Permissions::can($area, $shop), "Shop managers gained {$area} by default.");
		}
	}
	$sub = (int) wp_insert_user(array('user_login' => 'zzperm_sub_' . wp_generate_password(5, false), 'user_pass' => wp_generate_password(24), 'user_email' => 'zzperm-sub-' . wp_generate_password(5, false) . '@example.test', 'role' => 'subscriber'));
	$users[] = $sub;
	$check(!MPTBM_Permissions::is_staff($sub), 'A subscriber counts as eCab staff.');

	/* 3. A role given one area gets exactly that area. */
	add_role($role_slug, 'ZZ Perm', array('read' => true, MPTBM_Permissions::cap('bookings') => true));
	$staff = (int) wp_insert_user(array('user_login' => 'zzperm_ops_' . wp_generate_password(5, false), 'user_pass' => wp_generate_password(24), 'user_email' => 'zzperm-ops-' . wp_generate_password(5, false) . '@example.test', 'role' => $role_slug));
	$users[] = $staff;
	$check(MPTBM_Permissions::can('bookings', $staff) && MPTBM_Permissions::is_staff($staff), 'A role with the Bookings area cannot use it.');
	foreach (array('drivers', 'vehicles', 'reports', 'payouts', 'settings') as $area) {
		$check(!MPTBM_Permissions::can($area, $staff), "The Bookings area also opened {$area}.");
	}
	$check(!user_can($staff, 'manage_options') && !user_can($staff, 'edit_posts'), 'An area capability widened WordPress capabilities.');

	/* 4. WooCommerce lets eCab staff into wp-admin, nobody else. */
	wp_set_current_user($staff);
	$check(false === apply_filters('woocommerce_prevent_admin_access', true), 'WooCommerce still keeps eCab staff out of wp-admin.');
	wp_set_current_user($sub);
	$check(true === apply_filters('woocommerce_prevent_admin_access', true), 'A subscriber was let into wp-admin.');
	wp_set_current_user(0);

	/* 5. Settings tabs: options.php for the Settings area, never custom site CSS or WordPress settings. */
	MPTBM_Permissions::settings_page_capability();
	$groups = MPTBM_Permissions::settings_groups();
	$check(!in_array('mp_add_custom_css', $groups, true), 'Custom site CSS is open to the Settings area.');
	foreach ($groups as $group) {
		$check(0 === strpos($group, 'mptbm_') || in_array($group, array('mp_global_settings', 'mp_style_settings'), true), "A non-eCab settings group was opened: {$group}");
		$check(MPTBM_Permissions::cap('settings') === apply_filters('option_page_capability_' . $group, 'manage_options'), "options.php does not accept the Settings area for {$group}.");
	}
	foreach (array('general', 'reading', 'mp_add_custom_css', 'woocommerce') as $group) {
		$check('manage_options' === apply_filters('option_page_capability_' . $group, 'manage_options'), "options.php capability changed for {$group}.");
	}

	/* 6. Free screens ask the right area. */
	$sources = array(
		'Admin/MPTBM_Booking_List_Free.php'      => "MPTBM_Permissions::cap('bookings')",
		'Admin/MPTBM_Analytics_Dashboard.php'    => "MPTBM_Permissions::cap('reports')",
		'Admin/MPTBM_Transportation.php'         => "MPTBM_Permissions::cap('vehicles')",
		'Admin/MPTBM_Settings_Global.php'        => "MPTBM_Permissions::cap('settings')",
		'Admin/MPTBM_Wc_Checkout_Fields.php'     => "MPTBM_Permissions::cap('settings')",
		'Admin/MPTBM_App_Notifications.php'      => "MPTBM_Permissions::cap('settings')",
	);
	foreach ($sources as $file => $needle) {
		$code = (string) file_get_contents(MPTBM_PLUGIN_DIR . '/' . $file);
		$check(false !== strpos($code, $needle), "{$file} no longer asks {$needle}.");
	}
	$api = (string) file_get_contents(MPTBM_PLUGIN_DIR . '/Admin/MPTBM_API_Documentation.php');
	$check(false === strpos($api, 'MPTBM_Permissions::'), 'REST API keys left administrator-only control.');
} catch (Throwable $e) {
	$failures[] = get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
} finally {
	wp_set_current_user(0);
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ($users as $id) {
		wp_delete_user($id);
	}
	remove_role($role_slug);
}

if ($failures) {
	WP_CLI::error(sprintf("%d of %d permission checks failed:\n- %s", count($failures), $checks, implode("\n- ", $failures)));
}
WP_CLI::success(sprintf('All %d permission checks passed.', $checks));
