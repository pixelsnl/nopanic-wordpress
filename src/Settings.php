<?php
/**
 * Plugin settings, read from the option and from constants or environment variables.
 *
 * @package NoPanic
 */

namespace NoPanic\WordPress;

use Pixels\NoPanic\Client\Config;

/**
 * The settings of the plugin. A constant or environment variable wins over the saved option.
 */
final class Settings {

	public const OPTION = 'nopanic_settings';

	private const CONSTANTS = array(
		'key'                  => 'NOPANIC_KEY',
		'stage'                => 'NOPANIC_STAGE',
		'enabled_environments' => 'NOPANIC_ENABLED_ENVIRONMENTS',
		'send_user_email'      => 'NOPANIC_SEND_USER_EMAIL',
		'send_request_body'    => 'NOPANIC_SEND_REQUEST_BODY',
		'report_warnings'      => 'NOPANIC_REPORT_WARNINGS',
	);

	private const DEFAULT_ENVIRONMENTS = array( 'production', 'staging' );

	/**
	 * Fields of WordPress forms that are censored on top of the defaults of the client: the
	 * passwords of the profile, login and reset forms, nonces and the password reset key.
	 */
	private const CENSOR = array( 'pass1', 'pass2', 'pass1-text', 'user_pass', 'pwd', '_wpnonce', 'key', 'rp_key' );

	/**
	 * Request headers that are censored on top of the defaults of the client.
	 */
	private const CENSOR_HEADERS = array( 'x-wp-nonce' );

	/**
	 * Error levels that are reported when PHP warnings are off: the ones that end the request.
	 */
	private const FATAL_ERROR_LEVELS = E_USER_ERROR | E_RECOVERABLE_ERROR;

	/**
	 * Resolved values, keyed by field name.
	 *
	 * @var array<string, mixed>
	 */
	private $values;

	/**
	 * Field names that a constant or environment variable determines.
	 *
	 * @var array<string, bool>
	 */
	private $locked;

	/**
	 * Application version from NOPANIC_APP_VERSION.
	 *
	 * @var string|null
	 */
	private $application_version;

	/**
	 * Use Settings::current().
	 *
	 * @param array<string, mixed> $values              Resolved values.
	 * @param array<string, bool>  $locked              Locked fields.
	 * @param string|null          $application_version Application version.
	 */
	private function __construct( array $values, array $locked, ?string $application_version ) {
		$this->values              = $values;
		$this->locked              = $locked;
		$this->application_version = $application_version;
	}

	/**
	 * Reads the option, constants and environment variables.
	 *
	 * @return Settings
	 */
	public static function current(): Settings {
		$stored = self::stored();
		$values = array();
		$locked = array();

		foreach ( self::CONSTANTS as $field => $name ) {
			$external = self::external( $field, $name );

			if ( null !== $external ) {
				$values[ $field ] = $external;
				$locked[ $field ] = true;
			} elseif ( array_key_exists( $field, $stored ) ) {
				$values[ $field ] = self::normalise( $field, $stored[ $field ] );
			} else {
				$values[ $field ] = null;
			}
		}

		$version = self::lookup( 'NOPANIC_APP_VERSION' );

		return new self(
			$values,
			$locked,
			is_string( $version ) && '' !== $version ? $version : null
		);
	}

	/**
	 * The project key, if there is one.
	 *
	 * @return string|null
	 */
	public function key(): ?string {
		$key = $this->values['key'];

		return is_string( $key ) && '' !== $key ? $key : null;
	}

	/**
	 * The stage of this site.
	 *
	 * @return string
	 */
	public function stage(): string {
		$stage = $this->values['stage'];

		return is_string( $stage ) && '' !== $stage ? $stage : wp_get_environment_type();
	}

	/**
	 * The stages in which errors are reported.
	 *
	 * @return list<string>
	 */
	public function enabledEnvironments(): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		$environments = $this->values['enabled_environments'];

