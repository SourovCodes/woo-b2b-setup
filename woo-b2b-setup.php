<?php
/**
 * Plugin Name: Woo B2B Setup
 * Plugin URI: https://3ag.app
 * Description: Convert a WooCommerce storefront into an approved-customer B2B site with login, registration, and admin approval.
 * Version: 0.1.0
 * Author: 3AG
 * Author URI: https://3ag.app
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: woo-b2b-setup
 * Domain Path: /languages
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * WC requires at least: 5.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WBS_VERSION', '0.1.0' );
define( 'WBS_PLUGIN_FILE', __FILE__ );
define( 'WBS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WBS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'WBS_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
define( 'WBS_PRODUCT_SLUG', 'woo-b2b-setup' );

final class Woo_B2B_Setup {
	private const STATUS_META = '_woo_b2b_approval_status';
	private const FIELDS_META = '_woo_b2b_registration_fields';
	private const FILES_META  = '_woo_b2b_uploaded_documents';
	private const PAGE_OPTION = 'woo_b2b_auth_page_id';
	private const NONCE_FIELD = 'woo_b2b_nonce';
	private const TRANSIENT_PREFIX = 'woo_b2b_notice_';
	private const MAX_FILE_SIZE = 10485760;

	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'load_textdomain' ) );
		add_action( 'init', array( __CLASS__, 'handle_auth_forms' ) );
		add_action( 'template_redirect', array( __CLASS__, 'gate_frontend_access' ), 1 );
		add_shortcode( 'woo_b2b_auth', array( __CLASS__, 'render_auth_shortcode' ) );

		add_action( 'admin_menu', array( __CLASS__, 'register_admin_menu' ) );
		add_action( 'admin_post_woo_b2b_customer_action', array( __CLASS__, 'handle_customer_action' ) );
		add_action( 'show_user_profile', array( __CLASS__, 'render_profile_fields' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'render_profile_fields' ) );
		add_action( 'personal_options_update', array( __CLASS__, 'save_profile_fields' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'save_profile_fields' ) );
		add_filter( 'manage_users_columns', array( __CLASS__, 'add_users_column' ) );
		add_filter( 'manage_users_custom_column', array( __CLASS__, 'render_users_column' ), 10, 3 );

		add_filter( 'woocommerce_is_purchasable', array( __CLASS__, 'block_unapproved_purchases' ), 10, 2 );
		add_filter( 'woocommerce_add_to_cart_validation', array( __CLASS__, 'block_unapproved_add_to_cart' ), 10, 2 );

		if ( is_admin() ) {
			add_action( 'admin_notices', array( __CLASS__, 'woocommerce_missing_notice' ) );
		}
	}

	public static function load_textdomain(): void {
		load_plugin_textdomain( 'woo-b2b-setup', false, dirname( WBS_PLUGIN_BASENAME ) . '/languages' );
	}

	public static function activate(): void {
		$page_id = absint( get_option( self::PAGE_OPTION ) );

		if ( $page_id && get_post( $page_id ) ) {
			return;
		}

		$existing = get_page_by_path( 'b2b-account' );

		if ( $existing instanceof WP_Post ) {
			update_option( self::PAGE_OPTION, $existing->ID );
			return;
		}

		$page_id = wp_insert_post(
			array(
				'post_title'   => 'B2B Account',
				'post_name'    => 'b2b-account',
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => '[woo_b2b_auth]',
			)
		);

		if ( $page_id && ! is_wp_error( $page_id ) ) {
			update_option( self::PAGE_OPTION, (int) $page_id );
		}
	}

	public static function handle_auth_forms(): void {
		if ( 'POST' !== $_SERVER['REQUEST_METHOD'] || empty( $_POST['woo_b2b_action'] ) ) {
			return;
		}

		$action = sanitize_key( wp_unslash( $_POST['woo_b2b_action'] ) );

		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ), $action ) ) {
			self::redirect_with_notice( 'error', __( 'Security check failed. Please try again.', 'woo-b2b-setup' ) );
		}

		if ( 'login' === $action ) {
			self::handle_login();
		}

		if ( 'register' === $action ) {
			self::handle_registration();
		}
	}

	private static function handle_login(): void {
		$username = isset( $_POST['b2b_login_email'] ) ? sanitize_text_field( wp_unslash( $_POST['b2b_login_email'] ) ) : '';
		$password = isset( $_POST['b2b_login_password'] ) ? (string) wp_unslash( $_POST['b2b_login_password'] ) : '';

		if ( '' === $username || '' === $password ) {
			self::redirect_with_notice( 'error', __( 'Enter your email address and password.', 'woo-b2b-setup' ) );
		}

		$user = wp_signon(
			array(
				'user_login'    => $username,
				'user_password' => $password,
				'remember'      => ! empty( $_POST['b2b_remember'] ),
			),
			is_ssl()
		);

		if ( is_wp_error( $user ) ) {
			self::redirect_with_notice( 'error', __( 'Those login details were not recognized.', 'woo-b2b-setup' ) );
		}

		if ( self::is_user_approved( $user->ID ) ) {
			wp_safe_redirect( self::requested_redirect_to() );
			exit;
		}

		self::redirect_with_notice( 'info', self::status_message( $user->ID ) );
	}

	private static function handle_registration(): void {
		if ( ! empty( $_POST['woo_b2b_hp'] ) ) {
			self::redirect_with_notice( 'error', __( 'Registration could not be completed.', 'woo-b2b-setup' ) );
		}

		$fields = self::sanitize_registration_fields();
		$errors = self::validate_registration_fields( $fields );

		if ( email_exists( $fields['email'] ) ) {
			$errors[] = __( 'An account already exists for this email address.', 'woo-b2b-setup' );
		}

		$file_errors = self::validate_uploaded_documents();
		$errors = array_merge( $errors, $file_errors );

		if ( $errors ) {
			self::redirect_with_notice( 'error', implode( ' ', $errors ) );
		}

		$user_id = wp_create_user( $fields['email'], $fields['password'], $fields['email'] );

		if ( is_wp_error( $user_id ) ) {
			self::redirect_with_notice( 'error', $user_id->get_error_message() );
		}

		wp_update_user(
			array(
				'ID'           => $user_id,
				'first_name'   => $fields['first_name'],
				'last_name'    => $fields['last_name'],
				'display_name' => trim( $fields['first_name'] . ' ' . $fields['last_name'] ),
			)
		);

		$user = new WP_User( $user_id );
		$user->set_role( get_role( 'customer' ) ? 'customer' : 'subscriber' );

		unset( $fields['password'], $fields['password_confirm'], $fields['email_confirm'] );

		update_user_meta( $user_id, self::STATUS_META, 'pending' );
		update_user_meta( $user_id, self::FIELDS_META, $fields );
		update_user_meta( $user_id, 'billing_first_name', $fields['first_name'] );
		update_user_meta( $user_id, 'billing_last_name', $fields['last_name'] );
		update_user_meta( $user_id, 'billing_company', $fields['company'] );
		update_user_meta( $user_id, 'billing_email', $fields['email'] );
		update_user_meta( $user_id, 'billing_phone', $fields['billing_phone'] );
		update_user_meta( $user_id, 'billing_address_1', $fields['billing_street'] );
		update_user_meta( $user_id, 'billing_address_2', $fields['billing_address_extra'] );
		update_user_meta( $user_id, 'billing_city', $fields['billing_city'] );
		update_user_meta( $user_id, 'billing_postcode', $fields['billing_postcode'] );
		update_user_meta( $user_id, 'billing_country', $fields['billing_country'] );
		update_user_meta( $user_id, 'billing_state', $fields['billing_state'] );
		update_user_meta( $user_id, 'billing_vat_id', $fields['vat_id'] );

		if ( ! empty( $fields['different_shipping'] ) ) {
			update_user_meta( $user_id, 'shipping_first_name', $fields['shipping_first_name'] );
			update_user_meta( $user_id, 'shipping_last_name', $fields['shipping_last_name'] );
			update_user_meta( $user_id, 'shipping_company', $fields['shipping_company'] );
			update_user_meta( $user_id, 'shipping_address_1', $fields['shipping_street'] );
			update_user_meta( $user_id, 'shipping_address_2', $fields['shipping_address_extra'] );
			update_user_meta( $user_id, 'shipping_city', $fields['shipping_city'] );
			update_user_meta( $user_id, 'shipping_postcode', $fields['shipping_postcode'] );
			update_user_meta( $user_id, 'shipping_country', $fields['shipping_country'] );
			update_user_meta( $user_id, 'shipping_state', $fields['shipping_state'] );
			update_user_meta( $user_id, 'shipping_phone', $fields['shipping_phone'] );
		}

		$documents = self::save_uploaded_documents( $user_id );
		update_user_meta( $user_id, self::FILES_META, $documents );

		self::email_admin_new_registration( $user_id, $fields );
		self::email_user_pending( $user_id );

		self::redirect_with_notice( 'success', __( 'Your registration has been sent. You will be able to shop after an admin approves your account.', 'woo-b2b-setup' ) );
	}

	private static function sanitize_registration_fields(): array {
		$text_fields = array(
			'salutation',
			'first_name',
			'last_name',
			'company',
			'department',
			'vat_id',
			'billing_street',
			'billing_postcode',
			'billing_city',
			'billing_address_extra',
			'billing_country',
			'billing_state',
			'billing_phone',
			'shipping_salutation',
			'shipping_first_name',
			'shipping_last_name',
			'shipping_company',
			'shipping_department',
			'shipping_street',
			'shipping_postcode',
			'shipping_city',
			'shipping_address_extra',
			'shipping_country',
			'shipping_state',
			'shipping_phone',
		);

		$fields = array();

		foreach ( $text_fields as $field ) {
			$key = 'b2b_' . $field;
			$fields[ $field ] = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		}

		$fields['email'] = isset( $_POST['b2b_email'] ) ? sanitize_email( wp_unslash( $_POST['b2b_email'] ) ) : '';
		$fields['email_confirm'] = isset( $_POST['b2b_email_confirm'] ) ? sanitize_email( wp_unslash( $_POST['b2b_email_confirm'] ) ) : '';
		$fields['password'] = isset( $_POST['b2b_password'] ) ? (string) wp_unslash( $_POST['b2b_password'] ) : '';
		$fields['password_confirm'] = isset( $_POST['b2b_password_confirm'] ) ? (string) wp_unslash( $_POST['b2b_password_confirm'] ) : '';
		$fields['different_shipping'] = ! empty( $_POST['b2b_different_shipping'] ) ? '1' : '';
		$fields['accepted_terms'] = ! empty( $_POST['b2b_accepted_terms'] ) ? '1' : '';

		return $fields;
	}

	private static function validate_registration_fields( array $fields ): array {
		$errors = array();
		$required = array(
			'first_name'       => __( 'First name is required.', 'woo-b2b-setup' ),
			'last_name'        => __( 'Last name is required.', 'woo-b2b-setup' ),
			'company'          => __( 'Company is required.', 'woo-b2b-setup' ),
			'email'            => __( 'Email address is required.', 'woo-b2b-setup' ),
			'email_confirm'    => __( 'Email confirmation is required.', 'woo-b2b-setup' ),
			'password'         => __( 'Password is required.', 'woo-b2b-setup' ),
			'password_confirm' => __( 'Password confirmation is required.', 'woo-b2b-setup' ),
			'billing_street'   => __( 'Billing street address is required.', 'woo-b2b-setup' ),
			'billing_city'     => __( 'Billing city is required.', 'woo-b2b-setup' ),
			'billing_country'  => __( 'Billing country is required.', 'woo-b2b-setup' ),
		);

		foreach ( $required as $field => $message ) {
			if ( '' === $fields[ $field ] ) {
				$errors[] = $message;
			}
		}

		if ( $fields['email'] && ! is_email( $fields['email'] ) ) {
			$errors[] = __( 'Enter a valid email address.', 'woo-b2b-setup' );
		}

		if ( $fields['email'] !== $fields['email_confirm'] ) {
			$errors[] = __( 'Email addresses do not match.', 'woo-b2b-setup' );
		}

		if ( strlen( $fields['password'] ) < 8 ) {
			$errors[] = __( 'Password must be at least 8 characters.', 'woo-b2b-setup' );
		}

		if ( $fields['password'] !== $fields['password_confirm'] ) {
			$errors[] = __( 'Passwords do not match.', 'woo-b2b-setup' );
		}

		if ( empty( $fields['accepted_terms'] ) ) {
			$errors[] = __( 'You must accept the privacy policy and terms.', 'woo-b2b-setup' );
		}

		if ( ! empty( $fields['different_shipping'] ) ) {
			$shipping_required = array(
				'shipping_first_name' => __( 'Shipping first name is required.', 'woo-b2b-setup' ),
				'shipping_last_name'  => __( 'Shipping last name is required.', 'woo-b2b-setup' ),
				'shipping_company'    => __( 'Shipping company is required.', 'woo-b2b-setup' ),
				'shipping_street'     => __( 'Shipping street address is required.', 'woo-b2b-setup' ),
				'shipping_city'       => __( 'Shipping city is required.', 'woo-b2b-setup' ),
				'shipping_country'    => __( 'Shipping country is required.', 'woo-b2b-setup' ),
			);

			foreach ( $shipping_required as $field => $message ) {
				if ( '' === $fields[ $field ] ) {
					$errors[] = $message;
				}
			}
		}

		return $errors;
	}

	private static function validate_uploaded_documents(): array {
		$errors = array();

		foreach ( self::normalized_uploads() as $file ) {
			if ( UPLOAD_ERR_NO_FILE === (int) $file['error'] ) {
				continue;
			}

			if ( UPLOAD_ERR_OK !== (int) $file['error'] ) {
				$errors[] = __( 'A document upload failed. Please try again.', 'woo-b2b-setup' );
				continue;
			}

			if ( (int) $file['size'] > self::MAX_FILE_SIZE ) {
				$errors[] = __( 'Each document must be 10 MB or smaller.', 'woo-b2b-setup' );
				continue;
			}

			$type = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'], self::allowed_mimes() );

			if ( empty( $type['ext'] ) || empty( $type['type'] ) ) {
				$errors[] = __( 'Documents must be PDF, JPG, or PNG files.', 'woo-b2b-setup' );
			}
		}

		return $errors;
	}

	private static function save_uploaded_documents( int $user_id ): array {
		$documents = array();
		$uploads = self::normalized_uploads();

		if ( ! $uploads ) {
			return $documents;
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';

		add_filter( 'upload_dir', array( __CLASS__, 'filter_upload_dir' ) );

		foreach ( $uploads as $file ) {
			if ( UPLOAD_ERR_OK !== (int) $file['error'] ) {
				continue;
			}

			$result = wp_handle_upload(
				$file,
				array(
					'test_form' => false,
					'mimes'     => self::allowed_mimes(),
				)
			);

			if ( ! empty( $result['file'] ) ) {
				$documents[] = array(
					'name' => sanitize_file_name( $file['name'] ),
					'url'  => esc_url_raw( $result['url'] ),
					'file' => $result['file'],
					'type' => sanitize_mime_type( $result['type'] ),
				);
			}
		}

		remove_filter( 'upload_dir', array( __CLASS__, 'filter_upload_dir' ) );

		if ( $documents ) {
			update_user_meta( $user_id, self::FILES_META, $documents );
		}

		return $documents;
	}

	public static function filter_upload_dir( array $uploads ): array {
		$subdir = '/b2b-documents';

		$uploads['subdir'] = $subdir . $uploads['subdir'];
		$uploads['path'] = $uploads['basedir'] . $uploads['subdir'];
		$uploads['url'] = $uploads['baseurl'] . $uploads['subdir'];

		return $uploads;
	}

	private static function normalized_uploads(): array {
		if ( empty( $_FILES['b2b_documents'] ) || empty( $_FILES['b2b_documents']['name'] ) ) {
			return array();
		}

		$files = $_FILES['b2b_documents'];

		if ( ! is_array( $files['name'] ) ) {
			return array( $files );
		}

		$normalized = array();
		$count = count( $files['name'] );

		for ( $i = 0; $i < $count; $i++ ) {
			$normalized[] = array(
				'name'     => $files['name'][ $i ],
				'type'     => $files['type'][ $i ],
				'tmp_name' => $files['tmp_name'][ $i ],
				'error'    => $files['error'][ $i ],
				'size'     => $files['size'][ $i ],
			);
		}

		return $normalized;
	}

	private static function allowed_mimes(): array {
		return array(
			'pdf'  => 'application/pdf',
			'jpg'  => 'image/jpeg',
			'jpeg' => 'image/jpeg',
			'png'  => 'image/png',
		);
	}

	public static function gate_frontend_access(): void {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || is_feed() ) {
			return;
		}

		$auth_page_id = self::auth_page_id();

		if ( $auth_page_id && is_page( $auth_page_id ) ) {
			if ( is_user_logged_in() && self::is_user_approved( get_current_user_id() ) ) {
				wp_safe_redirect( home_url( '/' ) );
				exit;
			}

			return;
		}

		if ( self::is_allowed_public_page() ) {
			return;
		}

		if ( is_user_logged_in() && self::is_user_approved( get_current_user_id() ) ) {
			return;
		}

		$auth_url = self::auth_page_url();

		if ( ! $auth_url ) {
			return;
		}

		wp_safe_redirect(
			add_query_arg(
				'redirect_to',
				self::current_url(),
				$auth_url
			)
		);
		exit;
	}

	public static function render_auth_shortcode(): string {
		if ( is_user_logged_in() && ! self::is_user_approved( get_current_user_id() ) ) {
			return self::render_pending_account();
		}

		ob_start();
		self::render_styles();
		self::render_notice();
		?>
		<div class="woo-b2b-auth">
			<section class="woo-b2b-panel woo-b2b-login">
				<h2><?php esc_html_e( 'Existing customer', 'woo-b2b-setup' ); ?></h2>
				<p><?php esc_html_e( 'Log in with your email address and password.', 'woo-b2b-setup' ); ?></p>
				<form method="post" action="<?php echo esc_url( self::auth_page_url() ); ?>">
					<?php wp_nonce_field( 'login', self::NONCE_FIELD ); ?>
					<input type="hidden" name="woo_b2b_action" value="login">
					<input type="hidden" name="redirect_to" value="<?php echo esc_attr( self::requested_redirect_to() ); ?>">
					<label for="b2b-login-email"><?php esc_html_e( 'Email address', 'woo-b2b-setup' ); ?></label>
					<input id="b2b-login-email" name="b2b_login_email" type="email" autocomplete="email" required>
					<label for="b2b-login-password"><?php esc_html_e( 'Password', 'woo-b2b-setup' ); ?></label>
					<input id="b2b-login-password" name="b2b_login_password" type="password" autocomplete="current-password" required>
					<label class="woo-b2b-check">
						<input name="b2b_remember" type="checkbox" value="1">
						<span><?php esc_html_e( 'Remember me', 'woo-b2b-setup' ); ?></span>
					</label>
					<a class="woo-b2b-link" href="<?php echo esc_url( wp_lostpassword_url( self::auth_page_url() ) ); ?>"><?php esc_html_e( 'Forgot your password?', 'woo-b2b-setup' ); ?></a>
					<button type="submit"><?php esc_html_e( 'Log in', 'woo-b2b-setup' ); ?></button>
				</form>
				<div class="woo-b2b-advantages">
					<h3><?php esc_html_e( 'Registration benefits', 'woo-b2b-setup' ); ?></h3>
					<ul>
						<li><?php esc_html_e( 'Fast B2B ordering after approval', 'woo-b2b-setup' ); ?></li>
						<li><?php esc_html_e( 'Saved company and address details', 'woo-b2b-setup' ); ?></li>
						<li><?php esc_html_e( 'Order history and shipping information', 'woo-b2b-setup' ); ?></li>
						<li><?php esc_html_e( 'Account settings in one place', 'woo-b2b-setup' ); ?></li>
					</ul>
				</div>
			</section>

			<section class="woo-b2b-panel woo-b2b-register">
				<h2><?php esc_html_e( 'New B2B customer', 'woo-b2b-setup' ); ?></h2>
				<form method="post" action="<?php echo esc_url( self::auth_page_url() ); ?>" enctype="multipart/form-data">
					<?php wp_nonce_field( 'register', self::NONCE_FIELD ); ?>
					<input type="hidden" name="woo_b2b_action" value="register">
					<input type="hidden" name="woo_b2b_hp" value="">

					<h3><?php esc_html_e( 'Contact details', 'woo-b2b-setup' ); ?></h3>
					<div class="woo-b2b-grid">
						<?php self::render_salutation_field( 'b2b_salutation', 'b2b-salutation', __( 'Salutation', 'woo-b2b-setup' ) ); ?>
						<?php self::render_input( 'b2b_first_name', __( 'First name', 'woo-b2b-setup' ), 'text', true, 'given-name' ); ?>
						<?php self::render_input( 'b2b_last_name', __( 'Last name', 'woo-b2b-setup' ), 'text', true, 'family-name' ); ?>
						<?php self::render_input( 'b2b_company', __( 'Company', 'woo-b2b-setup' ), 'text', true, 'organization' ); ?>
						<?php self::render_input( 'b2b_department', __( 'Department', 'woo-b2b-setup' ) ); ?>
						<?php self::render_input( 'b2b_vat_id', __( 'VAT ID', 'woo-b2b-setup' ) ); ?>
						<?php self::render_input( 'b2b_email', __( 'New email address', 'woo-b2b-setup' ), 'email', true, 'email' ); ?>
						<?php self::render_input( 'b2b_email_confirm', __( 'Confirm email address', 'woo-b2b-setup' ), 'email', true, 'email' ); ?>
						<?php self::render_input( 'b2b_password', __( 'Password', 'woo-b2b-setup' ), 'password', true, 'new-password', 8 ); ?>
						<?php self::render_input( 'b2b_password_confirm', __( 'Confirm password', 'woo-b2b-setup' ), 'password', true, 'new-password', 8 ); ?>
					</div>

					<h3><?php esc_html_e( 'Billing address', 'woo-b2b-setup' ); ?></h3>
					<div class="woo-b2b-grid">
						<?php self::render_input( 'b2b_billing_street', __( 'Street and house number', 'woo-b2b-setup' ), 'text', true, 'billing street-address' ); ?>
						<?php self::render_input( 'b2b_billing_postcode', __( 'Postcode', 'woo-b2b-setup' ), 'text', false, 'billing postal-code' ); ?>
						<?php self::render_input( 'b2b_billing_city', __( 'City', 'woo-b2b-setup' ), 'text', true, 'billing address-level2' ); ?>
						<?php self::render_input( 'b2b_billing_address_extra', __( 'Address line 2', 'woo-b2b-setup' ) ); ?>
						<?php self::render_country_field( 'b2b_billing_country', __( 'Country', 'woo-b2b-setup' ), true ); ?>
						<?php self::render_input( 'b2b_billing_state', __( 'State / region', 'woo-b2b-setup' ) ); ?>
						<?php self::render_input( 'b2b_billing_phone', __( 'Phone number', 'woo-b2b-setup' ), 'tel', false, 'tel' ); ?>
					</div>

					<label class="woo-b2b-check woo-b2b-toggle">
						<input id="b2b-different-shipping" name="b2b_different_shipping" type="checkbox" value="1">
						<span><?php esc_html_e( 'Shipping address is different from billing address.', 'woo-b2b-setup' ); ?></span>
					</label>

					<div id="b2b-shipping-fields" class="woo-b2b-shipping" hidden>
						<h3><?php esc_html_e( 'Shipping address', 'woo-b2b-setup' ); ?></h3>
						<div class="woo-b2b-grid">
							<?php self::render_salutation_field( 'b2b_shipping_salutation', 'b2b-shipping-salutation', __( 'Salutation', 'woo-b2b-setup' ) ); ?>
							<?php self::render_input( 'b2b_shipping_first_name', __( 'First name', 'woo-b2b-setup' ) ); ?>
							<?php self::render_input( 'b2b_shipping_last_name', __( 'Last name', 'woo-b2b-setup' ) ); ?>
							<?php self::render_input( 'b2b_shipping_company', __( 'Company', 'woo-b2b-setup' ) ); ?>
							<?php self::render_input( 'b2b_shipping_department', __( 'Department', 'woo-b2b-setup' ) ); ?>
							<?php self::render_input( 'b2b_shipping_street', __( 'Street and house number', 'woo-b2b-setup' ) ); ?>
							<?php self::render_input( 'b2b_shipping_postcode', __( 'Postcode', 'woo-b2b-setup' ) ); ?>
							<?php self::render_input( 'b2b_shipping_city', __( 'City', 'woo-b2b-setup' ) ); ?>
							<?php self::render_input( 'b2b_shipping_address_extra', __( 'Address line 2', 'woo-b2b-setup' ) ); ?>
							<?php self::render_country_field( 'b2b_shipping_country', __( 'Country', 'woo-b2b-setup' ) ); ?>
							<?php self::render_input( 'b2b_shipping_state', __( 'State / region', 'woo-b2b-setup' ) ); ?>
							<?php self::render_input( 'b2b_shipping_phone', __( 'Phone number', 'woo-b2b-setup' ), 'tel' ); ?>
						</div>
					</div>

					<h3><?php esc_html_e( 'Business documents', 'woo-b2b-setup' ); ?></h3>
					<p class="woo-b2b-muted"><?php esc_html_e( 'Upload PDF, JPG, or PNG documents up to 10 MB each.', 'woo-b2b-setup' ); ?></p>
					<label for="b2b-documents"><?php esc_html_e( 'Document 1', 'woo-b2b-setup' ); ?></label>
					<input id="b2b-documents" name="b2b_documents[]" type="file" multiple accept="application/pdf,image/jpeg,image/png">

					<label class="woo-b2b-check woo-b2b-terms">
						<input name="b2b_accepted_terms" type="checkbox" value="1" required>
						<span><?php echo wp_kses_post( self::terms_label() ); ?></span>
					</label>

					<p class="woo-b2b-muted"><?php esc_html_e( 'Fields marked with * are required.', 'woo-b2b-setup' ); ?></p>
					<button type="submit"><?php esc_html_e( 'Submit registration', 'woo-b2b-setup' ); ?></button>
				</form>
			</section>
		</div>
		<script>
			(function () {
				var checkbox = document.getElementById('b2b-different-shipping');
				var fields = document.getElementById('b2b-shipping-fields');
				if (!checkbox || !fields) {
					return;
				}
				function syncShipping() {
					fields.hidden = !checkbox.checked;
				}
				checkbox.addEventListener('change', syncShipping);
				syncShipping();
			})();
		</script>
		<?php
		return (string) ob_get_clean();
	}

	private static function render_pending_account(): string {
		ob_start();
		self::render_styles();
		self::render_notice();
		$status = self::approval_status( get_current_user_id() );
		?>
		<div class="woo-b2b-auth woo-b2b-single">
			<section class="woo-b2b-panel">
				<h2><?php esc_html_e( 'Account review', 'woo-b2b-setup' ); ?></h2>
				<p><?php echo esc_html( self::status_message( get_current_user_id() ) ); ?></p>
				<p class="woo-b2b-muted"><?php printf( esc_html__( 'Current status: %s', 'woo-b2b-setup' ), esc_html( ucfirst( $status ) ) ); ?></p>
				<a class="woo-b2b-button" href="<?php echo esc_url( wp_logout_url( self::auth_page_url() ) ); ?>"><?php esc_html_e( 'Log out', 'woo-b2b-setup' ); ?></a>
			</section>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	private static function render_input( string $name, string $label, string $type = 'text', bool $required = false, string $autocomplete = '', int $minlength = 0 ): void {
		$id = str_replace( '_', '-', $name );
		?>
		<div class="woo-b2b-field">
			<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?><?php echo $required ? ' *' : ''; ?></label>
			<input
				id="<?php echo esc_attr( $id ); ?>"
				name="<?php echo esc_attr( $name ); ?>"
				type="<?php echo esc_attr( $type ); ?>"
				<?php echo $required ? 'required' : ''; ?>
				<?php echo $autocomplete ? 'autocomplete="' . esc_attr( $autocomplete ) . '"' : ''; ?>
				<?php echo $minlength ? 'minlength="' . esc_attr( (string) $minlength ) . '"' : ''; ?>
			>
		</div>
		<?php
	}

	private static function render_salutation_field( string $name, string $id, string $label ): void {
		?>
		<div class="woo-b2b-field">
			<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
			<select id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>">
				<option value=""><?php esc_html_e( 'No selection', 'woo-b2b-setup' ); ?></option>
				<option value="mrs"><?php esc_html_e( 'Mrs.', 'woo-b2b-setup' ); ?></option>
				<option value="mr"><?php esc_html_e( 'Mr.', 'woo-b2b-setup' ); ?></option>
				<option value="mx"><?php esc_html_e( 'Mx.', 'woo-b2b-setup' ); ?></option>
			</select>
		</div>
		<?php
	}

	private static function render_country_field( string $name, string $label, bool $required = false ): void {
		$id = str_replace( '_', '-', $name );
		$countries = self::countries();
		$default = self::default_country();
		?>
		<div class="woo-b2b-field">
			<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?><?php echo $required ? ' *' : ''; ?></label>
			<select id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" <?php echo $required ? 'required' : ''; ?>>
				<option value=""><?php esc_html_e( 'Select country', 'woo-b2b-setup' ); ?></option>
				<?php foreach ( $countries as $code => $country ) : ?>
					<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $code, $default ); ?>><?php echo esc_html( $country ); ?></option>
				<?php endforeach; ?>
			</select>
		</div>
		<?php
	}

	private static function countries(): array {
		if ( function_exists( 'WC' ) && WC() && isset( WC()->countries ) ) {
			return WC()->countries->get_countries();
		}

		return array(
			'US' => __( 'United States', 'woo-b2b-setup' ),
			'CA' => __( 'Canada', 'woo-b2b-setup' ),
			'GB' => __( 'United Kingdom', 'woo-b2b-setup' ),
			'CH' => __( 'Switzerland', 'woo-b2b-setup' ),
			'LI' => __( 'Liechtenstein', 'woo-b2b-setup' ),
			'BD' => __( 'Bangladesh', 'woo-b2b-setup' ),
		);
	}

	private static function default_country(): string {
		if ( function_exists( 'WC' ) && WC() && isset( WC()->countries ) ) {
			$default = WC()->countries->get_base_country();
			return $default ? $default : '';
		}

		return 'US';
	}

	private static function terms_label(): string {
		$privacy_link = get_privacy_policy_url();
		$terms_page_id = function_exists( 'wc_terms_and_conditions_page_id' ) ? wc_terms_and_conditions_page_id() : 0;
		$terms_link = $terms_page_id ? get_permalink( $terms_page_id ) : '';

		$privacy = $privacy_link ? sprintf( '<a href="%s" target="_blank" rel="noopener">%s</a>', esc_url( $privacy_link ), esc_html__( 'privacy policy', 'woo-b2b-setup' ) ) : esc_html__( 'privacy policy', 'woo-b2b-setup' );
		$terms = $terms_link ? sprintf( '<a href="%s" target="_blank" rel="noopener">%s</a>', esc_url( $terms_link ), esc_html__( 'terms and conditions', 'woo-b2b-setup' ) ) : esc_html__( 'terms and conditions', 'woo-b2b-setup' );

		return sprintf(
			/* translators: 1: privacy policy link, 2: terms link */
			__( 'I have read the %1$s and agree to the %2$s. *', 'woo-b2b-setup' ),
			$privacy,
			$terms
		);
	}

	private static function render_notice(): void {
		if ( empty( $_GET['woo_b2b_notice'] ) ) {
			return;
		}

		$key = sanitize_key( wp_unslash( $_GET['woo_b2b_notice'] ) );
		$notice = get_transient( self::TRANSIENT_PREFIX . $key );
		delete_transient( self::TRANSIENT_PREFIX . $key );

		if ( ! is_array( $notice ) || empty( $notice['message'] ) ) {
			return;
		}

		$type = isset( $notice['type'] ) ? sanitize_html_class( $notice['type'] ) : 'info';
		?>
		<div class="woo-b2b-notice woo-b2b-notice-<?php echo esc_attr( $type ); ?>">
			<?php echo esc_html( $notice['message'] ); ?>
		</div>
		<?php
	}

	private static function redirect_with_notice( string $type, string $message ): void {
		$key = wp_generate_password( 12, false, false );
		set_transient(
			self::TRANSIENT_PREFIX . $key,
			array(
				'type'    => $type,
				'message' => wp_strip_all_tags( $message ),
			),
			MINUTE_IN_SECONDS * 5
		);

		wp_safe_redirect( add_query_arg( 'woo_b2b_notice', $key, self::auth_page_url() ) );
		exit;
	}

	private static function auth_page_id(): int {
		return absint( get_option( self::PAGE_OPTION ) );
	}

	private static function auth_page_url(): string {
		$page_id = self::auth_page_id();
		$url = $page_id ? get_permalink( $page_id ) : '';

		return $url ? $url : wp_login_url();
	}

	private static function requested_redirect_to(): string {
		$redirect_to = '';

		if ( ! empty( $_POST['redirect_to'] ) ) {
			$redirect_to = esc_url_raw( wp_unslash( $_POST['redirect_to'] ) );
		} elseif ( ! empty( $_GET['redirect_to'] ) ) {
			$redirect_to = esc_url_raw( wp_unslash( $_GET['redirect_to'] ) );
		}

		return wp_validate_redirect( $redirect_to, home_url( '/' ) );
	}

	private static function is_allowed_public_page(): bool {
		$allowed_page_ids = array_filter(
			array(
				absint( get_option( 'wp_page_for_privacy_policy' ) ),
				function_exists( 'wc_terms_and_conditions_page_id' ) ? absint( wc_terms_and_conditions_page_id() ) : 0,
			)
		);

		foreach ( $allowed_page_ids as $page_id ) {
			if ( is_page( $page_id ) ) {
				return true;
			}
		}

		return false;
	}

	private static function current_url(): string {
		$scheme = is_ssl() ? 'https://' : 'http://';
		$host = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';

		return $scheme . $host . $uri;
	}

	private static function approval_status( int $user_id ): string {
		$status = get_user_meta( $user_id, self::STATUS_META, true );

		if ( in_array( $status, array( 'pending', 'approved', 'rejected' ), true ) ) {
			return $status;
		}

		return 'pending';
	}

	private static function status_message( int $user_id ): string {
		$status = self::approval_status( $user_id );

		if ( 'approved' === $status ) {
			return __( 'Your account is approved.', 'woo-b2b-setup' );
		}

		if ( 'rejected' === $status ) {
			return __( 'Your account was not approved. Please contact the store team for help.', 'woo-b2b-setup' );
		}

		return __( 'Your account is waiting for admin approval. You cannot view products or place orders yet.', 'woo-b2b-setup' );
	}

	private static function is_user_approved( int $user_id ): bool {
		if ( user_can( $user_id, 'manage_options' ) || user_can( $user_id, 'manage_woocommerce' ) ) {
			return true;
		}

		return 'approved' === self::approval_status( $user_id );
	}

	public static function block_unapproved_purchases( bool $purchasable, $product ): bool {
		if ( ! is_user_logged_in() || ! self::is_user_approved( get_current_user_id() ) ) {
			return false;
		}

		return $purchasable;
	}

	public static function block_unapproved_add_to_cart( bool $passed, int $product_id ): bool {
		if ( is_user_logged_in() && self::is_user_approved( get_current_user_id() ) ) {
			return $passed;
		}

		if ( function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( __( 'Your account must be approved before you can place orders.', 'woo-b2b-setup' ), 'error' );
		}

		return false;
	}

	public static function register_admin_menu(): void {
		add_users_page(
			__( 'B2B Approvals', 'woo-b2b-setup' ),
			__( 'B2B Approvals', 'woo-b2b-setup' ),
			'promote_users',
			'woo-b2b-approvals',
			array( __CLASS__, 'render_approvals_page' )
		);
	}

	public static function woocommerce_missing_notice(): void {
		if ( class_exists( 'WooCommerce' ) ) {
			return;
		}

		?>
		<div class="notice notice-error">
			<p><?php esc_html_e( 'Woo B2B Setup requires WooCommerce to be installed and active.', 'woo-b2b-setup' ); ?></p>
		</div>
		<?php
	}

	public static function render_approvals_page(): void {
		if ( ! current_user_can( 'promote_users' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage B2B approvals.', 'woo-b2b-setup' ) );
		}

		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'pending';

		if ( ! in_array( $status, array( 'pending', 'approved', 'rejected' ), true ) ) {
			$status = 'pending';
		}

		$users = get_users(
			array(
				'meta_key'   => self::STATUS_META,
				'meta_value' => $status,
				'number'     => 100,
				'orderby'    => 'registered',
				'order'      => 'DESC',
			)
		);

		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'B2B Customer Approvals', 'woo-b2b-setup' ); ?></h1>
			<?php self::render_admin_notices(); ?>
			<p>
				<a class="button <?php echo 'pending' === $status ? 'button-primary' : ''; ?>" href="<?php echo esc_url( admin_url( 'users.php?page=woo-b2b-approvals&status=pending' ) ); ?>"><?php esc_html_e( 'Pending', 'woo-b2b-setup' ); ?></a>
				<a class="button <?php echo 'approved' === $status ? 'button-primary' : ''; ?>" href="<?php echo esc_url( admin_url( 'users.php?page=woo-b2b-approvals&status=approved' ) ); ?>"><?php esc_html_e( 'Approved', 'woo-b2b-setup' ); ?></a>
				<a class="button <?php echo 'rejected' === $status ? 'button-primary' : ''; ?>" href="<?php echo esc_url( admin_url( 'users.php?page=woo-b2b-approvals&status=rejected' ) ); ?>"><?php esc_html_e( 'Rejected', 'woo-b2b-setup' ); ?></a>
			</p>
			<table class="widefat fixed striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Customer', 'woo-b2b-setup' ); ?></th>
						<th><?php esc_html_e( 'Company', 'woo-b2b-setup' ); ?></th>
						<th><?php esc_html_e( 'Address', 'woo-b2b-setup' ); ?></th>
						<th><?php esc_html_e( 'Documents', 'woo-b2b-setup' ); ?></th>
						<th><?php esc_html_e( 'Actions', 'woo-b2b-setup' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( ! $users ) : ?>
						<tr>
							<td colspan="5"><?php esc_html_e( 'No customers found for this status.', 'woo-b2b-setup' ); ?></td>
						</tr>
					<?php endif; ?>
					<?php foreach ( $users as $user ) : ?>
						<?php
						$fields = get_user_meta( $user->ID, self::FIELDS_META, true );
						$fields = is_array( $fields ) ? $fields : array();
						$documents = get_user_meta( $user->ID, self::FILES_META, true );
						$documents = is_array( $documents ) ? $documents : array();
						?>
						<tr>
							<td>
								<strong><a href="<?php echo esc_url( get_edit_user_link( $user->ID ) ); ?>"><?php echo esc_html( $user->display_name ?: $user->user_email ); ?></a></strong><br>
								<?php echo esc_html( $user->user_email ); ?><br>
								<?php echo esc_html( mysql2date( get_option( 'date_format' ), $user->user_registered ) ); ?>
							</td>
							<td>
								<?php echo esc_html( $fields['company'] ?? '' ); ?><br>
								<?php echo esc_html( $fields['department'] ?? '' ); ?><br>
								<?php echo esc_html( $fields['vat_id'] ?? '' ); ?>
							</td>
							<td>
								<?php echo esc_html( $fields['billing_street'] ?? '' ); ?><br>
								<?php echo esc_html( trim( ( $fields['billing_postcode'] ?? '' ) . ' ' . ( $fields['billing_city'] ?? '' ) ) ); ?><br>
								<?php echo esc_html( $fields['billing_country'] ?? '' ); ?>
							</td>
							<td>
								<?php if ( $documents ) : ?>
									<?php foreach ( $documents as $document ) : ?>
										<a href="<?php echo esc_url( $document['url'] ?? '' ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $document['name'] ?? __( 'Document', 'woo-b2b-setup' ) ); ?></a><br>
									<?php endforeach; ?>
								<?php else : ?>
									<?php esc_html_e( 'None', 'woo-b2b-setup' ); ?>
								<?php endif; ?>
							</td>
							<td>
								<?php self::render_admin_action_button( $user->ID, 'approved', __( 'Approve', 'woo-b2b-setup' ) ); ?>
								<?php self::render_admin_action_button( $user->ID, 'rejected', __( 'Reject', 'woo-b2b-setup' ) ); ?>
								<?php self::render_admin_action_button( $user->ID, 'pending', __( 'Mark pending', 'woo-b2b-setup' ) ); ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	private static function render_admin_action_button( int $user_id, string $status, string $label ): void {
		$url = wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'woo_b2b_customer_action',
					'user_id' => $user_id,
					'status' => $status,
				),
				admin_url( 'admin-post.php' )
			),
			'woo_b2b_customer_action_' . $user_id
		);
		?>
		<a class="button" href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $label ); ?></a>
		<?php
	}

	public static function handle_customer_action(): void {
		if ( ! current_user_can( 'promote_users' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage B2B approvals.', 'woo-b2b-setup' ) );
		}

		$user_id = isset( $_GET['user_id'] ) ? absint( $_GET['user_id'] ) : 0;
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';

		if ( ! $user_id || ! in_array( $status, array( 'pending', 'approved', 'rejected' ), true ) ) {
			wp_safe_redirect( admin_url( 'users.php?page=woo-b2b-approvals&woo_b2b_admin_notice=invalid' ) );
			exit;
		}

		check_admin_referer( 'woo_b2b_customer_action_' . $user_id );
		update_user_meta( $user_id, self::STATUS_META, $status );

		if ( 'approved' === $status ) {
			self::email_user_approval_status( $user_id, true );
		} elseif ( 'rejected' === $status ) {
			self::email_user_approval_status( $user_id, false );
		}

		wp_safe_redirect( admin_url( 'users.php?page=woo-b2b-approvals&status=' . $status . '&woo_b2b_admin_notice=updated' ) );
		exit;
	}

	private static function render_admin_notices(): void {
		if ( empty( $_GET['woo_b2b_admin_notice'] ) ) {
			return;
		}

		$notice = sanitize_key( wp_unslash( $_GET['woo_b2b_admin_notice'] ) );
		$message = 'updated' === $notice ? __( 'Customer approval status updated.', 'woo-b2b-setup' ) : __( 'Could not update customer status.', 'woo-b2b-setup' );
		$type = 'updated' === $notice ? 'success' : 'error';
		?>
		<div class="notice notice-<?php echo esc_attr( $type ); ?> is-dismissible">
			<p><?php echo esc_html( $message ); ?></p>
		</div>
		<?php
	}

	public static function render_profile_fields( WP_User $user ): void {
		if ( ! current_user_can( 'promote_users' ) ) {
			return;
		}

		$status = self::approval_status( $user->ID );
		$fields = get_user_meta( $user->ID, self::FIELDS_META, true );
		$fields = is_array( $fields ) ? $fields : array();
		$documents = get_user_meta( $user->ID, self::FILES_META, true );
		$documents = is_array( $documents ) ? $documents : array();
		?>
		<h2><?php esc_html_e( 'B2B Approval', 'woo-b2b-setup' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th><label for="woo-b2b-approval-status"><?php esc_html_e( 'Approval status', 'woo-b2b-setup' ); ?></label></th>
				<td>
					<select id="woo-b2b-approval-status" name="woo_b2b_approval_status">
						<option value="pending" <?php selected( $status, 'pending' ); ?>><?php esc_html_e( 'Pending', 'woo-b2b-setup' ); ?></option>
						<option value="approved" <?php selected( $status, 'approved' ); ?>><?php esc_html_e( 'Approved', 'woo-b2b-setup' ); ?></option>
						<option value="rejected" <?php selected( $status, 'rejected' ); ?>><?php esc_html_e( 'Rejected', 'woo-b2b-setup' ); ?></option>
					</select>
				</td>
			</tr>
			<?php if ( $fields ) : ?>
				<tr>
					<th><?php esc_html_e( 'Company details', 'woo-b2b-setup' ); ?></th>
					<td>
						<?php echo esc_html( $fields['company'] ?? '' ); ?><br>
						<?php echo esc_html( $fields['department'] ?? '' ); ?><br>
						<?php echo esc_html( $fields['vat_id'] ?? '' ); ?>
					</td>
				</tr>
			<?php endif; ?>
			<?php if ( $documents ) : ?>
				<tr>
					<th><?php esc_html_e( 'Documents', 'woo-b2b-setup' ); ?></th>
					<td>
						<?php foreach ( $documents as $document ) : ?>
							<a href="<?php echo esc_url( $document['url'] ?? '' ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $document['name'] ?? __( 'Document', 'woo-b2b-setup' ) ); ?></a><br>
						<?php endforeach; ?>
					</td>
				</tr>
			<?php endif; ?>
		</table>
		<?php
	}

	public static function save_profile_fields( int $user_id ): void {
		if ( ! current_user_can( 'promote_users' ) || empty( $_POST['woo_b2b_approval_status'] ) ) {
			return;
		}

		$status = sanitize_key( wp_unslash( $_POST['woo_b2b_approval_status'] ) );

		if ( in_array( $status, array( 'pending', 'approved', 'rejected' ), true ) ) {
			update_user_meta( $user_id, self::STATUS_META, $status );
		}
	}

	public static function add_users_column( array $columns ): array {
		$columns['woo_b2b_status'] = __( 'B2B status', 'woo-b2b-setup' );

		return $columns;
	}

	public static function render_users_column( string $output, string $column_name, int $user_id ): string {
		if ( 'woo_b2b_status' !== $column_name ) {
			return $output;
		}

		return esc_html( ucfirst( self::approval_status( $user_id ) ) );
	}

	private static function email_admin_new_registration( int $user_id, array $fields ): void {
		$admin_email = get_option( 'admin_email' );
		$user = get_user_by( 'id', $user_id );

		if ( ! $admin_email || ! $user ) {
			return;
		}

		$subject = sprintf( __( 'New B2B customer awaiting approval: %s', 'woo-b2b-setup' ), $fields['company'] );
		$message = sprintf(
			"%s\n\n%s\n%s\n\n%s",
			sprintf( __( 'A new B2B customer registered: %s', 'woo-b2b-setup' ), $user->user_email ),
			sprintf( __( 'Company: %s', 'woo-b2b-setup' ), $fields['company'] ),
			sprintf( __( 'Contact: %s %s', 'woo-b2b-setup' ), $fields['first_name'], $fields['last_name'] ),
			admin_url( 'users.php?page=woo-b2b-approvals&status=pending' )
		);

		wp_mail( $admin_email, $subject, $message );
	}

	private static function email_user_pending( int $user_id ): void {
		$user = get_user_by( 'id', $user_id );

		if ( ! $user ) {
			return;
		}

		wp_mail(
			$user->user_email,
			__( 'Your B2B account is awaiting approval', 'woo-b2b-setup' ),
			__( 'Thanks for registering. We will review your B2B account and email you when it has been approved.', 'woo-b2b-setup' )
		);
	}

	private static function email_user_approval_status( int $user_id, bool $approved ): void {
		$user = get_user_by( 'id', $user_id );

		if ( ! $user ) {
			return;
		}

		if ( $approved ) {
			$subject = __( 'Your B2B account has been approved', 'woo-b2b-setup' );
			$message = sprintf(
				"%s\n\n%s",
				__( 'Your B2B account has been approved. You can now log in and place orders.', 'woo-b2b-setup' ),
				self::auth_page_url()
			);
		} else {
			$subject = __( 'Your B2B account was not approved', 'woo-b2b-setup' );
			$message = __( 'Your B2B account was not approved. Please contact the store team if you have questions.', 'woo-b2b-setup' );
		}

		wp_mail( $user->user_email, $subject, $message );
	}

	private static function render_styles(): void {
		?>
		<style>
			.woo-b2b-auth {
				--woo-b2b-border: #d9dee5;
				--woo-b2b-text: #1f2933;
				--woo-b2b-muted: #657181;
				--woo-b2b-primary: #1f6feb;
				--woo-b2b-bg: #f6f8fb;
				display: grid;
				grid-template-columns: minmax(260px, 0.8fr) minmax(320px, 1.6fr);
				gap: 24px;
				margin: 32px auto;
				max-width: 1180px;
				color: var(--woo-b2b-text);
			}
			.woo-b2b-single {
				grid-template-columns: minmax(280px, 680px);
				justify-content: center;
			}
			.woo-b2b-panel {
				background: #fff;
				border: 1px solid var(--woo-b2b-border);
				border-radius: 8px;
				padding: 24px;
			}
			.woo-b2b-panel h2,
			.woo-b2b-panel h3 {
				margin: 0 0 14px;
				line-height: 1.25;
			}
			.woo-b2b-panel h3 {
				margin-top: 24px;
				font-size: 1.1rem;
			}
			.woo-b2b-panel p,
			.woo-b2b-panel ul {
				margin-top: 0;
			}
			.woo-b2b-grid {
				display: grid;
				grid-template-columns: repeat(2, minmax(0, 1fr));
				gap: 14px;
			}
			.woo-b2b-field,
			.woo-b2b-panel form {
				display: flex;
				flex-direction: column;
				gap: 8px;
			}
			.woo-b2b-panel form {
				gap: 14px;
			}
			.woo-b2b-auth label {
				font-weight: 600;
			}
			.woo-b2b-auth input,
			.woo-b2b-auth select {
				box-sizing: border-box;
				min-height: 44px;
				width: 100%;
				border: 1px solid var(--woo-b2b-border);
				border-radius: 6px;
				padding: 9px 11px;
				background: #fff;
				color: var(--woo-b2b-text);
			}
			.woo-b2b-auth input[type="checkbox"] {
				min-height: auto;
				width: auto;
			}
			.woo-b2b-check {
				display: flex;
				align-items: flex-start;
				gap: 10px;
				font-weight: 400;
			}
			.woo-b2b-toggle,
			.woo-b2b-terms {
				margin-top: 18px;
			}
			.woo-b2b-auth button,
			.woo-b2b-button {
				align-self: flex-start;
				display: inline-flex;
				justify-content: center;
				min-height: 44px;
				border: 0;
				border-radius: 6px;
				padding: 11px 18px;
				background: var(--woo-b2b-primary);
				color: #fff;
				font-weight: 700;
				text-decoration: none;
				cursor: pointer;
			}
			.woo-b2b-link {
				color: var(--woo-b2b-primary);
			}
			.woo-b2b-muted {
				color: var(--woo-b2b-muted);
			}
			.woo-b2b-advantages {
				margin-top: 28px;
				padding: 16px;
				background: var(--woo-b2b-bg);
				border-radius: 8px;
			}
			.woo-b2b-notice {
				grid-column: 1 / -1;
				border-radius: 6px;
				padding: 12px 14px;
				border: 1px solid var(--woo-b2b-border);
				background: #eef5ff;
			}
			.woo-b2b-notice-error {
				background: #fff1f1;
				border-color: #e7b5b5;
			}
			.woo-b2b-notice-success {
				background: #edf8f0;
				border-color: #a8d7b4;
			}
			.woo-b2b-honey {
				position: absolute;
				left: -9999px;
			}
			@media (max-width: 800px) {
				.woo-b2b-auth,
				.woo-b2b-grid {
					grid-template-columns: 1fr;
				}
				.woo-b2b-panel {
					padding: 18px;
				}
			}
		</style>
		<?php
	}
}

register_activation_hook( __FILE__, array( 'Woo_B2B_Setup', 'activate' ) );
Woo_B2B_Setup::init();
