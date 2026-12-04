<?php

namespace CaptainCore\Providers;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Amazon Route 53 (DNS) as a Settings → Providers entry.
 *
 * Credentials: `access_key_id` and `secret_access_key` of an IAM user whose
 * policy allows route53:* (the replica creates zones and delegation sets),
 * plus `delegation_set_id`: the reusable delegation set every zone is
 * created in, so the whole fleet answers on the same four Route 53 name
 * servers that ns1-4 of the white-label domain point at. Set it once with
 * `wp captaincore dns-replica delegation-set --create`.
 */
class Route53 {

	/**
	 * Same ownership rule as Providers\Constellix: only a system row
	 * (user_id 0) or an administrator's row may drive fleet DNS.
	 */
	public static function row_id() {
		$rows = \CaptainCore\Providers::where( [ "provider" => "route53" ] );
		$pick = 0;
		foreach ( $rows as $row ) {
			$owner = (int) $row->user_id;
			if ( $owner === 0 || user_can( $owner, 'manage_options' ) ) {
				$pick = max( $pick, (int) $row->provider_id );
			}
		}
		return $pick;
	}

	public static function credentials( $record = "", $provider_id = "route53" ) {
		if ( $provider_id === "route53" ) {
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
	 * Settings → Providers → Verify: one signed read with this row's keys.
	 *
	 * @return true|\WP_Error
	 */
	public static function verify( $provider_id = "route53" ) {
		$key    = self::credentials( "access_key_id", $provider_id );
		$secret = self::credentials( "secret_access_key", $provider_id );
		if ( $key === "" || $secret === "" ) {
			return new \WP_Error( 'route53_missing_keys', 'Add the access_key_id and secret_access_key credentials first.', [ 'status' => 400 ] );
		}
		return \CaptainCore\Remote\Route53::check( $key, $secret );
	}

}
