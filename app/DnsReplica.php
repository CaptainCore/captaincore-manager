<?php

namespace CaptainCore;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Copies DNS zones from Constellix (the live provider) to Route 53 (the
 * replica), so the white-label name servers can later be pointed at Route 53
 * with both providers answering identically.
 *
 * The replica is one-way and idempotent: translate() turns a Constellix
 * record list into Route 53 record sets, sync() diffs those against what the
 * Route 53 zone holds and sends only the difference. Running it twice changes
 * nothing; running it after a Constellix edit carries that edit over.
 *
 * What does not carry over as-is:
 * - ANAME: Route 53 aliases only reach AWS resources. Below the apex, the
 *   only record at its name becomes a CNAME; otherwise the target is resolved
 *   here and written as A/AAAA, kept in step by refresh_aliases() (DnsAliases).
 * - HTTP (Constellix URL redirect): no DNS equivalent anywhere; kept in
 *   `skipped` until a redirect host takes them over.
 * - Disabled records or values, and non-standard modes (failover, pools):
 *   skipped and listed.
 * - The zone's own apex NS: replaced by the white-label name servers.
 */
class DnsReplica {

	const ANAME_TTL = 300;

	/* ------------------------------------------------------------------
	 * Settings
	 * ------------------------------------------------------------------ */

	/**
	 * The white-label name servers (no trailing dot), from the route53 row's
	 * `nameservers` credential (comma separated), else ns1-4 of the domain in
	 * CAPTAINCORE_CONSTELLIX_SOA_NAME.
	 */
	public static function nameservers() {
		$list = Providers\Route53::credentials( 'nameservers' );
		if ( $list ) {
			return array_values( array_filter( array_map( function ( $n ) {
				return rtrim( strtolower( trim( $n ) ), '.' );
			}, explode( ',', $list ) ) ) );
		}
		$soa    = defined( 'CAPTAINCORE_CONSTELLIX_SOA_NAME' ) ? CAPTAINCORE_CONSTELLIX_SOA_NAME : 'ns1.anchor.host';
		$domain = preg_replace( '~^[^.]+\.~', '', rtrim( $soa, '.' ) );
		return [ "ns1.$domain", "ns2.$domain", "ns3.$domain", "ns4.$domain" ];
	}

	public static function delegation_set_id() {
		return Remote\Route53::strip_id( (string) Providers\Route53::credentials( 'delegation_set_id' ) );
	}

	/* ------------------------------------------------------------------
	 * Translation
	 * ------------------------------------------------------------------ */

	public static function fqdn( $name, $zone ) {
		$zone = rtrim( strtolower( $zone ), '.' );
		$name = strtolower( trim( (string) $name ) );
		$name = rtrim( $name, '.' );
		if ( $name === '' || $name === '@' ) {
			return "$zone.";
		}
		// Constellix names are always relative, even one that already ends in
		// the zone: "m.example.com" in example.com is served as
		// m.example.com.example.com (checked against ns1 on 2026-12-03). The
		// replica copies what is served, mistakes included.
		return "$name.$zone.";
	}

	/**
	 * A target as the zone file means it: dotted is absolute, '@' or empty is
	 * the apex, anything else is relative to the zone (BIND semantics).
	 */
	public static function qualify( $target, $zone ) {
		$target = trim( (string) $target );
		if ( $target === '' || $target === '@' ) {
			return rtrim( strtolower( $zone ), '.' ) . '.';
		}
		if ( str_ends_with( $target, '.' ) ) {
			return $target;
		}
		return $target . '.' . rtrim( strtolower( $zone ), '.' ) . '.';
	}

	/**
	 * A TXT value as Route 53 wants it: one or more quoted strings of at most
	 * 255 characters. Constellix hands back the quoted form ("v=spf1 …"),
	 * sometimes several strings; an unquoted value is one string.
	 */
	public static function txt_value( $value ) {
		$value = trim( (string) $value );
		$parts = [];
		if ( $value !== '' && $value[0] === '"' && preg_match_all( '~"((?:[^"\\\\]|\\\\.)*)"~s', $value, $m ) ) {
			foreach ( $m[1] as $quoted ) {
				$parts[] = preg_replace( '~\\\\(["\\\\])~', '$1', $quoted );
			}
		} else {
			$parts[] = $value;
		}
		$text   = implode( '', $parts );
		$chunks = $text === '' ? [ '' ] : str_split( $text, 255 );
		// Keep the original split when every part already fits: a DKIM key
		// split by its author is served the same way.
		if ( count( $parts ) > 1 && max( array_map( 'strlen', $parts ) ) <= 255 ) {
			$chunks = $parts;
		}
		return implode( ' ', array_map( function ( $c ) {
			return '"' . addcslashes( $c, '"\\' ) . '"';
		}, $chunks ) );
	}

	private static function normalize_value( $type, $value ) {
		if ( $type === 'A' || $type === 'AAAA' ) {
			$packed = @inet_pton( trim( $value ) );
			return $packed === false ? trim( $value ) : inet_ntop( $packed );
		}
		if ( in_array( $type, [ 'CNAME', 'NS', 'PTR', 'MX', 'SRV' ], true ) ) {
			return strtolower( trim( $value ) );
		}
		return trim( $value );
	}

