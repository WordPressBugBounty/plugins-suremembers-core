<?php
/**
 * Rules Engine.
 *
 * @package suremembers
 *
 * @since 1.0.0
 */

namespace SureMembersCore\Admin;

use SureMembersCore\Inc\Access;
use SureMembersCore\Inc\Access_Groups;
use SureMembersCore\Inc\Restricted;
use SureMembersCore\Inc\Settings;
use SureMembersCore\Inc\Template_Redirect;
use SureMembersCore\Inc\Traits\Get_Instance;
use SureMembersCore\Inc\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Rules Engine
 *
 * @since 0.0.1
 */
class Rules_Engine {
	use Get_Instance;

	/**
	 * IDs of posts hidden from the current user in this request.
	 *
	 * @var array<int, bool>
	 */
	private $restricted_post_ids = [];

	/**
	 * Constructor
	 *
	 * @since  0.0.1
	 */
	public function __construct() {
		add_action( 'init', [ $this, 'register_suremembers_post_type' ] );
		add_action( 'wp_ajax_nopriv_suremembers_user_log', [ $this, 'suremembers_user_login' ] );
		add_action( 'wp_ajax_suremembers_user_logout', [ $this, 'suremembers_user_logout' ] );
		add_filter( 'posts_results', [ $this, 'search_result' ], 10, 2 );
		add_filter( 'the_posts', [ $this, 'search_result' ], 10, 2 );
		add_filter( 'get_the_excerpt', [ $this, 'restricted_excerpt' ], 99, 2 );
		add_filter( 'the_content', [ $this, 'restricted_loop_content' ], 99 );
		add_action( 'wp_logout', [ $this, 'update_logout_url' ], 1, 1 );
		add_action( 'register_new_user', [ $this, 'grant_access_group' ] );
		add_action( 'user_register', [ $this, 'grant_access_group' ] );

		add_filter( 'login_redirect', [ $this, 'update_login_url' ], 9999999, 3 );
	}

	/**
	 * Registers custom post 'suremembers_access_groups'
	 *
	 * @since 1.0.0
	 */
	public function register_suremembers_post_type() {
		$labels = [
			'name'               => esc_html_x( 'Memberships', 'plan general name', 'suremembers-core' ),
			'menu_name'          => esc_html_x( 'SureMembers', 'plan general name', 'suremembers-core' ),
			'singular_name'      => esc_html_x( 'Membership', 'plan singular name', 'suremembers-core' ),
			'search_items'       => esc_html__( 'Search Memberships', 'suremembers-core' ),
			'all_items'          => esc_html__( 'Memberships', 'suremembers-core' ),
			'edit_item'          => esc_html__( 'Edit Membership', 'suremembers-core' ),
			'view_item'          => esc_html__( 'View Membership', 'suremembers-core' ),
			'add_new'            => esc_html__( 'Add New', 'suremembers-core' ),
			'update_item'        => esc_html__( 'Update Membership', 'suremembers-core' ),
			'add_new_item'       => esc_html__( 'Add New', 'suremembers-core' ),
			'new_item_name'      => esc_html__( 'New Membership Name', 'suremembers-core' ),
			'not_found'          => esc_html__( 'No Membership found', 'suremembers-core' ),
			'not_found_in_trash' => esc_html__( 'No Membership found', 'suremembers-core' ),
		];
		// Ignored in favor of functionality.
		$logo = file_get_contents( SUREMEMBERS_CORE_DIR . 'admin/assets/images/admin-icon.svg' ); //phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		$args = [
			'labels'              => $labels,
			'show_in_menu'        => true,
			'public'              => false,
			'publicly_queryable'  => false,
			'show_ui'             => true,
			'query_var'           => true,
			'can_export'          => true,
			'show_in_admin_bar'   => true,
			'exclude_from_search' => true,
			'has_archive'         => false,
			'rewrite'             => false,
			'supports'            => [ 'title', 'thumbnail', 'slug' ],
			'capability_type'     => 'post',
			'menu_position'       => 31,
		];

