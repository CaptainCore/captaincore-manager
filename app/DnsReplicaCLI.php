<?php

namespace CaptainCore;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Copy DNS zones from Constellix to Route 53.
 *
 * ## EXAMPLES
 *
 *     wp captaincore dns-replica limits
 *     wp captaincore dns-replica delegation-set --create
 *     wp captaincore dns-replica sync example.com --dry-run
 *     wp captaincore dns-replica sync --all --snapshot=/path/constellix.jsonl
 *     wp captaincore dns-replica status
 */
class DnsReplicaCLI {

	/**
	 * Copy one zone, several, or every Constellix zone to Route 53.
	 *
	 * Idempotent: a zone already in sync sends no changes. Creates missing
	 * hosted zones inside the white-label delegation set.
	 *
	 * ## OPTIONS
	 *
	 * [<domain>...]
	 * : Zone names.
	 *
	 * [--all]
	 * : Every zone in the Constellix account (or in the snapshot).
	 *
	 * [--snapshot=<file>]
	 * : Read records from a JSONL crawl (one zone per line: id, name, records) instead of the Constellix API.
	 *
	 * [--dry-run]
	 * : Show the changes without creating zones or writing records.
	 *
	 * [--limit=<n>]
	 * : Stop after this many zones.
	 *
	 * [--skip-synced]
	 * : Skip zones whose replica row is already synced.
	 *
	 * [--pause=<seconds>]
	 * : Pause between zones when reading from Constellix (default 2, to stay under its rate limit).
	 *
	 * [--verbose]
	 * : Print every change and skipped record.
	 *
	 * [--format=<format>]
	 * : table (default) or json.
	 *
	 * @when after_wp_load
	 */
	public function sync( $args, $assoc ) {
		$dry_run  = ! empty( $assoc['dry-run'] );
		$verbose  = ! empty( $assoc['verbose'] );
		$limit    = (int) ( $assoc['limit'] ?? 0 );
		$pause    = (float) ( $assoc['pause'] ?? 2 );
		$snapshot = $assoc['snapshot'] ?? '';
		$format   = $assoc['format'] ?? 'table';

		if ( ! $dry_run && ! Remote\Route53::configured() ) {
			\WP_CLI::error( Remote\Route53::MISSING_KEYS );
		}

		// The work list: [ name, source_id, records|null ].
		$work = [];
		if ( $snapshot ) {
			$fh = @fopen( $snapshot, 'r' );
			if ( ! $fh ) {
				\WP_CLI::error( "Cannot read $snapshot" );
			}
			$want = array_flip( array_map( 'strtolower', $args ) );
			while ( ( $line = fgets( $fh ) ) !== false ) {
				$zone = json_decode( $line );
				if ( ! $zone || empty( $zone->name ) ) {
					continue;
				}
				if ( empty( $assoc['all'] ) && ! isset( $want[ strtolower( $zone->name ) ] ) ) {
					continue;
				}
				if ( isset( $zone->ok ) && ! $zone->ok ) {
					\WP_CLI::warning( "{$zone->name}: snapshot read failed, skipped." );
					continue;
				}
				$work[] = [ $zone->name, (string) $zone->id, $zone->records ];
			}
			fclose( $fh );
		} elseif ( ! empty( $assoc['all'] ) ) {
			delete_transient( 'constellix_all_domains' );
			foreach ( (array) Remote\Constellix::all( 'domains' ) as $zone ) {
				$work[] = [ $zone->name, (string) $zone->id, null ];
			}
			if ( ! $work ) {
				\WP_CLI::error( 'Constellix returned no zones.' );
			}
		} else {
			if ( empty( $args ) ) {
				\WP_CLI::error( 'Name a domain or pass --all.' );
			}
			foreach ( $args as $name ) {
				$domain = ( new Domains )->where( [ 'name' => strtolower( $name ) ] );
				$work[] = [ $name, $domain ? (string) $domain[0]->remote_id : '', null ];
			}
		}

		$rows   = [];
		$done   = 0;
		$totals = [ 'synced' => 0, 'dry-run' => 0, 'error' => 0, 'pending' => 0, 'changes' => 0, 'skipped' => 0, 'anames' => 0 ];
		foreach ( $work as [ $name, $source_id, $records ] ) {
			if ( $limit && $done >= $limit ) {
				break;
			}
			if ( ! empty( $assoc['skip-synced'] ) ) {
				$row = DnsReplicas::for_zone( $name );
				if ( $row && $row->status === 'synced' ) {
					continue;
				}
			}
			$report = DnsReplica::sync( $name, $records, [ 'dry_run' => $dry_run, 'source_remote_id' => $source_id ] );
			$done++;
			$totals[ $report['status'] ] = ( $totals[ $report['status'] ] ?? 0 ) + 1;
			$totals['changes'] += count( $report['changes'] );
			$totals['skipped'] += count( $report['skipped'] );
			$totals['anames']  += count( $report['anames'] );

			$actions = array_count_values( array_column( $report['changes'], 'Action' ) );
			$rows[]  = [
				'zone'    => $report['zone'],
				'status'  => $report['status'],
				'zone_id' => $report['zone_id'],
				'sets'    => $report['sets'] ?? '',
				'changes' => $actions ? implode( ' ', array_map( function ( $k, $v ) { return "$k:$v"; }, array_keys( $actions ), $actions ) ) : '-',
				'skipped' => count( $report['skipped'] ),
				'note'    => $report['error'] ?: implode( '; ', array_column( $report['skipped'], 'reason' ) ),
			];
			if ( $format === 'table' && count( $work ) > 1 ) {
				\WP_CLI::log( sprintf( '[%d/%d] %s %s %s', $done, count( $work ), $report['zone'], $report['status'], $report['error'] ) );
			}
			if ( $verbose ) {
				foreach ( $report['changes'] as $c ) {
					\WP_CLI::log( sprintf( '    %-6s %s %s %d %s', $c['Action'], $c['Name'], $c['Type'], $c['TTL'], implode( ' | ', $c['Values'] ) ) );
				}
				foreach ( $report['skipped'] as $s ) {
					\WP_CLI::log( '    SKIP   ' . $s['record'] . ': ' . $s['reason'] . ( ! empty( $s['url'] ) ? ' → ' . $s['url'] : '' ) );
				}
				foreach ( $report['anames'] as $a ) {
					\WP_CLI::log( '    ANAME  ' . $a['name'] . ' → ' . implode( ', ', $a['targets'] ) . " (flattened, ttl {$a['ttl']})" );
				}
			}
			if ( $records === null && count( $work ) > 1 && $pause > 0 ) {
				usleep( (int) ( $pause * 1000000 ) );
			}
		}

		if ( $format === 'json' ) {
			\WP_CLI::log( wp_json_encode( [ 'zones' => $rows, 'totals' => $totals ], JSON_PRETTY_PRINT ) );
			return;
		}
		if ( count( $rows ) <= 50 ) {
			\WP_CLI\Utils\format_items( 'table', $rows, [ 'zone', 'status', 'zone_id', 'sets', 'changes', 'skipped', 'note' ] );
		}
		\WP_CLI::log( sprintf( 'Zones: %d · synced %d · dry-run %d · errors %d · changes %d · skipped records %d · ANAMEs flattened %d',
			$done, $totals['synced'], $totals['dry-run'], $totals['error'], $totals['changes'], $totals['skipped'], $totals['anames'] ) );
	}