	/**
	 * @param string $zone     Zone name.
	 * @param array  $records  Constellix v4 record objects (decoded JSON).
	 * @param array  $options  'resolve' => callable( host, type ) → string[] for ANAME flattening.
	 * @return array [ 'sets' => [ key => set ], 'anames' => [], 'skipped' => [] ]
	 */
	public static function translate( $zone, $records, $options = [] ) {
		$zone    = rtrim( strtolower( $zone ), '.' );
		$resolve = $options['resolve'] ?? [ self::class, 'resolve' ];
		$sets    = [];
		$anames  = [];
		$pending = [];
		$skipped = [];

		$add = function ( $name, $type, $ttl, $values ) use ( &$sets ) {
			if ( empty( $values ) ) {
				return;
			}
			$key = "$name|$type";
			if ( isset( $sets[ $key ] ) ) {
				$sets[ $key ]['Values'] = array_values( array_unique( array_merge( $sets[ $key ]['Values'], $values ) ) );
				$sets[ $key ]['TTL']    = min( $sets[ $key ]['TTL'], $ttl );
				return;
			}
			$sets[ $key ] = [ 'Name' => $name, 'Type' => $type, 'TTL' => $ttl, 'Values' => array_values( array_unique( $values ) ) ];
		};

		foreach ( $records as $record ) {
			$record = (object) $record;
			$type   = strtoupper( (string) $record->type );
			$name   = self::fqdn( $record->name ?? '', $zone );
			$ttl    = max( 0, (int) ( $record->ttl ?? 3600 ) );
			$label  = ( $record->name === '' ? '@' : $record->name ) . " $type";

			if ( isset( $record->enabled ) && ! $record->enabled ) {
				$skipped[] = [ 'record' => $label, 'reason' => 'disabled at Constellix' ];
				continue;
			}
			if ( ! empty( $record->mode ) && $record->mode !== 'standard' ) {
				$skipped[] = [ 'record' => $label, 'reason' => "Constellix mode {$record->mode}" ];
				continue;
			}
			if ( $type === 'HTTP' ) {
				$v         = (object) $record->value;
				$skipped[] = [ 'record' => $label, 'reason' => 'HTTP redirect', 'url' => $v->url ?? '', 'redirect' => $v->redirectType ?? '' ];
				continue;
			}

			$values = [];
			$items  = is_array( $record->value ) ? $record->value : [ $record->value ];
			$live   = [];
			foreach ( $items as $item ) {
				$item = (object) $item;
				if ( isset( $item->enabled ) && ! $item->enabled ) {
					continue;
				}
				$live[] = $item;
			}

			switch ( $type ) {
				case 'A':
				case 'AAAA':
					foreach ( $live as $item ) {
						$values[] = self::normalize_value( $type, $item->value );
					}
					$add( $name, $type, $ttl, $values );
					break;

				case 'CNAME':
					if ( $name === "$zone." ) {
						$skipped[] = [ 'record' => $label, 'reason' => 'CNAME at the zone apex' ];
						break;
					}
					if ( count( $live ) > 1 ) {
						$skipped[] = [ 'record' => $label, 'reason' => 'CNAME with ' . count( $live ) . ' values, kept the first' ];
					}
					if ( $live ) {
						$add( $name, 'CNAME', $ttl, [ strtolower( self::qualify( $live[0]->value, $zone ) ) ] );
					}
					break;

				case 'ANAME':
					// Resolved after the loop, once every other record at the name is known.
					$targets = [];
					foreach ( $live as $item ) {
						$targets[] = rtrim( strtolower( self::qualify( $item->value, $zone ) ), '.' );
					}
					if ( $targets ) {
						$pending[] = [ 'name' => $name, 'targets' => $targets, 'ttl' => $ttl, 'label' => $label ];
					}
					break;

				case 'MX':
					foreach ( $live as $item ) {
						$values[] = (int) $item->priority . ' ' . strtolower( self::qualify( $item->server, $zone ) );
					}
					$add( $name, 'MX', $ttl, $values );
					break;

				case 'SRV':
					foreach ( $live as $item ) {
						$values[] = (int) $item->priority . ' ' . (int) $item->weight . ' ' . (int) $item->port . ' ' . strtolower( self::qualify( $item->host, $zone ) );
					}
					$add( $name, 'SRV', $ttl, $values );
					break;

				case 'TXT':
				case 'SPF':
					foreach ( $live as $item ) {
						$values[] = self::txt_value( $item->value );
					}
					$add( $name, $type, $ttl, $values );
					break;

				case 'NS':
					if ( $name === "$zone." ) {
						$hosts     = array_map( function ( $i ) { return rtrim( $i->host ?? $i->value ?? '', '.' ); }, $live );
						$skipped[] = [ 'record' => $label, 'reason' => 'apex NS replaced by the white-label name servers (zone listed ' . implode( ', ', $hosts ) . ')' ];
						break;
					}
					foreach ( $live as $item ) {
						$values[] = strtolower( self::qualify( $item->host ?? $item->value, $zone ) );
					}
					$add( $name, 'NS', $ttl, $values );
					break;

				case 'PTR':
					foreach ( $live as $item ) {
						$values[] = strtolower( self::qualify( $item->value, $zone ) );
					}
					$add( $name, 'PTR', $ttl, $values );
					break;

				case 'CAA':
					foreach ( $live as $item ) {
						$tag   = $item->tag ?? '';
						$data  = $item->data ?? ( $item->value ?? '' );
						$flag  = (int) ( $item->flag ?? 0 );
						if ( $tag === '' ) {
							continue;
						}
						$values[] = $flag . ' ' . strtolower( $tag ) . ' "' . addcslashes( trim( (string) $data, '"' ), '"\\' ) . '"';
					}
					if ( ! $values ) {
						$skipped[] = [ 'record' => $label, 'reason' => 'CAA value not understood: ' . substr( wp_json_encode( $record->value ), 0, 200 ) ];
						break;
					}
					$add( $name, 'CAA', $ttl, $values );
					break;

				default:
					$skipped[] = [ 'record' => $label, 'reason' => "type $type not replicated", 'value' => substr( wp_json_encode( $record->value ), 0, 200 ) ];
			}
		}

		// ANAME. Below the apex a CNAME does the same job natively, when it is
		// the only record at its name and follows one host. Anything else is
		// flattened to A/AAAA and kept in step by refresh_aliases().
		$aname_names = array_count_values( array_column( $pending, 'name' ) );
		foreach ( $pending as $p ) {
			$name     = $p['name'];
			$crowded  = $aname_names[ $name ] > 1;
			foreach ( $sets as $set ) {
				if ( $set['Name'] === $name ) {
					$crowded = true;
					break;
				}
			}
			if ( $name !== "$zone." && count( $p['targets'] ) === 1 && ! $crowded ) {
				$add( $name, 'CNAME', $p['ttl'], [ $p['targets'][0] . '.' ] );
				continue;
			}
			$a    = [];
			$aaaa = [];
			foreach ( $p['targets'] as $target ) {
				$a    = array_merge( $a, (array) call_user_func( $resolve, $target, 'A' ) );
				$aaaa = array_merge( $aaaa, (array) call_user_func( $resolve, $target, 'AAAA' ) );
			}
			$a        = array_values( array_unique( array_map( function ( $v ) { return self::normalize_value( 'A', $v ); }, $a ) ) );
			$aaaa     = array_values( array_unique( array_map( function ( $v ) { return self::normalize_value( 'AAAA', $v ); }, $aaaa ) ) );
			$flat_ttl = min( $p['ttl'], self::ANAME_TTL );
			$anames[] = [ 'name' => $name, 'targets' => $p['targets'], 'ttl' => $flat_ttl, 'a' => $a, 'aaaa' => $aaaa ];
			if ( ! $a && ! $aaaa ) {
				$skipped[] = [ 'record' => $p['label'], 'reason' => 'ANAME target did not resolve: ' . implode( ', ', $p['targets'] ) ];
				continue;
			}
			$add( $name, 'A', $flat_ttl, $a );
			$add( $name, 'AAAA', $flat_ttl, $aaaa );
		}

		// A CNAME cannot share its name with any other type; Route 53 refuses the batch.
		foreach ( $sets as $key => $set ) {
			if ( $set['Type'] !== 'CNAME' ) {
				continue;
			}
			foreach ( $sets as $other ) {
				if ( $other['Name'] === $set['Name'] && $other['Type'] !== 'CNAME' ) {
					$skipped[] = [ 'record' => $set['Name'] . ' CNAME', 'reason' => 'CNAME next to ' . $other['Type'] . ' at the same name' ];
					unset( $sets[ $key ] );
					break;
				}
			}
		}

		// The apex NS and SOA: white-label, matching what Constellix serves.
		$ns              = self::nameservers();
		$sets["$zone.|NS"]  = [ 'Name' => "$zone.", 'Type' => 'NS', 'TTL' => 86400, 'Values' => array_map( function ( $n ) { return "$n."; }, $ns ) ];
		$sets["$zone.|SOA"] = [ 'Name' => "$zone.", 'Type' => 'SOA', 'TTL' => 900, 'Values' => [ $ns[0] . '. hostmaster.' . preg_replace( '~^[^.]+\.~', '', $ns[0] ) . '. 1 43200 3600 1209600 180' ] ];

		ksort( $sets );
		return [ 'sets' => $sets, 'anames' => $anames, 'skipped' => $skipped ];
	}

