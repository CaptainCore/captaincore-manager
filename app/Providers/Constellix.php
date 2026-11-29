<?php

namespace CaptainCore\Providers;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Constellix (DNS) as a Settings → Providers entry.
 *
 * Credentials: `api_key` and `secret_key`, from manage.constellix.com,
 * Manage Profile, API Keys. Constellix keys expire, so an optional
 * `expires` (YYYY-MM-DD) is shown on the Settings row as a reminder.
 * Remote\Constellix reads these and falls back to the CONSTELLIX_API_KEY /
 * CONSTELLIX_SECRET_KEY constants while a wp-config still defines them.
 */
class Constellix {

	/**
	 * The row whose keys the fleet uses. Any logged-in user can add a
	 * provider row, and Provider( "slug" ) takes the newest row of that type
	 * whoever owns it, so a customer's "constellix" row would take over every
	 * DNS call. Only a system row (user_id 0) or an administrator's counts.
	 */
	public static function row_id() {
		$rows = \CaptainCore\Providers::where( [ "provider" => "constellix" ] );
		$pick = 0;
		foreach ( $rows as $row ) {
			$owner = (int) $row->user_id;
			if ( $owner === 0 || user_can( $owner, 'manage_options' ) ) {
				$pick = max( $pick, (int) $row->provider_id );
			}
		}
		return $pick;
	}

	public static function credentials( $record = "", $provider_id = "constellix" ) {
		if ( $provider_id === "constellix" ) {
			$provider_id = self::row_id();
			if ( ! $provider_id ) {
				return $record == "" ? null : "";
			}
		}
		$credentials = ( new \CaptainCore\Provider( $provider_id ) )->credentials();
		if ( $record == "" ) {
			return $credentials;
		}
		foreach ( (array) $credentials as $credential ) {
			if ( isset( $credential->name ) && $credential->name == $record ) {
				return trim( (string) $credential->value );
			}
		}
		return "";
	}

	/**
	 * Settings → Providers → Verify: one signed request with this row's keys.
	 *
	 * @return true|\WP_Error
	 */
	public static function verify( $provider_id = "constellix" ) {
		$key    = self::credentials( "api_key", $provider_id );
		$secret = self::credentials( "secret_key", $provider_id );
		if ( $key === "" || $secret === "" ) {
			return new \WP_Error( 'constellix_missing_keys', 'Add the api_key and secret_key credentials first.', [ 'status' => 400 ] );
		}
		return \CaptainCore\Remote\Constellix::check( $key, $secret );
	}

}
