<?php
/**
 * The notice on the dashboard and the plugins page while there is no key.
 *
 * @package NoPanic
 */

namespace NoPanic\WordPress\Admin;

use NoPanic\WordPress\Settings;
use Throwable;

/**
 * Asks the administrator for a key until there is one or the notice is dismissed.
 */
final class Notices {

	public const DISMISSED_META = 'nopanic_dismissed_key_notice';

	public const DISMISS_ACTION = 'nopanic_dismiss_key_notice';

	/**
	 * Registers the notice and the dismiss action.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_notices', array( self::class, 'render' ) );
		add_action( 'admin_post_' . self::DISMISS_ACTION, array( self::class, 'handle_dismissal' ) );
	}

	/**
	 * Action admin_notices: shows the notice when it applies.
	 *
	 * @return void
	 */
	public static function render(): void {
		try {
			if ( ! self::applies() ) {
				return;
			}

			$settings_url = admin_url( 'options-general.php?page=' . SettingsPage::SLUG );
			$dismiss_url  = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS_ACTION ), self::DISMISS_ACTION );

			echo '<div class="notice notice-info"><p>';
			printf(
				wp_kses(
					/* translators: 1: link to the NoPanic settings, 2: link to the NoPanic registration page, 3: link that hides this notice. */
					__( 'NoPanic is installed but has no project key yet, so it does not report anything. %1$s or %2$s. %3$s', 'nopanic' ),
					array()
				),
				'<a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Add your key', 'nopanic' ) . '</a>',
				'<a href="' . esc_url( 'https://nopanic.app/register' ) . '">' . esc_html__( 'create a NoPanic account', 'nopanic' ) . '</a>',
				'<a href="' . esc_url( $dismiss_url ) . '">' . esc_html__( 'Dismiss', 'nopanic' ) . '</a>'
			);
			echo '</p></div>';
		} catch ( Throwable $e ) {
			// Never break the admin.
		}
	}

	/**
	 * Action admin_post_nopanic_dismiss_key_notice: hides the notice for this user and goes back.
	 *
	 * @return void
	 */
	public static function handle_dismissal(): void {
		self::process_dismissal();

		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Checks the nonce and the capability, then remembers the dismissal in the user meta.
	 *
	 * @return void
	 */
	public static function process_dismissal(): void {
		check_admin_referer( self::DISMISS_ACTION );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'nopanic' ), 403 );
		}

		update_user_meta( get_current_user_id(), self::DISMISSED_META, '1' );
	}

	/**
	 * Whether the notice is for this screen and user: no key, an administrator, the dashboard or plugins page, not dismissed.
	 *
	 * @return bool
	 */
	private static function applies(): bool {
		global $pagenow;

		return in_array( $pagenow, array( 'index.php', 'plugins.php' ), true )
			&& current_user_can( 'manage_options' )
			&& null === Settings::current()->key()
			&& '' === (string) get_user_meta( get_current_user_id(), self::DISMISSED_META, true );
	}
}