	/**
	 * Default ANAME resolver: the server's own resolver.
	 *
	 * @return string[]
	 */
	public static function resolve( $host, $type ) {
		$records = @dns_get_record( $host, $type === 'AAAA' ? DNS_AAAA : DNS_A );
		$out     = [];
		foreach ( (array) $records as $r ) {
			if ( $type === 'A' && ! empty( $r['ip'] ) ) {
				$out[] = $r['ip'];
			}
			if ( $type === 'AAAA' && ! empty( $r['ipv6'] ) ) {
				$out[] = $r['ipv6'];
			}
		}
		sort( $out );
		return array_values( array_unique( $out ) );
	}

	/* ------------------------------------------------------------------
	 * Diff
	 * ------------------------------------------------------------------ */

	private static function canonical( $set ) {
		$values = array_map( function ( $v ) use ( $set ) {
			return self::normalize_value( $set['Type'], $v );
		}, $set['Values'] );
		sort( $values );
		return (int) $set['TTL'] . '|' . implode( "\n", $values );
	}

	/**
	 * @param array $desired  translate()['sets']
	 * @param array $existing Remote\Route53::list_rrsets() rows
	 * @return array [ changes[], foreign[] ] foreign = alias / routing-policy sets left alone.
	 */
	public static function diff( $desired, $existing ) {
		$have    = [];
		$foreign = [];
		foreach ( $existing as $set ) {
			if ( ! empty( $set['AliasTarget'] ) || ! empty( $set['SetIdentifier'] ) ) {
				$foreign[] = $set['Name'] . ' ' . $set['Type'];
				continue;
			}
			$have[ strtolower( $set['Name'] ) . '|' . $set['Type'] ] = $set;
		}
		$changes = [];
		// Deletes go first so a name that changes type (A to CNAME) frees up
		// before the create. The apex NS and SOA are always desired, never deleted.
		foreach ( $have as $key => $set ) {
			if ( ! isset( $desired[ $key ] ) && $set['Type'] !== 'SOA' ) {
				$changes[] = [ 'Action' => 'DELETE' ] + $set;
			}
		}
		foreach ( $desired as $key => $set ) {
			if ( ! isset( $have[ $key ] ) ) {
				$changes[] = [ 'Action' => 'CREATE' ] + $set;
			} elseif ( self::canonical( $have[ $key ] ) !== self::canonical( $set ) ) {
				$changes[] = [ 'Action' => 'UPSERT' ] + $set;
			}
		}
		return [ $changes, $foreign ];
	}

	/* ------------------------------------------------------------------
	 * Source records
	 * ------------------------------------------------------------------ */

	/**
	 * Every record of a Constellix zone, paged, with a pause between pages
	 * and a wait on 429 so a fleet run stays inside Constellix's rate limit.
	 *
	 * @return array|object Records or a Constellix failure object.
	 */
	public static function constellix_records( $remote_id ) {
		$records = [];
		$page    = 1;
		do {
			for ( $try = 0; $try < 6; $try++ ) {
				$response = Remote\Constellix::get( "domains/$remote_id/records", [ 'perPage' => 100, 'page' => $page ] );
				if ( is_object( $response ) && ( $response->http_status ?? 0 ) === 429 ) {
					sleep( 20 );
					continue;
				}
				break;
			}
			if ( Remote\Constellix::is_error( $response ) ) {
				return $response;
			}
			$records = array_merge( $records, $response->data ?? [] );
			$total   = (int) ( $response->meta->pagination->total ?? 0 );
			$page++;
		} while ( count( $records ) < $total );
		return $records;
	}

	/* ------------------------------------------------------------------
	 * Sync
	 * ------------------------------------------------------------------ */

