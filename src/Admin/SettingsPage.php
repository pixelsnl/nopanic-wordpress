<?php
/**
 * The settings screen under Settings, NoPanic.
 *
 * @package NoPanic
 */

namespace NoPanic\WordPress\Admin;

use NoPanic\WordPress\Diagnostics;
use NoPanic\WordPress\Settings;
use Throwable;

/**
 * Builds the screen with the Settings API and handles the test report button.
 */
final class SettingsPage {

	public const SLUG = 'nopanic';

	public const TEST_ACTION = 'nopanic_test';

	private const ENVIRONMENTS = array( 'production', 'staging', 'development', 'local' );

	/**
	 * Registers the menu item, the fields and the admin-post action.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ) );
		add_action( 'admin_init', array( self::class, 'register_fields' ) );
		add_action( 'admin_post_' . self::TEST_ACTION, array( self::class, 'handle_test_request' ) );
	}

	/**
	 * Action admin_menu: adds Settings, NoPanic.
	 *
	 * @return void
	 */
	public static function add_menu(): void {
		add_options_page(
			__( 'NoPanic', 'nopanic' ),
			__( 'NoPanic', 'nopanic' ),
			'manage_options',
			self::SLUG,
			array( self::class, 'render' )
		);
	}

	/**
	 * Action admin_init: adds the section and the fields.
	 *
	 * @return void
	 */
	public static function register_fields(): void {
		add_settings_section( 'nopanic_main', '', '__return_empty_string', self::SLUG );

		$fields = array(
			'key'                  => __( 'Project key', 'nopanic' ),
			'stage'                => __( 'Stage', 'nopanic' ),
			'enabled_environments' => __( 'Report in these environments', 'nopanic' ),
			'send_user_email'      => __( 'Send the e-mail address of the user', 'nopanic' ),
			'send_request_body'    => __( 'Send the request body', 'nopanic' ),
			'report_warnings'      => __( 'Report PHP warnings', 'nopanic' ),
		);

		foreach ( $fields as $field => $label ) {
			add_settings_field(
				'nopanic_' . $field,
				$label,
				array( self::class, 'render_field' ),
				self::SLUG,
				'nopanic_main',
				array(
					'field'     => $field,
					'label_for' => 'nopanic_' . $field,
				)
			);
		}
	}

	/**
	 * Renders the screen.
	 *
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'nopanic' ), 403 );
		}

		try {
			echo '<div class="wrap"><h1>' . esc_html__( 'NoPanic', 'nopanic' ) . '</h1>';

			self::render_result();

			echo '<form method="post" action="options.php">';
			settings_fields( 'nopanic' );
			do_settings_sections( self::SLUG );
			submit_button();
			echo '</form>';

			echo '<h2>' . esc_html__( 'Test report', 'nopanic' ) . '</h2>';
			echo '<p>' . esc_html__( 'Sends a test exception to NoPanic with the saved settings, also when the stage is not enabled. Save your changes first.', 'nopanic' ) . '</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="' . esc_attr( self::TEST_ACTION ) . '" />';
			wp_nonce_field( self::TEST_ACTION );
			submit_button( __( 'Send test report', 'nopanic' ), 'secondary', 'submit', false );
			echo '</form>';

			self::render_loader_section();

			echo '</div>';
		} catch ( Throwable $e ) {
			// Never break the admin.
		}
	}

	/**
	 * Renders one field. Callback of add_settings_field().
	 *
	 * @param array{field?: string} $args Arguments of the field.
	 * @return void
	 */
	public static function render_field( $args ): void {
		try {
			$field    = is_array( $args ) && isset( $args['field'] ) ? (string) $args['field'] : '';
			$settings = Settings::current();
			$locked   = $settings->isLocked( $field );

			switch ( $field ) {
				case 'key':
					self::render_key( $settings, $locked );
					break;
				case 'stage':
					self::render_stage( $settings, $locked );
					break;
				case 'enabled_environments':
					self::render_environments( $settings, $locked );
					break;
				case 'send_user_email':
					self::render_checkbox( $field, $settings->sendUserEmail(), $locked, __( 'Include the e-mail address of the logged in user in reports.', 'nopanic' ) );
					break;
				case 'send_request_body':
					self::render_checkbox( $field, $settings->sendRequestBody(), $locked, __( 'Include the body of the request in reports. Sensitive fields are censored.', 'nopanic' ) );
					break;
				case 'report_warnings':
					self::render_checkbox( $field, $settings->reportWarnings(), $locked, __( 'Report PHP warnings, not only fatal errors and uncaught exceptions.', 'nopanic' ) );
					echo '<p class="description">' . esc_html__( 'Warnings from third-party plugins count towards your monthly quota at NoPanic. Switch this off to report only fatal errors and uncaught exceptions.', 'nopanic' ) . '</p>';
					break;
			}

			self::render_locked_note( $field, $locked );
		} catch ( Throwable $e ) {
			// Never break the admin.
		}
	}

