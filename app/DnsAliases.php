<?php

namespace CaptainCore;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hostnames CaptainCore keeps flattened to A/AAAA records on the DNS replica.
 *
 * Route 53 aliases only reach AWS resources, so an ANAME (an apex that
 * follows another hostname, such as site.hosting.kinsta.cloud) is served as
 * plain A/AAAA records that DnsReplica::refresh_aliases() re-resolves every
 * five minutes. `name` is the record's FQDN with the trailing dot, `targets`
 * a JSON list of hostnames, `a_values` / `aaaa_values` what was last
 * written. `verified_at` is when the values were last compared with Route 53
 * itself (daily), `failures` the consecutive runs no target resolved.
 */
class DnsAliases extends DB {

	static $primary_key = 'dns_alias_id';

	public static function table() {
		global $wpdb;
		return $wpdb->base_prefix . 'captaincore_dns_aliases';
	}

	public static function for_zone( $zone, $provider = 'route53' ) {
		global $wpdb;
		$table = self::table();
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE provider = %s AND zone = %s ORDER BY name", $provider, strtolower( $zone ) ) );
	}

	public static function all_rows( $provider = 'route53' ) {
		global $wpdb;
		$table = self::table();
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE provider = %s ORDER BY zone, name", $provider ) );
	}

	/**
	 * Makes the zone's rows match a sync's ANAME list: new names are added,
	 * changed targets or TTLs updated (and re-verified), names gone removed.
	 *
	 * @param string $zone
	 * @param array  $anames [ [ name, targets[], ttl, a?, aaaa? ] ]
	 */
	public static function reconcile( $zone, $anames, $provider = 'route53' ) {
		global $wpdb;
		$zone  = strtolower( $zone );
		$now   = current_time( 'mysql' );
		$have  = [];
		foreach ( self::for_zone( $zone, $provider ) as $row ) {
			$have[ $row->name ] = $row;
		}
		$keep = [];
		foreach ( (array) $anames as $aname ) {
			$name = strtolower( (string) ( $aname['name'] ?? '' ) );
			if ( $name === '' || empty( $aname['targets'] ) ) {
				continue;
			}
			$keep[ $name ] = true;
			$targets       = wp_json_encode( array_values( $aname['targets'] ) );
			$ttl           = (int) ( $aname['ttl'] ?? DnsReplica::ANAME_TTL );
			$data          = [ 'targets' => $targets, 'ttl' => $ttl, 'updated_at' => $now ];
			// The sync just wrote these values to Route 53.
			if ( isset( $aname['a'] ) || isset( $aname['aaaa'] ) ) {
				$data['a_values']    = wp_json_encode( array_values( (array) ( $aname['a'] ?? [] ) ) );
				$data['aaaa_values'] = wp_json_encode( array_values( (array) ( $aname['aaaa'] ?? [] ) ) );
				$data['checked_at']  = $now;
				$data['verified_at'] = $now;
			}
			if ( isset( $have[ $name ] ) ) {
				if ( $have[ $name ]->targets !== $targets || (int) $have[ $name ]->ttl !== $ttl ) {
					$data['verified_at'] = null;
				}
				self::update( $data, [ 'dns_alias_id' => $have[ $name ]->dns_alias_id ] );
				continue;
			}
			self::insert( $data + [ 'provider' => $provider, 'zone' => $zone, 'name' => $name, 'status' => 'ok', 'created_at' => $now ] );
		}
		foreach ( $have as $name => $row ) {
			if ( ! isset( $keep[ $name ] ) ) {
				$wpdb->delete( self::table(), [ 'dns_alias_id' => $row->dns_alias_id ] );
			}
		}
	}

	public static function remove_zone( $zone, $provider = 'route53' ) {
		global $wpdb;
		$wpdb->delete( self::table(), [ 'provider' => $provider, 'zone' => strtolower( $zone ) ] );
	}

}