	/**
	 * Copies one zone to Route 53.
	 *
	 * @param string     $zone      Zone name.
	 * @param array|null $records   Constellix records; null fetches them live.
	 * @param array      $options   dry_run (bool), source_remote_id, resolve (callable), create (bool, default true).
	 * @return array Report: status, zone_id, changes[], skipped[], anames[], foreign[], error.
	 */
	public static function sync( $zone, $records = null, $options = [] ) {
		$zone      = rtrim( strtolower( trim( $zone ) ), '.' );
		$dry_run   = ! empty( $options['dry_run'] );
		$create    = $options['create'] ?? true;
		$row       = DnsReplicas::for_zone( $zone );
		$domain    = ( new Domains )->where( [ 'name' => $zone ] );
		$domain    = $domain ? $domain[0] : null;
		$source_id = (string) ( $options['source_remote_id'] ?? ( $row->source_remote_id ?? ( $domain->remote_id ?? '' ) ) );
		$report    = [ 'zone' => $zone, 'status' => 'error', 'zone_id' => $row->remote_zone_id ?? '', 'changes' => [], 'skipped' => [], 'anames' => [], 'foreign' => [], 'error' => '' ];

		if ( $records === null ) {
			if ( $source_id === '' ) {
				$report['error'] = 'No Constellix zone id for this domain.';
				return self::record( $row, $zone, $domain, $source_id, $report, $dry_run );
			}
			$records = self::constellix_records( $source_id );
			// Success is an array of records; Constellix::is_error() calls any
			// non-object an error, so test for the array instead.
			if ( ! is_array( $records ) ) {
				$report['error'] = 'Constellix: ' . ( Remote\Constellix::error_text( $records ) ?: 'could not read the zone\'s records.' );
				return self::record( $row, $zone, $domain, $source_id, $report, $dry_run );
			}
		}

		$translated        = self::translate( $zone, $records, $options );
		$report['skipped'] = $translated['skipped'];
		$report['anames']  = $translated['anames'];
		$report['sets']    = count( $translated['sets'] );

		if ( $dry_run && ! Remote\Route53::configured() ) {
			// Nothing to diff against: show the zone as it would be created.
			[ $report['changes'] ] = self::diff( $translated['sets'], [] );
			$report['status']      = 'dry-run';
			return $report;
		}

		// Find or create the hosted zone, inside the white-label delegation set.
		$zone_id = $report['zone_id'];
		if ( $zone_id === '' ) {
			$found = Remote\Route53::find_zone( $zone );
			if ( $found !== null && Remote\Route53::is_error( $found ) ) {
				$report['error'] = 'Route 53: ' . Remote\Route53::error_text( $found );
				return self::record( $row, $zone, $domain, $source_id, $report, $dry_run );
			}
			if ( $found !== null ) {
				$zone_id = Remote\Route53::strip_id( (string) $found->Id );
				$zone_ds = Remote\Route53::zone_delegation_set( $zone_id );
				if ( $zone_ds !== self::delegation_set_id() ) {
					$report['error'] = "Route 53 already has a zone for $zone ($zone_id) outside delegation set " . self::delegation_set_id() . '; delete it or adopt it by hand.';
					return self::record( $row, $zone, $domain, $source_id, $report, $dry_run );
				}
			}
		}
		if ( $zone_id === '' ) {
			if ( $dry_run || ! $create ) {
				[ $report['changes'] ] = self::diff( $translated['sets'], [] );
				$report['status']      = $dry_run ? 'dry-run' : 'pending';
				return $dry_run ? $report : self::record( $row, $zone, $domain, $source_id, $report, $dry_run );
			}
			if ( self::delegation_set_id() === '' ) {
				$report['error'] = 'No delegation_set_id on the route53 provider row: run `wp captaincore dns-replica delegation-set --create` first.';
				return self::record( $row, $zone, $domain, $source_id, $report, $dry_run );
			}
			$created = Remote\Route53::create_zone( $zone, self::delegation_set_id(), 'CaptainCore replica of Constellix zone ' . $source_id );
			if ( Remote\Route53::is_error( $created ) ) {
				$report['error'] = 'Route 53 create: ' . Remote\Route53::error_text( $created );
				return self::record( $row, $zone, $domain, $source_id, $report, $dry_run );
			}
			$zone_id = Remote\Route53::strip_id( (string) $created->HostedZone->Id );
		}
		$report['zone_id'] = $zone_id;

		$existing = Remote\Route53::list_rrsets( $zone_id );
		if ( Remote\Route53::is_error( $existing ) ) {
			$report['error'] = 'Route 53 list: ' . Remote\Route53::error_text( $existing );
			return self::record( $row, $zone, $domain, $source_id, $report, $dry_run );
		}
		[ $changes, $foreign ] = self::diff( $translated['sets'], $existing );
		// An ANAME whose target did not resolve this run keeps what Route 53 serves.
		$unresolved = [];
		foreach ( $translated['anames'] as $a ) {
			if ( empty( $a['a'] ) && empty( $a['aaaa'] ) ) {
				$unresolved[ strtolower( $a['name'] ) ] = true;
			}
		}
		if ( $unresolved ) {
			$changes = array_values( array_filter( $changes, function ( $c ) use ( $unresolved ) {
				return ! ( $c['Action'] === 'DELETE' && in_array( $c['Type'], [ 'A', 'AAAA' ], true ) && isset( $unresolved[ strtolower( $c['Name'] ) ] ) );
			} ) );
		}
		$report['changes']     = $changes;
		$report['foreign']     = $foreign;

		if ( $dry_run ) {
			$report['status'] = 'dry-run';
			return $report;
		}
		if ( $changes ) {
			$applied = Remote\Route53::change_rrsets( $zone_id, $changes, 'CaptainCore sync from Constellix' );
			if ( $applied !== true ) {
				$report['error'] = 'Route 53 change: ' . Remote\Route53::error_text( $applied );
				return self::record( $row, $zone, $domain, $source_id, $report, $dry_run );
			}
		}
		$report['status'] = 'synced';
		$report['hash']   = hash( 'sha256', wp_json_encode( $translated['sets'] ) );
		return self::record( $row, $zone, $domain, $source_id, $report, $dry_run );
	}

	private static function record( $row, $zone, $domain, $source_id, $report, $dry_run ) {
		if ( $dry_run ) {
			return $report;
		}
		$now  = current_time( 'mysql' );
		$data = [
			'provider'         => 'route53',
			'name'             => $zone,
			'domain_id'        => (int) ( $domain->domain_id ?? 0 ),
			'source_remote_id' => (string) $source_id,
			'remote_zone_id'   => (string) $report['zone_id'],
			'status'           => $report['status'],
			'record_sets'      => (int) ( $report['sets'] ?? ( $row->record_sets ?? 0 ) ),
			'anames'           => wp_json_encode( $report['anames'] ),
			'skipped'          => wp_json_encode( $report['skipped'] ),
			'last_error'       => $report['error'],
			'updated_at'       => $now,
		];
		if ( $report['status'] === 'synced' ) {
			$data['desired_hash']   = $report['hash'] ?? '';
			$data['last_synced_at'] = $now;
			DnsAliases::reconcile( $zone, $report['anames'] );
		}
		if ( $row ) {
			// A failed run keeps what the last good run learned.
			if ( $report['status'] === 'error' ) {
				$data = array_intersect_key( $data, array_flip( [ 'status', 'last_error', 'updated_at', 'remote_zone_id' ] ) );
				if ( $data['remote_zone_id'] === '' ) {
					unset( $data['remote_zone_id'] );
				}
			}
			DnsReplicas::update( $data, [ 'dns_replica_id' => $row->dns_replica_id ] );
		} else {
			$data['created_at'] = $now;
			DnsReplicas::insert( $data );
		}
		return $report;
	}

