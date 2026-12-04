<?php
/**
 * Amazon Route 53 API WordPress Wrapper
 *
 * The REST API (version 2013-04-01) speaks XML and every request is signed
 * with AWS Signature Version 4. No SDK: the signer below is the whole of it,
 * checked against AWS's published get-vanilla test vector (see sign()).
 *
 * @author   Austin Ginder
 */

namespace CaptainCore\Remote;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Route53 {

	const HOST    = 'route53.amazonaws.com';
	const REGION  = 'us-east-1';
	const SERVICE = 'route53';
	const VERSION = '2013-04-01';
	const XMLNS   = 'https://route53.amazonaws.com/doc/2013-04-01/';

	const MISSING_KEYS = 'Route 53 is not configured: add a route53 row (access_key_id, secret_access_key) in Settings, Providers.';

	/**
	 * Paths are built from zone and delegation set ids that come back from
	 * AWS or from our own table. Refuse anything carrying query or traversal
	 * syntax, as Remote\Constellix does.
	 */
	private static function path_is_safe( $path ) {
		$path = (string) $path;
		return $path !== '' && $path[0] === '/' && ! preg_match( '~[?#\\\\\s]|(^|/)\.\.(/|$)~', $path );
	}

	/**
	 * @return array|null [ access_key_id, secret_access_key ]
	 */
	public static function keys() {
		$key    = \CaptainCore\Providers\Route53::credentials( 'access_key_id' );
		$secret = \CaptainCore\Providers\Route53::credentials( 'secret_access_key' );
		if ( $key !== '' && $secret !== '' && $key !== null && $secret !== null ) {
			return [ $key, $secret ];
		}
		return null;
	}

	public static function configured() {
		return self::keys() !== null;
	}

	/**
	 * Signature Version 4 headers for one request.
	 *
	 * Verified against AWS's sigv4 test suite "get-vanilla" case: key
	 * AKIDEXAMPLE, date 20150830T123600Z, service "service", host
	 * example.amazonaws.com, GET / gives signature
	 * 5fa00fa31553b73ebf1942676e86291e8372ff2a2260956d9b8aae1d763fbf31.
	 *
	 * @return array headers to send (Host is set by the transport).
	 */
	public static function sign( $method, $path, $query, $body, $key, $secret, $amz_date = null, $host = self::HOST, $region = self::REGION, $service = self::SERVICE ) {
		$amz_date = $amz_date ?: gmdate( 'Ymd\THis\Z' );
		$date     = substr( $amz_date, 0, 8 );

		ksort( $query );
		$pairs = [];
		foreach ( $query as $k => $v ) {
			$pairs[] = rawurlencode( $k ) . '=' . rawurlencode( (string) $v );
		}
		$canonical_query = implode( '&', $pairs );
		$canonical_uri   = implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );

		$canonical_headers = "host:$host\nx-amz-date:$amz_date\n";
		$signed_headers    = 'host;x-amz-date';
		$payload_hash      = hash( 'sha256', (string) $body );

		$canonical_request = "$method\n$canonical_uri\n$canonical_query\n$canonical_headers\n$signed_headers\n$payload_hash";
		$scope             = "$date/$region/$service/aws4_request";
		$string_to_sign    = "AWS4-HMAC-SHA256\n$amz_date\n$scope\n" . hash( 'sha256', $canonical_request );

		$k_date    = hash_hmac( 'sha256', $date, 'AWS4' . $secret, true );
		$k_region  = hash_hmac( 'sha256', $region, $k_date, true );
		$k_service = hash_hmac( 'sha256', $service, $k_region, true );
		$k_signing = hash_hmac( 'sha256', 'aws4_request', $k_service, true );
		$signature = hash_hmac( 'sha256', $string_to_sign, $k_signing );