		if ( $logo ) {
			// Ignored in the favor of functionality.
			$args['menu_icon'] = 'data:image/svg+xml;base64,' . base64_encode( $logo ); //phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}

		register_post_type( SUREMEMBERS_POST_TYPE, $args );

		$this->register_suremembers_post_status();
	}
	/**
	 * User login action.
	 *
	 * @since 1.1.0
	 */
	public function suremembers_user_login() {
		if ( ! isset( $_POST['login-nonce'] ) || ! wp_verify_nonce( sanitize_text_field( $_POST['login-nonce'] ), 'suremembers_user_login' ) ) {
			$message = [
				'message' => __( 'Something wrong is happening..', 'suremembers-core' ),
			];
			wp_send_json_error( [ 'result' => $message ] );
		}

		// Check if Simple Turnstile plugin is active.
		if ( ! function_exists( 'is_plugin_active' ) ) {
			include_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$simple_turnstile_active = is_plugin_active( 'simple-cloudflare-turnstile/simple-cloudflare-turnstile.php' );

		// Only verify our Turnstile if Simple Turnstile is NOT active.
		$login_page_settings = Settings::get_setting( SUREMEMBERS_LOGIN_FORM_SETTINGS );
		if ( isset( $login_page_settings['enable_turnstile'] ) && $login_page_settings['enable_turnstile'] && ! $simple_turnstile_active ) {
			$secret_key = $login_page_settings['turnstile_secret_key'] ?? '';

			if ( ! empty( $secret_key ) ) {
				$turnstile_response = isset( $_POST['cf-turnstile-response'] ) ? sanitize_text_field( $_POST['cf-turnstile-response'] ) : '';

				if ( empty( $turnstile_response ) ) {
					$message['message'] = __( 'Please complete the Turnstile verification.', 'suremembers-core' );
					wp_send_json_error( [ 'result' => $message ] );
				}

				// Verify with Cloudflare.
				$remote_ip = '';
                // phpcs:disable WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__
				if ( ! empty( $_SERVER['REMOTE_ADDR'] ) ) {
					$remote_ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
					// Validate IP address format.
					if ( ! filter_var( $remote_ip, FILTER_VALIDATE_IP ) ) {
						$remote_ip = '';
					}
				}
                // phpcs:enable WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__

				$response = wp_remote_post(
					'https://challenges.cloudflare.com/turnstile/v0/siteverify',
					[
						'body' => [
							'secret'   => $secret_key,
							'response' => $turnstile_response,
							'remoteip' => $remote_ip,
						],
					]
				);

				if ( is_wp_error( $response ) ) {
					$message['message'] = __( 'Unable to verify Turnstile. Please try again.', 'suremembers-core' );
					wp_send_json_error( [ 'result' => $message ] );
				}

				$result = json_decode( wp_remote_retrieve_body( $response ), true );

				if ( ! isset( $result['success'] ) || ! $result['success'] ) {
					$message['message'] = __( 'Turnstile verification failed. Please try again.', 'suremembers-core' );
					wp_send_json_error( [ 'result' => $message ] );
				}
			}
		}

		// When empty username or pwd.
		if ( empty( $_POST['pwd'] ) || empty( $_POST['user_name'] ) ) {
			$message['message'] = __( 'Something wrong is happening..', 'suremembers-core' );
			if ( empty( $_POST['pwd'] ) ) {
				$message['pwd'] = __( 'The password field is empty.', 'suremembers-core' );
			}
			if ( empty( $_POST['user_name'] ) ) {
				$message['user_name'] = __( 'The username field is empty.', 'suremembers-core' );
			}
			wp_send_json_error( [ 'result' => $message ] );
		}

		$username = sanitize_text_field( $_POST['user_name'] );
		// Passwords must not be passed through sanitize_text_field(); doing so strips valid characters (whitespace, control chars). wp_unslash() is sufficient before handing to wp_signon().
		$password   = isset( $_POST['pwd'] ) ? wp_unslash( $_POST['pwd'] ) : ''; //phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$rememberme = ! empty( $_POST['rememberme'] ) ? sanitize_text_field( $_POST['rememberme'] ) : '';

		// Reject early when this IP has exceeded the failed-login threshold. This gives
		// the unauthenticated AJAX login vector the same brute-force resistance expected
		// on wp-login.php, since WAF/hide-login/rate-limit rules scoped to wp-login.php
		// do not cover admin-ajax.php.
		if ( $this->is_login_locked_out() ) {
			wp_send_json_error( [ 'result' => [ 'message' => __( 'Too many failed login attempts. Please try again later.', 'suremembers-core' ) ] ] );
		}

		$user_data = wp_signon(
			[
				'user_login'    => $username,
				'user_password' => $password,
				'remember'      => $rememberme === 'forever' ? true : false,
			],
			is_ssl()
		);

		if ( is_wp_error( $user_data ) ) {
			// Return a single generic message for all credential errors so the response
			// cannot be used to tell whether a given username/email exists on the site
			// (user enumeration). Non-credential errors keep their specific message.
			$credential_error_codes = [ 'invalid_email', 'invalid_username', 'incorrect_password', 'incorrect_password_email', 'invalidcombo', 'authentication_failed' ];
			if ( array_intersect( $user_data->get_error_codes(), $credential_error_codes ) ) {
				$message = __( 'The username or password you entered is incorrect. Please try again.', 'suremembers-core' );
			} else {
				$message = $user_data->get_error_message();
			}

			// Fire the standard failed-login hook so brute-force/lockout plugins that
			// harden wp-login.php also observe attempts against this AJAX endpoint.
			do_action( 'wp_login_failed', $username, $user_data );

			$this->register_failed_login_attempt();
			wp_send_json_error( [ 'result' => [ 'message' => $message ] ] );
		} else {
			$this->clear_failed_login_attempts();
			wp_set_current_user( $user_data->ID, $username );
			do_action( 'wp_login', $user_data->user_login, $user_data );
			wp_send_json_success();
		}
	}

	/**
	 * Build the transient key used to throttle failed logins for the caller's IP.
	 *
	 * Uses REMOTE_ADDR only (never client-supplied forwarding headers, which are
	 * spoofable). Requests without a valid IP share a single fallback bucket.
	 *
	 * @since 1.4.1
	 *
	 * @return string Transient key.
	 */
	private function get_login_lock_key() {
		$remote_ip = '';
		// phpcs:disable WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__
		if ( ! empty( $_SERVER['REMOTE_ADDR'] ) ) {
			$candidate = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
			if ( filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
				$remote_ip = $candidate;
			}
		}
		// phpcs:enable WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__

		return 'suremembers_login_attempts_' . md5( 'no-ip' === $remote_ip || '' === $remote_ip ? 'no-ip' : $remote_ip );
	}

	/**
	 * Whether the caller's IP has exceeded the failed-login threshold.
	 *
	 * @since 1.4.1
	 *
	 * @return bool True when the caller is currently locked out.
	 */
	private function is_login_locked_out() {
		$max_attempts = (int) apply_filters( 'suremembers_login_max_attempts', 10 );
		$attempts     = (int) get_transient( $this->get_login_lock_key() );
		return $attempts >= $max_attempts;
	}

	/**
	 * Increment the failed-login counter for the caller's IP within a rolling window.
	 *
	 * @since 1.4.1
	 *
	 * @return void
	 */
	private function register_failed_login_attempt() {
		$window   = (int) apply_filters( 'suremembers_login_lockout_window', 15 * MINUTE_IN_SECONDS );
		$key      = $this->get_login_lock_key();
		$attempts = (int) get_transient( $key );
		set_transient( $key, $attempts + 1, $window );
	}

	/**
	 * Clear the failed-login counter after a successful authentication.
	 *
	 * @since 1.4.1
	 *
	 * @return void
	 */
	private function clear_failed_login_attempts() {
		delete_transient( $this->get_login_lock_key() );
	}

	/**
	 * User Logout action.
	 *
	 * @since 1.9.4
	 */
	public function suremembers_user_logout() {
		// Verify the nonce for security purpose.
		if ( ! isset( $_POST['logout_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( $_POST['logout_nonce'] ), 'suremembers_user_logout' ) ) {
			$message = [
				'message' => __( 'Something wrong is happening..', 'suremembers-core' ),
			];
			wp_send_json_error( [ 'result' => $message ] );
		}

		$is_logout_success = wp_logout();

		if ( is_wp_error( $is_logout_success ) ) {
			wp_send_json_error( [ 'result' => [ 'message' => __( 'Something went wrong. Reload the page and try again.', 'suremembers-core' ) ] ] );
		} else {
			wp_send_json_success();
		}
	}

	/**
	 * Returns filtered posts for search results
	 *
	 * @param array<string, mixed> $posts list of posts.
	 * @param \WP_Query|null       $query the query that returned the posts.
	 *
	 * @return array<string, mixed>
	 *
	 * @since 1.2.0
	 */
	public function search_result( $posts, $query = null ) {
		if ( function_exists( 'is_user_logged_in' ) ) {
			// un-restricting everything for site admins.
			if ( is_user_logged_in() && current_user_can( 'administrator' ) ) {
				return $posts;
			}
		}

		if ( apply_filters( 'suremembers_restrict_post_in_loop', $this->should_restrict_post_in_loop( $query ), $query ) ) {
			return $this->unrestricted_posts( $posts );
		}

		return $posts;
	}

	/**
	 * Should restrict the post content in loop
	 *
	 * @param \WP_Query|null $query the query that returned the posts.
	 *
	 * @since 1.5.0
	 */
	public function should_restrict_post_in_loop( $query = null ) {
		// Feeds, archives and the blog page list full posts, so restricted content must always be hidden there.
		// Checked on the_posts, because WordPress adds sticky posts to the blog page after posts_results.
		if ( 'the_posts' === current_filter() ) {
			return $query instanceof \WP_Query && ! is_admin() && $query->is_main_query() && ( $query->is_feed() || $query->is_archive() || $query->is_home() );
		}

		$admin_settings = Settings::get_setting( SUREMEMBERS_ADMIN_SETTINGS );
		if ( ! empty( $admin_settings['enable_search_restriction'] ) && is_search() ) {
			return true;
		}
		return false;
	}

	/**
	 * Returns unrestricted posts for current user.
	 *
	 * @param array<string, mixed> $posts list of posts.
	 *
	 * @return array<string, mixed>
	 *
	 * @since 1.2.0
	 */
	public function unrestricted_posts( $posts ) {
		if ( empty( $posts ) || ! is_array( $posts ) ) {
			return $posts;
		}

		$response = [];

		foreach ( $posts as $post ) {
			$option = [
				'include'           => SUREMEMBERS_PLAN_INCLUDE,
				'exclusion'         => SUREMEMBERS_PLAN_EXCLUDE,
				'priority'          => SUREMEMBERS_PLAN_PRIORITY,
				'current_post_id'   => absint( $post->ID ),
				'current_post_type' => $post->post_type,
				'current_page_type' => 'is_singular',
				'match_post_url'    => true,
			];

			$access_groups = Restricted::by_access_groups( SUREMEMBERS_POST_TYPE, $option );
			if ( empty( $access_groups ) || empty( $access_groups[ SUREMEMBERS_POST_TYPE ] ) ) {
				$response[] = $post;
				continue;
			}

			// Same order as the single post check: role-based access first, then access group meta.
			$user_id               = get_current_user_id();
			$template_redirect     = Template_Redirect::get_instance();
			$has_role_access       = empty( get_user_meta( $user_id, SUREMEMBERS_USER_META, true ) ) && $template_redirect instanceof Template_Redirect && $template_redirect->provide_access_by_user_role( $user_id, $access_groups );
			$check_user_has_access = $has_role_access || Access_Groups::check_if_user_has_access( array_keys( $access_groups[ SUREMEMBERS_POST_TYPE ] ) );

			if ( ! $check_user_has_access ) {
				if ( apply_filters( 'suremembers_show_restricted_post_in_loop', true ) ) {
					// Remember the ID: blocks like core/post-excerpt load the post again by ID, from the unchanged cache.
					$this->restricted_post_ids[ absint( $post->ID ) ] = true;

					$post->post_content = $this->loop_message();
					$post->post_excerpt = '';

					$response[] = $post;
				}
			} else {
				$response[] = $post;
			}
		}

		return $response;
	}

	/**
	 * Message shown in place of restricted content in lists.
	 *
	 * @return string
	 *
	 * @since 1.4.3
	 */
	private function loop_message() {
		$loop_content = Settings::get_custom_content_data( 'loop_content' );
		return ! empty( $loop_content['value'] ) ? sanitize_text_field( $loop_content['value'] ) : $loop_content['default'];
	}

	/**
	 * Hides the excerpt of a restricted post when it is loaded by ID.
	 *
	 * @param string            $excerpt the post excerpt.
	 * @param \WP_Post|int|null $post    the post the excerpt belongs to.
	 *
	 * @return string
	 *
	 * @since 1.4.3
	 */
	public function restricted_excerpt( $excerpt, $post = null ) {
		$post_id = $post instanceof \WP_Post ? $post->ID : absint( $post );
		return isset( $this->restricted_post_ids[ $post_id ] ) ? $this->loop_message() : $excerpt;
	}

	/**
	 * Hides the content of a restricted post when it is loaded by ID.
	 *
	 * @param string $content the post content.
	 *
	 * @return string
	 *
	 * @since 1.4.3
	 */
	public function restricted_loop_content( $content ) {
		return isset( $this->restricted_post_ids[ absint( get_the_ID() ) ] ) ? wpautop( $this->loop_message() ) : $content;
	}

	/**
	 * Redirect to login url
	 *
	 * @param string $login_url current login url.
	 * @param string $requested_to requested to url.
	 * @param object $user logged in user.
	 *
	 * @since 1.3.0
	 */
	public function update_login_url( $login_url, $requested_to, $user ) {
		if ( ! is_wp_error( $user ) ) {
			if ( ! empty( $user->roles ) && is_array( $user->roles ) && in_array( 'administrator', $user->roles, true ) ) {
				return admin_url();
			}
		}

		$rules = Settings::get_setting( SUREMEMBERS_REDIRECT_RULES );
		if ( ! empty( $rules['login_redirect'] ) && apply_filters( 'suremembers_restrict_login_redirect', true, $requested_to ) ) {
			$login_url = esc_url( $rules['login_redirect'] );
		}

		return esc_url( apply_filters( 'suremembers_restrict_login_redirect_url', $login_url, $requested_to ) );
	}

	/**
	 * Updates logout url
	 *
	 * @param int $user_id logged out user id.
	 *
	 * @since 1.3.0
	 */
	public function update_logout_url( $user_id ) {
		$user = get_user_by( 'ID', $user_id );
		if ( ! empty( $user->roles ) && is_array( $user->roles ) && in_array( 'administrator', $user->roles, true ) ) {
			return;
		}
		$rules = Settings::get_setting( SUREMEMBERS_REDIRECT_RULES );
		if ( ! empty( $rules['logout_redirect'] ) ) {
			$logout_url = esc_url( $rules['logout_redirect'] );
			// Ignored in the favor of functionality as we might get data from user that mighnt not pass through wp_safe_redirect.
			wp_redirect( $logout_url ); //phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
			exit;
		}
	}

	/**
	 * Adds assigned roles to new registered member
	 *
	 * @param int $user_id new registered user id.
	 *
	 * @since 1.4.0
	 */
	public function grant_access_group( $user_id ) {
		if ( empty( $user_id ) ) {
			return;
		}

		$settings = Settings::get_setting( SUREMEMBERS_ADMIN_SETTINGS );
		if ( empty( $settings['registration_access_group'] ) ) {
			return;
		}

		$access_group_ids = Utils::sanitize_recursively( 'absint', $settings['registration_access_group'] );
		if ( empty( $access_group_ids ) ) {
			return;
		}

		Access::grant( $user_id, $access_group_ids );
	}

	/**
	 * Registers a custom post status for archived suremembers posts
	 *
	 * @since 1.0.0
	 */
	private function register_suremembers_post_status() {
		$args = [
			'label'                     => esc_html_x( 'Archive', 'suremembers archive post label', 'suremembers-core' ),
			/* Translators: post count*/
			'label_count'               => _n_noop( 'Archive <span class="count">(%s)</span>', 'Archive <span class="count">(%s)</span>', 'suremembers-core' ),
			'public'                    => true,
			'show_in_admin_status_list' => true,

		];

		register_post_status( SUREMEMBERS_ARCHIVE, $args );
	}
}