	/* ------------------------------------------------------------------
	 * Editor bridge: Route 53 record sets in the Constellix record shape
	 * ------------------------------------------------------------------
	 * The DNS editor (templates/core/domains.js) speaks Constellix's record
	 * JSON: { id, name (relative, '' = apex), type, ttl, value: [ {value} |
	 * {priority, server} | {priority, weight, port, host} ] }. These helpers
	 * serve Route 53 in that same shape so the one editor drives both. Route
	 * 53 has no record ids; a record set is its name + type, so the id is
	 * that pair, base64url encoded.
	 */

	/** Types the editor may create or change on Route 53. */
	const EDITOR_TYPES = [ 'A', 'AAAA', 'CNAME', 'MX', 'TXT', 'SRV', 'CAA', 'NS', 'PTR', 'HTTPS', 'SVCB', 'TLSA', 'SSHFP', 'NAPTR', 'DS', 'SPF' ];

	public static function record_id( $type, $relative ) {
		return rtrim( strtr( base64_encode( strtoupper( $type ) . '|' . $relative ), '+/', '-_' ), '=' );
	}

	/**
	 * @return array|null [ type, relative name ]
	 */
	public static function parse_record_id( $rid ) {
		$raw = base64_decode( strtr( (string) $rid, '-_', '+/' ), true );
		if ( $raw === false || strpos( $raw, '|' ) === false ) {
			return null;
		}
		[ $type, $relative ] = explode( '|', $raw, 2 );
		$type = strtoupper( $type );
		return preg_match( '~^[A-Z0-9]{1,10}$~', $type ) ? [ $type, $relative ] : null;
	}

	/** example.com. in zone example.com → '', www.example.com. → www. */
	public static function relative( $fqdn, $zone ) {
		$fqdn = rtrim( strtolower( $fqdn ), '.' );
		$zone = rtrim( strtolower( $zone ), '.' );
		if ( $fqdn === $zone ) {
			return '';
		}
		return str_ends_with( $fqdn, ".$zone" ) ? substr( $fqdn, 0, -strlen( ".$zone" ) ) : $fqdn;
	}

	/**
	 * One Route 53 record set as an editor record.
	 */
	public static function set_to_editor( $zone, $set ) {
		$type     = $set['Type'];
		$relative = self::relative( $set['Name'], $zone );
		$values   = [];
		foreach ( $set['Values'] as $v ) {
			if ( $type === 'MX' ) {
				$p        = preg_split( '~\s+~', trim( $v ), 2 );
				$values[] = [ 'priority' => (int) $p[0], 'server' => $p[1] ?? '', 'enabled' => true ];
			} elseif ( $type === 'SRV' ) {
				$p        = preg_split( '~\s+~', trim( $v ), 4 );
				$values[] = [ 'priority' => (int) $p[0], 'weight' => (int) ( $p[1] ?? 0 ), 'port' => (int) ( $p[2] ?? 0 ), 'host' => $p[3] ?? '', 'enabled' => true ];
			} else {
				$values[] = [ 'value' => $v, 'enabled' => true ];
			}
		}
		return [
			'id'    => self::record_id( $type, $relative ),
			'name'  => $relative,
			'type'  => $type,
			'ttl'   => (int) $set['TTL'],
			'value' => $values,
		];
	}

	/**
	 * An editor record (Constellix request shape) as a Route 53 record set.
	 *
	 * @return array|\WP_Error [ Name, Type, TTL, Values ]
	 */
	public static function editor_to_set( $zone, $type, $name, $value, $ttl ) {
		$zone = rtrim( strtolower( $zone ), '.' );
		$type = strtoupper( trim( (string) $type ) );
		if ( $type === 'ANAME' ) {
			return new \WP_Error( 'route53_type', 'Route 53 has no ANAME. Use an A record with the target\'s IP addresses, or a CNAME on a subdomain.', [ 'status' => 400 ] );
		}
		if ( $type === 'HTTP' ) {
			return new \WP_Error( 'route53_type', 'Route 53 has no HTTP redirect records. Point the name at a web server that redirects instead.', [ 'status' => 400 ] );
		}
		if ( ! in_array( $type, self::EDITOR_TYPES, true ) ) {
			return new \WP_Error( 'route53_type', "Record type $type is not supported here.", [ 'status' => 400 ] );
		}
		$name = trim( (string) $name );
		$fqdn = self::fqdn( $name === '@' ? '' : $name, $zone );
		if ( $type === 'NS' && $fqdn === "$zone." ) {
			return new \WP_Error( 'route53_apex_ns', 'The zone\'s own NS records are managed by CaptainCore (the white-label name servers).', [ 'status' => 400 ] );
		}
		if ( $type === 'CNAME' && $fqdn === "$zone." ) {
			return new \WP_Error( 'route53_apex_cname', 'A CNAME cannot sit at the zone apex. Use A/AAAA records there.', [ 'status' => 400 ] );
		}
		$items  = is_array( $value ) ? $value : [ [ 'value' => $value ] ];
		$values = [];
		foreach ( $items as $item ) {
			$item = (array) $item;
			if ( isset( $item['enabled'] ) && ! $item['enabled'] ) {
				continue;
			}
			switch ( $type ) {
				case 'A':
				case 'AAAA':
					$ip = trim( (string) ( $item['value'] ?? '' ) );
					if ( ! filter_var( $ip, FILTER_VALIDATE_IP, $type === 'A' ? FILTER_FLAG_IPV4 : FILTER_FLAG_IPV6 ) ) {
						return new \WP_Error( 'route53_value', "\"$ip\" is not an " . ( $type === 'A' ? 'IPv4' : 'IPv6' ) . ' address.', [ 'status' => 400 ] );
					}
					$values[] = self::normalize_value( $type, $ip );
					break;
				case 'MX':
					$values[] = (int) ( $item['priority'] ?? 10 ) . ' ' . strtolower( self::qualify( $item['server'] ?? '', $zone ) );
					break;
				case 'SRV':
					$values[] = (int) ( $item['priority'] ?? 0 ) . ' ' . (int) ( $item['weight'] ?? 0 ) . ' ' . (int) ( $item['port'] ?? 0 ) . ' ' . strtolower( self::qualify( $item['host'] ?? '', $zone ) );
					break;
				case 'TXT':
				case 'SPF':
					$values[] = self::txt_value( $item['value'] ?? '' );
					break;
				case 'CNAME':
				case 'NS':
				case 'PTR':
					$values[] = strtolower( self::qualify( $item['value'] ?? '', $zone ) );
					break;
				default:
					// CAA, HTTPS, SVCB, TLSA, SSHFP, NAPTR, DS: presentation format
					// as typed (0 issue "letsencrypt.org"); Route 53 validates it.
					$raw = trim( (string) ( $item['value'] ?? '' ) );
					if ( $raw !== '' ) {
						$values[] = $raw;
					}
			}
		}
		$values = array_values( array_unique( array_filter( $values, 'strlen' ) ) );
		if ( ! $values ) {
			return new \WP_Error( 'route53_value', 'The record has no value.', [ 'status' => 400 ] );
		}
		if ( $type === 'CNAME' && count( $values ) > 1 ) {
			return new \WP_Error( 'route53_value', 'A CNAME holds one target.', [ 'status' => 400 ] );
		}
		$ttl = (int) $ttl;
		return [ 'Name' => $fqdn, 'Type' => $type, 'TTL' => $ttl > 0 ? $ttl : 3600, 'Values' => $values ];
	}