		return is_array( $environments ) && array() !== $environments ? $environments : self::DEFAULT_ENVIRONMENTS;
	}

	/**
	 * Whether the e-mail address of the user is sent along.
	 *
	 * @return bool
	 */
	public function sendUserEmail(): bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		return true === $this->values['send_user_email'];
	}

	/**
	 * Whether the request body is sent along.
	 *
	 * @return bool
	 */
	public function sendRequestBody(): bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		return true === $this->values['send_request_body'];
	}

	/**
	 * Whether PHP warnings are reported. On unless switched off.
	 *
	 * @return bool
	 */
	public function reportWarnings(): bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		return false !== $this->values['report_warnings'];
	}

	/**
	 * Whether a constant or environment variable determines the field.
	 *
	 * @param string $field Field name, such as 'key'.
	 * @return bool
	 */
	public function isLocked( string $field ): bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		return isset( $this->locked[ $field ] );
	}

	/**
	 * Whether errors are reported: there is a key and the stage is enabled.
	 *
	 * @return bool
	 */
	public function isActive(): bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		return null !== $this->key() && $this->isEnabledEnvironment( $this->stage() );
	}

	/**
	 * Whether errors are reported in this environment. The case does not matter.
	 *
	 * @param string $environment Environment, such as production.
	 * @return bool
	 */
	public function isEnabledEnvironment( string $environment ): bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		foreach ( $this->enabledEnvironments() as $enabled ) {
			if ( 0 === strcasecmp( $enabled, $environment ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Options for Config::fromArray().
	 *
	 * @return array<string, mixed>
	 */
	public function clientOptions(): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		$stage    = $this->stage();
		$defaults = Config::fromArray( array( 'applicationPath' => ABSPATH ) );
		$options  = array(
			'key'                 => $this->key(),
			'stage'               => $stage,
			// The client compares the stage case-sensitively, so an environment that matches is passed in the case of the stage.
			'enabledEnvironments' => array_map(
				static function ( string $environment ) use ( $stage ): string {
					return 0 === strcasecmp( $environment, $stage ) ? $stage : $environment;
				},
				$this->enabledEnvironments()
			),
			'censor'              => array_values( array_unique( array_merge( $defaults->censor, self::CENSOR ) ) ),
			'censorHeaders'       => array_values( array_unique( array_merge( $defaults->censorHeaders, self::CENSOR_HEADERS ) ) ), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- A property of the client.
			'sendRequestBody'     => $this->sendRequestBody(),
			'applicationVersion'  => $this->application_version,
			'framework'           => 'wordpress',
			'frameworkVersion'    => get_bloginfo( 'version' ),
			'notifier'            => 'nopanic/wordpress ' . ( defined( 'NOPANIC_PLUGIN_VERSION' ) ? NOPANIC_PLUGIN_VERSION : 'dev' ),
			'clientVersion'       => defined( 'NOPANIC_CLIENT_VERSION' ) ? NOPANIC_CLIENT_VERSION : null,
			'applicationPath'     => ABSPATH,
		);

		if ( ! $this->reportWarnings() ) {
			// Uncaught exceptions and fatal errors are reported without the error handler.
			$options['errorLevels'] = self::FATAL_ERROR_LEVELS;
		}

		return $options;
	}

	/**
	 * Cleans the submitted settings. Fields that a constant or variable determines keep their saved value.
	 *
	 * @param mixed $input Submitted values; anything but an array counts as empty.
	 * @return array<string, mixed>
	 */
	public static function sanitize( $input ): array {
		if ( ! is_array( $input ) ) {
			$input = array();
		}

		$stored    = self::stored();
		$clean     = array();
		$booleans  = array( 'send_user_email', 'send_request_body', 'report_warnings' );
		$text_keys = array( 'stage' );

		foreach ( self::CONSTANTS as $field => $name ) {
			if ( null !== self::external( $field, $name ) ) {
				if ( array_key_exists( $field, $stored ) ) {
					$clean[ $field ] = $stored[ $field ];
				}
				continue;
			}

			if ( 'key' === $field ) {
				$clean[ $field ] = self::submitted_key( $input, $stored );
			} elseif ( in_array( $field, $text_keys, true ) ) {
				$clean[ $field ] = self::text( $input[ $field ] ?? '' );
			} elseif ( 'enabled_environments' === $field ) {
				$clean[ $field ] = self::environments( $input[ $field ] ?? array() );
			} elseif ( in_array( $field, $booleans, true ) ) {
				$clean[ $field ] = self::to_bool( $input[ $field ] ?? false ) === true;
			}
		}

		return $clean;
	}

	/**
	 * The name of the constant or environment variable that determines a field.
	 *
	 * @param string $field Field name, such as 'key'.
	 * @return string|null Null for an unknown field.
	 */
	public static function constantName( string $field ): ?string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		return self::CONSTANTS[ $field ] ?? null;
	}

	/**
	 * Registers the option.
	 *
	 * @return void
	 */
	public static function register(): void {
		register_setting(
			'nopanic',
			self::OPTION,
			array(
				'sanitize_callback' => array( self::class, 'sanitize' ),
				'type'              => 'array',
				'default'           => array(),
			)
		);
	}

	/**
	 * The key from a submitted form. The form never shows the saved key, so an empty field keeps it;
	 * the field remove_key clears it.
	 *
	 * @param array<mixed>         $input  Submitted values.
	 * @param array<string, mixed> $stored Saved values.
	 * @return string
	 */
	private static function submitted_key( array $input, array $stored ): string {
		$submitted = self::text( $input['key'] ?? '' );

		if ( '' !== $submitted || true === self::to_bool( $input['remove_key'] ?? false ) ) {
			return $submitted;
		}

		return isset( $stored['key'] ) && is_string( $stored['key'] ) ? $stored['key'] : '';
	}

	/**
	 * The saved option as an array.
	 *
	 * @return array<string, mixed>
	 */
	private static function stored(): array {
		$stored = get_option( self::OPTION, array() );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * The value that a constant or environment variable gives a field, or null.
	 *
	 * @param string $field Field name.
	 * @param string $name  Constant or variable name.
	 * @return mixed
	 */
	private static function external( string $field, string $name ) {
		$value = self::lookup( $name );

		if ( null === $value ) {
			return null;
		}

		if ( 'key' === $field || 'stage' === $field ) {
			return is_string( $value ) ? trim( $value ) : null;
		}

		if ( 'enabled_environments' === $field ) {
			$list = self::environments( $value );

			return array() === $list ? null : $list;
		}

		return self::to_bool( $value );
	}

	/**
	 * Reads a constant, then an environment variable.
	 *
	 * @param string $name Constant or variable name.
	 * @return mixed Null when neither exists.
	 */
	private static function lookup( string $name ) {
		if ( defined( $name ) ) {
			$constant = constant( $name );

			return is_string( $constant ) && '' === trim( $constant ) ? null : $constant;
		}

		$value = getenv( $name );

		if ( false !== $value && '' !== trim( $value ) ) {
			return $value;
		}

		foreach ( array( $_SERVER, $_ENV ) as $source ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			if ( isset( $source[ $name ] ) && is_string( $source[ $name ] ) && '' !== trim( $source[ $name ] ) ) {
				return $source[ $name ];
			}
		}

		return null;
	}

	/**
	 * Cleans a stored value.
	 *
	 * @param string $field Field name.
	 * @param mixed  $value Stored value.
	 * @return mixed
	 */
	private static function normalise( string $field, $value ) {
		if ( 'key' === $field || 'stage' === $field ) {
			return is_string( $value ) ? trim( $value ) : '';
		}

		if ( 'enabled_environments' === $field ) {
			return self::environments( $value );
		}

		return self::to_bool( $value );
	}

	/**
	 * Sanitizes a line of text.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function text( $value ): string {
		return is_string( $value ) ? trim( sanitize_text_field( $value ) ) : '';
	}

	/**
	 * Turns a comma separated string or an array into a list without empty values.
	 *
	 * @param mixed $value Raw value.
	 * @return list<string>
	 */
	private static function environments( $value ): array {
		if ( is_string( $value ) ) {
			$value = explode( ',', $value );
		}

		if ( ! is_array( $value ) ) {
			return array();
		}

		$list = array();

		foreach ( $value as $item ) {
			$item = self::text( $item );

			if ( '' !== $item && ! in_array( $item, $list, true ) ) {
				$list[] = $item;
			}
		}

		return $list;
	}

	/**
	 * Reads a boolean from a bool or from true/false/1/0/yes/no/on/off.
	 *
	 * @param mixed $value Raw value.
	 * @return bool|null Null when it is not a boolean.
	 */
	private static function to_bool( $value ): ?bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_int( $value ) && ( 0 === $value || 1 === $value ) ) {
			return 1 === $value;
		}

		if ( ! is_string( $value ) ) {
			return null;
		}

		switch ( strtolower( trim( $value ) ) ) {
			case 'true':
			case '1':
			case 'yes':
			case 'on':
				return true;
			case 'false':
			case '0':
			case 'no':
			case 'off':
				return false;
		}

		return null;
	}
}
