<?php
/**
 * Router for the built-in PHP server that IngestServer starts: logs each request and answers it.
 *
 * @package NoPanic
 */

$nopanic_status_file = getenv( 'NOPANIC_TEST_STATUS' );
$nopanic_log_file    = getenv( 'NOPANIC_TEST_LOG' );
$nopanic_headers     = array();

foreach ( getallheaders() as $nopanic_name => $nopanic_value ) {
	$nopanic_headers[ strtolower( $nopanic_name ) ] = $nopanic_value;
}

if ( is_string( $nopanic_log_file ) && '' !== $nopanic_log_file ) {
	file_put_contents(
		$nopanic_log_file,
		json_encode(
			array(
				'method'  => isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
				'uri'     => isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
				'headers' => $nopanic_headers,
				'body'    => file_get_contents( 'php://input' ),
			),
			JSON_INVALID_UTF8_SUBSTITUTE
		) . "\n",
		FILE_APPEND | LOCK_EX
	);
}

$nopanic_status = 202;
$nopanic_extra  = array();
$nopanic_sleep  = 0;

if ( is_string( $nopanic_status_file ) && '' !== $nopanic_status_file && is_file( $nopanic_status_file ) ) {
	$nopanic_config = json_decode( (string) file_get_contents( $nopanic_status_file ), true );

	if ( is_array( $nopanic_config ) && isset( $nopanic_config['status'] ) && is_int( $nopanic_config['status'] ) ) {
		$nopanic_status = $nopanic_config['status'];
		$nopanic_sleep  = isset( $nopanic_config['sleep'] ) && is_int( $nopanic_config['sleep'] ) ? $nopanic_config['sleep'] : 0;
		$nopanic_extra  = isset( $nopanic_config['headers'] ) && is_array( $nopanic_config['headers'] ) ? $nopanic_config['headers'] : array();
	}
}

if ( $nopanic_sleep > 0 ) {
	sleep( $nopanic_sleep );
}

http_response_code( $nopanic_status );

foreach ( $nopanic_extra as $nopanic_name => $nopanic_value ) {
	header( $nopanic_name . ': ' . $nopanic_value );
}

header( 'Content-Type: application/json' );
echo '{}';