	/**
	 * The editor's view of a replicated zone: every set except the managed
	 * apex NS/SOA and alias / routing-policy sets (none are written by the
	 * replica). Flattened ANAME sets carry a note.
	 *
	 * @return array|\WP_Error
	 */
	public static function editor_records( $row ) {
		$sets = Remote\Route53::list_rrsets( $row->remote_zone_id );
		if ( Remote\Route53::is_error( $sets ) ) {
			return new \WP_Error( 'route53_unavailable', 'Could not load the Route 53 zone: ' . Remote\Route53::error_text( $sets ), [ 'status' => 503 ] );
		}
		$flattened = [];
		foreach ( DnsAliases::for_zone( $row->name ) as $a ) {
			$flattened[ $a->name ] = implode( ', ', (array) json_decode( (string) $a->targets, true ) );
		}
		$records = [];
		foreach ( $sets as $set ) {
			$apex = strtolower( $set['Name'] ) === $row->name . '.';
			if ( ! empty( $set['AliasTarget'] ) || ! empty( $set['SetIdentifier'] ) || $set['Type'] === 'SOA' || ( $apex && $set['Type'] === 'NS' ) ) {
				continue;
			}
			$record = self::set_to_editor( $row->name, $set );
			if ( in_array( $set['Type'], [ 'A', 'AAAA' ], true ) && isset( $flattened[ strtolower( $set['Name'] ) ] ) ) {
				$record['note'] = 'Flattened ANAME → ' . $flattened[ strtolower( $set['Name'] ) ];
			}
			$records[] = $record;
		}
		usort( $records, function ( $a, $b ) {
			return [ $a['type'], $a['name'] ] <=> [ $b['type'], $b['name'] ];
		} );
		return $records;
	}

	/**
	 * Applies one editor write to the replica zone and marks the replica as
	 * edited (it no longer mirrors Constellix until the next sync).
	 *
	 * @param object      $row    DnsReplicas row.
	 * @param string      $action create | update | delete
	 * @param string|null $rid    Record id for update/delete.
	 * @param array       $body   type, name, value, ttl for create/update.
	 * @return array|\WP_Error The written record (editor shape), or [ 'deleted' => true ].
	 */
	public static function editor_write( $row, $action, $rid = null, $body = [] ) {
		$zone    = $row->name;
		$changes = [];
		$old     = null;
		if ( $action !== 'create' ) {
			$parsed = self::parse_record_id( $rid );
			if ( ! $parsed ) {
				return new \WP_Error( 'route53_record', 'Unknown record id.', [ 'status' => 404 ] );
			}
			$old = Remote\Route53::get_rrset( $row->remote_zone_id, self::fqdn( $parsed[1], $zone ), $parsed[0] );
			if ( Remote\Route53::is_error( $old ) ) {
				return new \WP_Error( 'route53_unavailable', Remote\Route53::error_text( $old ), [ 'status' => 503 ] );
			}
			if ( ! $old ) {
				return new \WP_Error( 'route53_record', 'That record is no longer in the Route 53 zone. Reload the zone.', [ 'status' => 404 ] );
			}
			if ( strtolower( $old['Name'] ) === "$zone." && in_array( $old['Type'], [ 'NS', 'SOA' ], true ) ) {
				return new \WP_Error( 'route53_apex_ns', 'The zone\'s own NS and SOA records are managed by CaptainCore.', [ 'status' => 400 ] );
			}
		}
		$new = null;
		if ( $action !== 'delete' ) {
			$new = self::editor_to_set( $zone, $body['type'] ?? '', $body['name'] ?? '', $body['value'] ?? [], $body['ttl'] ?? 3600 );
			if ( is_wp_error( $new ) ) {
				return $new;
			}
		}
		if ( $action === 'create' ) {
			$changes[] = [ 'Action' => 'CREATE' ] + $new;
		} elseif ( $action === 'delete' ) {
			$changes[] = [ 'Action' => 'DELETE' ] + $old;
		} elseif ( strtolower( $old['Name'] ) === strtolower( $new['Name'] ) && $old['Type'] === $new['Type'] ) {
			$changes[] = [ 'Action' => 'UPSERT' ] + $new;
		} else {
			// Renamed or retyped: one atomic batch, so it never half-applies.
			$changes[] = [ 'Action' => 'DELETE' ] + $old;
			$changes[] = [ 'Action' => 'CREATE' ] + $new;
		}
		$applied = Remote\Route53::change_rrsets( $row->remote_zone_id, $changes, 'CaptainCore DNS editor' );
		if ( $applied !== true ) {
			$status = ( $applied->code ?? '' ) === 'InvalidChangeBatch' || ( $applied->http_status ?? 0 ) === 400 ? 400 : 503;
			return new \WP_Error( 'route53_rejected', 'Route 53: ' . Remote\Route53::error_text( $applied ), [ 'status' => $status ] );
		}
		DnsReplicas::update( [ 'status' => 'edited', 'updated_at' => current_time( 'mysql' ) ], [ 'dns_replica_id' => $row->dns_replica_id ] );
		return $new ? self::set_to_editor( $zone, $new ) : [ 'deleted' => true ];
	}