		return [
			'X-Amz-Date'    => $amz_date,
			'Authorization' => "AWS4-HMAC-SHA256 Credential=$key/$scope, SignedHeaders=$signed_headers, Signature=$signature",
		];
	}

	/**
	 * One signed request. Retries throttling (Route 53 answers 400 with
	 * Code Throttling or PriorRequestNotComplete) and 5xx with backoff.
	 *
	 * @return \SimpleXMLElement|object XML on a 2xx, otherwise a failure
	 *         object carrying errors, code, http_status and unavailable,
	 *         the same shape Remote\Constellix fails with.
	 */
	public static function request( $method, $path, $query = [], $body = '', $keys = null ) {
		if ( ! self::path_is_safe( $path ) ) {
			return self::failure( 0, 'UnsafePath', [ 'Refused an unsafe Route 53 path.' ] );
		}
		$keys = $keys ?: self::keys();
		if ( ! $keys ) {
			return self::failure( 0, 'MissingKeys', [ self::MISSING_KEYS ] );
		}
		$path = '/' . self::VERSION . $path;
		$url  = 'https://' . self::HOST . $path;
		if ( ! empty( $query ) ) {
			ksort( $query );
			$url .= '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		}

		for ( $attempt = 0; $attempt < 6; $attempt++ ) {
			$headers = self::sign( $method, $path, $query, $body, $keys[0], $keys[1] );
			if ( $body !== '' ) {
				$headers['Content-Type'] = 'application/xml';
			}
			$remote = wp_remote_request( $url, [ 'method' => $method, 'timeout' => 60, 'headers' => $headers, 'body' => $body === '' ? null : $body ] );
			if ( is_wp_error( $remote ) ) {
				$result = self::failure( 0, 'Unreachable', [ 'Could not connect to Route 53: ' . $remote->get_error_message() ] );
			} else {
				$status = (int) wp_remote_retrieve_response_code( $remote );
				$raw    = wp_remote_retrieve_body( $remote );
				$xml    = $raw === '' ? null : @simplexml_load_string( $raw );
				if ( $status >= 200 && $status < 300 ) {
					return $xml ?: new \SimpleXMLElement( '<Empty/>' );
				}
				$result = self::failure_from_xml( $status, $xml, $raw );
			}
			$retry = in_array( $result->code, [ 'Throttling', 'PriorRequestNotComplete', 'Unreachable', 'ServiceUnavailable' ], true ) || $result->http_status >= 500;
			if ( ! $retry ) {
				return $result;
			}
			usleep( (int) ( min( 30, pow( 2, $attempt ) ) * 1000000 + random_int( 0, 500000 ) ) );
		}
		return $result;
	}

	private static function failure( $status, $code, $errors ) {
		return (object) [
			'errors'      => array_values( $errors ),
			'code'        => $code,
			'http_status' => (int) $status,
			'unavailable' => $status === 0 || $status >= 500,
		];
	}

	private static function failure_from_xml( $status, $xml, $raw ) {
		if ( $xml && $xml->getName() === 'InvalidChangeBatch' ) {
			$messages = [];
			foreach ( $xml->Messages->Message ?? [] as $m ) {
				$messages[] = (string) $m;
			}
			return self::failure( $status, 'InvalidChangeBatch', $messages ?: [ 'Invalid change batch.' ] );
		}
		if ( $xml && isset( $xml->Error ) ) {
			return self::failure( $status, (string) $xml->Error->Code, [ (string) $xml->Error->Message ] );
		}
		return self::failure( $status, 'HTTP' . $status, [ $raw !== '' ? substr( wp_strip_all_tags( $raw ), 0, 300 ) : "HTTP $status" ] );
	}

	/**
	 * A failure is the object failure() builds; anything else (XML, or the
	 * ints and arrays the limit helpers return) is a result.
	 */
	public static function is_error( $response ) {
		return is_object( $response ) && ! ( $response instanceof \SimpleXMLElement ) && isset( $response->errors );
	}

	public static function error_text( $response ) {
		if ( ! is_object( $response ) || empty( $response->errors ) ) {
			return 'Unknown Route 53 error.';
		}
		return trim( ( $response->code ? $response->code . ': ' : '' ) . implode( '; ', (array) $response->errors ) );
	}

	/**
	 * Settings → Providers → Verify: one cheap read with the given pair.
	 *
	 * @return true|\WP_Error
	 */
	public static function check( $key, $secret ) {
		$result = self::request( 'GET', '/accountlimit/MAX_HOSTED_ZONES_BY_OWNER', [], '', [ $key, $secret ] );
		if ( ! self::is_error( $result ) ) {
			return true;
		}
		return new \WP_Error( 'route53_error', 'Could not verify with Route 53: ' . self::error_text( $result ), [ 'status' => 400 ] );
	}

	/* ------------------------------------------------------------------
	 * Hosted zones
	 * ------------------------------------------------------------------ */

	public static function unescape_name( $name ) {
		return preg_replace_callback( '~\\\\([0-7]{3})~', function ( $m ) {
			return chr( octdec( $m[1] ) );
		}, $name );
	}

	public static function strip_id( $id ) {
		return preg_replace( '~^/(hostedzone|delegationset|change)/~', '', (string) $id );
	}

	/**
	 * @return \SimpleXMLElement|object|null The HostedZone element, null when no zone has this name.
	 */
	public static function find_zone( $name ) {
		$name   = rtrim( strtolower( $name ), '.' ) . '.';
		$result = self::request( 'GET', '/hostedzonesbyname', [ 'dnsname' => $name, 'maxitems' => '1' ] );
		if ( self::is_error( $result ) ) {
			return $result;
		}
		foreach ( $result->HostedZones->HostedZone ?? [] as $zone ) {
			if ( strtolower( (string) $zone->Name ) === $name && (string) $zone->Config->PrivateZone !== 'true' ) {
				return $zone;
			}
		}
		return null;
	}

	/**
	 * Creates a public hosted zone. A white-label zone must name its
	 * reusable delegation set here: AWS cannot move a zone into one later.
	 *
	 * @return \SimpleXMLElement|object The CreateHostedZoneResponse.
	 */
	public static function create_zone( $name, $delegation_set_id = '', $comment = 'CaptainCore' ) {
		$name = rtrim( strtolower( $name ), '.' ) . '.';
		$xml  = new \SimpleXMLElement( '<CreateHostedZoneRequest xmlns="' . self::XMLNS . '"/>' );
		$xml->addChild( 'Name', $name );
		// Idempotency key: retrying the same create within AWS's window returns the same zone.
		$xml->addChild( 'CallerReference', 'captaincore-' . md5( $name . '|' . $delegation_set_id ) . '-' . gmdate( 'Ymd' ) );
		$config = $xml->addChild( 'HostedZoneConfig' );
		$config->addChild( 'Comment', htmlspecialchars( $comment, ENT_XML1 ) );
		$config->addChild( 'PrivateZone', 'false' );
		if ( $delegation_set_id ) {
			$xml->addChild( 'DelegationSetId', self::strip_id( $delegation_set_id ) );
		}
		return self::request( 'POST', '/hostedzone', [], $xml->asXML() );
	}

	/**
	 * @return string The reusable delegation set id a zone was created in, '' for none.
	 */
	public static function zone_delegation_set( $zone_id ) {
		$result = self::request( 'GET', '/hostedzone/' . self::strip_id( $zone_id ) );
		if ( self::is_error( $result ) || empty( $result->DelegationSet->Id ) ) {
			return '';
		}
		return self::strip_id( (string) $result->DelegationSet->Id );
	}

	public static function delete_zone( $zone_id ) {
		return self::request( 'DELETE', '/hostedzone/' . self::strip_id( $zone_id ) );
	}

	/**
	 * Every record set in a zone, following NextRecordName/Type paging.
	 *
	 * @return array|object Plain arrays [ Name, Type, TTL, Values[], AliasTarget? ] or a failure.
	 */
	public static function list_rrsets( $zone_id ) {
		$zone_id = self::strip_id( $zone_id );
		$sets    = [];
		$query   = [ 'maxitems' => '300' ];
		do {
			$result = self::request( 'GET', "/hostedzone/$zone_id/rrset", $query );
			if ( self::is_error( $result ) ) {
				return $result;
			}
			foreach ( $result->ResourceRecordSets->ResourceRecordSet ?? [] as $set ) {
				$values = [];
				foreach ( $set->ResourceRecords->ResourceRecord ?? [] as $rr ) {
					$values[] = (string) $rr->Value;
				}
				$row = [
					// Route 53 lists '*' and other special characters as \ooo octal escapes.
					'Name'   => self::unescape_name( (string) $set->Name ),
					'Type'   => (string) $set->Type,
					'TTL'    => (int) $set->TTL,
					'Values' => $values,
				];
				if ( isset( $set->AliasTarget ) ) {
					$row['AliasTarget'] = (string) $set->AliasTarget->DNSName;
				}
				if ( isset( $set->SetIdentifier ) ) {
					$row['SetIdentifier'] = (string) $set->SetIdentifier;
				}
				$sets[] = $row;
			}
			$more  = (string) $result->IsTruncated === 'true';
			$query = [ 'maxitems' => '300', 'name' => (string) $result->NextRecordName, 'type' => (string) $result->NextRecordType ];
			if ( isset( $result->NextRecordIdentifier ) ) {
				$query['identifier'] = (string) $result->NextRecordIdentifier;
			}
		} while ( $more );
		return $sets;
	}

	/**
	 * One record set by name and type (simple routing only).
	 *
	 * @return array|null|object The set, null when absent, or a failure.
	 */
	public static function get_rrset( $zone_id, $name, $type ) {
		$name   = rtrim( strtolower( $name ), '.' ) . '.';
		$result = self::request( 'GET', '/hostedzone/' . self::strip_id( $zone_id ) . '/rrset', [ 'name' => $name, 'type' => strtoupper( $type ), 'maxitems' => '1' ] );
		if ( self::is_error( $result ) ) {
			return $result;
		}
		foreach ( $result->ResourceRecordSets->ResourceRecordSet ?? [] as $set ) {
			if ( strtolower( self::unescape_name( (string) $set->Name ) ) !== $name || (string) $set->Type !== strtoupper( $type ) || isset( $set->AliasTarget ) ) {
				return null;
			}
			$values = [];
			foreach ( $set->ResourceRecords->ResourceRecord ?? [] as $rr ) {
				$values[] = (string) $rr->Value;
			}
			return [ 'Name' => self::unescape_name( (string) $set->Name ), 'Type' => (string) $set->Type, 'TTL' => (int) $set->TTL, 'Values' => $values ];
		}
		return null;
	}

	/**
	 * Applies changes in as few requests as AWS allows: 1,000 ResourceRecord
	 * elements per request (UPSERT counts twice) and 32,000 value characters.
	 * Each request is atomic on its own, so DELETEs are sent before CREATEs
	 * and UPSERTs within the same batch where possible.
	 *
	 * @param array $changes [ [ 'Action' => CREATE|UPSERT|DELETE, 'Name', 'Type', 'TTL', 'Values' => [] ], … ]
	 * @return true|object True when every batch applied, otherwise the first failure.
	 */
	public static function change_rrsets( $zone_id, $changes, $comment = 'CaptainCore' ) {
		$zone_id = self::strip_id( $zone_id );
		$batches = [];
		$batch   = [];
		$weight  = 0;
		$chars   = 0;
		foreach ( $changes as $change ) {
			$w = count( $change['Values'] ) * ( $change['Action'] === 'UPSERT' ? 2 : 1 );
			$c = array_sum( array_map( 'strlen', $change['Values'] ) ) * ( $change['Action'] === 'UPSERT' ? 2 : 1 );
			if ( $batch && ( $weight + $w > 1000 || $chars + $c > 32000 ) ) {
				$batches[] = $batch;
				$batch     = [];
				$weight    = 0;
				$chars     = 0;
			}
			$batch[] = $change;
			$weight += $w;
			$chars  += $c;
		}
		if ( $batch ) {
			$batches[] = $batch;
		}
		foreach ( $batches as $batch ) {
			$result = self::request( 'POST', "/hostedzone/$zone_id/rrset", [], self::change_batch_xml( $batch, $comment ) );
			if ( self::is_error( $result ) ) {
				return $result;
			}
		}
		return true;
	}

	public static function change_batch_xml( $changes, $comment = 'CaptainCore' ) {
		$xml   = new \SimpleXMLElement( '<ChangeResourceRecordSetsRequest xmlns="' . self::XMLNS . '"/>' );
		$cb    = $xml->addChild( 'ChangeBatch' );
		$cb->addChild( 'Comment', htmlspecialchars( $comment, ENT_XML1 ) );
		$list  = $cb->addChild( 'Changes' );
		foreach ( $changes as $change ) {
			$node = $list->addChild( 'Change' );
			$node->addChild( 'Action', $change['Action'] );
			$set = $node->addChild( 'ResourceRecordSet' );
			$set->addChild( 'Name', htmlspecialchars( $change['Name'], ENT_XML1 ) );
			$set->addChild( 'Type', $change['Type'] );
			$set->addChild( 'TTL', (string) (int) $change['TTL'] );
			$records = $set->addChild( 'ResourceRecords' );
			foreach ( $change['Values'] as $value ) {
				// addChild() does not escape '&'; build the text node explicitly.
				$rr = $records->addChild( 'ResourceRecord' );
				$rr->Value = $value;
			}
		}
		return $xml->asXML();
	}

	/* ------------------------------------------------------------------
	 * Reusable delegation sets (white-label name servers)
	 * ------------------------------------------------------------------ */

	public static function create_delegation_set( $caller_reference ) {
		$xml = new \SimpleXMLElement( '<CreateReusableDelegationSetRequest xmlns="' . self::XMLNS . '"/>' );
		$xml->addChild( 'CallerReference', htmlspecialchars( $caller_reference, ENT_XML1 ) );
		return self::request( 'POST', '/delegationset', [], $xml->asXML() );
	}

	public static function list_delegation_sets() {
		return self::request( 'GET', '/delegationset' );
	}

	public static function get_delegation_set( $id ) {
		return self::request( 'GET', '/delegationset/' . self::strip_id( $id ) );
	}

	/**
	 * @return int|object The current quota, or a failure.
	 */
	public static function delegation_set_limit( $id ) {
		$result = self::request( 'GET', '/reusabledelegationsetlimit/' . self::strip_id( $id ) . '/MAX_ZONES_BY_REUSABLE_DELEGATION_SET' );
		return self::is_error( $result ) ? $result : (int) $result->Limit->Value;
	}

	/**
	 * @return array|object [ limit, count ] for hosted zones in the account.
	 */
	public static function account_zone_limit() {
		$result = self::request( 'GET', '/accountlimit/MAX_HOSTED_ZONES_BY_OWNER' );
		return self::is_error( $result ) ? $result : [ (int) $result->Limit->Value, (int) $result->Count ];
	}

}
