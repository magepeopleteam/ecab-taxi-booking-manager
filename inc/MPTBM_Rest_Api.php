<?php
/*
 * @Author: MagePeople Team
 * Copyright: mage-people.com
 */
if (!defined('ABSPATH')) {
    die;
} // Cannot access pages directly.

if (!class_exists('MPTBM_REST_API')) {
    class MPTBM_REST_API {
        
        private $namespace = 'ecab-taxi/v1';
        private $api_keys_table;
        private $api_logs_table;
        /** Per-request memo for validate_api_key(): api key => row|false. */
        private $validated_keys = array();
        
        public function __construct() {
            // Initialize table names first
            $this->init_table_names();
            
            add_action('rest_api_init', array($this, 'register_routes'));
            add_action('init', array($this, 'ensure_database_tables'));
			add_filter('rest_pre_dispatch', array($this, 'check_api_permissions'), 10, 3);
            
            // Add CORS support
            add_action('rest_api_init', array($this, 'add_cors_support'));
            
            // Cleanup old logs daily
			add_action('mptbm_cleanup_api_logs', array($this, 'cleanup_old_api_logs'));
			if (!wp_next_scheduled('mptbm_cleanup_api_logs')) {
				wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'mptbm_cleanup_api_logs');
            }
        }
        
        private function init_table_names() {
            global $wpdb;
            
            $this->api_keys_table = $wpdb->prefix . 'mptbm_api_keys';
            $this->api_logs_table = $wpdb->prefix . 'mptbm_api_logs';
        }
        
        public function ensure_database_tables() {
            global $wpdb;
            
            // Ensure table names are set
            if (empty($this->api_keys_table) || empty($this->api_logs_table)) {
                $this->init_table_names();
            }
            
			if ('2' !== get_option('mptbm_api_schema_version')) {
				if (method_exists('MPTBM_Plugin', 'create_api_tables')) {
					MPTBM_Plugin::create_api_tables();
				} else {
					$this->create_api_tables();
				}
				update_option('mptbm_api_schema_version', '2', false);
				return;
			}

			// Check if tables exist, create them if they don't
            $keys_table_exists = $wpdb->get_var("SHOW TABLES LIKE '{$this->api_keys_table}'");
            $logs_table_exists = $wpdb->get_var("SHOW TABLES LIKE '{$this->api_logs_table}'");
            
            if (!$keys_table_exists || !$logs_table_exists) {
                // Use main plugin method if available, otherwise create locally
                if (method_exists('MPTBM_Plugin', 'create_api_tables')) {
                    MPTBM_Plugin::create_api_tables();
                } else {
                    $this->create_api_tables();
                }
            }
        }
        
        private function create_api_tables() {
            global $wpdb;
            
            $charset_collate = $wpdb->get_charset_collate();
            
            // API Keys table
            $api_keys_sql = "CREATE TABLE {$this->api_keys_table} (
                id int(11) NOT NULL AUTO_INCREMENT,
                user_id int(11) NOT NULL,
                api_key varchar(64) NOT NULL,
                api_secret varchar(255) NOT NULL,
                name varchar(200) NOT NULL,
                permissions text,
                last_used datetime DEFAULT NULL,
                created_at datetime DEFAULT CURRENT_TIMESTAMP,
                expires_at datetime DEFAULT NULL,
                status enum('active','revoked') DEFAULT 'active',
                PRIMARY KEY (id),
                UNIQUE KEY api_key (api_key),
                KEY user_id (user_id),
                KEY status (status)
            ) $charset_collate;";
            
            // API Logs table
            $api_logs_sql = "CREATE TABLE {$this->api_logs_table} (
                id int(11) NOT NULL AUTO_INCREMENT,
                api_key_id int(11) DEFAULT NULL,
                endpoint varchar(255) NOT NULL,
                method varchar(10) NOT NULL,
                request_data text,
                response_code int(3) NOT NULL,
                response_data text,
                ip_address varchar(45) NOT NULL,
                user_agent text,
                created_at datetime DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY api_key_id (api_key_id),
                KEY endpoint (endpoint),
                KEY created_at (created_at)
            ) $charset_collate;";
            
            require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
            dbDelta($api_keys_sql);
            dbDelta($api_logs_sql);
        }
        
        public function register_routes() {
            $settings = MP_Global_Function::get_settings('mptbm_rest_api_settings', 'enable_rest_api', 'no');
            
            if ($settings !== 'yes') {
                return;
            }
            
            // Authentication routes
            register_rest_route($this->namespace, '/auth/generate-key', array(
                'methods' => 'POST',
                'callback' => array($this, 'generate_api_key_endpoint'),
                'permission_callback' => array($this, 'check_admin_permissions'),
                'args' => array(
                    'name' => array(
                        'required' => true,
                        'type' => 'string',
                        'description' => 'Name for the API key'
                    ),
                    'permissions' => array(
                        'required' => false,
                        'type' => 'array',
                        'description' => 'Array of permissions'
                    )
                )
            ));
            
            register_rest_route($this->namespace, '/auth/revoke-key', array(
                'methods' => 'POST',
                'callback' => array($this, 'revoke_api_key_endpoint'),
                'permission_callback' => array($this, 'check_admin_permissions'),
                'args' => array(
                    'api_key' => array(
                        'required' => true,
                        'type' => 'string',
                        'description' => 'API key to revoke'
                    )
                )
            ));
            
            register_rest_route($this->namespace, '/auth/validate-key', array(
                'methods' => array('GET', 'POST'),
                'callback' => array($this, 'validate_api_key_endpoint'),
                'permission_callback' => '__return_true',
                'args' => array(
                    'api_key' => array(
                        'required' => true,
                        'type' => 'string'
					),
					'api_secret' => array(
						'required' => false,
						'type' => 'string'
                    )
                )
            ));
            
            // Taxi management routes
            register_rest_route($this->namespace, '/taxis', array(
                array(
                    'methods' => 'GET',
                    'callback' => array($this, 'get_taxis'),
                    'permission_callback' => array($this, 'check_read_permissions')
                ),
                array(
                    'methods' => 'POST',
                    'callback' => array($this, 'create_taxi'),
                    'permission_callback' => array($this, 'check_write_permissions')
                )
            ));
            
            register_rest_route($this->namespace, '/taxis/(?P<id>\d+)', array(
                array(
                    'methods' => 'GET',
                    'callback' => array($this, 'get_taxi'),
                    'permission_callback' => array($this, 'check_read_permissions')
                ),
                array(
                    'methods' => 'PUT',
                    'callback' => array($this, 'update_taxi'),
                    'permission_callback' => array($this, 'check_write_permissions')
                ),
                array(
                    'methods' => 'DELETE',
                    'callback' => array($this, 'delete_taxi'),
                    'permission_callback' => array($this, 'check_write_permissions')
                )
            ));
            
            register_rest_route($this->namespace, '/taxis/(?P<id>\d+)/availability', array(
                'methods' => 'GET',
                'callback' => array($this, 'check_taxi_availability'),
                'permission_callback' => array($this, 'check_read_permissions')
            ));
            
            register_rest_route($this->namespace, '/taxis/search', array(
                'methods' => array('GET', 'POST'),
                'callback' => array($this, 'search_taxis'),
                'permission_callback' => array($this, 'check_read_permissions')
            ));
            
            // Booking management routes
            register_rest_route($this->namespace, '/bookings', array(
                array(
                    'methods' => 'GET',
                    'callback' => array($this, 'get_bookings'),
                    'permission_callback' => array($this, 'check_read_permissions')
                ),
                array(
                    'methods' => 'POST',
                    'callback' => array($this, 'create_booking'),
                    'permission_callback' => array($this, 'check_write_permissions')
                )
            ));
            
            register_rest_route($this->namespace, '/bookings/(?P<id>\d+)', array(
                array(
                    'methods' => 'GET',
                    'callback' => array($this, 'get_booking'),
                    'permission_callback' => array($this, 'check_read_permissions')
                ),
                array(
                    'methods' => 'PUT',
                    'callback' => array($this, 'update_booking'),
                    'permission_callback' => array($this, 'check_write_permissions')
                ),
                array(
                    'methods' => 'DELETE',
                    'callback' => array($this, 'cancel_booking'),
                    'permission_callback' => array($this, 'check_write_permissions')
                )
            ));
            
            register_rest_route($this->namespace, '/bookings/(?P<id>\d+)/status', array(
                'methods' => 'PUT',
                'callback' => array($this, 'update_booking_status'),
                'permission_callback' => array($this, 'check_write_permissions')
            ));
            
            register_rest_route($this->namespace, '/bookings/calculate-price', array(
                'methods' => 'POST',
                'callback' => array($this, 'calculate_booking_price'),
                'permission_callback' => array($this, 'check_read_permissions')
            ));
            
            // Location and mapping routes
            register_rest_route($this->namespace, '/locations/autocomplete', array(
                'methods' => 'GET',
                'callback' => array($this, 'location_autocomplete'),
                'permission_callback' => array($this, 'check_read_permissions')
            ));
            
            register_rest_route($this->namespace, '/locations/distance', array(
                'methods' => 'POST',
                'callback' => array($this, 'calculate_distance'),
                'permission_callback' => array($this, 'check_read_permissions')
            ));
            
            register_rest_route($this->namespace, '/locations/routes', array(
                'methods' => 'POST',
                'callback' => array($this, 'get_route_information'),
                'permission_callback' => array($this, 'check_read_permissions')
            ));
            
            // Settings routes
            register_rest_route($this->namespace, '/settings/pricing', array(
                'methods' => 'GET',
                'callback' => array($this, 'get_pricing_settings'),
                'permission_callback' => array($this, 'check_read_permissions')
            ));
            
            register_rest_route($this->namespace, '/settings/operational', array(
                'methods' => 'GET',
                'callback' => array($this, 'get_operational_settings'),
                'permission_callback' => array($this, 'check_read_permissions')
            ));
            
            register_rest_route($this->namespace, '/settings/zones', array(
                'methods' => 'GET',
                'callback' => array($this, 'get_operation_zones'),
                'permission_callback' => array($this, 'check_read_permissions')
            ));
        }
        
        // Authentication methods
        public function generate_api_key_endpoint($request) {
            // Additional security check
            if (!current_user_can('manage_options')) {
                return new WP_Error('insufficient_permissions', 'Insufficient permissions to generate API keys', array('status' => 403));
            }
            
            $name = sanitize_text_field($request->get_param('name'));
            
            // Validate name
            if (empty($name) || strlen($name) > 200) {
                return new WP_Error('invalid_name', 'API key name must be between 1 and 200 characters', array('status' => 400));
            }
            
            // Validate and sanitize permissions
            $allowed_permissions = array('read', 'write');
            $permissions = $request->get_param('permissions');
            
            if (!is_array($permissions)) {
                $permissions = array('read');
            }
            
            $permissions = array_intersect($permissions, $allowed_permissions);
            if (empty($permissions)) {
                $permissions = array('read');
            }
            
            // Check if user has permission to create API keys with these capabilities
            $allowed_roles = MP_Global_Function::get_settings('mptbm_rest_api_settings', 'allowed_user_roles', array('administrator'));
            if (!is_array($allowed_roles)) {
                $allowed_roles = array('administrator');
            }
            
            $user = wp_get_current_user();
            $user_roles = $user->roles;
            $has_permission = false;
            
            foreach ($user_roles as $role) {
                if (in_array($role, $allowed_roles)) {
                    $has_permission = true;
                    break;
                }
            }
            
            if (!$has_permission) {
                return new WP_Error('insufficient_role', 'Your user role is not permitted to generate API keys', array('status' => 403));
            }
            
            // Check rate limiting for API key creation (max 5 keys per hour per user)
            if ($this->is_api_key_creation_rate_limited(get_current_user_id())) {
                return new WP_Error('rate_limited', 'Too many API keys created recently. Please wait before creating more.', array('status' => 429));
            }
            
            $api_key = $this->create_api_key(get_current_user_id(), $name, $permissions);
            
            if ($api_key) {
                return new WP_REST_Response(array(
                    'success' => true,
                    'data' => $api_key
                ), 201);
            }
            
            return new WP_Error('api_key_creation_failed', 'Failed to create API key', array('status' => 500));
        }
        
        public function revoke_api_key_endpoint($request) {
            // Security check
            if (!current_user_can('manage_options')) {
                return new WP_Error('insufficient_permissions', 'Insufficient permissions to revoke API keys', array('status' => 403));
            }
            
            $api_key = sanitize_text_field($request->get_param('api_key'));
            
            // Validate API key format
            if (empty($api_key) || !preg_match('/^etbm_[a-zA-Z0-9]{32}$/', $api_key)) {
                return new WP_Error('invalid_api_key', 'Invalid API key format', array('status' => 400));
            }
            
            // Check if user owns this API key or is admin
            if (!$this->user_can_manage_api_key($api_key, get_current_user_id())) {
                return new WP_Error('unauthorized', 'You can only revoke your own API keys', array('status' => 403));
            }
            
            $result = $this->revoke_api_key($api_key);
            
            if ($result) {
                return new WP_REST_Response(array(
                    'success' => true,
                    'message' => 'API key revoked successfully'
                ), 200);
            }
            
            return new WP_Error('api_key_revoke_failed', 'Failed to revoke API key', array('status' => 500));
        }
        
        public function validate_api_key_endpoint($request) {
            $api_key = sanitize_text_field($request->get_param('api_key'));
            
            // Validate API key format
            if (empty($api_key) || !preg_match('/^etbm_[a-zA-Z0-9]{32}$/', $api_key)) {
                return new WP_REST_Response(array(
                    'success' => true,
                    'valid' => false,
                    'message' => 'Invalid API key format'
                ), 200);
            }
            
			$key_data = $this->validate_api_key($api_key);
			$api_secret = $this->get_api_secret_from_request($request);
            
			if ($key_data && $this->validate_api_secret($key_data, $api_secret)) {
                return new WP_REST_Response(array(
                    'success' => true,
                    'valid' => true,
                    'data' => array(
                        'user_id' => $key_data['user_id'],
                        'permissions' => json_decode($key_data['permissions'], true),
                        'last_used' => $key_data['last_used'],
                        'expires_at' => $key_data['expires_at']
                    )
                ), 200);
            }
            
            return new WP_REST_Response(array(
                'success' => true,
                'valid' => false
            ), 200);
        }
        
        private function is_api_key_creation_rate_limited($user_id) {
            global $wpdb;
            
            // Ensure table names are initialized
            if (empty($this->api_keys_table)) {
                $this->init_table_names();
            }
            
            $user_id = absint($user_id);
            if ($user_id <= 0) {
                return true;
            }
            
            $count = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$this->api_keys_table} 
                 WHERE user_id = %d 
                 AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)",
                $user_id
            ));
            
            return ($count >= 5); // Max 5 API keys per hour
        }
        
        private function user_can_manage_api_key($api_key, $user_id) {
            global $wpdb;
            
            // Ensure table names are initialized
            if (empty($this->api_keys_table)) {
                $this->init_table_names();
            }
            
            // Admins can manage all keys
            if (current_user_can('manage_options')) {
                return true;
            }
            
            // Check if user owns the key
            $key_owner = $wpdb->get_var($wpdb->prepare(
                "SELECT user_id FROM {$this->api_keys_table} WHERE api_key = %s",
                $api_key
            ));
            
            return ($key_owner == $user_id);
        }
        
        private function create_api_key($user_id, $name, $permissions) {
            global $wpdb;
            
            // Ensure table names are initialized
            if (empty($this->api_keys_table)) {
                $this->init_table_names();
            }
            
            // Ensure tables exist
            $this->ensure_database_tables();
            
            // Validate and sanitize inputs
            $user_id = absint($user_id);
            if ($user_id <= 0) {
                return false;
            }
            
            $name = sanitize_text_field($name);
            if (strlen($name) > 200) {
                $name = substr($name, 0, 200);
            }
            
            // Validate permissions array
            $allowed_permissions = array('read', 'write');
            if (!is_array($permissions)) {
                $permissions = array('read');
            }
            $permissions = array_intersect($permissions, $allowed_permissions);
            if (empty($permissions)) {
                $permissions = array('read');
            }
            
            $api_key = 'etbm_' . wp_generate_password(32, false);
			$api_secret = wp_generate_password(48, false);
			$api_secret_hash = wp_hash_password($api_secret);
            $expiry_days = absint(MP_Global_Function::get_settings('mptbm_rest_api_settings', 'api_key_expiry', 365));
            $expires_at = $expiry_days > 0 ? gmdate('Y-m-d H:i:s', strtotime("+{$expiry_days} days")) : null;
            
            $result = $wpdb->insert(
                $this->api_keys_table,
                array(
                    'user_id' => $user_id,
                    'api_key' => $api_key,
					'api_secret' => $api_secret_hash,
                    'name' => $name,
                    'permissions' => json_encode($permissions),
                    'expires_at' => $expires_at,
                    'status' => 'active'
                ),
                array('%d', '%s', '%s', '%s', '%s', '%s', '%s')
            );
            
            if ($result) {
                return array(
                    'api_key' => $api_key,
                    'api_secret' => $api_secret,
                    'name' => $name,
                    'permissions' => $permissions,
                    'expires_at' => $expires_at
                );
            }
            
            return false;
        }
        
        private function validate_api_key($api_key) {
            global $wpdb;

            // Authorisation is now established in more than one place per request (the
            // rest_pre_dispatch gate and the route's own permission_callback), which is
            // the point - but the lookup behind it should still happen once. Cached for
            // the request only, so a key revoked mid-request is still rejected next time.
            if (isset($this->validated_keys[$api_key])) {
                return $this->validated_keys[$api_key];
            }

            // Ensure table names are initialized
            if (empty($this->api_keys_table)) {
                $this->init_table_names();
            }

            $key_data = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$this->api_keys_table} 
                 WHERE api_key = %s 
                 AND status = 'active' 
                 AND (expires_at IS NULL OR expires_at > NOW())",
                $api_key
            ), ARRAY_A);
            
            if ($key_data) {
                // Update last used timestamp
                $wpdb->update(
                    $this->api_keys_table,
                    array('last_used' => current_time('mysql')),
                    array('id' => $key_data['id'])
                );

                $this->validated_keys[$api_key] = $key_data;
                return $key_data;
            }

            $this->validated_keys[$api_key] = false;
            return false;
        }
        
        private function revoke_api_key($api_key) {
            global $wpdb;
            
            // Ensure table names are initialized
            if (empty($this->api_keys_table)) {
                $this->init_table_names();
            }
            
            return $wpdb->update(
                $this->api_keys_table,
                array('status' => 'revoked'),
                array('api_key' => $api_key)
            );
        }
        
        /**
         * Does this route belong to our namespace?
         *
         * SECURITY: deliberately case-INSENSITIVE. WP_REST_Server::dispatch() matches
         * registered routes with a case-insensitive pattern ('@^' . $route . '$@i'), so
         * /Ecab-Taxi/v1/taxis reaches exactly the same handler as /ecab-taxi/v1/taxis.
         * A case-sensitive test here therefore did not decide "is this our route" - it
         * decided "did the caller spell it the way we expected", and any other spelling
         * skipped the API-key gate entirely while still being dispatched. That was an
         * unauthenticated read/write bypass of the whole API.
         */
        private function is_plugin_route($route, $suffix = '') {
            return stripos((string) $route, '/' . $this->namespace . '/' . $suffix) === 0;
        }

        /**
         * Establish that a request carries a valid API key holding $required_scope.
         *
         * Called from the per-route permission_callback rather than inferred from the
         * route string: which endpoints are reads and which are writes is already
         * declared at register_rest_route() time, and a declaration cannot be defeated by
         * changing the spelling of the URL. The previous scope test compared the route
         * against a hard-coded list with in_array(..., true), so /Ecab-Taxi/v1/Taxis fell
         * through to 'read' and a read-only key could create records.
         *
         * @return true|WP_Error
         */
        private function authorize_api_request($request, $required_scope) {
            $api_key = $this->get_api_key_from_request($request);

            if (!$api_key) {
                return new WP_Error('missing_api_key', 'API key is required', array('status' => 401));
            }

            $key_data = $this->validate_api_key($api_key);

            if (!$key_data) {
                return new WP_Error('invalid_api_key', 'Invalid or expired API key', array('status' => 401));
            }

            if (!$this->validate_api_secret($key_data, $this->get_api_secret_from_request($request))) {
                return new WP_Error('invalid_api_credentials', 'Invalid API credentials', array('status' => 401));
            }

            $permissions = json_decode((string) $key_data['permissions'], true);
            $permissions = is_array($permissions) ? $permissions : array();

            // A write key implies read: anything allowed to change a record is allowed to
            // see it, and this keeps existing write-only keys working on read routes.
            $granted = in_array($required_scope, $permissions, true)
                || ('read' === $required_scope && in_array('write', $permissions, true));

            if (!$granted) {
                return new WP_Error('insufficient_api_scope', sprintf('This API key does not have %s permission', $required_scope), array('status' => 403));
            }

            return true;
        }

        // Permission checking methods
        public function check_api_permissions($result, $server, $request) {
            // Only check for our API routes
            if (!$this->is_plugin_route($request->get_route())) {
                return $result;
            }

            // Skip auth routes
            if ($this->is_plugin_route($request->get_route(), 'auth/')) {
                return $result;
            }

            // Credentials are re-established per route by the permission callbacks, which
            // also enforce the read/write scope. This pass exists to reject unauthenticated
            // callers early and to rate-limit and log by key.
            $authorized = $this->authorize_api_request($request, 'read');
            if (is_wp_error($authorized)) {
                return $authorized;
            }

            $key_data = $this->validate_api_key($this->get_api_key_from_request($request));
            if (!$key_data) {
                return new WP_Error('invalid_api_key', 'Invalid or expired API key', array('status' => 401));
            }

            $method = strtoupper($request->get_method());

            // Check rate limiting with endpoint-specific limits
			$endpoint = $request->get_route();
			if ($this->is_rate_limited($key_data['id'], $endpoint, $method)) {
                return new WP_Error('rate_limited', 'Rate limit exceeded for this endpoint', array('status' => 429));
            }

            // Log the request
            $this->log_api_request($key_data['id'], $request);

            return $result;
        }
        
        private function get_api_key_from_request($request) {
            $api_key = null;
            
            // Check for API key in header
            $header_key = $request->get_header('X-API-Key');
            if (!empty($header_key)) {
                $api_key = sanitize_text_field($header_key);
            }
            
            // Fallback to query parameter if header not present
            if (empty($api_key)) {
                $param_key = $request->get_param('api_key');
                if (!empty($param_key)) {
                    $api_key = sanitize_text_field($param_key);
                }
            }
            
            // Validate API key format
            if (!empty($api_key) && !preg_match('/^etbm_[a-zA-Z0-9]{32}$/', $api_key)) {
                return null;
            }
            
            return $api_key;
        }

		private function get_api_secret_from_request($request) {
			$secret = $request->get_header('X-API-Secret');
			if (empty($secret)) {
				$secret = $request->get_param('api_secret');
			}
			return is_string($secret) && strlen($secret) <= 200 ? sanitize_text_field($secret) : '';
		}

		private function validate_api_secret($key_data, $provided_secret) {
			if (empty($provided_secret) || empty($key_data['api_secret'])) {
				return false;
			}
			$stored = (string) $key_data['api_secret'];
			if (wp_check_password($provided_secret, $stored)) {
				return true;
			}
			// Migrate keys created before secrets were hashed.
			if (strlen($stored) === 32 && hash_equals($stored, $provided_secret)) {
				global $wpdb;
				$wpdb->update($this->api_keys_table, array('api_secret' => wp_hash_password($provided_secret)), array('id' => absint($key_data['id'])), array('%s'), array('%d'));
				return true;
			}
			return false;
		}
        
        private function is_rate_limited($api_key_id, $endpoint = null, $method = 'GET') {
            $rate_limit_enabled = MP_Global_Function::get_settings('mptbm_rest_api_settings', 'rate_limit_enabled', 'yes');
            
            if ($rate_limit_enabled !== 'yes') {
                return false;
            }
            
            global $wpdb;
            
            // Ensure table names are initialized
            if (empty($this->api_logs_table)) {
                $this->init_table_names();
            }
            
            // Per-endpoint rate limiting
            if ($endpoint) {
                $endpoint_limits = array(
                    'create_booking' => 5, // Max 5 bookings per minute
                    'update_booking' => 10, // Max 10 updates per minute
                    'cancel_booking' => 3, // Max 3 cancellations per minute
                    'calculate_booking_price' => 30, // Max 30 calculations per minute
                    'location_autocomplete' => 60, // Max 60 autocomplete requests per minute
                    'calculate_distance' => 20, // Max 20 distance calculations per minute
                );
                
				$path = preg_replace('#^/' . preg_quote($this->namespace, '#') . '#', '', (string) $endpoint);
				if ($method === 'POST' && $path === '/bookings') {
					$endpoint_slug = 'create_booking';
				} elseif ($method === 'PUT' && preg_match('#^/bookings/\d+(?:/status)?$#', $path)) {
					$endpoint_slug = 'update_booking';
				} elseif ($method === 'DELETE' && preg_match('#^/bookings/\d+$#', $path)) {
					$endpoint_slug = 'cancel_booking';
				} elseif ($path === '/bookings/calculate-price') {
					$endpoint_slug = 'calculate_booking_price';
				} elseif ($path === '/locations/autocomplete') {
					$endpoint_slug = 'location_autocomplete';
				} elseif ($path === '/locations/distance' || $path === '/locations/routes') {
					$endpoint_slug = 'calculate_distance';
				} else {
					$endpoint_slug = '';
				}
                $specific_limit = isset($endpoint_limits[$endpoint_slug]) ? $endpoint_limits[$endpoint_slug] : 50;
                
                $endpoint_count = $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$this->api_logs_table} 
                     WHERE api_key_id = %d 
                     AND endpoint = %s
                     AND created_at > DATE_SUB(NOW(), INTERVAL 1 MINUTE)",
                    $api_key_id,
                    $endpoint
                ));
                
                if ($endpoint_count >= $specific_limit) {
                    return true;
                }
            }
            
            // Global rate limiting
            $global_limit = absint(MP_Global_Function::get_settings('mptbm_rest_api_settings', 'rate_limit_requests', 100));
            
            $total_count = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$this->api_logs_table} 
                 WHERE api_key_id = %d 
                 AND created_at > DATE_SUB(NOW(), INTERVAL 1 MINUTE)",
                $api_key_id
            ));
            
            return $total_count >= $global_limit;
        }
        
        private function log_api_request($api_key_id, $request) {
            $logging_enabled = MP_Global_Function::get_settings('mptbm_rest_api_settings', 'api_logging', 'yes');
            
            if ($logging_enabled !== 'yes') {
                return;
            }
            
            global $wpdb;
            
            // Ensure table names are initialized
            if (empty($this->api_logs_table)) {
                $this->init_table_names();
            }
            
            // Sanitize and limit data to prevent DoS attacks
            $api_key_id = absint($api_key_id);
            $endpoint = sanitize_text_field($request->get_route());
            $method = sanitize_text_field($request->get_method());
            $ip_address = $this->get_client_ip();
            $user_agent = sanitize_text_field(substr($request->get_header('User-Agent') ?: '', 0, 500));
            
            // Sanitize request data and limit size
            $request_params = $request->get_params();
            $sanitized_params = array();
            
			$sensitive_keys = array('api_key', 'api_secret', 'authorization', 'password', 'token', 'secret');
			foreach ($request_params as $key => $value) {
				$sanitized_key = sanitize_key($key);
				if (in_array($sanitized_key, $sensitive_keys, true)) {
					$sanitized_params[$sanitized_key] = '[redacted]';
					continue;
				}
                if (is_array($value)) {
                    $sanitized_params[$sanitized_key] = array_map('sanitize_text_field', $value);
                } else {
                    $sanitized_params[$sanitized_key] = sanitize_text_field($value);
                }
            }
            
            $request_data = wp_json_encode($sanitized_params);
            
            // Limit request data size to prevent DoS
            if (strlen($request_data) > 10000) {
                $request_data = substr($request_data, 0, 10000) . '...[truncated]';
            }
            
            $wpdb->insert(
                $this->api_logs_table,
                array(
                    'api_key_id' => $api_key_id,
                    'endpoint' => $endpoint,
                    'method' => $method,
                    'request_data' => $request_data,
                    'response_code' => 200,
                    'ip_address' => $ip_address,
                    'user_agent' => $user_agent
                ),
                array('%d', '%s', '%s', '%s', '%d', '%s', '%s')
            );
        }
        
        private function get_client_ip() {
            // Start with REMOTE_ADDR as it's most reliable
            $ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '0.0.0.0';
            
            // Check proxy headers only if behind trusted proxy
            $proxy_headers = array(
                'HTTP_X_FORWARDED_FOR',
                'HTTP_X_REAL_IP',
                'HTTP_CLIENT_IP'
            );
            
            foreach ($proxy_headers as $header) {
                if (!empty($_SERVER[$header])) {
                    $proxy_ip = $_SERVER[$header];
                    
                    // Handle comma-separated IPs
                    if (strpos($proxy_ip, ',') !== false) {
                        $ip_list = explode(',', $proxy_ip);
                        $proxy_ip = trim($ip_list[0]);
                    }
                    
                    // Validate IP format
                    if (filter_var($proxy_ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                        $ip = $proxy_ip;
                        break;
                    }
                }
            }
            
            // Final validation and sanitization
            $ip = filter_var($ip, FILTER_VALIDATE_IP);
            return $ip ? $ip : '0.0.0.0';
        }
        
        public function check_admin_permissions($request) {
            return current_user_can('manage_options');
        }
        
        /**
         * These used to return true unconditionally, delegating entirely to the single
         * rest_pre_dispatch gate. That left one check standing between the internet and
         * every endpoint, and when a case-flipped namespace slipped past it there was
         * nothing behind it. A permission_callback is the check WordPress guarantees runs
         * for the route it is registered on, whatever the URL looks like, so the scope
         * each route needs is now enforced here.
         */
        public function check_read_permissions($request) {
            return $this->authorize_api_request($request, 'read');
        }

        public function check_write_permissions($request) {
            return $this->authorize_api_request($request, 'write');
        }
        
        public function add_cors_support() {
            $cors_enabled = MP_Global_Function::get_settings('mptbm_rest_api_settings', 'cors_enabled', 'yes');
            
            if ($cors_enabled !== 'yes') {
                return;
            }
            
			$allowed_origins = MP_Global_Function::get_settings('mptbm_rest_api_settings', 'cors_allowed_origins', '*');
            
            remove_filter('rest_pre_serve_request', 'rest_send_cors_headers');
			add_filter('rest_pre_serve_request', function ($value) use ($allowed_origins) {
				$request_origin = isset($_SERVER['HTTP_ORIGIN']) ? esc_url_raw(wp_unslash($_SERVER['HTTP_ORIGIN'])) : '';
				$origins = array_filter(array_map('trim', explode(',', (string) $allowed_origins)));
				if ('*' === trim((string) $allowed_origins)) {
					header('Access-Control-Allow-Origin: *');
				} elseif ($request_origin && in_array($request_origin, $origins, true)) {
					header('Access-Control-Allow-Origin: ' . $request_origin);
					header('Vary: Origin', false);
				} else {
					return $value;
				}
				header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
				header('Access-Control-Allow-Headers: Authorization, Content-Type, X-API-Key, X-API-Secret');
				if ('*' !== trim((string) $allowed_origins)) {
					header('Access-Control-Allow-Credentials: true');
				}
                header('Content-Type: application/json; charset=utf-8');
                
                return $value;
            });
        }
        
        // Taxi operations
        public function get_taxis($request) {
            // Get request parameters
            $page = $request->get_param('page') ? absint($request->get_param('page')) : 1;
            $per_page = $request->get_param('per_page') ? absint($request->get_param('per_page')) : 10;
            $status = $request->get_param('status') ? sanitize_text_field($request->get_param('status')) : 'publish';
            
            // Ensure per_page is reasonable
            $per_page = min($per_page, 100); // Max 100 per page
            
            // Query for transportation posts
            $args = array(
                'post_type' => MPTBM_Function::get_cpt(), // 'mptbm_rent'
                'post_status' => $status,
                'posts_per_page' => $per_page,
                'paged' => $page,
                'meta_query' => array(
                    'relation' => 'OR',
                    array(
                        'key' => 'mptbm_rent_type',
                        'value' => 'taxi',
                        'compare' => 'LIKE'
                    ),
                    array(
                        'key' => 'mptbm_rent_type',
                        'compare' => 'NOT EXISTS'
                    )
                )
            );
            
            $query = new WP_Query($args);
            $taxis = array();
            
            if ($query->have_posts()) {
                while ($query->have_posts()) {
                    $query->the_post();
                    $post_id = get_the_ID();
                    
                    // Get taxi details
                    $taxi_data = array(
                        'id' => $post_id,
                        'title' => get_the_title(),
                        'description' => get_the_excerpt(),
                        'status' => get_post_status(),
                        'featured_image' => get_the_post_thumbnail_url($post_id, 'full'),
                        'price' => MP_Global_Function::get_post_info($post_id, 'mptbm_rent_price', 0),
                        'max_passengers' => MPTBM_Function::get_feature_passenger($post_id),
                        'max_bags' => MPTBM_Function::get_feature_bag($post_id),
                        'rent_type' => MP_Global_Function::get_post_info($post_id, 'mptbm_rent_type', 'taxi'),
                        'created_date' => get_the_date('Y-m-d H:i:s'),
                        'permalink' => get_permalink($post_id)
                    );
                    
                    // Get categories
                    $categories = get_the_terms($post_id, MPTBM_Function::get_category_slug());
                    if ($categories && !is_wp_error($categories)) {
                        $taxi_data['categories'] = array_map(function($cat) {
                            return array(
                                'id' => $cat->term_id,
                                'name' => $cat->name,
                                'slug' => $cat->slug
                            );
                        }, $categories);
                    } else {
                        $taxi_data['categories'] = array();
                    }
                    
                    $taxis[] = $taxi_data;
                }
                wp_reset_postdata();
            }
            
            // Prepare response with pagination info
            $response_data = array(
                'success' => true,
                'data' => $taxis,
                'pagination' => array(
                    'page' => $page,
                    'per_page' => $per_page,
                    'total_items' => $query->found_posts,
                    'total_pages' => $query->max_num_pages
                ),
                'message' => sprintf(
                    'Found %d taxis (page %d of %d)',
                    count($taxis),
                    $page,
                    $query->max_num_pages
                )
            );
            
            return new WP_REST_Response($response_data, 200);
        }
        
        public function create_taxi($request) {
            // Validate required parameters
            $required_params = array('title', 'price');
            
            foreach ($required_params as $param) {
                if (!$request->get_param($param)) {
                    return new WP_Error('missing_parameter', "Missing required parameter: {$param}", array('status' => 400));
                }
            }
            
            // Sanitize input data
            $title = sanitize_text_field($request->get_param('title'));
            $description = sanitize_textarea_field($request->get_param('description'));
            $price = floatval($request->get_param('price'));
            $max_passengers = absint($request->get_param('max_passengers')) ?: 4;
            $max_bags = absint($request->get_param('max_bags')) ?: 2;
            $featured_image_id = absint($request->get_param('featured_image_id'));
            $categories = $request->get_param('categories') ? array_map('absint', (array) $request->get_param('categories')) : array();
            
            // Create the taxi post
            $taxi_id = wp_insert_post(array(
                'post_type' => MPTBM_Function::get_cpt(),
                'post_title' => $title,
                'post_content' => $description,
                'post_status' => 'publish',
                'post_author' => get_current_user_id()
            ));
            
            if (is_wp_error($taxi_id)) {
                return new WP_Error('taxi_creation_failed', 'Failed to create taxi', array('status' => 500));
            }
            
            // Set taxi metadata
            update_post_meta($taxi_id, 'mptbm_rent_price', $price);
            update_post_meta($taxi_id, 'mptbm_maximum_passenger', $max_passengers);
            update_post_meta($taxi_id, 'mptbm_maximum_bag', $max_bags);
            update_post_meta($taxi_id, 'mptbm_rent_type', 'taxi');
            
            // Set featured image if provided
            if ($featured_image_id) {
                set_post_thumbnail($taxi_id, $featured_image_id);
            }
            
            // Set categories if provided
            if (!empty($categories)) {
                wp_set_object_terms($taxi_id, $categories, MPTBM_Function::get_category_slug());
            }
            
            // Prepare response
            $response_data = array(
                'success' => true,
                'data' => array(
                    'id' => $taxi_id,
                    'title' => $title,
                    'price' => $price,
                    'max_passengers' => $max_passengers,
                    'max_bags' => $max_bags,
                    'permalink' => get_permalink($taxi_id)
                ),
                'message' => 'Taxi created successfully'
            );
            
            return new WP_REST_Response($response_data, 201);
        }
        
        public function get_taxi($request) {
            $taxi_id = $request->get_param('id');
            
            if (!$taxi_id) {
                return new WP_Error('missing_id', 'Taxi ID is required', array('status' => 400));
            }
            
            $taxi_post = get_post(absint($taxi_id));
            
            if (!$taxi_post || $taxi_post->post_type !== MPTBM_Function::get_cpt()) {
                return new WP_Error('taxi_not_found', 'Taxi not found', array('status' => 404));
            }
            
            // Get taxi details
            $taxi_data = array(
                'id' => $taxi_post->ID,
                'title' => $taxi_post->post_title,
                'description' => $taxi_post->post_content,
                'excerpt' => $taxi_post->post_excerpt,
                'status' => $taxi_post->post_status,
                'featured_image' => get_the_post_thumbnail_url($taxi_post->ID, 'full'),
                'price' => MP_Global_Function::get_post_info($taxi_post->ID, 'mptbm_rent_price', 0),
                'max_passengers' => MPTBM_Function::get_feature_passenger($taxi_post->ID),
                'max_bags' => MPTBM_Function::get_feature_bag($taxi_post->ID),
                'rent_type' => MP_Global_Function::get_post_info($taxi_post->ID, 'mptbm_rent_type', 'taxi'),
                'created_date' => $taxi_post->post_date,
                'modified_date' => $taxi_post->post_modified,
                'permalink' => get_permalink($taxi_post->ID),
                'schedule' => MPTBM_Function::get_schedule($taxi_post->ID)
            );
            
            // Get categories
            $categories = get_the_terms($taxi_post->ID, MPTBM_Function::get_category_slug());
            if ($categories && !is_wp_error($categories)) {
                $taxi_data['categories'] = array_map(function($cat) {
                    return array(
                        'id' => $cat->term_id,
                        'name' => $cat->name,
                        'slug' => $cat->slug
                    );
                }, $categories);
            } else {
                $taxi_data['categories'] = array();
            }
            
            $response_data = array(
                'success' => true,
                'data' => $taxi_data
            );
            
            return new WP_REST_Response($response_data, 200);
        }
        
        public function update_taxi($request) {
            $taxi_id = $request->get_param('id');
            
            if (!$taxi_id) {
                return new WP_Error('missing_id', 'Taxi ID is required', array('status' => 400));
            }
            
            $taxi_post = get_post(absint($taxi_id));
            
            if (!$taxi_post || $taxi_post->post_type !== MPTBM_Function::get_cpt()) {
                return new WP_Error('taxi_not_found', 'Taxi not found', array('status' => 404));
            }
            
            // Prepare update data
            $update_data = array(
                'ID' => $taxi_id
            );
            
            // Update fields if provided
            if ($request->get_param('title')) {
                $update_data['post_title'] = sanitize_text_field($request->get_param('title'));
            }
            
            if ($request->get_param('description')) {
                $update_data['post_content'] = sanitize_textarea_field($request->get_param('description'));
            }
            
            if ($request->get_param('status')) {
                $status = sanitize_text_field($request->get_param('status'));
                if (in_array($status, array('publish', 'draft', 'private'))) {
                    $update_data['post_status'] = $status;
                }
            }
            
            // Update the post
            $result = wp_update_post($update_data);
            
            if (is_wp_error($result)) {
                return new WP_Error('update_failed', 'Failed to update taxi', array('status' => 500));
            }
            
            // Update metadata if provided
            if ($request->get_param('price') !== null) {
                update_post_meta($taxi_id, 'mptbm_rent_price', floatval($request->get_param('price')));
            }
            
            if ($request->get_param('max_passengers') !== null) {
                update_post_meta($taxi_id, 'mptbm_maximum_passenger', absint($request->get_param('max_passengers')));
            }
            
            if ($request->get_param('max_bags') !== null) {
                update_post_meta($taxi_id, 'mptbm_maximum_bag', absint($request->get_param('max_bags')));
            }
            
            // Update featured image if provided
            if ($request->get_param('featured_image_id') !== null) {
                $image_id = absint($request->get_param('featured_image_id'));
                if ($image_id > 0) {
                    set_post_thumbnail($taxi_id, $image_id);
                } else {
                    delete_post_thumbnail($taxi_id);
                }
            }
            
            // Update categories if provided
            if ($request->get_param('categories') !== null) {
                $categories = array_map('absint', (array) $request->get_param('categories'));
                wp_set_object_terms($taxi_id, $categories, MPTBM_Function::get_category_slug());
            }
            
            $response_data = array(
                'success' => true,
                'message' => 'Taxi updated successfully',
                'data' => array(
                    'id' => $taxi_id,
                    'permalink' => get_permalink($taxi_id)
                )
            );
            
            return new WP_REST_Response($response_data, 200);
        }
        
        public function delete_taxi($request) {
            $taxi_id = $request->get_param('id');
            
            if (!$taxi_id) {
                return new WP_Error('missing_id', 'Taxi ID is required', array('status' => 400));
            }
            
            $taxi_post = get_post(absint($taxi_id));
            
            if (!$taxi_post || $taxi_post->post_type !== MPTBM_Function::get_cpt()) {
                return new WP_Error('taxi_not_found', 'Taxi not found', array('status' => 404));
            }
            
			$active_bookings = get_posts(array(
				'post_type'      => 'mptbm_booking',
				'post_status'    => array('publish', 'pending', 'private', 'draft'),
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => array(
					array('key' => 'mptbm_id', 'value' => $taxi_id, 'compare' => '='),
					array('key' => 'mptbm_order_status', 'value' => array('cancelled', 'refunded', 'failed'), 'compare' => 'NOT IN'),
				),
			));
            
			if (!empty($active_bookings)) {
                return new WP_Error('taxi_has_bookings', 'Cannot delete taxi with active bookings', array('status' => 409));
            }
            
            // Delete the taxi
            $result = wp_delete_post($taxi_id, true);
            
            if (!$result) {
                return new WP_Error('delete_failed', 'Failed to delete taxi', array('status' => 500));
            }
            
            $response_data = array(
                'success' => true,
                'message' => 'Taxi deleted successfully',
                'data' => array(
                    'id' => $taxi_id
                )
            );
            
            return new WP_REST_Response($response_data, 200);
        }
        
        public function check_taxi_availability($request) {
            $taxi_id = $request->get_param('id');
            $pickup_date = sanitize_text_field($request->get_param('pickup_date'));
            $pickup_time = sanitize_text_field($request->get_param('pickup_time'));
            $return_date = sanitize_text_field($request->get_param('return_date'));
            $return_time = sanitize_text_field($request->get_param('return_time'));
            
            if (!$taxi_id) {
                return new WP_Error('missing_id', 'Taxi ID is required', array('status' => 400));
            }
            
            if (!$pickup_date) {
                return new WP_Error('missing_date', 'Pickup date is required', array('status' => 400));
            }
            
            $taxi_post = get_post(absint($taxi_id));
            
            if (!$taxi_post || $taxi_post->post_type !== MPTBM_Function::get_cpt()) {
                return new WP_Error('taxi_not_found', 'Taxi not found', array('status' => 404));
            }
            
            // Check if taxi is published
            if ($taxi_post->post_status !== 'publish') {
                return new WP_REST_Response(array(
                    'success' => true,
                    'available' => false,
                    'reason' => 'Taxi is not available'
                ), 200);
            }
            
			$return_datetime = $return_date ? trim($return_date . ' ' . ($return_time ?: '23:59:59')) : '';
			$force_single = get_post_meta($taxi_id, 'mptbm_enable_inventory', true) !== 'yes';
			$available_quantity = MPTBM_Function::get_available_quantity($taxi_id, $pickup_date, $pickup_time ?: '00:00:00', $force_single, 0, $return_datetime);
			$is_available = $available_quantity > 0;
            
            $response_data = array(
                'success' => true,
                'available' => $is_available,
                'taxi_id' => $taxi_id,
                'pickup_date' => $pickup_date,
                'pickup_time' => $pickup_time,
				'available_quantity' => (int) $available_quantity
            );
            
            if (!$is_available) {
                $response_data['reason'] = 'Taxi is already booked for this time period';
            }
            
            return new WP_REST_Response($response_data, 200);
        }
        
        public function search_taxis($request) {
            // Get search parameters
            $search = sanitize_text_field($request->get_param('search'));
            $min_price = floatval($request->get_param('min_price'));
            $max_price = floatval($request->get_param('max_price'));
            $min_passengers = absint($request->get_param('min_passengers'));
            $category = absint($request->get_param('category'));
            $page = absint($request->get_param('page')) ?: 1;
            $per_page = min(absint($request->get_param('per_page')) ?: 10, 100);
            
            // Build query args
            $args = array(
                'post_type' => MPTBM_Function::get_cpt(),
                'post_status' => 'publish',
                'posts_per_page' => $per_page,
                'paged' => $page,
                'meta_query' => array('relation' => 'AND')
            );
            
            // Add search term
            if ($search) {
                $args['s'] = $search;
            }
            
            // Add price range filter
            if ($min_price > 0 || $max_price > 0) {
                $price_query = array(
                    'key' => 'mptbm_rent_price',
                    'type' => 'NUMERIC'
                );
                
                if ($min_price > 0 && $max_price > 0) {
                    $price_query['value'] = array($min_price, $max_price);
                    $price_query['compare'] = 'BETWEEN';
                } elseif ($min_price > 0) {
                    $price_query['value'] = $min_price;
                    $price_query['compare'] = '>=';
                } elseif ($max_price > 0) {
                    $price_query['value'] = $max_price;
                    $price_query['compare'] = '<=';
                }
                
                $args['meta_query'][] = $price_query;
            }
            
            // Add passenger filter
            if ($min_passengers > 0) {
                $args['meta_query'][] = array(
                    'key' => 'mptbm_maximum_passenger',
                    'value' => $min_passengers,
                    'type' => 'NUMERIC',
                    'compare' => '>='
                );
            }
            
            // Add category filter
            if ($category > 0) {
                $args['tax_query'] = array(
                    array(
                        'taxonomy' => MPTBM_Function::get_category_slug(),
                        'field' => 'term_id',
                        'terms' => $category
                    )
                );
            }
            
            $query = new WP_Query($args);
            $taxis = array();
            
            if ($query->have_posts()) {
                while ($query->have_posts()) {
                    $query->the_post();
                    $post_id = get_the_ID();
                    
                    // Get taxi details
                    $taxi_data = array(
                        'id' => $post_id,
                        'title' => get_the_title(),
                        'description' => get_the_excerpt(),
                        'featured_image' => get_the_post_thumbnail_url($post_id, 'medium'),
                        'price' => MP_Global_Function::get_post_info($post_id, 'mptbm_rent_price', 0),
                        'max_passengers' => MPTBM_Function::get_feature_passenger($post_id),
                        'max_bags' => MPTBM_Function::get_feature_bag($post_id),
                        'permalink' => get_permalink($post_id)
                    );
                    
                    // Get categories
                    $categories = get_the_terms($post_id, MPTBM_Function::get_category_slug());
                    if ($categories && !is_wp_error($categories)) {
                        $taxi_data['categories'] = array_map(function($cat) {
                            return array(
                                'id' => $cat->term_id,
                                'name' => $cat->name,
                                'slug' => $cat->slug
                            );
                        }, $categories);
                    } else {
                        $taxi_data['categories'] = array();
                    }
                    
                    $taxis[] = $taxi_data;
                }
                wp_reset_postdata();
            }
            
            $response_data = array(
                'success' => true,
                'data' => $taxis,
                'pagination' => array(
                    'page' => $page,
                    'per_page' => $per_page,
                    'total_items' => $query->found_posts,
                    'total_pages' => $query->max_num_pages
                ),
                'search_params' => array(
                    'search' => $search,
                    'min_price' => $min_price,
                    'max_price' => $max_price,
                    'min_passengers' => $min_passengers,
                    'category' => $category
                ),
                'message' => sprintf('Found %d taxis matching search criteria', count($taxis))
            );
            
            return new WP_REST_Response($response_data, 200);
        }
        
        // Booking operations
        public function get_bookings($request) {
            // Get request parameters
            $page = $request->get_param('page') ? absint($request->get_param('page')) : 1;
            $per_page = $request->get_param('per_page') ? absint($request->get_param('per_page')) : 10;
            $status = $request->get_param('status') ? sanitize_text_field($request->get_param('status')) : '';
            $user_id = $request->get_param('user_id') ? absint($request->get_param('user_id')) : 0;
            
            // Ensure per_page is reasonable
            $per_page = min($per_page, 100);
            
            // Use WooCommerce query to get orders
            $args = array(
                'limit' => -1, // Get all orders, we'll filter and paginate manually
                'orderby' => 'date',
                'order' => 'DESC',
                'return' => 'ids'
            );
            
            // Add status filter if provided
            if ($status) {
                $args['status'] = 'wc-' . $status;
            } else {
                // Get all order statuses except auto-draft and trash
                $args['status'] = array_keys(wc_get_order_statuses());
            }
            
            // Add customer filter if provided
            if ($user_id) {
                $args['customer_id'] = $user_id;
            }
            
            // Get all order IDs first
            $all_order_ids = wc_get_orders($args);
            
            // Filter orders to find only those with taxi bookings
            $taxi_booking_order_ids = array();
            
            foreach ($all_order_ids as $order_id) {
                $order = function_exists('wc_get_order') ? wc_get_order($order_id) : null;
                
                if (!$order) {
                    continue;
                }
                
                // Check if order has taxi booking items
                $has_taxi_booking = false;
                foreach ($order->get_items() as $item_id => $item) {
                    // Check for _mptbm_id in order item meta
                    $item_taxi_id = wc_get_order_item_meta($item_id, '_mptbm_id', true);
                    
                    // If no _mptbm_id found, check if product is linked to taxi booking
                    if (empty($item_taxi_id)) {
                        $product_id = $item->get_product_id();
                        if ($product_id) {
                            $linked_taxi_id = get_post_meta($product_id, 'link_mptbm_id', true);
                            if ($linked_taxi_id && get_post_type($linked_taxi_id) == MPTBM_Function::get_cpt()) {
                                $item_taxi_id = $linked_taxi_id;
                            }
                        }
                    }
                    
                    if ($item_taxi_id && get_post_type($item_taxi_id) == MPTBM_Function::get_cpt()) {
                        $has_taxi_booking = true;
                        break;
                    }
                }
                
                if ($has_taxi_booking) {
                    $taxi_booking_order_ids[] = $order_id;
                }
            }
            
            // Get total count
            $total_items = count($taxi_booking_order_ids);
            
            // Apply pagination
            $offset = ($page - 1) * $per_page;
            $paginated_order_ids = array_slice($taxi_booking_order_ids, $offset, $per_page);
            
            $bookings = array();
            
            foreach ($paginated_order_ids as $order_id) {
                // Get WooCommerce order
                $order = function_exists('wc_get_order') ? wc_get_order($order_id) : null;
                
                // Normalize order to handle refunds (prevent fatal errors)
                $order = $this->get_actual_order($order);
                
                if (!$order) {
                    continue;
                }
                
                // Find taxi booking item in order
                $taxi_item_id = null;
                $taxi_id = null;
                $booking_item_data = array();
                
                foreach ($order->get_items() as $item_id => $item) {
                    // Check for _mptbm_id in order item meta
                    $item_taxi_id = wc_get_order_item_meta($item_id, '_mptbm_id', true);
                    
                    // If no _mptbm_id found, check if product is linked to taxi booking
                    if (empty($item_taxi_id)) {
                        $product_id = $item->get_product_id();
                        if ($product_id) {
                            $linked_taxi_id = get_post_meta($product_id, 'link_mptbm_id', true);
                            if ($linked_taxi_id && get_post_type($linked_taxi_id) == MPTBM_Function::get_cpt()) {
                                $item_taxi_id = $linked_taxi_id;
                            }
                        }
                    }
                    
                    if ($item_taxi_id && get_post_type($item_taxi_id) == MPTBM_Function::get_cpt()) {
                        $taxi_item_id = $item_id;
                        $taxi_id = $item_taxi_id;
                        
                        // Get all booking data from order item meta
                        $booking_date = wc_get_order_item_meta($item_id, '_mptbm_date', true);
                        $pickup_date = '';
                        $pickup_time = '';
                        
                        // Extract date and time from booking_date
                        if (!empty($booking_date)) {
                            $date_parts = explode(' ', $booking_date);
                            $pickup_date = $date_parts[0];
                            if (count($date_parts) > 1) {
                                $pickup_time = $date_parts[1];
                            }
                        }
                        
                        $return_flag = wc_get_order_item_meta($item_id, '_mptbm_taxi_return', true);
                        $return_date_meta = $this->get_return_date_from_item($item_id, $pickup_date, $return_flag);
                        $return_time_meta = $this->get_return_time_from_item($item_id, $pickup_time, $return_flag);
                        $is_actual_return = $this->is_actual_return_trip($return_flag, $return_date_meta);
                        $extra_service_info = wc_get_order_item_meta($item_id, '_mptbm_service_info', true);
                        $bag_count = wc_get_order_item_meta($item_id, '_mptbm_bags', true);
                        if ($bag_count === '') {
                            $bag_count = wc_get_order_item_meta($item_id, '_mptbm_max_bag', true);
                        }
                        $bag_count = ($bag_count === '' || $bag_count === null) ? '' : absint($bag_count);

                        $bag_count = $this->get_booking_bag_count_from_item($item_id);

                        $booking_item_data = array(
                            'pickup_location' => wc_get_order_item_meta($item_id, '_mptbm_start_place', true),
                            'dropoff_location' => wc_get_order_item_meta($item_id, '_mptbm_end_place', true),
                            'pickup_date' => $pickup_date,
                            'pickup_time' => $pickup_time,
                            'return_date' => $return_date_meta,
                            'return_time' => $return_time_meta,
                            'is_return' => $is_actual_return,
                            'passenger_count' => absint(wc_get_order_item_meta($item_id, '_mptbm_passengers', true)) ?: 1,
                            'taxi_id' => absint($item_taxi_id),
                            // Reflect what was selected in the booking form
                            'max_passengers' => absint(wc_get_order_item_meta($item_id, '_mptbm_passengers', true)) ?: 1,
                            'max_bags' => $bag_count !== '' ? $bag_count : MPTBM_Function::get_feature_bag($item_taxi_id),
                            'bag_count' => $bag_count,
                            'distance' => floatval(wc_get_order_item_meta($item_id, '_mptbm_distance', true)),
                            'duration' => wc_get_order_item_meta($item_id, '_mptbm_duration_text', true) ?: wc_get_order_item_meta($item_id, '_mptbm_duration', true),
                            'distance_text' => wc_get_order_item_meta($item_id, '_mptbm_distance_text', true),
                            'waiting_time' => wc_get_order_item_meta($item_id, '_mptbm_waiting_time', true),
                            'return' => wc_get_order_item_meta($item_id, '_mptbm_taxi_return', true),
                            'fixed_hours' => wc_get_order_item_meta($item_id, '_mptbm_fixed_hours', true),
                            'base_price' => floatval(wc_get_order_item_meta($item_id, '_mptbm_base_price', true)),
                            'transport_quantity' => absint(wc_get_order_item_meta($item_id, '_mptbm_transport_quantity', true)) ?: 1,
                            'extra_service_info' => $extra_service_info
                        );
                        
                        break; // Use first taxi booking item found
                    }
                }
                
                // Skip if no taxi booking found in this order
                if (!$taxi_id) {
                    continue;
                }
                
                $date_created = $order->get_date_created();
                $date_modified = $order->get_date_modified();
                
                $booking_data = array(
                    'id' => $order_id,
                    'status' => str_replace('wc-', '', $order->get_status()),
                    'date_created' => $date_created ? $date_created->date('Y-m-d H:i:s') : '',
                    'date_modified' => $date_modified ? $date_modified->date('Y-m-d H:i:s') : '',
                    'total' => floatval($order->get_total()),
                    'currency' => $order->get_currency(),
                    'customer_id' => $order->get_customer_id(),
                    'customer_email' => $order->get_billing_email(),
                    'customer_name' => trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
                    'booking_details' => $booking_item_data
                );
                
                // Get taxi details if taxi_id exists
                if ($taxi_id) {
                        $taxi_details = $this->build_taxi_details($taxi_id);
                        if (!empty($taxi_details)) {
                            $booking_data['taxi_details'] = $taxi_details;
                        }
                }
                
                $bookings[] = $booking_data;
            }
            
            $response_data = array(
                'success' => true,
                'data' => $bookings,
                'pagination' => array(
                    'page' => $page,
                    'per_page' => $per_page,
                    'total_items' => (int) $total_items,
                    'total_pages' => ceil($total_items / $per_page)
                ),
                'message' => sprintf('Found %d bookings', count($bookings))
            );
            
            return new WP_REST_Response($response_data, 200);
        }
        
        public function create_booking($request) {
            // Validate required parameters
            $required_params = array('taxi_id', 'pickup_location', 'dropoff_location', 'pickup_date', 'pickup_time', 'customer_email');
            
            foreach ($required_params as $param) {
                if (!$request->get_param($param)) {
                    return new WP_Error('missing_parameter', "Missing required parameter: {$param}", array('status' => 400));
                }
            }
            
            // Sanitize input data
            $taxi_id = absint($request->get_param('taxi_id'));
            $pickup_location = MPTBM_Function::plain_text($request->get_param('pickup_location'));
            $dropoff_location = MPTBM_Function::plain_text($request->get_param('dropoff_location'));
            $pickup_date = sanitize_text_field($request->get_param('pickup_date'));
            $pickup_time = sanitize_text_field($request->get_param('pickup_time'));
            $return_date = sanitize_text_field($request->get_param('return_date'));
            $return_time = sanitize_text_field($request->get_param('return_time'));
            $passenger_count = absint($request->get_param('passenger_count')) ?: 1;
            $customer_email = sanitize_email($request->get_param('customer_email'));
            $customer_name = sanitize_text_field($request->get_param('customer_name'));
            $customer_phone = sanitize_text_field($request->get_param('customer_phone'));
			$pricing_type = sanitize_key($request->get_param('pricing_type') ?: 'dynamic');
			$pricing_type = $pricing_type === 'distance' ? 'dynamic' : $pricing_type;
			if (!in_array($pricing_type, array('dynamic', 'manual', 'fixed_distance', 'fixed_map'), true)) {
				return new WP_Error('invalid_pricing_type', 'Unsupported pricing type', array('status' => 400));
			}
            
            // Validate taxi exists
            $taxi_post = get_post($taxi_id);
            if (!$taxi_post || $taxi_post->post_type !== MPTBM_Function::get_cpt()) {
                return new WP_Error('invalid_taxi', 'Invalid taxi ID', array('status' => 400));
            }
            
            // Validate email
            if (!is_email($customer_email)) {
                return new WP_Error('invalid_email', 'Invalid email address', array('status' => 400));
            }
			$max_passengers = absint(get_post_meta($taxi_id, 'mptbm_maximum_passenger', true));
			if ($max_passengers && $passenger_count > $max_passengers) {
				return new WP_Error('capacity_exceeded', 'Passenger count exceeds this vehicle capacity', array('status' => 400));
			}
			// Only a taxi the website's search offers for this pricing type and route can be booked:
			// another model has no fare formula for it and would be priced at 0.
			$offered = MPTBM_Function::validate_vehicle_for_quote($taxi_id, array(
				'price_based' => $pricing_type,
				'start_place' => $pickup_location,
				'end_place'   => $dropoff_location,
			));
			if (is_wp_error($offered)) {
				return new WP_Error('taxi_not_offered', 'This taxi is not offered for this pricing type or route', array('status' => 400));
			}
            
            // Validate date format
			$pickup_timestamp = strtotime($pickup_date . ' ' . $pickup_time);
            if (!$pickup_timestamp || $pickup_timestamp <= current_time('timestamp')) {
                return new WP_Error('invalid_date', 'Invalid pickup date format', array('status' => 400));
            }
            
            // Check if this is actually a return trip (has return date and is not empty/false)
            $is_actual_return = $this->is_actual_return_trip($request->get_param('is_return'), $return_date);
			$route = $this->calculate_distance_between_locations($pickup_location, $dropoff_location);
			if (is_wp_error($route)) {
				return new WP_Error('route_not_verified', 'The route could not be verified by the server', array('status' => 400));
			}
			$distance = (float) $route['distance_km'] * 1000;
			$duration = absint($route['duration_value'] ?? 0);
			$return_multiplier = $is_actual_return ? 2 : 1;
			$pricing_filter = static function () use ($pricing_type) { return $pricing_type; };
			add_filter('mptbm_original_price_based', $pricing_filter);
			$transport_price = MPTBM_Function::get_price($taxi_id, $distance, $duration, $pickup_location, $dropoff_location, 0, $return_multiplier, 0);
			remove_filter('mptbm_original_price_based', $pricing_filter);
			if (is_wp_error(MPTBM_Function::validate_transport_price($taxi_id, $transport_price))) {
				return new WP_Error('price_unavailable', 'This trip cannot be priced for this taxi', array('status' => 400));
			}
			$total_price = (float) $transport_price;

			$extra_service_info = $this->normalize_api_extra_services($taxi_id, $request->get_param('extra_service_info'));
			if (is_wp_error($extra_service_info)) {
				return $extra_service_info;
			}
			foreach ($extra_service_info as $service) {
				$total_price += (float) $service['service_price'] * absint($service['service_quantity']);
			}
			$total_price = round(max(0, $total_price), 2);
            
            // Create WooCommerce order if WooCommerce is active
            if (function_exists('wc_create_order')) {
                try {
                    $order = wc_create_order();
                    
                    // Add taxi as a product to the order
                    $product_data = array(
                        'name' => sprintf('Taxi Booking: %s', $taxi_post->post_title),
                        'price' => $total_price,
                        'quantity' => 1
                    );
                    
                    $order->add_product(null, 1, $product_data);
                    
                    // Set customer details
                    $order->set_billing_email($customer_email);
                    if ($customer_name) {
                        $name_parts = explode(' ', $customer_name, 2);
                        $order->set_billing_first_name($name_parts[0]);
                        if (isset($name_parts[1])) {
                            $order->set_billing_last_name($name_parts[1]);
                        }
                    }
                    if ($customer_phone) {
                        $order->set_billing_phone($customer_phone);
                    }
                    
                    // Set order status
                    $order->set_status('pending');
                    
                    // Calculate totals
                    $order->calculate_totals();
                    $order->save();
                    
                    $order_id = $order->get_id();

					foreach ($order->get_items() as $item_id => $item) {
						$item->add_meta_data('_mptbm_id', $taxi_id);
						$item->add_meta_data('_mptbm_date', $pickup_date . ' ' . $pickup_time);
						$item->add_meta_data('_mptbm_start_place', $pickup_location);
						$item->add_meta_data('_mptbm_end_place', $dropoff_location);
						$item->add_meta_data('_mptbm_distance', $distance);
						$item->add_meta_data('_mptbm_duration', $duration);
						if (!empty($extra_service_info)) {
                            $item->add_meta_data('_mptbm_service_info', $extra_service_info);
                        }
						$item->save();
                    }
                } catch (Exception $e) {
                    return new WP_Error('order_creation_failed', 'Failed to create order: ' . $e->getMessage(), array('status' => 500));
                }
            } else {
				$order_id = 0;
            }
            
            // Store booking metadata
            $booking_meta = array(
                'mptbm_taxi_id' => $taxi_id,
                'mptbm_pickup_location' => $pickup_location,
                'mptbm_dropoff_location' => $dropoff_location,
                'mptbm_pickup_date' => $pickup_date,
                'mptbm_pickup_time' => $pickup_time,
                'mptbm_return_date' => $return_date,
                'mptbm_return_time' => $return_time,
                'mptbm_passenger_count' => $passenger_count,
                'mptbm_distance' => $distance,
                'mptbm_duration' => $duration,
                'mptbm_service_info' => $extra_service_info,
                'mptbm_booking_created_via' => 'api'
            );
            
            foreach ($booking_meta as $key => $value) {
				if ($order_id) {
					update_post_meta($order_id, $key, $value);
				}
            }

			$booking_data = array(
				'mptbm_id'                    => $taxi_id,
				'mptbm_order_id'              => $order_id,
				'mptbm_order_status'          => 'pending',
				'mptbm_date'                  => $pickup_date . ' ' . $pickup_time,
				'mptbm_start_place'           => $pickup_location,
				'mptbm_end_place'             => $dropoff_location,
				'mptbm_return_target_date'    => $return_date,
				'mptbm_return_target_time'    => $return_time,
				'mptbm_taxi_return'           => $return_multiplier,
				'mptbm_distance'              => $distance,
				'mptbm_duration'              => $duration,
				'mptbm_passengers'            => $passenger_count,
				'mptbm_base_price'            => $total_price,
				'mptbm_tp'                    => $total_price,
				'mptbm_service_info'          => $extra_service_info,
				'mptbm_billing_name'          => $customer_name,
				'mptbm_billing_email'         => $customer_email,
				'mptbm_billing_phone'         => $customer_phone,
				'mptbm_transport_quantity'    => 1,
				'mptbm_booking_created_via'   => 'api',
				'mptbm_original_price_base'   => $pricing_type,
			);
			$booking_post_id = class_exists('MPTBM_Woocommerce')
				? MPTBM_Woocommerce::add_cpt_data('mptbm_booking', $customer_name ?: sprintf('API Booking %d', $order_id), $booking_data, 'publish')
				: 0;
			if (!$booking_post_id) {
				if (isset($order) && is_object($order) && method_exists($order, 'delete')) {
					$order->delete(true);
				}
				return new WP_Error('taxi_unavailable', 'The taxi is no longer available for this time', array('status' => 409));
			}
			if (!$order_id) {
				$order_id = $booking_post_id;
			}
            
            // Prepare response data
            $response_data = array(
                'success' => true,
                'data' => array(
                    'booking_id' => $order_id,
					'booking_post_id' => $booking_post_id,
                    'status' => 'pending',
                    'taxi_id' => $taxi_id,
                    'taxi_title' => $taxi_post->post_title,
                    'pickup_location' => $pickup_location,
                    'dropoff_location' => $dropoff_location,
                    'pickup_date' => $pickup_date,
                    'pickup_time' => $pickup_time,
                    'return_date' => $return_date,
                    'return_time' => $return_time,
                    'is_return' => $is_actual_return,
                    'passenger_count' => $passenger_count,
                    'extra_service_info' => $extra_service_info,
                    'total_price' => $total_price,
                    'currency' => get_option('woocommerce_currency', 'USD'),
                    'customer_email' => $customer_email
                ),
                'message' => 'Booking created successfully'
            );
            
            return new WP_REST_Response($response_data, 201);
        }
        
        public function get_booking($request) {
            $booking_id = $request->get_param('id');
            
            if (!$booking_id) {
                return new WP_Error('missing_id', 'Booking ID is required', array('status' => 400));
            }
            
            $booking_id = absint($booking_id);
            
            // First, try to get WooCommerce order directly
            $order = null;
            $booking_post = null;
            
            if (function_exists('wc_get_order')) {
                $order = wc_get_order($booking_id);
                // Normalize order to handle refunds (prevent fatal errors)
                $order = $this->get_actual_order($order);
                
                if ($order && $order->get_id()) {
                    // Order exists, get the post for additional info
                    $booking_post = get_post($booking_id);
                }
            }
            
            // If order not found via WooCommerce, try to get post directly
            if (!$order) {
                $booking_post = get_post($booking_id);
                
                // Check if it's a shop_order or custom booking post type
                if ($booking_post && ($booking_post->post_type === 'shop_order' || $booking_post->post_type === 'mptbm_booking')) {
                    // Try to get order again
                    if ($booking_post->post_type === 'shop_order' && function_exists('wc_get_order')) {
                        $order = wc_get_order($booking_id);
                        // Normalize order to handle refunds (prevent fatal errors)
                        $order = $this->get_actual_order($order);
                    }
                } else {
                    // Post doesn't exist or is not a valid booking type
                    return new WP_Error('booking_not_found', 'Booking not found', array('status' => 404));
                }
            }
            
            // Final check - if we still don't have order or post, return error
            if (!$order && !$booking_post) {
                return new WP_Error('booking_not_found', 'Booking not found', array('status' => 404));
            }
            
            // If we have order but not post, get post
            if ($order && !$booking_post) {
                $booking_post = get_post($booking_id);
            }
            
            // Find taxi booking item in order
            $taxi_id = null;
            $booking_item_data = array();
            
            if ($order) {
                // Check if order has items
                $order_items = $order->get_items();
                if (empty($order_items)) {
                    return new WP_Error('order_empty', 'Order has no items', array('status' => 404));
                }
                
                // Check order items for taxi booking data
                foreach ($order_items as $item_id => $item) {
                    // Check for _mptbm_id in order item meta
                    $item_taxi_id = wc_get_order_item_meta($item_id, '_mptbm_id', true);
                    
                    // If no _mptbm_id found, check if product is linked to taxi booking
                    if (empty($item_taxi_id)) {
                        $product_id = $item->get_product_id();
                        if ($product_id) {
                            $linked_taxi_id = get_post_meta($product_id, 'link_mptbm_id', true);
                            if ($linked_taxi_id && get_post_type($linked_taxi_id) == MPTBM_Function::get_cpt()) {
                                $item_taxi_id = $linked_taxi_id;
                            }
                        }
                    }
                    
                    if ($item_taxi_id && get_post_type($item_taxi_id) == MPTBM_Function::get_cpt()) {
                        $taxi_id = $item_taxi_id;
                        
                        // Get all booking data from order item meta
                        $booking_date = wc_get_order_item_meta($item_id, '_mptbm_date', true);
                        $pickup_date = '';
                        $pickup_time = '';
                        
                        // Extract date and time from booking_date
                        if (!empty($booking_date)) {
                            $date_parts = explode(' ', $booking_date);
                            $pickup_date = $date_parts[0];
                            if (count($date_parts) > 1) {
                                $pickup_time = $date_parts[1];
                            }
                        }
                        
                        // Check if this is actually a return trip
                        $return_flag = wc_get_order_item_meta($item_id, '_mptbm_taxi_return', true);
                        $return_date_meta = $this->get_return_date_from_item($item_id, $pickup_date, $return_flag);
                        $return_time_meta = $this->get_return_time_from_item($item_id, $pickup_time, $return_flag);
                        $is_actual_return = $this->is_actual_return_trip($return_flag, $return_date_meta);
                        $extra_service_info = wc_get_order_item_meta($item_id, '_mptbm_service_info', true);
                        
                        $booking_item_data = array(
                            'pickup_location' => wc_get_order_item_meta($item_id, '_mptbm_start_place', true),
                            'dropoff_location' => wc_get_order_item_meta($item_id, '_mptbm_end_place', true),
                            'pickup_date' => $pickup_date,
                            'pickup_time' => $pickup_time,
                            'return_date' => $return_date_meta,
                            'return_time' => $return_time_meta,
                            'is_return' => $is_actual_return,
                            'passenger_count' => absint(wc_get_order_item_meta($item_id, '_mptbm_passengers', true)) ?: 1,
                            'taxi_id' => absint($item_taxi_id),
                            'distance' => floatval(wc_get_order_item_meta($item_id, '_mptbm_distance', true)),
                            'duration' => wc_get_order_item_meta($item_id, '_mptbm_duration_text', true) ?: wc_get_order_item_meta($item_id, '_mptbm_duration', true),
                            'distance_text' => wc_get_order_item_meta($item_id, '_mptbm_distance_text', true),
                            'waiting_time' => wc_get_order_item_meta($item_id, '_mptbm_waiting_time', true),
                            'return' => wc_get_order_item_meta($item_id, '_mptbm_taxi_return', true),
                            'fixed_hours' => wc_get_order_item_meta($item_id, '_mptbm_fixed_hours', true),
                            'base_price' => floatval(wc_get_order_item_meta($item_id, '_mptbm_base_price', true)),
                            'transport_quantity' => absint(wc_get_order_item_meta($item_id, '_mptbm_transport_quantity', true)) ?: 1,
                            'extra_service_info' => $extra_service_info,
                            'booking_type' => wc_get_order_item_meta($item_id, '_mptbm_fixed_hours', true) ? 'fixed_hourly' : 'distance',
                            'created_via' => 'web'
                        );
                        
                        break; // Use first taxi booking item found
                    }
                }
                
                // Check if this booking belongs to taxi booking system
                if (!$taxi_id) {
                    // Fallback: check for custom post type booking
                    if ($booking_post->post_type === 'mptbm_booking') {
                        $taxi_id = get_post_meta($booking_id, 'mptbm_id', true);
                        if (!$taxi_id) {
                            return new WP_Error('not_taxi_booking', 'This is not a taxi booking', array('status' => 404));
                        }
                        // Get data from post meta for custom booking post type
                        $pickup_date_meta = get_post_meta($booking_id, 'mptbm_date', true);
                        $return_flag = get_post_meta($booking_id, 'mptbm_taxi_return', true);
                        $return_date_meta = $this->get_return_date_from_post_meta($booking_id, $pickup_date_meta, $return_flag);
                        $return_time_meta = $this->get_return_time_from_post_meta($booking_id, '', $return_flag);
                        $is_actual_return = $this->is_actual_return_trip($return_flag, $return_date_meta);
                        $bag_count = $this->get_booking_bag_count_from_post($booking_id);
                        if ($bag_count === '') {
                            $bag_count = get_post_meta($booking_id, 'mptbm_maximum_bag', true);
                            $bag_count = $bag_count === '' ? '' : absint($bag_count);
                        }
                        
                        $booking_item_data = array(
                            'pickup_location' => get_post_meta($booking_id, 'mptbm_start_place', true),
                            'dropoff_location' => get_post_meta($booking_id, 'mptbm_end_place', true),
                            'pickup_date' => $pickup_date_meta,
                            'pickup_time' => '',
                            'return_date' => $return_date_meta,
                            'return_time' => $return_time_meta,
                            'is_return' => $is_actual_return,
                            'passenger_count' => absint(get_post_meta($booking_id, 'mptbm_passengers', true)) ?: 1,
                            'taxi_id' => absint($taxi_id),
                            // Reflect what was selected in the booking form
                            'max_passengers' => absint(get_post_meta($booking_id, 'mptbm_passengers', true)) ?: 1,
                            'max_bags' => $bag_count !== '' ? $bag_count : MPTBM_Function::get_feature_bag($taxi_id),
                            'bag_count' => $bag_count,
                            'distance' => floatval(get_post_meta($booking_id, 'mptbm_distance', true)),
                            'duration' => get_post_meta($booking_id, 'mptbm_duration', true),
                            'extra_service_info' => get_post_meta($booking_id, 'mptbm_service_info', true),
                            'created_via' => 'web'
                        );
                    } else {
                        return new WP_Error('not_taxi_booking', 'This is not a taxi booking', array('status' => 404));
                    }
                }
            } else {
                // Handle custom booking post type
                $taxi_id = get_post_meta($booking_id, 'mptbm_id', true);
                if (!$taxi_id) {
                    return new WP_Error('not_taxi_booking', 'This is not a taxi booking', array('status' => 404));
                }
                // Get data from post meta
                $bag_count = $this->get_booking_bag_count_from_post($booking_id);
                if ($bag_count === '') {
                    $bag_count = get_post_meta($booking_id, 'mptbm_maximum_bag', true);
                    $bag_count = $bag_count === '' ? '' : absint($bag_count);
                }
                $pickup_date_meta = get_post_meta($booking_id, 'mptbm_date', true);
                $return_flag = get_post_meta($booking_id, 'mptbm_taxi_return', true);
                $return_date_meta = $this->get_return_date_from_post_meta($booking_id, $pickup_date_meta, $return_flag);
                $return_time_meta = $this->get_return_time_from_post_meta($booking_id, '', $return_flag);
                $is_actual_return = $this->is_actual_return_trip($return_flag, $return_date_meta);
                
                $booking_item_data = array(
                    'pickup_location' => get_post_meta($booking_id, 'mptbm_start_place', true),
                    'dropoff_location' => get_post_meta($booking_id, 'mptbm_end_place', true),
                    'pickup_date' => $pickup_date_meta,
                    'pickup_time' => '',
                    'return_date' => $return_date_meta,
                    'return_time' => $return_time_meta,
                    'is_return' => $is_actual_return,
                    'passenger_count' => absint(get_post_meta($booking_id, 'mptbm_passengers', true)) ?: 1,
                    'taxi_id' => absint($taxi_id),
                    'max_passengers' => absint(get_post_meta($booking_id, 'mptbm_passengers', true)) ?: 1,
                    'max_bags' => $bag_count !== '' ? $bag_count : MPTBM_Function::get_feature_bag($taxi_id),
                    'bag_count' => $bag_count,
                    'distance' => floatval(get_post_meta($booking_id, 'mptbm_distance', true)),
                    'duration' => get_post_meta($booking_id, 'mptbm_duration', true),
                    'created_via' => 'web'
                );
            }
            
            // Build booking data
            $booking_data = array(
                'id' => $booking_id,
                'status' => $order ? str_replace('wc-', '', $order->get_status()) : str_replace('wc-', '', $booking_post->post_status),
                'date_created' => $order ? ($order->get_date_created() ? $order->get_date_created()->date('Y-m-d H:i:s') : $booking_post->post_date) : $booking_post->post_date,
                'date_modified' => $order ? ($order->get_date_modified() ? $order->get_date_modified()->date('Y-m-d H:i:s') : $booking_post->post_modified) : $booking_post->post_modified,
                'total' => $order ? floatval($order->get_total()) : floatval(get_post_meta($booking_id, '_order_total', true)),
                'currency' => $order ? $order->get_currency() : get_option('woocommerce_currency', 'USD'),
                'customer_id' => $order ? $order->get_customer_id() : get_post_meta($booking_id, '_customer_user', true),
                'customer_details' => array(
                    'email' => $order ? $order->get_billing_email() : get_post_meta($booking_id, '_billing_email', true),
                    'first_name' => $order ? $order->get_billing_first_name() : get_post_meta($booking_id, '_billing_first_name', true),
                    'last_name' => $order ? $order->get_billing_last_name() : get_post_meta($booking_id, '_billing_last_name', true),
                    'phone' => $order ? $order->get_billing_phone() : get_post_meta($booking_id, '_billing_phone', true),
                    'address' => array(
                        'address_1' => $order ? $order->get_billing_address_1() : get_post_meta($booking_id, '_billing_address_1', true),
                        'address_2' => $order ? $order->get_billing_address_2() : get_post_meta($booking_id, '_billing_address_2', true),
                        'city' => $order ? $order->get_billing_city() : get_post_meta($booking_id, '_billing_city', true),
                        'state' => $order ? $order->get_billing_state() : get_post_meta($booking_id, '_billing_state', true),
                        'postcode' => $order ? $order->get_billing_postcode() : get_post_meta($booking_id, '_billing_postcode', true),
                        'country' => $order ? $order->get_billing_country() : get_post_meta($booking_id, '_billing_country', true)
                    )
                ),
                'booking_details' => $booking_item_data,
                'payment_details' => array(
                    'payment_method' => $order ? $order->get_payment_method() : get_post_meta($booking_id, '_payment_method', true),
                    'payment_method_title' => $order ? $order->get_payment_method_title() : get_post_meta($booking_id, '_payment_method_title', true),
                    'transaction_id' => $order ? $order->get_transaction_id() : get_post_meta($booking_id, '_transaction_id', true),
                    'date_paid' => $order ? ($order->get_date_paid() ? $order->get_date_paid()->date('Y-m-d H:i:s') : null) : get_post_meta($booking_id, '_date_paid', true)
                )
            );
            
            // Get taxi details
            $taxi_details = $this->build_taxi_details($taxi_id);
            if (!empty($taxi_details)) {
                $booking_data['taxi_details'] = $taxi_details;
            }
            
            // Get order items if WooCommerce order
            if ($order) {
                $booking_data['order_items'] = array();
                foreach ($order->get_items() as $item_id => $item) {
                    $booking_data['order_items'][] = array(
                        'id' => $item_id,
                        'name' => $item->get_name(),
                        'quantity' => $item->get_quantity(),
                        'total' => $item->get_total(),
                        'product_id' => $item->get_product_id(),
                        'variation_id' => $item->get_variation_id()
                    );
                }
            }
            
            $response_data = array(
                'success' => true,
                'data' => $booking_data
            );
            
            return new WP_REST_Response($response_data, 200);
        }
        
        public function update_booking($request) {
            $booking_id = $request->get_param('id');
            
            if (!$booking_id) {
                return new WP_Error('missing_id', 'Booking ID is required', array('status' => 400));
            }
            
            $booking_post = get_post(absint($booking_id));
            
            if (!$booking_post || ($booking_post->post_type !== 'shop_order' && $booking_post->post_type !== 'mptbm_booking')) {
                return new WP_Error('booking_not_found', 'Booking not found', array('status' => 404));
            }
            
            // Check if this booking belongs to taxi booking system
            $taxi_id = get_post_meta($booking_id, 'mptbm_taxi_id', true);
            if (!$taxi_id) {
                return new WP_Error('not_taxi_booking', 'This is not a taxi booking', array('status' => 404));
            }
            
            // Check if booking can be modified (not completed, cancelled, refunded)
            $current_status = get_post_status($booking_id);
            $immutable_statuses = array('wc-completed', 'wc-cancelled', 'wc-refunded', 'completed', 'cancelled', 'refunded');
            
            if (in_array($current_status, $immutable_statuses)) {
                return new WP_Error('booking_immutable', 'This booking cannot be modified', array('status' => 409));
            }
            
            $updated = false;
            $order = null;
            
            if ($booking_post->post_type === 'shop_order' && function_exists('wc_get_order')) {
                $order = wc_get_order($booking_id);
                // Normalize order to handle refunds (prevent fatal errors)
                $order = $this->get_actual_order($order);
            }
            
            // Update customer details if provided
            if ($request->get_param('customer_email')) {
                $email = sanitize_email($request->get_param('customer_email'));
                if (is_email($email)) {
                    if ($order) {
                        $order->set_billing_email($email);
                    } else {
                        update_post_meta($booking_id, '_billing_email', $email);
                    }
                    $updated = true;
                }
            }
            
            if ($request->get_param('customer_name')) {
                $name = sanitize_text_field($request->get_param('customer_name'));
                $name_parts = explode(' ', $name, 2);
                if ($order) {
                    $order->set_billing_first_name($name_parts[0]);
                    if (isset($name_parts[1])) {
                        $order->set_billing_last_name($name_parts[1]);
                    }
                } else {
                    update_post_meta($booking_id, '_billing_first_name', $name_parts[0]);
                    if (isset($name_parts[1])) {
                        update_post_meta($booking_id, '_billing_last_name', $name_parts[1]);
                    }
                }
                $updated = true;
            }
            
            if ($request->get_param('customer_phone')) {
                $phone = sanitize_text_field($request->get_param('customer_phone'));
                if ($order) {
                    $order->set_billing_phone($phone);
                } else {
                    update_post_meta($booking_id, '_billing_phone', $phone);
                }
                $updated = true;
            }
            
            // Update booking details if provided
            $booking_updates = array(
                'pickup_location' => 'mptbm_pickup_location',
                'dropoff_location' => 'mptbm_dropoff_location',
                'pickup_date' => 'mptbm_pickup_date',
                'pickup_time' => 'mptbm_pickup_time',
                'return_date' => 'mptbm_return_date',
                'return_time' => 'mptbm_return_time',
                'passenger_count' => 'mptbm_passenger_count',
                'special_instructions' => 'mptbm_special_instructions'
            );
            
            foreach ($booking_updates as $param => $meta_key) {
                if ($request->get_param($param) !== null) {
                    $value = sanitize_text_field($request->get_param($param));
                    
                    // Special handling for passenger_count
                    if ($param === 'passenger_count') {
                        $value = absint($value);
                        if ($value <= 0) {
                            continue;
                        }
                    }
                    
                    // Special handling for dates
                    if (in_array($param, array('pickup_date', 'return_date')) && $value && !strtotime($value)) {
                        continue; // Skip invalid dates
                    }
                    
                    update_post_meta($booking_id, $meta_key, $value);
                    $updated = true;
                }
            }
            
            // Update taxi if provided
            if ($request->get_param('taxi_id')) {
                $new_taxi_id = absint($request->get_param('taxi_id'));
                $taxi_post = get_post($new_taxi_id);
                
                if ($taxi_post && $taxi_post->post_type === MPTBM_Function::get_cpt()) {
                    update_post_meta($booking_id, 'mptbm_taxi_id', $new_taxi_id);
                    $updated = true;
                }
            }
            
            // Save WooCommerce order if it exists
            if ($order && $updated) {
                $order->save();
                $order->add_order_note('Booking updated via API', false, true);
            }
            
            if (!$updated) {
                return new WP_Error('no_changes', 'No valid changes provided', array('status' => 400));
            }
            
            // Add update timestamp
            update_post_meta($booking_id, 'mptbm_last_updated_via_api', current_time('mysql'));
            
            $response_data = array(
                'success' => true,
                'message' => 'Booking updated successfully',
                'data' => array(
                    'id' => $booking_id,
                    'status' => get_post_status($booking_id)
                )
            );
            
            return new WP_REST_Response($response_data, 200);
        }
        
        public function cancel_booking($request) {
            $booking_id = $request->get_param('id');
            
            if (!$booking_id) {
                return new WP_Error('missing_id', 'Booking ID is required', array('status' => 400));
            }
            
            $booking_post = get_post(absint($booking_id));
            
            if (!$booking_post || ($booking_post->post_type !== 'shop_order' && $booking_post->post_type !== 'mptbm_booking')) {
                return new WP_Error('booking_not_found', 'Booking not found', array('status' => 404));
            }
            
            // Check if this booking belongs to taxi booking system
            $taxi_id = get_post_meta($booking_id, 'mptbm_taxi_id', true);
            if (!$taxi_id) {
                return new WP_Error('not_taxi_booking', 'This is not a taxi booking', array('status' => 404));
            }
            
            $current_status = get_post_status($booking_id);
            $already_cancelled = in_array($current_status, array('wc-cancelled', 'cancelled'));
            
            if ($already_cancelled) {
                return new WP_Error('already_cancelled', 'Booking is already cancelled', array('status' => 409));
            }
            
            $completed_statuses = array('wc-completed', 'completed');
            if (in_array($current_status, $completed_statuses)) {
                return new WP_Error('cannot_cancel_completed', 'Cannot cancel completed booking', array('status' => 409));
            }
            
            $reason = MPTBM_Function::plain_text($request->get_param('reason')) ?: 'Cancelled via API';
            $refund_amount = floatval($request->get_param('refund_amount'));
            
            $order = null;
            if ($booking_post->post_type === 'shop_order' && function_exists('wc_get_order')) {
                $order = wc_get_order($booking_id);
                // Normalize order to handle refunds (prevent fatal errors)
                $order = $this->get_actual_order($order);
            }
            
            // Cancel the booking
            if ($order) {
                $order->update_status('cancelled', $reason);
                $order->add_order_note(sprintf('Booking cancelled via API. Reason: %s', $reason), false, true);
                
                // Handle refund if requested
                if ($refund_amount > 0 && $refund_amount <= $order->get_total()) {
                    if (function_exists('wc_create_refund')) {
                        $refund = wc_create_refund(array(
                            'order_id' => $booking_id,
                            'amount' => $refund_amount,
                            'reason' => $reason,
                            'line_items' => array(),
                        ));
                        
                        if (!is_wp_error($refund)) {
                            $order->add_order_note(sprintf('Refund of %s created via API', wc_price($refund_amount)), false, true);
                        }
                    }
                }
            } else {
                // Update custom post status
                wp_update_post(array(
                    'ID' => $booking_id,
                    'post_status' => 'cancelled'
                ));
            }
            
            // Store cancellation details
            update_post_meta($booking_id, 'mptbm_cancelled_at', current_time('mysql'));
            update_post_meta($booking_id, 'mptbm_cancellation_reason', $reason);
            update_post_meta($booking_id, 'mptbm_cancelled_via', 'api');
            
            if ($refund_amount > 0) {
                update_post_meta($booking_id, 'mptbm_refund_amount', $refund_amount);
            }
            
            // Trigger webhook if configured
            $this->trigger_webhook('booking.cancelled', array(
                'booking_id' => $booking_id,
                'taxi_id' => $taxi_id,
                'reason' => $reason,
                'refund_amount' => $refund_amount,
                'cancelled_at' => current_time('mysql')
            ));
            
            $response_data = array(
                'success' => true,
                'message' => 'Booking cancelled successfully',
                'data' => array(
                    'id' => $booking_id,
                    'status' => 'cancelled',
                    'reason' => $reason,
                    'cancelled_at' => current_time('mysql'),
                    'refund_amount' => $refund_amount
                )
            );
            
            return new WP_REST_Response($response_data, 200);
        }
        
        public function update_booking_status($request) {
            $booking_id = $request->get_param('id');
            $new_status = sanitize_text_field($request->get_param('status'));
            
            if (!$booking_id) {
                return new WP_Error('missing_id', 'Booking ID is required', array('status' => 400));
            }
            
            if (!$new_status) {
                return new WP_Error('missing_status', 'Status is required', array('status' => 400));
            }
            
            $booking_post = get_post(absint($booking_id));
            
            if (!$booking_post || ($booking_post->post_type !== 'shop_order' && $booking_post->post_type !== 'mptbm_booking')) {
                return new WP_Error('booking_not_found', 'Booking not found', array('status' => 404));
            }
            
            // Check if this booking belongs to taxi booking system
            $taxi_id = get_post_meta($booking_id, 'mptbm_taxi_id', true);
            if (!$taxi_id) {
                return new WP_Error('not_taxi_booking', 'This is not a taxi booking', array('status' => 404));
            }
            
            // Validate status
            $valid_statuses = array(
                'pending', 'processing', 'on-hold', 'completed', 'cancelled', 'refunded', 'failed'
            );
            
            if (!in_array($new_status, $valid_statuses)) {
                return new WP_Error('invalid_status', 'Invalid status provided', array('status' => 400));
            }
            
            $current_status = str_replace('wc-', '', get_post_status($booking_id));
            
            if ($current_status === $new_status) {
                return new WP_Error('same_status', 'Status is already set to this value', array('status' => 409));
            }
            
            $note = MPTBM_Function::plain_text($request->get_param('note')) ?: sprintf('Status changed to %s via API', $new_status);
            
            $order = null;
            if ($booking_post->post_type === 'shop_order' && function_exists('wc_get_order')) {
                $order = wc_get_order($booking_id);
                // Normalize order to handle refunds (prevent fatal errors)
                $order = $this->get_actual_order($order);
            }
            
            // Update the status
            if ($order) {
                $order->update_status($new_status, $note);
                $order->add_order_note($note, false, true);
            } else {
                wp_update_post(array(
                    'ID' => $booking_id,
                    'post_status' => $new_status
                ));
            }
            
            // Store status change details
            $status_history = get_post_meta($booking_id, 'mptbm_status_history', true) ?: array();
            $status_history[] = array(
                'from' => $current_status,
                'to' => $new_status,
                'note' => $note,
                'changed_at' => current_time('mysql'),
                'changed_via' => 'api'
            );
            update_post_meta($booking_id, 'mptbm_status_history', $status_history);
            
            // Trigger webhook if configured
            $this->trigger_webhook('booking.status_changed', array(
                'booking_id' => $booking_id,
                'taxi_id' => $taxi_id,
                'from_status' => $current_status,
                'to_status' => $new_status,
                'note' => $note,
                'changed_at' => current_time('mysql')
            ));
            
            $response_data = array(
                'success' => true,
                'message' => sprintf('Booking status updated to %s', $new_status),
                'data' => array(
                    'id' => $booking_id,
                    'previous_status' => $current_status,
                    'new_status' => $new_status,
                    'note' => $note,
                    'changed_at' => current_time('mysql')
                )
            );
            
            return new WP_REST_Response($response_data, 200);
        }
        
        public function calculate_booking_price($request) {
            // Validate required parameters
            $required_params = array('taxi_id', 'pickup_location', 'dropoff_location');
            
            foreach ($required_params as $param) {
                if (!$request->get_param($param)) {
                    return new WP_Error('missing_parameter', "Missing required parameter: {$param}", array('status' => 400));
                }
            }
            
            $taxi_id = absint($request->get_param('taxi_id'));
            $pickup_location = MPTBM_Function::plain_text($request->get_param('pickup_location'));
            $dropoff_location = MPTBM_Function::plain_text($request->get_param('dropoff_location'));
            $passenger_count = absint($request->get_param('passenger_count')) ?: 1;
            $pricing_type = sanitize_text_field($request->get_param('pricing_type')) ?: 'distance';
            $pickup_date = sanitize_text_field($request->get_param('pickup_date'));
            $pickup_time = sanitize_text_field($request->get_param('pickup_time'));
            $return_date = sanitize_text_field($request->get_param('return_date'));
            $hours = floatval($request->get_param('hours')); // For hourly pricing
            
            // Validate taxi exists
            $taxi_post = get_post($taxi_id);
            if (!$taxi_post || $taxi_post->post_type !== MPTBM_Function::get_cpt()) {
                return new WP_Error('invalid_taxi', 'Invalid taxi ID', array('status' => 400));
            }
            
            // Get base pricing
            $base_price = floatval(MP_Global_Function::get_post_info($taxi_id, 'mptbm_rent_price', 0));
            $price_per_km = floatval(MP_Global_Function::get_settings('mptbm_general_settings', 'price_per_km', 2));
            $price_per_hour = floatval(MP_Global_Function::get_settings('mptbm_general_settings', 'price_per_hour', 25));
            
            $pricing_breakdown = array(
                'base_price' => $base_price,
                'distance_price' => 0,
                'time_price' => 0,
                'surcharges' => array(),
                'total_before_tax' => $base_price
            );
            
            // Calculate distance-based pricing
            if ($pricing_type === 'distance' || $pricing_type === 'dynamic') {
                $distance = $this->calculate_distance_between_locations($pickup_location, $dropoff_location);
                
                if (!is_wp_error($distance)) {
                    $distance_km = $distance['distance_km'];
                    $pricing_breakdown['distance'] = array(
                        'value' => $distance_km,
                        'unit' => 'km',
                        'duration' => $distance['duration']
                    );
                    $pricing_breakdown['distance_price'] = $distance_km * $price_per_km;
                }
            }
            
            // Calculate hourly pricing
            if ($pricing_type === 'hourly' && $hours > 0) {
                $pricing_breakdown['time_price'] = $hours * $price_per_hour;
                $pricing_breakdown['hours'] = $hours;
            }
            
            // Check if this is actually a return trip (has return date and is not empty/false)
            $is_actual_return = $this->is_actual_return_trip($request->get_param('is_return'), $return_date);
            // Calculate return trip if provided
            if ($is_actual_return && $pricing_type === 'distance') {
                $pricing_breakdown['distance_price'] *= 2; // Round trip
                $pricing_breakdown['return_trip'] = true;
            }
            
            // Apply passenger multiplier
            $passenger_multiplier = floatval(MP_Global_Function::get_settings('mptbm_general_settings', 'passenger_price_multiplier', 1));
            if ($passenger_count > 1 && $passenger_multiplier > 1) {
                $extra_passenger_cost = ($passenger_count - 1) * ($passenger_multiplier - 1) * $base_price;
                $pricing_breakdown['surcharges']['extra_passengers'] = $extra_passenger_cost;
            }
            
            // Apply time-based surcharges
            if ($pickup_date && $pickup_time) {
                $pickup_datetime = strtotime($pickup_date . ' ' . $pickup_time);
                $hour = date('H', $pickup_datetime);
                $day_of_week = date('w', $pickup_datetime);
                
                // Night surcharge (22:00 - 06:00)
                $night_surcharge = floatval(MP_Global_Function::get_settings('mptbm_general_settings', 'night_surcharge', 0));
                if (($hour >= 22 || $hour < 6) && $night_surcharge > 0) {
                    $pricing_breakdown['surcharges']['night_surcharge'] = $night_surcharge;
                }
                
                // Weekend surcharge (Saturday = 6, Sunday = 0)
                $weekend_surcharge = floatval(MP_Global_Function::get_settings('mptbm_general_settings', 'weekend_surcharge', 0));
                if (($day_of_week == 0 || $day_of_week == 6) && $weekend_surcharge > 0) {
                    $pricing_breakdown['surcharges']['weekend_surcharge'] = $weekend_surcharge;
                }
            }
            
            // Calculate total before tax
            $pricing_breakdown['total_before_tax'] = $base_price + $pricing_breakdown['distance_price'] + 
                                                    $pricing_breakdown['time_price'] + 
                                                    array_sum($pricing_breakdown['surcharges']);
            
            // Apply tax
            $tax_rate = floatval(MP_Global_Function::get_settings('mptbm_general_settings', 'tax_rate', 0));
            $pricing_breakdown['tax'] = array(
                'rate' => $tax_rate,
                'amount' => ($pricing_breakdown['total_before_tax'] * $tax_rate / 100)
            );
            
            $pricing_breakdown['total'] = $pricing_breakdown['total_before_tax'] + $pricing_breakdown['tax']['amount'];
            
            // Round prices to 2 decimal places
            $pricing_breakdown['base_price'] = round($pricing_breakdown['base_price'], 2);
            $pricing_breakdown['distance_price'] = round($pricing_breakdown['distance_price'], 2);
            $pricing_breakdown['time_price'] = round($pricing_breakdown['time_price'], 2);
            $pricing_breakdown['total_before_tax'] = round($pricing_breakdown['total_before_tax'], 2);
            $pricing_breakdown['tax']['amount'] = round($pricing_breakdown['tax']['amount'], 2);
            $pricing_breakdown['total'] = round($pricing_breakdown['total'], 2);
            
            foreach ($pricing_breakdown['surcharges'] as $key => $value) {
                $pricing_breakdown['surcharges'][$key] = round($value, 2);
            }
            
            $response_data = array(
                'success' => true,
                'data' => array(
                    'taxi_id' => $taxi_id,
                    'taxi_title' => $taxi_post->post_title,
                    'pricing_type' => $pricing_type,
                    'passenger_count' => $passenger_count,
                    'pickup_location' => $pickup_location,
                    'dropoff_location' => $dropoff_location,
                    'return_date' => $return_date,
                    'is_return' => $is_actual_return,
                    'pricing_breakdown' => $pricing_breakdown,
                    'currency' => get_option('woocommerce_currency', 'USD'),
                    'currency_symbol' => function_exists('get_woocommerce_currency_symbol') ? get_woocommerce_currency_symbol() : '$',
                    'calculated_at' => current_time('mysql')
                ),
                'message' => sprintf('Price calculated: %s %s', 
                    function_exists('get_woocommerce_currency_symbol') ? get_woocommerce_currency_symbol() : '$',
                    $pricing_breakdown['total']
                )
            );
            
            return new WP_REST_Response($response_data, 200);
        }
        
        // Helper method for distance calculation in price calculation
        private function calculate_distance_between_locations($origin, $destination) {
            $api_key = MP_Global_Function::get_settings('mptbm_map_api_settings', 'gmap_api_key');
            if (!$api_key) {
                return new WP_Error('missing_api_key', 'Google Maps API key not configured');
            }
            
            $url = 'https://maps.googleapis.com/maps/api/distancematrix/json';
            $params = array(
                'origins' => $origin,
                'destinations' => $destination,
                'key' => $api_key,
                'units' => 'metric',
                'mode' => 'driving'
            );
            
            $response = wp_remote_get($url . '?' . http_build_query($params));
            
            if (is_wp_error($response)) {
                return $response;
            }
            
            $body = wp_remote_retrieve_body($response);
            $data = json_decode($body, true);
            
            if ($data['status'] !== 'OK') {
                return new WP_Error('google_api_error', 'Google API error: ' . $data['status']);
            }
            
            $element = $data['rows'][0]['elements'][0] ?? null;
            
            if (!$element || $element['status'] !== 'OK') {
                return new WP_Error('route_not_found', 'Route not found');
            }
            
            return array(
                'distance_km' => $element['distance']['value'] / 1000,
				'duration' => $element['duration']['text'],
				'duration_value' => absint($element['duration']['value'])
            );
        }
        
        // Enhanced input validation helpers
        private function validate_date($date, $field_name = 'date') {
            if (empty($date)) {
                return new WP_Error('missing_date', "Missing {$field_name}", array('status' => 400));
            }
            
            $timestamp = strtotime($date);
            if (!$timestamp) {
                return new WP_Error('invalid_date', "Invalid {$field_name} format. Use Y-m-d format.", array('status' => 400));
            }
            
            // Check if date is in the past (for pickup dates)
            if ($field_name === 'pickup_date' && $timestamp < strtotime('today')) {
                return new WP_Error('past_date', 'Pickup date cannot be in the past', array('status' => 400));
            }
            
            // Check if date is too far in the future
            $max_advance_days = absint(MP_Global_Function::get_settings('mptbm_general_settings', 'max_advance_days', 365));
            if ($timestamp > strtotime("+{$max_advance_days} days")) {
                return new WP_Error('date_too_far', "Date cannot be more than {$max_advance_days} days in advance", array('status' => 400));
            }
            
            return true;
        }
        
        private function validate_time($time, $field_name = 'time') {
            if (empty($time)) {
                return new WP_Error('missing_time', "Missing {$field_name}", array('status' => 400));
            }
            
            // Validate time format (H:i or H:i:s)
            if (!preg_match('/^([01]?[0-9]|2[0-3]):[0-5][0-9](:[0-5][0-9])?$/', $time)) {
                return new WP_Error('invalid_time', "Invalid {$field_name} format. Use H:i format (e.g., 14:30)", array('status' => 400));
            }
            
            return true;
        }
        
        private function validate_location($location, $field_name = 'location') {
            if (empty($location)) {
                return new WP_Error('missing_location', "Missing {$field_name}", array('status' => 400));
            }
            
            $location = sanitize_text_field($location);
            if (strlen($location) < 3) {
                return new WP_Error('location_too_short', "{$field_name} must be at least 3 characters long", array('status' => 400));
            }
            
            if (strlen($location) > 255) {
                return new WP_Error('location_too_long', "{$field_name} cannot exceed 255 characters", array('status' => 400));
            }
            
            return $location;
        }
        
        private function validate_passenger_count($count, $taxi_id = null) {
            $count = absint($count);
            
            if ($count <= 0) {
                return new WP_Error('invalid_passenger_count', 'Passenger count must be at least 1', array('status' => 400));
            }
            
            if ($count > 50) {
                return new WP_Error('too_many_passengers', 'Passenger count cannot exceed 50', array('status' => 400));
            }
            
            // Check against taxi capacity if taxi_id is provided
            if ($taxi_id) {
                $max_passengers = MPTBM_Function::get_feature_passenger($taxi_id);
                if ($max_passengers && $count > $max_passengers) {
                    return new WP_Error('exceeds_capacity', "Selected taxi can accommodate maximum {$max_passengers} passengers", array('status' => 400));
                }
            }
            
            return $count;
        }
        
        private function validate_email($email, $field_name = 'email') {
            if (empty($email)) {
                return new WP_Error('missing_email', "Missing {$field_name}", array('status' => 400));
            }
            
            $email = sanitize_email($email);
            if (!is_email($email)) {
                return new WP_Error('invalid_email', "Invalid {$field_name} format", array('status' => 400));
            }
            
            return $email;
        }
        
        private function validate_phone($phone, $required = false) {
            if (empty($phone)) {
                if ($required) {
                    return new WP_Error('missing_phone', 'Phone number is required', array('status' => 400));
                }
                return '';
            }
            
            $phone = sanitize_text_field($phone);
            
            // Basic phone validation - allow numbers, spaces, dashes, parentheses, plus sign
            if (!preg_match('/^[+]?[(]?[\d\s\-()]+$/', $phone)) {
                return new WP_Error('invalid_phone', 'Invalid phone number format', array('status' => 400));
            }
            
            // Check length
            $digits_only = preg_replace('/[^\d]/', '', $phone);
            if (strlen($digits_only) < 7 || strlen($digits_only) > 15) {
                return new WP_Error('invalid_phone_length', 'Phone number must contain 7-15 digits', array('status' => 400));
            }
            
            return $phone;
        }
        
        private function validate_booking_permissions($booking_id, $action = 'view') {
            // Check if user has permission to access this booking
            $current_user = wp_get_current_user();
            
            // Admins can access any booking
            if (current_user_can('manage_options')) {
                return true;
            }
            
            // Check if it's the customer's own booking
            $customer_id = get_post_meta($booking_id, '_customer_user', true);
            if ($customer_id && $customer_id == $current_user->ID) {
                return true;
            }
            
            // Check if customer email matches current user email
            $customer_email = get_post_meta($booking_id, '_billing_email', true);
            if ($customer_email && $customer_email === $current_user->user_email) {
                return true;
            }
            
            return new WP_Error('insufficient_permissions', "Insufficient permissions to {$action} this booking", array('status' => 403));
        }
        
        private function sanitize_and_validate_parameters($request, $validation_rules) {
            $validated_data = array();
            $errors = array();
            
            foreach ($validation_rules as $param => $rules) {
                $value = $request->get_param($param);
                $field_errors = array();
                
                // Check if required
                if (isset($rules['required']) && $rules['required'] && empty($value)) {
                    $field_errors[] = "Missing required parameter: {$param}";
                    continue;
                }
                
                // Skip validation if value is empty and not required
                if (empty($value) && (!isset($rules['required']) || !$rules['required'])) {
                    $validated_data[$param] = '';
                    continue;
                }
                
                // Apply sanitization
                switch ($rules['type']) {
                    case 'email':
                        $value = sanitize_email($value);
                        if (!is_email($value)) {
                            $field_errors[] = "Invalid email format for {$param}";
                        }
                        break;
                        
                    case 'int':
                        $value = absint($value);
                        if (isset($rules['min']) && $value < $rules['min']) {
                            $field_errors[] = "{$param} must be at least {$rules['min']}";
                        }
                        if (isset($rules['max']) && $value > $rules['max']) {
                            $field_errors[] = "{$param} cannot exceed {$rules['max']}";
                        }
                        break;
                        
                    case 'float':
                        $value = floatval($value);
                        if (isset($rules['min']) && $value < $rules['min']) {
                            $field_errors[] = "{$param} must be at least {$rules['min']}";
                        }
                        if (isset($rules['max']) && $value > $rules['max']) {
                            $field_errors[] = "{$param} cannot exceed {$rules['max']}";
                        }
                        break;
                        
                    case 'string':
                        $value = sanitize_text_field($value);
                        if (isset($rules['min_length']) && strlen($value) < $rules['min_length']) {
                            $field_errors[] = "{$param} must be at least {$rules['min_length']} characters long";
                        }
                        if (isset($rules['max_length']) && strlen($value) > $rules['max_length']) {
                            $field_errors[] = "{$param} cannot exceed {$rules['max_length']} characters";
                        }
                        break;
                        
                    case 'textarea':
                        $value = sanitize_textarea_field($value);
                        if (isset($rules['max_length']) && strlen($value) > $rules['max_length']) {
                            $field_errors[] = "{$param} cannot exceed {$rules['max_length']} characters";
                        }
                        break;
                        
                    case 'date':
                        $validation_result = $this->validate_date($value, $param);
                        if (is_wp_error($validation_result)) {
                            $field_errors[] = $validation_result->get_error_message();
                        }
                        break;
                        
                    case 'time':
                        $validation_result = $this->validate_time($value, $param);
                        if (is_wp_error($validation_result)) {
                            $field_errors[] = $validation_result->get_error_message();
                        }
                        break;
                        
                    case 'enum':
                        if (isset($rules['values']) && !in_array($value, $rules['values'])) {
                            $field_errors[] = "{$param} must be one of: " . implode(', ', $rules['values']);
                        }
                        break;
                }
                
                if (!empty($field_errors)) {
                    $errors[$param] = $field_errors;
                } else {
                    $validated_data[$param] = $value;
                }
            }
            
            if (!empty($errors)) {
                return new WP_Error('validation_failed', 'Validation failed', array(
                    'status' => 400,
                    'errors' => $errors
                ));
            }
            
            return $validated_data;
        }
        
        // Enhanced error logging
        private function log_api_error($error, $request, $context = '') {
            if (MP_Global_Function::get_settings('mptbm_rest_api_settings', 'error_logging', 'yes') !== 'yes') {
                return;
            }
            
            $log_entry = array(
                'timestamp' => current_time('mysql'),
                'endpoint' => $request->get_route(),
                'method' => $request->get_method(),
                'error_code' => $error->get_error_code(),
                'error_message' => $error->get_error_message(),
                'context' => $context,
                'user_agent' => $request->get_header('User-Agent'),
                'ip_address' => $this->get_client_ip()
            );
            
        }
        
        // Webhook functionality
        private function trigger_webhook($event, $data) {
            $webhook_url = MP_Global_Function::get_settings('mptbm_rest_api_settings', 'webhook_url', '');
            
            if (!$webhook_url) {
                return; // No webhook configured
            }
            
            $webhook_secret = MP_Global_Function::get_settings('mptbm_rest_api_settings', 'webhook_secret', '');
            
            $payload = array(
                'event' => $event,
                'data' => $data,
                'timestamp' => current_time('timestamp'),
                'site_url' => get_site_url()
            );
            
            $headers = array(
                'Content-Type' => 'application/json',
                'User-Agent' => 'MPTBM-Webhook/1.0'
            );
            
            // Add signature if secret is configured
            if ($webhook_secret) {
                $signature = hash_hmac('sha256', json_encode($payload), $webhook_secret);
                $headers['X-MPTBM-Signature'] = 'sha256=' . $signature;
            }
            
            // Send webhook asynchronously
            wp_remote_post($webhook_url, array(
                'method' => 'POST',
                'headers' => $headers,
                'body' => json_encode($payload),
                'timeout' => 10,
                'blocking' => false // Don't wait for response
            ));
            
           
        }
        
        // Location operations
        public function location_autocomplete($request) {
            $query = sanitize_text_field($request->get_param('query'));
            $limit = min(absint($request->get_param('limit')) ?: 5, 20);
            
            if (!$query) {
                return new WP_Error('missing_query', 'Search query is required', array('status' => 400));
            }
            
            $api_key = MP_Global_Function::get_settings('mptbm_map_api_settings', 'gmap_api_key');
            if (!$api_key) {
                return new WP_Error('missing_api_key', 'Google Maps API key not configured', array('status' => 500));
            }
            
            // Call Google Places API
            $url = 'https://maps.googleapis.com/maps/api/place/autocomplete/json';
            $params = array(
                'input' => $query,
                'key' => $api_key,
                'types' => 'address',
                'components' => 'country:' . MP_Global_Function::get_settings('mptbm_map_api_settings', 'mp_country', 'BD')
            );
            
            $response = wp_remote_get($url . '?' . http_build_query($params));
            
            if (is_wp_error($response)) {
                return new WP_Error('api_error', 'Failed to fetch autocomplete suggestions', array('status' => 500));
            }
            
            $body = wp_remote_retrieve_body($response);
            $data = json_decode($body, true);
            
            if ($data['status'] !== 'OK' && $data['status'] !== 'ZERO_RESULTS') {
                return new WP_Error('google_api_error', 'Google API error: ' . $data['status'], array('status' => 500));
            }
            
            $suggestions = array();
            if (isset($data['predictions'])) {
                $predictions = array_slice($data['predictions'], 0, $limit);
                
                foreach ($predictions as $prediction) {
                    $suggestions[] = array(
                        'place_id' => $prediction['place_id'],
                        'description' => $prediction['description'],
                        'main_text' => $prediction['structured_formatting']['main_text'] ?? '',
                        'secondary_text' => $prediction['structured_formatting']['secondary_text'] ?? ''
                    );
                }
            }
            
            return new WP_REST_Response(array(
                'success' => true,
                'data' => $suggestions,
                'query' => $query,
                'message' => sprintf('Found %d suggestions', count($suggestions))
            ), 200);
        }
        
        public function calculate_distance($request) {
            $origin = sanitize_text_field($request->get_param('origin'));
            $destination = sanitize_text_field($request->get_param('destination'));
            
            if (!$origin || !$destination) {
                return new WP_Error('missing_locations', 'Origin and destination are required', array('status' => 400));
            }
            
            $api_key = MP_Global_Function::get_settings('mptbm_map_api_settings', 'gmap_api_key');
            if (!$api_key) {
                return new WP_Error('missing_api_key', 'Google Maps API key not configured', array('status' => 500));
            }
            
            // Call Google Distance Matrix API
            $url = 'https://maps.googleapis.com/maps/api/distancematrix/json';
            $params = array(
                'origins' => $origin,
                'destinations' => $destination,
                'key' => $api_key,
                'units' => 'metric',
                'mode' => 'driving'
            );
            
            $response = wp_remote_get($url . '?' . http_build_query($params));
            
            if (is_wp_error($response)) {
                return new WP_Error('api_error', 'Failed to calculate distance', array('status' => 500));
            }
            
            $body = wp_remote_retrieve_body($response);
            $data = json_decode($body, true);
            
            if ($data['status'] !== 'OK') {
                return new WP_Error('google_api_error', 'Google API error: ' . $data['status'], array('status' => 500));
            }
            
            $element = $data['rows'][0]['elements'][0] ?? null;
            
            if (!$element || $element['status'] !== 'OK') {
                return new WP_Error('route_not_found', 'Route not found', array('status' => 404));
            }
            
            // Calculate price based on distance
            $distance_km = $element['distance']['value'] / 1000;
            $base_price = floatval(MP_Global_Function::get_settings('mptbm_general_settings', 'base_price', 50));
            $price_per_km = floatval(MP_Global_Function::get_settings('mptbm_general_settings', 'price_per_km', 2));
            $estimated_price = $base_price + ($distance_km * $price_per_km);
            
            return new WP_REST_Response(array(
                'success' => true,
                'data' => array(
                    'distance' => array(
                        'text' => $element['distance']['text'],
                        'value' => $element['distance']['value'],
                        'kilometers' => round($distance_km, 2)
                    ),
                    'duration' => array(
                        'text' => $element['duration']['text'],
                        'value' => $element['duration']['value'],
                        'minutes' => round($element['duration']['value'] / 60, 1)
                    ),
                    'price_estimate' => array(
                        'amount' => round($estimated_price, 2),
                        'currency' => get_option('woocommerce_currency', 'USD'),
                        'base_price' => $base_price,
                        'distance_price' => round($distance_km * $price_per_km, 2)
                    )
                ),
                'origin' => $origin,
                'destination' => $destination
            ), 200);
        }
        
        public function get_route_information($request) {
            $origin = sanitize_text_field($request->get_param('origin'));
            $destination = sanitize_text_field($request->get_param('destination'));
            $waypoints = $request->get_param('waypoints') ? sanitize_text_field($request->get_param('waypoints')) : '';
            
            if (!$origin || !$destination) {
                return new WP_Error('missing_locations', 'Origin and destination are required', array('status' => 400));
            }
            
            $api_key = MP_Global_Function::get_settings('mptbm_map_api_settings', 'gmap_api_key');
            if (!$api_key) {
                return new WP_Error('missing_api_key', 'Google Maps API key not configured', array('status' => 500));
            }
            
            // Call Google Directions API
            $url = 'https://maps.googleapis.com/maps/api/directions/json';
            $params = array(
                'origin' => $origin,
                'destination' => $destination,
                'key' => $api_key,
                'mode' => 'driving',
                'alternatives' => 'true'
            );
            
            if ($waypoints) {
                $params['waypoints'] = $waypoints;
            }
            
            $response = wp_remote_get($url . '?' . http_build_query($params));
            
            if (is_wp_error($response)) {
                return new WP_Error('api_error', 'Failed to get route information', array('status' => 500));
            }
            
            $body = wp_remote_retrieve_body($response);
            $data = json_decode($body, true);
            
            if ($data['status'] !== 'OK') {
                return new WP_Error('google_api_error', 'Google API error: ' . $data['status'], array('status' => 500));
            }
            
            $routes = array();
            foreach ($data['routes'] as $route) {
                $leg = $route['legs'][0];
                $routes[] = array(
                    'summary' => $route['summary'],
                    'distance' => $leg['distance'],
                    'duration' => $leg['duration'],
                    'start_address' => $leg['start_address'],
                    'end_address' => $leg['end_address'],
                    'polyline' => $route['overview_polyline']['points']
                );
            }
            
            return new WP_REST_Response(array(
                'success' => true,
                'data' => $routes,
                'origin' => $origin,
                'destination' => $destination
            ), 200);
        }
        
        // Settings operations
        public function get_pricing_settings($request) {
            $pricing_settings = array(
                'base_price' => floatval(MP_Global_Function::get_settings('mptbm_general_settings', 'base_price', 50)),
                'price_per_km' => floatval(MP_Global_Function::get_settings('mptbm_general_settings', 'price_per_km', 2)),
                'passenger_price_multiplier' => floatval(MP_Global_Function::get_settings('mptbm_general_settings', 'passenger_price_multiplier', 1)),
                'night_surcharge' => floatval(MP_Global_Function::get_settings('mptbm_general_settings', 'night_surcharge', 0)),
                'weekend_surcharge' => floatval(MP_Global_Function::get_settings('mptbm_general_settings', 'weekend_surcharge', 0)),
                'currency' => get_option('woocommerce_currency', 'USD'),
                'currency_symbol' => get_woocommerce_currency_symbol(),
                'tax_rate' => floatval(MP_Global_Function::get_settings('mptbm_general_settings', 'tax_rate', 0))
            );
            
            return new WP_REST_Response(array(
                'success' => true,
                'data' => $pricing_settings
            ), 200);
        }
        
        public function get_operational_settings($request) {
            $operational_settings = array(
                'booking_buffer_time' => absint(MP_Global_Function::get_settings('mptbm_general_settings', 'enable_buffer_time', 60)),
                'max_advance_booking_days' => absint(MP_Global_Function::get_settings('mptbm_general_settings', 'max_advance_days', 30)),
                'operating_hours' => array(
                    'start' => MP_Global_Function::get_settings('mptbm_general_settings', 'operating_start_time', '06:00'),
                    'end' => MP_Global_Function::get_settings('mptbm_general_settings', 'operating_end_time', '22:00')
                ),
                'timezone' => get_option('timezone_string', 'UTC'),
                'date_format' => get_option('date_format', 'Y-m-d'),
                'time_format' => get_option('time_format', 'H:i'),
                'minimum_trip_distance' => floatval(MP_Global_Function::get_settings('mptbm_general_settings', 'min_distance', 1)),
                'maximum_trip_distance' => floatval(MP_Global_Function::get_settings('mptbm_general_settings', 'max_distance', 100)),
                'auto_confirm_bookings' => MP_Global_Function::get_settings('mptbm_general_settings', 'auto_confirm', 'no') === 'yes'
            );
            
            return new WP_REST_Response(array(
                'success' => true,
                'data' => $operational_settings
            ), 200);
        }
        
        public function get_operation_zones($request) {
            // Get configured operation zones
            $zones_setting = MP_Global_Function::get_settings('mptbm_general_settings', 'operation_zones', '');
            $zones = array();
            
            if ($zones_setting) {
                // Parse zones if stored as JSON or serialized data
                $parsed_zones = maybe_unserialize($zones_setting);
                if (is_array($parsed_zones)) {
                    $zones = $parsed_zones;
                } else {
                    // Fallback: treat as comma-separated list
                    $zone_names = array_map('trim', explode(',', $zones_setting));
                    foreach ($zone_names as $name) {
                        if (!empty($name)) {
                            $zones[] = array(
                                'name' => $name,
                                'type' => 'area',
                                'coordinates' => array()
                            );
                        }
                    }
                }
            }
            
            // Add default zone based on map settings if no zones configured
            if (empty($zones)) {
                $zones[] = array(
                    'name' => 'Default Service Area',
                    'type' => 'circle',
                    'center' => array(
                        'lat' => floatval(MP_Global_Function::get_settings('mptbm_map_api_settings', 'mp_latitude', 23.81234828905659)),
                        'lng' => floatval(MP_Global_Function::get_settings('mptbm_map_api_settings', 'mp_longitude', 90.41069652669002))
                    ),
                    'radius' => floatval(MP_Global_Function::get_settings('mptbm_general_settings', 'service_radius', 50)), // km
                    'country' => MP_Global_Function::get_settings('mptbm_map_api_settings', 'mp_country', 'BD')
                );
            }
            
            return new WP_REST_Response(array(
                'success' => true,
                'data' => $zones,
                'message' => sprintf('Found %d operation zones', count($zones))
            ), 200);
        }

        /**
         * Determine whether the request indicates an actual return trip.
         */
        private function is_actual_return_trip($is_return_value, $return_date_value) {
            $has_return_flag = !empty($is_return_value) && $is_return_value != '0' && $is_return_value != 'false' && $is_return_value !== false;
            $has_return_date = !empty($return_date_value) && $return_date_value != '0' && $return_date_value != 'false' && $return_date_value !== false;
            return $has_return_flag && $has_return_date;
        }

        /**
         * Sanitize the optional extra service data coming from the API.
         */
        private function sanitize_extra_service_info($extra_service) {
            if (empty($extra_service)) {
                return array();
            }

            if (is_string($extra_service)) {
                $decoded = json_decode($extra_service, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                    $extra_service = $decoded;
                } else {
                    return sanitize_text_field($extra_service);
                }
            }

            if (!is_array($extra_service)) {
                return array();
            }

            return array_map(function($value) {
                if (is_array($value)) {
                    return array_map('sanitize_text_field', $value);
                }
                return sanitize_text_field($value);
            }, $extra_service);
        }

		private function normalize_api_extra_services($taxi_id, $extra_service) {
			$rows = $this->sanitize_extra_service_info($extra_service);
			if (empty($rows)) {
				return array();
			}
			if (!is_array($rows)) {
				return new WP_Error('invalid_extra_service', 'Extra services must be an array', array('status' => 400));
			}
			if (isset($rows['service_name'])) {
				$rows = array($rows);
			}
			$allowed = wp_list_pluck(MPTBM_Function::get_available_extra_services($taxi_id), 'service_name');
			$normalized = array();
			foreach (array_slice($rows, 0, 25) as $row) {
				if (!is_array($row)) {
					return new WP_Error('invalid_extra_service', 'Invalid extra service data', array('status' => 400));
				}
				$name = sanitize_text_field($row['service_name'] ?? $row['name'] ?? '');
				$quantity = max(1, absint($row['service_quantity'] ?? $row['quantity'] ?? 1));
				if (!$name || $quantity > 100 || !in_array($name, $allowed, true)) {
					return new WP_Error('invalid_extra_service', 'An invalid extra service was selected', array('status' => 400));
				}
				$normalized[] = array(
					'service_name'     => $name,
					'service_quantity' => $quantity,
					'service_price'    => (float) MPTBM_Function::get_extra_service_price_by_name($taxi_id, $name),
				);
			}
			return $normalized;
		}

        /**
         * Get the actual parent order if the provided order is a refund.
         * This handles the Automattic\WooCommerce\Admin\Overrides\OrderRefund fatal errors
         * where methods like get_customer_id() are missing on refund objects.
         */
        private function get_actual_order($order) {
            if (!$order) {
                return $order;
            }

            // If it's a refund, it will have a parent order ID
            if (method_exists($order, 'get_parent_id') && $order->get_parent_id() > 0) {
                $parent_order = wc_get_order($order->get_parent_id());
                return $parent_order ?: $order;
            }

            return $order;
        }

        /**
         * Build a richer taxi details payload for booking responses.
         */
        private function build_taxi_details($taxi_id) {
            $taxi_post = get_post($taxi_id);
            if (!$taxi_post || $taxi_post->post_type !== MPTBM_Function::get_cpt()) {
                return array();
            }

            $details = array(
                'id' => $taxi_post->ID,
                'title' => $taxi_post->post_title,
                'description' => $taxi_post->post_content,
                'excerpt' => $taxi_post->post_excerpt,
                'status' => get_post_status($taxi_post),
                'featured_image' => get_the_post_thumbnail_url($taxi_post->ID, 'full'),
                'permalink' => get_permalink($taxi_post),
                'price' => MP_Global_Function::get_post_info($taxi_post->ID, 'mptbm_rent_price', 0),
                'rent_type' => MP_Global_Function::get_post_info($taxi_post->ID, 'mptbm_rent_type', 'taxi'),
                'max_passengers' => MPTBM_Function::get_feature_passenger($taxi_post->ID),
                'max_bags' => MPTBM_Function::get_feature_bag($taxi_post->ID),
                'schedule' => method_exists('MPTBM_Function', 'get_schedule') ? MPTBM_Function::get_schedule($taxi_post->ID) : array(),
                'meta' => array(
                    'vehicle_type' => MP_Global_Function::get_post_info($taxi_post->ID, 'mptbm_vehicle_type', ''),
                    'vehicle_model' => MP_Global_Function::get_post_info($taxi_post->ID, 'mptbm_vehicle_model', ''),
                    'vehicle_color' => MP_Global_Function::get_post_info($taxi_post->ID, 'mptbm_vehicle_color', ''),
                ),
            );

            // Add taxonomy data (categories)
            $categories = get_the_terms($taxi_post->ID, MPTBM_Function::get_category_slug());
            if ($categories && !is_wp_error($categories)) {
                $details['categories'] = array_map(function($cat) {
                    return array(
                        'id' => $cat->term_id,
                        'name' => $cat->name,
                        'slug' => $cat->slug
                    );
                }, $categories);
            } else {
                $details['categories'] = array();
            }

            return $details;
        }

        /**
         * Get return date from order item, handling same-day returns
         */
        private function get_return_date_from_item($item_id, $pickup_date, $return_flag) {
            // Check if it's a return trip
            if (empty($return_flag) || $return_flag == '0' || $return_flag == '1') {
                return '';
            }
            
            // First check for different date return
            $return_date = wc_get_order_item_meta($item_id, '_mptbm_return_target_date', true);
            if (!empty($return_date)) {
                return $return_date;
            }
            
            // Check alternative meta key
            $return_date = wc_get_order_item_meta($item_id, '_mptbm_return_date', true);
            if (!empty($return_date)) {
                return $return_date;
            }
            
            // If it's a return trip but no separate date stored, it's same-day return
            // Use pickup date as return date
            if ($return_flag > 1 && !empty($pickup_date)) {
                return $pickup_date;
            }
            
            return '';
        }

        /**
         * Get return time from order item, handling same-day returns
         */
        private function get_return_time_from_item($item_id, $pickup_time, $return_flag) {
            // Check if it's a return trip
            if (empty($return_flag) || $return_flag == '0' || $return_flag == '1') {
                return '';
            }
            
            // First check for different date return time
            $return_time = wc_get_order_item_meta($item_id, '_mptbm_return_target_time', true);
            if (!empty($return_time) && $return_time != '0') {
                // Convert decimal time to HH:MM format if needed
                return $this->format_return_time($return_time);
            }
            
            // Check alternative meta key
            $return_time = wc_get_order_item_meta($item_id, '_mptbm_return_time', true);
            if (!empty($return_time) && $return_time != '0') {
                return $this->format_return_time($return_time);
            }
            
            // For same-day returns, return time might not be stored separately
            // Return empty string - caller can use pickup_time if needed
            return '';
        }

        /**
         * Format return time from decimal format to HH:MM
         */
        private function format_return_time($return_time) {
            if (empty($return_time) || $return_time == '0') {
                return '';
            }
            
            // If already in HH:MM format, return as is
            if (preg_match('/^\d{2}:\d{2}$/', $return_time)) {
                return $return_time;
            }
            
            // Convert decimal time to HH:MM
            $time_parts = explode('.', $return_time);
            $hours = isset($time_parts[0]) ? intval($time_parts[0]) : 0;
            $decimal_part = isset($time_parts[1]) ? intval($time_parts[1]) : 0;
            
            $interval_time = method_exists('MPTBM_Function', 'get_general_settings') 
                ? MPTBM_Function::get_general_settings('mptbm_pickup_interval_time') 
                : '30';
            
            if ($interval_time == "5" || $interval_time == "15") {
                if ($decimal_part != 3) {
                    $minutes = $decimal_part * 1;
                } else {
                    $minutes = $decimal_part * 10;
                }
            } else {
                $minutes = $decimal_part * 1;
            }
            
            // Ensure minutes are within valid range
            if ($minutes >= 60) {
                $hours += floor($minutes / 60);
                $minutes = $minutes % 60;
            }
            
            return sprintf('%02d:%02d', $hours, $minutes);
        }

        /**
         * Get selected bag count from WooCommerce order item meta
         */
        private function get_booking_bag_count_from_item($item_id) {
            $bag_keys = array(
                '_mptbm_max_bag',
                '_mptbm_bag',
                '_mptbm_bags',
                '_mptbm_maximum_bag'
            );

            foreach ($bag_keys as $key) {
                $val = wc_get_order_item_meta($item_id, $key, true);
                if ($val !== '' && $val !== null) {
                    return absint($val);
                }
            }

            return '';
        }

        /**
         * Get selected bag count from custom booking post meta
         */
        private function get_booking_bag_count_from_post($post_id) {
            $bag_keys = array(
                'mptbm_max_bag',
                'mptbm_bag',
                'mptbm_bags',
                'mptbm_maximum_bag'
            );

            foreach ($bag_keys as $key) {
                $val = get_post_meta($post_id, $key, true);
                if ($val !== '' && $val !== null) {
                    return absint($val);
                }
            }

            return '';
        }

        /**
         * Get return date from post meta, handling same-day returns
         */
        private function get_return_date_from_post_meta($post_id, $pickup_date, $return_flag) {
            // Check if it's a return trip
            if (empty($return_flag) || $return_flag == '0' || $return_flag == '1') {
                return '';
            }
            
            // First check for different date return
            $return_date = get_post_meta($post_id, 'mptbm_return_target_date', true);
            if (!empty($return_date)) {
                return $return_date;
            }
            
            // Check alternative meta key
            $return_date = get_post_meta($post_id, 'mptbm_return_date', true);
            if (!empty($return_date)) {
                return $return_date;
            }
            
            // If it's a return trip but no separate date stored, it's same-day return
            // Use pickup date as return date
            if ($return_flag > 1 && !empty($pickup_date)) {
                return $pickup_date;
            }
            
            return '';
        }

        /**
         * Get return time from post meta, handling same-day returns
         */
        private function get_return_time_from_post_meta($post_id, $pickup_time, $return_flag) {
            // Check if it's a return trip
            if (empty($return_flag) || $return_flag == '0' || $return_flag == '1') {
                return '';
            }
            
            // First check for different date return time
            $return_time = get_post_meta($post_id, 'mptbm_return_target_time', true);
            if (!empty($return_time) && $return_time != '0') {
                return $this->format_return_time($return_time);
            }
            
            // Check alternative meta key
            $return_time = get_post_meta($post_id, 'mptbm_return_time', true);
            if (!empty($return_time) && $return_time != '0') {
                return $this->format_return_time($return_time);
            }
            
            // For same-day returns, return time might not be stored separately
            return '';
        }
        
        // Cleanup method for old API logs
        public function cleanup_old_api_logs() {
            $logging_enabled = MP_Global_Function::get_settings('mptbm_rest_api_settings', 'api_logging', 'yes');
            
            if ($logging_enabled !== 'yes') {
                return;
            }
            
            global $wpdb;
            
            // Ensure table names are initialized
            if (empty($this->api_logs_table)) {
                $this->init_table_names();
            }
            
            // Delete logs older than 30 days to prevent database bloat
            $deleted = $wpdb->query(
                "DELETE FROM {$this->api_logs_table} 
                 WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 DAY) 
                 LIMIT 1000"
            );
            
            
        }
    }
}