	/**
	 * Replica progress: zones per status, and every skipped record or error.
	 *
	 * ## OPTIONS
	 *
	 * [--skipped]
	 * : List each skipped record (HTTP redirects, disabled, etc.).
	 *
	 * [--errors]
	 * : List zones in error.
	 *
	 * @when after_wp_load
	 */
	public function status( $args, $assoc ) {
		$counts = DnsReplicas::counts();
		if ( ! $counts ) {
			\WP_CLI::log( 'No zones replicated yet.' );
			return;
		}
		\WP_CLI\Utils\format_items( 'table', array_map( function ( $r ) { return (array) $r; }, $counts ), [ 'status', 'total' ] );
		if ( ! empty( $assoc['errors'] ) ) {
			foreach ( DnsReplicas::by_provider( 'route53', 'error' ) as $row ) {
				\WP_CLI::log( "{$row->name}: {$row->last_error}" );
			}
		}
		if ( ! empty( $assoc['skipped'] ) ) {
			foreach ( DnsReplicas::by_provider() as $row ) {
				foreach ( (array) json_decode( (string) $row->skipped, true ) as $s ) {
					\WP_CLI::log( "{$row->name}  {$s['record']}: {$s['reason']}" . ( ! empty( $s['url'] ) ? " → {$s['url']}" : '' ) );
				}
			}
		}
	}

