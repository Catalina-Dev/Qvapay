<?php

defined( 'ABSPATH' ) || exit;

class QVAPAY_WC_Updater {
	const RELEASE_API_URL = 'https://api.github.com/repos/Catalina-Dev/Qvapay/releases/latest';
	const RELEASE_PAGE_URL = 'https://github.com/Catalina-Dev/Qvapay/releases';
	const RELEASE_CACHE_KEY = 'qvapay_wc_latest_github_release';
	const RELEASE_CACHE_TTL = 3600;
	const PLUGIN_SLUG = 'qvapay-woocommerce';
	const MAX_RESPONSE_SIZE = 262144;

	public static function init() {
		add_filter( 'update_plugins_github.com', array( __CLASS__, 'get_update_response' ), 10, 4 );
	}

	public static function get_update_response( $update, $plugin_data, $plugin_file, $locales ) {
		if ( plugin_basename( QVAPAY_WC_FILE ) !== $plugin_file ) {
			return $update;
		}

		$installed_version = isset( $plugin_data['Version'] ) && is_string( $plugin_data['Version'] )
			? $plugin_data['Version']
			: QVAPAY_WC_VERSION;
		if ( ! self::is_semver( $installed_version ) ) {
			return $update;
		}

		$release = self::get_latest_release();
		if ( is_wp_error( $release ) ) {
			self::report_error( $release->get_error_code() );
			return $update;
		}

		if ( version_compare( $release['version'], $installed_version, '<=' ) ) {
			return $update;
		}

		return array(
			'slug'         => self::PLUGIN_SLUG,
			'version'      => $release['version'],
			'url'          => $release['url'],
			'package'      => $release['package'],
			'requires_php' => '7.4',
			'autoupdate'   => false,
		);
	}

	private static function get_latest_release() {
		$cached_release = get_transient( self::RELEASE_CACHE_KEY );
		if ( is_array( $cached_release ) && self::is_valid_cached_release( $cached_release ) ) {
			return $cached_release;
		}

		$response = wp_remote_get(
			self::RELEASE_API_URL,
			array(
				'timeout'             => 5,
				'redirection'         => 0,
				'limit_response_size' => self::MAX_RESPONSE_SIZE,
				'headers'             => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'QvaPay-WooCommerce-Updater',
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status_code ) {
			return new WP_Error( 'qvapay_github_http_error', 'GitHub returned an unexpected response status.' );
		}

		$body = wp_remote_retrieve_body( $response );
		if ( ! is_string( $body ) || strlen( $body ) > self::MAX_RESPONSE_SIZE ) {
			return new WP_Error( 'qvapay_github_invalid_response', 'GitHub returned an invalid release response.' );
		}

		$release_data = json_decode( $body, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $release_data ) ) {
			return new WP_Error( 'qvapay_github_invalid_response', 'GitHub returned invalid release metadata.' );
		}

		$release = self::normalize_release( $release_data );
		if ( is_wp_error( $release ) ) {
			return $release;
		}

		set_transient( self::RELEASE_CACHE_KEY, $release, self::RELEASE_CACHE_TTL );
		return $release;
	}

	private static function normalize_release( $release_data ) {
		if (
			! isset( $release_data['tag_name'], $release_data['draft'], $release_data['prerelease'], $release_data['html_url'], $release_data['assets'] ) ||
			false !== $release_data['draft'] ||
			false !== $release_data['prerelease'] ||
			! is_string( $release_data['tag_name'] ) ||
			! is_string( $release_data['html_url'] ) ||
			! is_array( $release_data['assets'] )
		) {
			return new WP_Error( 'qvapay_github_invalid_release', 'GitHub release metadata is incomplete or unpublished.' );
		}

		$tag_name = $release_data['tag_name'];
		if ( 1 !== preg_match( '/^v((0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*))$/D', $tag_name, $tag_matches ) ) {
			return new WP_Error( 'qvapay_github_invalid_version', 'GitHub release tag is not a supported stable version.' );
		}
		$version = $tag_matches[1];

		$expected_release_url = self::RELEASE_PAGE_URL . '/tag/' . rawurlencode( $tag_name );
		if ( $expected_release_url !== $release_data['html_url'] ) {
			return new WP_Error( 'qvapay_github_invalid_release_url', 'GitHub release URL does not match the configured repository.' );
		}

		$expected_asset_name = self::PLUGIN_SLUG . '-' . $version . '.zip';
		$expected_asset_url  = 'https://github.com/Catalina-Dev/Qvapay/releases/download/' .
			rawurlencode( $tag_name ) . '/' . rawurlencode( $expected_asset_name );
		foreach ( $release_data['assets'] as $asset ) {
			if (
				! is_array( $asset ) ||
				! isset( $asset['name'], $asset['state'], $asset['size'], $asset['browser_download_url'] ) ||
				$expected_asset_name !== $asset['name']
			) {
				continue;
			}

			if (
				'uploaded' !== $asset['state'] ||
				! is_numeric( $asset['size'] ) ||
				(int) $asset['size'] < 1 ||
				$expected_asset_url !== $asset['browser_download_url']
			) {
				return new WP_Error( 'qvapay_github_invalid_asset', 'GitHub release installer asset is invalid.' );
			}

			return array(
				'version' => $version,
				'url'     => $expected_release_url,
				'package' => $expected_asset_url,
			);
		}

		return new WP_Error( 'qvapay_github_missing_asset', 'GitHub release does not contain the expected installer ZIP.' );
	}

	private static function is_valid_cached_release( $release ) {
		return isset( $release['version'], $release['url'], $release['package'] ) &&
			is_string( $release['version'] ) &&
			self::is_semver( $release['version'] ) &&
			'https://github.com/Catalina-Dev/Qvapay/releases/tag/v' . $release['version'] === $release['url'] &&
			'https://github.com/Catalina-Dev/Qvapay/releases/download/v' . $release['version'] . '/' .
				self::PLUGIN_SLUG . '-' . $release['version'] . '.zip' === $release['package'];
	}

	private static function is_semver( $version ) {
		return 1 === preg_match( '/^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$/D', $version );
	}

	private static function report_error( $error_code ) {
		$error_code = sanitize_key( $error_code );
		do_action( 'qvapay_wc_update_check_failed', $error_code );

		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning(
				'GitHub update check failed (' . $error_code . ').',
				array( 'source' => 'qvapay-updater' )
			);
			return;
		}

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'QvaPay GitHub update check failed (' . $error_code . ').' );
		}
	}
}