	/* ------------------------------------------------------------------
	 * Flattened ANAMEs, kept in step (DnsAliases)
	 * ------------------------------------------------------------------ */

	/** Consecutive failed runs (5 minutes apart) before an alias is "failing" and signalled. */
	const ALIAS_FAILING_AFTER = 12;

	/**
	 * Re-resolves every flattened ANAME and rewrites the A/AAAA sets whose
	 * answer moved. Runs every five minutes (captaincore_dns_tick). A normal
	 * run compares with the values it last wrote, so it costs no Route 53
	 * calls; once a day, or after a failed write, it compares with Route 53
	 * itself to undo a hand edit. A lookup that fails never removes a record:
	 * the last good answer stays until the target resolves again.
	 *
	 * @param bool  $dry_run Report without writing.
	 * @param array $options resolve (callable), verify (bool: compare every zone with Route 53 now).
	 * @return array [ zone => changes applied | 'error: …' ]
	 */
	public static function refresh_aliases( $dry_run = false, $options = [] ) {
		$resolve = $options['resolve'] ?? [ self::class, 'resolve' ];
		$now     = current_time( 'mysql' );
		$day_ago = current_time( 'timestamp' ) - DAY_IN_SECONDS;
		$zones   = [];
		foreach ( DnsAliases::all_rows() as $row ) {
			$zones[ $row->zone ][] = $row;
		}
		$out = [];
		foreach ( $zones as $zone => $rows ) {
			$replica = DnsReplicas::for_zone( $zone );
			if ( ! $replica || $replica->remote_zone_id === '' ) {
				continue;
			}
			$resolved = [];
			$verify   = ! empty( $options['verify'] );
			foreach ( $rows as $row ) {
				$answer = [ 'A' => [], 'AAAA' => [] ];
				foreach ( (array) json_decode( (string) $row->targets, true ) as $target ) {
					foreach ( [ 'A', 'AAAA' ] as $type ) {
						$answer[ $type ] = array_merge( $answer[ $type ], (array) call_user_func( $resolve, $target, $type ) );
					}
				}
				foreach ( [ 'A', 'AAAA' ] as $type ) {
					$answer[ $type ] = array_values( array_unique( array_map( function ( $v ) use ( $type ) { return self::normalize_value( $type, $v ); }, $answer[ $type ] ) ) );
					sort( $answer[ $type ] );
				}
				if ( ! $answer['A'] && ! $answer['AAAA'] ) {
					$failures = (int) $row->failures + 1;
					if ( ! $dry_run ) {
						DnsAliases::update( [
							'failures'   => $failures,
							'status'     => $failures >= self::ALIAS_FAILING_AFTER ? 'failing' : $row->status,
							'last_error' => 'No A or AAAA answer for ' . implode( ', ', (array) json_decode( (string) $row->targets, true ) ),
							'checked_at' => $now,
							'updated_at' => $now,
						], [ 'dns_alias_id' => $row->dns_alias_id ] );
					}
					continue;
				}
				$resolved[] = [ $row, $answer ];
				if ( empty( $row->verified_at ) || strtotime( $row->verified_at ) < $day_ago ) {
					$verify = true;
				}
			}
			if ( ! $resolved ) {
				continue;
			}
			$live = [];
			if ( $verify ) {
				$sets = Remote\Route53::list_rrsets( $replica->remote_zone_id );
				if ( Remote\Route53::is_error( $sets ) ) {
					$out[ $zone ] = 'error: ' . Remote\Route53::error_text( $sets );
					continue;
				}
				foreach ( $sets as $set ) {
					if ( empty( $set['AliasTarget'] ) && empty( $set['SetIdentifier'] ) ) {
						$live[ strtolower( $set['Name'] ) . '|' . $set['Type'] ] = $set;
					}
				}
			}
			$changes = [];
			$moved   = [];
			foreach ( $resolved as [ $row, $answer ] ) {
				foreach ( [ 'A', 'AAAA' ] as $type ) {
					if ( $verify ) {
						$current = $live[ $row->name . '|' . $type ] ?? null;
					} else {
						$stored  = (array) json_decode( (string) ( $type === 'A' ? $row->a_values : $row->aaaa_values ), true );
						$current = $stored ? [ 'Name' => $row->name, 'Type' => $type, 'TTL' => (int) $row->ttl, 'Values' => $stored ] : null;
					}
					$want = [ 'Name' => $row->name, 'Type' => $type, 'TTL' => (int) $row->ttl, 'Values' => $answer[ $type ] ];
					if ( $answer[ $type ] ) {
						if ( ! $current || self::canonical( $current ) !== self::canonical( $want ) ) {
							$changes[]                  = [ 'Action' => 'UPSERT' ] + $want;
							$moved[ $row->dns_alias_id ] = true;
						}
					} elseif ( $current ) {
						// The target dropped this family (say, no more IPv6). The
						// other family answered, so the name stays served.
						$changes[]                  = [ 'Action' => 'DELETE' ] + $current;
						$moved[ $row->dns_alias_id ] = true;
					}
				}
			}
			if ( $changes && ! $dry_run ) {
				$applied = Remote\Route53::change_rrsets( $replica->remote_zone_id, $changes, 'CaptainCore ANAME refresh' );
				if ( $applied !== true ) {
					$out[ $zone ] = 'error: ' . Remote\Route53::error_text( $applied );
					// What we stored may not be what Route 53 holds: compare with it next run.
					foreach ( $resolved as [ $row ] ) {
						DnsAliases::update( [ 'verified_at' => null, 'last_error' => $out[ $zone ], 'updated_at' => $now ], [ 'dns_alias_id' => $row->dns_alias_id ] );
					}
					continue;
				}
			}
			if ( ! $dry_run ) {
				foreach ( $resolved as [ $row, $answer ] ) {
					$data = [
						'a_values'    => wp_json_encode( $answer['A'] ),
						'aaaa_values' => wp_json_encode( $answer['AAAA'] ),
						'failures'    => 0,
						'status'      => 'ok',
						'last_error'  => '',
						'checked_at'  => $now,
						'updated_at'  => $now,
					];
					if ( $verify ) {
						$data['verified_at'] = $now;
					}
					if ( isset( $moved[ $row->dns_alias_id ] ) ) {
						$data['changed_at'] = $now;
						error_log( "CaptainCore: ANAME {$row->name} now " . implode( ' ', array_merge( $answer['A'], $answer['AAAA'] ) ) );
					}
					DnsAliases::update( $data, [ 'dns_alias_id' => $row->dns_alias_id ] );
				}
			}
			if ( $changes ) {
				$out[ $zone ] = count( $changes );
			}
		}
		if ( ! $dry_run ) {
			self::signal_failing_aliases();
		}
		return $out;
	}