	/**
	 * Action admin_post_nopanic_test: runs the test, then goes back to the screen with the result.
	 *
	 * @return void
	 */
	public static function handle_test_request(): void {
		self::process_test_request();

		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::SLUG ) );
		exit;
	}

	/**
	 * Checks the nonce and the capability, sends the test report and keeps the result for this user.
	 *
	 * @return void
	 */
	public static function process_test_request(): void {
		check_admin_referer( self::TEST_ACTION );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'nopanic' ), 403 );
		}

		self::store_result( Diagnostics::sendTestReport( Settings::current() ) );
	}

	/**
	 * Keeps the result of an action for the current user, to show once as a notice.
	 *
	 * @param array{ok?: bool, message?: string, manual?: array{path: string, contents: string}} $result The result. The optional manual block shows a file to place by hand.
	 * @return void
	 */
	public static function store_result( array $result ): void {
		set_transient( self::result_key(), $result, MINUTE_IN_SECONDS );
	}

	/**
	 * Place for the button of the early loader. Hook the action nopanic_settings_loader_section.
	 *
	 * @return void
	 */
	public static function render_loader_section(): void {
		/**
		 * Fires below the test report, inside the wrap of the settings screen.
		 */
		do_action( 'nopanic_settings_loader_section' );
	}

	/**
	 * Shows the result of the last test as a notice, once.
	 *
	 * @return void
	 */
	private static function render_result(): void {
		$result = get_transient( self::result_key() );

		if ( false === $result ) {
			return;
		}

		delete_transient( self::result_key() );

		if ( ! is_array( $result ) || ! isset( $result['message'] ) ) {
			return;
		}

		printf(
			'<div class="notice %1$s"><p>%2$s</p></div>',
			esc_attr( ! empty( $result['ok'] ) ? 'notice-success' : 'notice-error' ),
			esc_html( (string) $result['message'] )
		);

		if ( isset( $result['manual'] ) && is_array( $result['manual'] ) && isset( $result['manual']['path'], $result['manual']['contents'] ) ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %s: path of a file, such as /var/www/wp-content/mu-plugins/nopanic-loader.php. */
					__( 'Create the file %s with this content. On Bedrock, the folder is web/app/mu-plugins.', 'nopanic' ),
					(string) $result['manual']['path']
				)
			) . '</p>';
			echo '<pre>' . esc_html( (string) $result['manual']['contents'] ) . '</pre>';
		}
	}

	/**
	 * The transient that holds the result for the current user.
	 *
	 * @return string
	 */
	private static function result_key(): string {
		return 'nopanic_test_result_' . get_current_user_id();
	}

	/**
	 * The key field: it never shows the key, only the last four characters as a placeholder.
	 *
	 * @param Settings $settings The settings.
	 * @param bool     $locked   Whether a constant determines it.
	 * @return void
	 */
	private static function render_key( Settings $settings, bool $locked ): void {
		$key         = $settings->key();
		$placeholder = null === $key ? '' : self::mask( $key );

		printf(
			'<input type="password" id="nopanic_key" name="%1$s[key]" value="" class="regular-text" autocomplete="off" placeholder="%2$s"%3$s />',
			esc_attr( Settings::OPTION ),
			esc_attr( $placeholder ),
			$locked ? ' readonly="readonly"' : ''
		);

		if ( ! $locked && null !== $key ) {
			echo '<p class="description">' . esc_html__( 'Leave empty to keep the saved key.', 'nopanic' ) . '</p>';
			printf(
				'<p><label><input type="checkbox" name="%1$s[remove_key]" value="1" /> %2$s</label></p>',
				esc_attr( Settings::OPTION ),
				esc_html__( 'Remove the saved key', 'nopanic' )
			);
		}

		if ( ! $locked && null === $key ) {
			printf(
				'<p class="description">%s</p>',
				wp_kses(
					sprintf(
						/* translators: %s: link to the NoPanic registration page. */
						__( 'You find the key in your project on NoPanic. No account yet? %s.', 'nopanic' ),
						'<a href="' . esc_url( 'https://nopanic.app/register' ) . '">' . esc_html__( 'Create one', 'nopanic' ) . '</a>'
					),
					array( 'a' => array( 'href' => array() ) )
				)
			);
		}
	}

	/**
	 * The stage field. An empty value follows the environment type of WordPress.
	 *
	 * @param Settings $settings The settings.
	 * @param bool     $locked   Whether a constant determines it.
	 * @return void
	 */
	private static function render_stage( Settings $settings, bool $locked ): void {
		$stored = get_option( Settings::OPTION, array() );
		$value  = $locked ? $settings->stage() : ( is_array( $stored ) && isset( $stored['stage'] ) && is_string( $stored['stage'] ) ? $stored['stage'] : '' );

		printf(
			'<input type="text" id="nopanic_stage" name="%1$s[stage]" value="%2$s" class="regular-text" placeholder="%3$s"%4$s />',
			esc_attr( Settings::OPTION ),
			esc_attr( $value ),
			esc_attr( wp_get_environment_type() ),
			$locked ? ' readonly="readonly"' : ''
		);

		if ( ! $locked ) {
			echo '<p class="description">' . esc_html__( 'Leave empty to use the environment type of WordPress.', 'nopanic' ) . '</p>';
		}
	}

	/**
	 * The environments as checkboxes: the four environment types, plus any other saved value.
	 *
	 * @param Settings $settings The settings.
	 * @param bool     $locked   Whether a constant determines it.
	 * @return void
	 */
	private static function render_environments( Settings $settings, bool $locked ): void {
		$environments = self::ENVIRONMENTS;

		foreach ( $settings->enabledEnvironments() as $enabled ) {
			if ( ! in_array( strtolower( $enabled ), array_map( 'strtolower', $environments ), true ) ) {
				$environments[] = $enabled;
			}
		}

		echo '<fieldset id="nopanic_enabled_environments">';

		foreach ( $environments as $environment ) {
			printf(
				'<label><input type="checkbox" name="%1$s[enabled_environments][]" value="%2$s"%3$s%4$s /> %2$s</label><br />',
				esc_attr( Settings::OPTION ),
				esc_attr( $environment ),
				checked( $settings->isEnabledEnvironment( $environment ), true, false ),
				$locked ? ' disabled="disabled"' : ''
			);
		}

		echo '</fieldset>';
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: %s: the environment type of this site, such as production. */
				__( 'Errors are reported only when the stage is one of these. This site is %s.', 'nopanic' ),
				$settings->stage()
			)
		) . '</p>';
	}

	/**
	 * A checkbox field.
	 *
	 * @param string $field   Field name.
	 * @param bool   $checked Whether it is on.
	 * @param bool   $locked  Whether a constant determines it.
	 * @param string $label   Text next to the checkbox.
	 * @return void
	 */
	private static function render_checkbox( string $field, bool $checked, bool $locked, string $label ): void {
		printf(
			'<label><input type="checkbox" id="nopanic_%1$s" name="%2$s[%1$s]" value="1"%3$s%4$s /> %5$s</label>',
			esc_attr( $field ),
			esc_attr( Settings::OPTION ),
			checked( $checked, true, false ),
			$locked ? ' disabled="disabled"' : '',
			esc_html( $label )
		);
	}

	/**
	 * Says which constant determines a locked field.
	 *
	 * @param string $field  Field name.
	 * @param bool   $locked Whether a constant determines it.
	 * @return void
	 */
	private static function render_locked_note( string $field, bool $locked ): void {
		$constant = Settings::constantName( $field );

		if ( ! $locked || null === $constant ) {
			return;
		}

		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: %s: name of a constant, such as NOPANIC_KEY. */
				__( 'Set by %s in wp-config.php or the environment.', 'nopanic' ),
				$constant
			)
		) . '</p>';
	}

	/**
	 * A key as bullets and its last four characters.
	 *
	 * @param string $key The key.
	 * @return string
	 */
	private static function mask( string $key ): string {
		return '••••••••' . ( strlen( $key ) > 8 ? substr( $key, -4 ) : '' );
	}
}