	/**
	 * Show or create the reusable delegation set (the four Route 53 name
	 * servers that ns1-4 of the white-label domain will point at).
	 *
	 * ## OPTIONS
	 *
	 * [--create]
	 * : Create a new reusable delegation set and save its id on the route53 provider row.
	 *
	 * @subcommand delegation-set
	 * @when after_wp_load
	 */
	public function delegation_set( $args, $assoc ) {
		if ( ! Remote\Route53::configured() ) {
			\WP_CLI::error( Remote\Route53::MISSING_KEYS );
		}
		$id = DnsReplica::delegation_set_id();
		if ( ! empty( $assoc['create'] ) ) {
			if ( $id !== '' ) {
				\WP_CLI::error( "The route53 row already names delegation set $id. Remove that credential first to make another." );
			}
			$created = Remote\Route53::create_delegation_set( 'captaincore-' . gmdate( 'YmdHis' ) );
			if ( Remote\Route53::is_error( $created ) ) {
				\WP_CLI::error( Remote\Route53::error_text( $created ) );
			}
			$id = Remote\Route53::strip_id( (string) $created->DelegationSet->Id );
			$provider_id = Providers\Route53::row_id();
			$creds       = (array) Providers\Route53::credentials();
			$creds[]     = (object) [ 'name' => 'delegation_set_id', 'value' => $id ];
			( new Providers )->update( [ 'credentials' => wp_json_encode( array_values( $creds ) ) ], [ 'provider_id' => $provider_id ] );
			\WP_CLI::success( "Created delegation set $id and saved it on provider row $provider_id." );
		}
		if ( $id === '' ) {
			\WP_CLI::log( 'No delegation_set_id on the route53 provider row. Existing sets in the account:' );
			$list = Remote\Route53::list_delegation_sets();
			if ( Remote\Route53::is_error( $list ) ) {
				\WP_CLI::error( Remote\Route53::error_text( $list ) );
			}
			foreach ( $list->DelegationSets->DelegationSet ?? [] as $set ) {
				\WP_CLI::log( '  ' . Remote\Route53::strip_id( (string) $set->Id ) . ': ' . implode( ', ', array_map( 'strval', iterator_to_array( $set->NameServers->NameServer, false ) ) ) );
			}
			return;
		}
		$set = Remote\Route53::get_delegation_set( $id );
		if ( Remote\Route53::is_error( $set ) ) {
			\WP_CLI::error( Remote\Route53::error_text( $set ) );
		}
		$rows  = [];
		$white = DnsReplica::nameservers();
		$i     = 0;
		foreach ( $set->DelegationSet->NameServers->NameServer as $ns ) {
			$ns     = rtrim( (string) $ns, '.' );
			$rows[] = [
				'white_label' => $white[ $i ] ?? '',
				'route53'     => $ns,
				'ipv4'        => implode( ' ', DnsReplica::resolve( $ns, 'A' ) ),
				'ipv6'        => implode( ' ', DnsReplica::resolve( $ns, 'AAAA' ) ),
			];
			$i++;
		}
		\WP_CLI::log( "Delegation set $id" );
		\WP_CLI\Utils\format_items( 'table', $rows, [ 'white_label', 'route53', 'ipv4', 'ipv6' ] );
		$limit = Remote\Route53::delegation_set_limit( $id );
		if ( ! Remote\Route53::is_error( $limit ) ) {
			\WP_CLI::log( "Zones allowed in this set: $limit" );
		}
	}

