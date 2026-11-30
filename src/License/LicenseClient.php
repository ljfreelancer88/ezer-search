<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\License;

use MinimaxWeb\EzerSearch\Shared\Options;

/**
 * Calls the Ezer Search licensing server to validate / activate / deactivate a Pro key.
 */
final class LicenseClient {
	public const DEFAULT_API_URL = 'https://license.minimaxweb.ca/api/v1/ezer-search';
	private const TIMEOUT_SECONDS = 8;

	private string $apiUrl;

	public function __construct( ?string $apiUrl = null ) {
		$this->apiUrl = rtrim( $apiUrl ?? (string) ( Options::get( 'license_api_url' ) ?? self::DEFAULT_API_URL ), '/' );
	}

	/**
	 * @return array{
	 *   valid: bool,
	 *   status: string,
	 *   expires_at: int|null,
	 *   activations_left: int|null,
	 *   message: string
	 * }
	 */
	public function validate( string $key, string $domain ): array {
		return $this->request( 'validate', [ 'key' => $key, 'domain' => $domain ] );
	}

	/**
	 * @return array{
	 *   valid: bool,
	 *   status: string,
	 *   expires_at: int|null,
	 *   activations_left: int|null,
	 *   message: string
	 * }
	 */
	public function activate( string $key, string $domain ): array {
		return $this->request( 'activate', [ 'key' => $key, 'domain' => $domain ] );
	}

	/**
	 * @return array{valid: bool, status: string, message: string}
	 */
	public function deactivate( string $key, string $domain ): array {
		return $this->request( 'deactivate', [ 'key' => $key, 'domain' => $domain ] );
	}

	/**
	 * @param array<string, mixed> $body
	 * @return array<string, mixed>
	 */
	private function request( string $action, array $body ): array {
		$url  = $this->apiUrl . '/' . $action;
		$body = array_merge( $body, [
			'plugin'  => 'ezer-search',
			'version' => defined( 'EZER_SEARCH_VERSION' ) ? EZER_SEARCH_VERSION : '1.0.0',
		] );

		$raw = $this->httpPost( $url, $body );

		if ( $raw === null ) {
			return $this->errorResponse( 'Connection to license server failed. Using cached status if available.' );
		}

		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) {
			return $this->errorResponse( 'Invalid response from license server.' );
		}

		return [
			'valid'            => (bool) ( $decoded['valid'] ?? false ),
			'status'           => (string) ( $decoded['status'] ?? 'unknown' ),
			'expires_at'       => isset( $decoded['expires_at'] ) ? (int) $decoded['expires_at'] : null,
			'activations_left' => isset( $decoded['activations_left'] ) ? (int) $decoded['activations_left'] : null,
			'message'          => (string) ( $decoded['message'] ?? '' ),
		];
	}

	private function httpPost( string $url, array $body ): ?string {
		// Use WP's HTTP API if available (respects proxy settings, SSL, etc.).
		if ( function_exists( 'wp_remote_post' ) ) {
			$response = wp_remote_post( $url, [
				'timeout'    => self::TIMEOUT_SECONDS,
				'body'       => json_encode( $body ),
				'headers'    => [ 'Content-Type' => 'application/json', 'Accept' => 'application/json' ],
				'user-agent' => 'EzerSearch/' . ( defined( 'EZER_SEARCH_VERSION' ) ? EZER_SEARCH_VERSION : '1.0.0' ),
				'sslverify'  => true,
			] );

			if ( function_exists( 'is_wp_error' ) && is_wp_error( $response ) ) {
				return null;
			}

			return function_exists( 'wp_remote_retrieve_body' ) ? (string) wp_remote_retrieve_body( $response ) : null;
		}

		// Fallback: stream_context (environments without WP HTTP API, e.g. during tests).
		$context = @stream_context_create( [
			'http' => [
				'method'  => 'POST',
				'header'  => "Content-Type: application/json\r\nAccept: application/json\r\n",
				'content' => json_encode( $body ),
				'timeout' => self::TIMEOUT_SECONDS,
			],
		] );

		$result = @file_get_contents( $url, false, $context );
		return is_string( $result ) ? $result : null;
	}

	/**
	 * @return array{valid: bool, status: string, expires_at: null, activations_left: null, message: string}
	 */
	private function errorResponse( string $message ): array {
		return [
			'valid'            => false,
			'status'           => 'unreachable',
			'expires_at'       => null,
			'activations_left' => null,
			'message'          => $message,
		];
	}
}