	/**
	 * Aliases that have not resolved for an hour, as security signals
	 * (source dns, priority) so they reach the attention list; one clears
	 * itself on the first good run.
	 */
	public static function signal_failing_aliases() {
		$findings = [];
		foreach ( DnsAliases::all_rows() as $row ) {
			if ( $row->status !== 'failing' ) {
				continue;
			}
			$name       = rtrim( $row->name, '.' );
			$serving    = array_merge( (array) json_decode( (string) $row->a_values, true ), (array) json_decode( (string) $row->aaaa_values, true ) );
			$findings[] = (object) [
				'filename'              => 'dns:' . $name,
				'signature_id'          => 'dns-aname-unresolved',
				'signature_name'        => "ANAME target for $name does not resolve",
				'signature_description' => 'Following ' . implode( ', ', (array) json_decode( (string) $row->targets, true ) ) . ', which has had no A/AAAA answer for ' . (int) $row->failures * 5 . ' minutes. Route 53 keeps serving ' . ( $serving ? implode( ' ', $serving ) : 'nothing' ) . '.',
				'matched_text'          => (string) $row->last_error,
				'severity'              => 'high',
				'content_hash'          => hash( 'sha256', 'dns-aname-unresolved|' . $name ),
			];
		}
		return MalwareFindings::sync_state( 0, 0, 'dns:route53', 'dns', $findings );
	}

	/* ------------------------------------------------------------------
	 * Follow Constellix: a write there re-syncs the replica
	 * ------------------------------------------------------------------ */

	const QUEUE_OPTION = 'captaincore_dns_replica_queue';

	/** Seconds a zone waits after its last Constellix write, so a burst of edits syncs once. */
	const QUEUE_SETTLE = 45;

	/**
	 * Called after every successful Constellix write (Remote\Constellix). A
	 * zone that has a replica is queued for a sync; zones never copied are
	 * not ours to copy here. A deleted Constellix zone only marks its replica:
	 * the Route 53 zone is removed by hand (`dns-replica delete`).
	 */
	public static function constellix_changed( $remote_id, $method, $endpoint ) {
		global $wpdb;
		if ( ! self::following() ) {
			return;
		}
		$table = $wpdb->base_prefix . 'captaincore_dns_replicas';
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE provider = 'route53' AND source_remote_id = %s", (string) $remote_id ) );
		if ( ! $row ) {
			return;
		}
		if ( $method === 'DELETE' && preg_match( '~^domains/\d+$~', $endpoint ) ) {
			DnsReplicas::update( [ 'status' => 'orphaned', 'last_error' => 'The Constellix zone was deleted; the Route 53 zone is still there.', 'updated_at' => current_time( 'mysql' ) ], [ 'dns_replica_id' => $row->dns_replica_id ] );
			return;
		}
		$queue                = (array) get_site_option( self::QUEUE_OPTION, [] );
		$queue[ $row->name ]  = time();
		update_site_option( self::QUEUE_OPTION, $queue );
	}

	/** Following Constellix is on unless `captaincore_dns_replica_follow` is set to 0, and needs Route 53 keys. */
	public static function following() {
		return get_site_option( 'captaincore_dns_replica_follow', '1' ) !== '0' && Remote\Route53::configured();
	}

	/**
	 * Syncs the queued zones whose last write has settled.
	 *
	 * @return array [ zone => status ]
	 */
	public static function run_queue( $settle = self::QUEUE_SETTLE ) {
		$queue = (array) get_site_option( self::QUEUE_OPTION, [] );
		$out   = [];
		foreach ( $queue as $zone => $at ) {
			if ( time() - (int) $at < $settle ) {
				continue;
			}
			$report       = self::sync( $zone, null, [ 'create' => false ] );
			$out[ $zone ] = $report['status'] === 'error' ? 'error: ' . $report['error'] : $report['status'] . ' (' . count( $report['changes'] ) . ' changes)';
			// Re-read: a write during the sync queued the zone again, keep that.
			$latest = (array) get_site_option( self::QUEUE_OPTION, [] );
			if ( isset( $latest[ $zone ] ) && (int) $latest[ $zone ] === (int) $at ) {
				unset( $latest[ $zone ] );
				update_site_option( self::QUEUE_OPTION, $latest );
			}
		}
		return $out;
	}

	/** The five-minute DNS job: queued Constellix changes, then flattened ANAMEs. */
	public static function tick() {
		if ( ! Remote\Route53::configured() ) {
			return;
		}
		self::run_queue();
		self::refresh_aliases();
	}

	/**
	 * Deletes a replica's Route 53 zone (every record set but the apex NS and
	 * SOA first, as Route 53 requires) and forgets the replica.
	 *
	 * @return true|string Error text.
	 */
	public static function delete_replica( $zone ) {
		$row = DnsReplicas::for_zone( $zone );
		if ( ! $row ) {
			return "No Route 53 replica for $zone.";
		}
		if ( $row->remote_zone_id !== '' ) {
			$sets = Remote\Route53::list_rrsets( $row->remote_zone_id );
			if ( Remote\Route53::is_error( $sets ) ) {
				return 'Route 53: ' . Remote\Route53::error_text( $sets );
			}
			$changes = [];
			foreach ( $sets as $set ) {
				if ( strtolower( $set['Name'] ) === $row->name . '.' && in_array( $set['Type'], [ 'NS', 'SOA' ], true ) ) {
					continue;
				}
				$changes[] = [ 'Action' => 'DELETE' ] + $set;
			}
			if ( $changes ) {
				$applied = Remote\Route53::change_rrsets( $row->remote_zone_id, $changes, 'CaptainCore delete replica' );
				if ( $applied !== true ) {
					return 'Route 53: ' . Remote\Route53::error_text( $applied );
				}
			}
			$deleted = Remote\Route53::delete_zone( $row->remote_zone_id );
			if ( Remote\Route53::is_error( $deleted ) ) {
				return 'Route 53: ' . Remote\Route53::error_text( $deleted );
			}
		}
		global $wpdb;
		$wpdb->delete( $wpdb->base_prefix . 'captaincore_dns_replicas', [ 'dns_replica_id' => $row->dns_replica_id ] );
		DnsAliases::remove_zone( $row->name );
		return true;
	}

}