	/**
	 * Route 53 quotas that a fleet-size replica runs into.
	 *
	 * @when after_wp_load
	 */
	public function limits( $args, $assoc ) {
		if ( ! Remote\Route53::configured() ) {
			\WP_CLI::error( Remote\Route53::MISSING_KEYS );
		}
		$account = Remote\Route53::account_zone_limit();
		if ( Remote\Route53::is_error( $account ) ) {
			\WP_CLI::error( Remote\Route53::error_text( $account ) );
		}
		\WP_CLI::log( "Hosted zones: {$account[1]} of {$account[0]} allowed" );
		$id = DnsReplica::delegation_set_id();
		if ( $id !== '' ) {
			$limit = Remote\Route53::delegation_set_limit( $id );
			\WP_CLI::log( "Zones per delegation set $id: " . ( Remote\Route53::is_error( $limit ) ? Remote\Route53::error_text( $limit ) : $limit ) );
		}
		\WP_CLI::log( 'The fleet needs about 3,400 of each; raise both in Service Quotas (us-east-1) before a full sync.' );
	}

	/**
	 * Re-resolve every flattened ANAME and rewrite the A/AAAA records whose answer moved.
	 *
	 * Runs on its own every five minutes (captaincore_dns_tick).
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Report without writing.
	 *
	 * [--verify]
	 * : Compare with Route 53 itself, not the last written values.
	 *
	 * [--list]
	 * : List the flattened ANAMEs and their state.
	 *
	 * @subcommand refresh-anames
	 * @when after_wp_load
	 */
	public function refresh_anames( $args, $assoc ) {
		if ( ! empty( $assoc['list'] ) ) {
			$rows = array_map( function ( $r ) {
				return [
					'name'     => rtrim( $r->name, '.' ),
					'follows'  => implode( ', ', (array) json_decode( (string) $r->targets, true ) ),
					'serving'  => implode( ' ', array_merge( (array) json_decode( (string) $r->a_values, true ), (array) json_decode( (string) $r->aaaa_values, true ) ) ),
					'status'   => $r->status . ( $r->failures ? " ({$r->failures} misses)" : '' ),
					'checked'  => $r->checked_at,
					'changed'  => $r->changed_at,
				];
			}, DnsAliases::all_rows() );
			\WP_CLI\Utils\format_items( 'table', $rows, [ 'name', 'follows', 'serving', 'status', 'checked', 'changed' ] );
			return;
		}
		$out = DnsReplica::refresh_aliases( ! empty( $assoc['dry-run'] ), [ 'verify' => ! empty( $assoc['verify'] ) ] );
		if ( ! $out ) {
			\WP_CLI::success( 'Every flattened ANAME is current.' );
			return;
		}
		foreach ( $out as $zone => $result ) {
			\WP_CLI::log( "$zone: $result" );
		}
	}

	/**
	 * Sync the zones queued by Constellix writes.
	 *
	 * A write to a replicated zone at Constellix queues it; the five-minute
	 * job syncs it once its edits settle. Turn following off with
	 * `wp site option update captaincore_dns_replica_follow 0`.
	 *
	 * ## OPTIONS
	 *
	 * [--now]
	 * : Sync every queued zone, settled or not. Without it, only list the queue.
	 *
	 * @when after_wp_load
	 */
	public function queue( $args, $assoc ) {
		if ( empty( $assoc['now'] ) ) {
			$queue = (array) get_site_option( DnsReplica::QUEUE_OPTION, [] );
			\WP_CLI::log( 'Following Constellix: ' . ( DnsReplica::following() ? 'on' : 'off' ) );
			foreach ( $queue as $zone => $at ) {
				\WP_CLI::log( "$zone\tqueued " . human_time_diff( (int) $at ) . ' ago' );
			}
			\WP_CLI::log( count( $queue ) . ' queued.' );
			return;
		}
		foreach ( DnsReplica::run_queue( 0 ) as $zone => $result ) {
			\WP_CLI::log( "$zone: $result" );
		}
	}

	/**
	 * Delete a zone's Route 53 replica: its records, the hosted zone, and the replica row.
	 *
	 * ## OPTIONS
	 *
	 * <domain>
	 * : Zone name.
	 *
	 * [--yes]
	 * : Skip the confirmation.
	 *
	 * @when after_wp_load
	 */
	public function delete( $args, $assoc ) {
		\WP_CLI::confirm( "Delete the Route 53 zone for {$args[0]}?", $assoc );
		$result = DnsReplica::delete_replica( $args[0] );
		if ( $result !== true ) {
			\WP_CLI::error( $result );
		}
		\WP_CLI::success( "Deleted the Route 53 replica of {$args[0]}." );
	}

}
