<?php

namespace CaptainCore;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One row per DNS zone copied to a second DNS provider (Route 53 today).
 *
 * Keyed by provider + zone name rather than by domain, because the source
 * provider holds zones the domains table does not know (domain_id is 0 for
 * those). `source_remote_id` is the zone's id at the source (Constellix),
 * `remote_zone_id` its id at the replica. `anames` keeps the apex-alias
 * targets that were flattened to A/AAAA so a refresh can re-resolve them, and
 * `skipped` the records the replica cannot hold (HTTP redirects, disabled
 * values, traffic-steering modes) so nothing is lost silently.
 */
class DnsReplicas extends DB {

	static $primary_key = 'dns_replica_id';

	public static function for_zone( $name, $provider = 'route53' ) {
		global $wpdb;
		$table = $wpdb->base_prefix . 'captaincore_dns_replicas';
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE provider = %s AND name = %s", $provider, strtolower( $name ) ) );
	}

	public static function counts( $provider = 'route53' ) {
		global $wpdb;
		$table = $wpdb->base_prefix . 'captaincore_dns_replicas';
		return $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) total FROM $table WHERE provider = %s GROUP BY status", $provider ) );
	}

	public static function by_provider( $provider = 'route53', $status = '' ) {
		global $wpdb;
		$table = $wpdb->base_prefix . 'captaincore_dns_replicas';
		if ( $status !== '' ) {
			return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE provider = %s AND status = %s ORDER BY name", $provider, $status ) );
		}
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE provider = %s ORDER BY name", $provider ) );
	}

}
