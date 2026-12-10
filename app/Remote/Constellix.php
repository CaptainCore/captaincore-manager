<?php 
/**
 * Constellix API WordPress Wrapper
 *
 * @author   Austin Ginder
 */

namespace CaptainCore\Remote;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Constellix {

    /**
     * Constellix answers an expired or invalid API key with the same
     * 500 {"message":"Server Error"} as a real outage (checked 2026-11-29,
     * after the account key expired and every call failed that way), so a
     * 500 always points the operator at the key as well.
     */
    const KEY_HINT = 'Constellix returns this same 500 for an expired or invalid API key: check its expiry at manage.constellix.com, Manage Profile, API Keys, and the keys in Settings, Providers.';

    /**
     * Endpoints are built by interpolating ids into an API path, and several
     * of those ids arrive from request input. A value carrying path or query
     * syntax would steer the request at a different tenant's zone while still
     * sending the account-wide key and HMAC, so reject it before the call.
     *
     * Mirrors Remote\Spaceship::endpoint_is_safe().
     *
     * @param string $endpoint
     * @return bool
     */
    private static function endpoint_is_safe( $endpoint ) {
        $endpoint = (string) $endpoint;
        if ( $endpoint === '' ) {
            return false;
        }
        return ! preg_match( '~[?#\\\\\s]|(^|/)\.\.(/|$)~', $endpoint );
    }

    const MISSING_KEYS = 'Constellix API keys are not set. Add a Constellix provider with api_key and secret_key in Settings, Providers.';

    /**
     * The API key pair: the Constellix row in Settings → Providers, else the
     * CONSTELLIX_API_KEY / CONSTELLIX_SECRET_KEY constants (the old home,
     * kept as a fallback until each wp-config drops them).
     *
     * @return array|null [ key, secret ]
     */
    public static function keys() {
        $key    = \CaptainCore\Providers\Constellix::credentials( 'api_key' );
        $secret = \CaptainCore\Providers\Constellix::credentials( 'secret_key' );
        if ( $key !== '' && $secret !== '' ) {
            return [ $key, $secret ];
        }
        if ( defined( 'CONSTELLIX_API_KEY' ) && defined( 'CONSTELLIX_SECRET_KEY' ) && CONSTELLIX_API_KEY && CONSTELLIX_SECRET_KEY ) {
            return [ CONSTELLIX_API_KEY, CONSTELLIX_SECRET_KEY ];
        }
        return null;
    }

    public static function configured() {
        return self::keys() !== null;
    }

    private static function headers( $key = null, $secret = null ) {
        if ( $key === null ) {
            [ $key, $secret ] = self::keys() ?? [ '', '' ];
        }
        $timestamp = round( microtime( true ) * 1000 );
        return [
            'Content-type'         => 'application/json',
            'x-cnsdns-apiKey'      => $key,
            'x-cnsdns-hmac'        => base64_encode( hash_hmac( 'sha1', $timestamp, $secret, true ) ),
            'x-cnsdns-requestDate' => $timestamp,
        ];
    }

    /**
     * One signed request with the given pair, for Settings → Providers →
     * Verify before (or after) they are saved.
     *
     * @return true|\WP_Error
     */
    public static function check( $key, $secret ) {
        $remote = wp_remote_get( 'https://api.dns.constellix.com/v4/domains?perPage=1', [ 'timeout' => 30, 'headers' => self::headers( $key, $secret ) ] );
        $result = self::result( $remote, 'GET', 'domains' );
        if ( ! self::is_error( $result ) ) {
            return true;
        }
        $status = (int) ( $result->http_status ?? 0 );
        if ( $status === 500 || $status === 401 || $status === 403 ) {
            return new \WP_Error( 'constellix_bad_keys', "Constellix refused these keys (HTTP $status). Check the key and secret, and that the key has not expired.", [ 'status' => 400 ] );
        }
        return new \WP_Error( 'constellix_error', 'Could not verify with Constellix: ' . self::error_text( $result ), [ 'status' => 400 ] );
    }

    /**
     * Turns a wp_remote_* response into what callers expect: the decoded
     * body on a 2xx, otherwise an object whose `errors` is always set.
     *
     * Constellix fails in shapes callers never noticed. A refused connection
     * came back as a bare string, and a 5xx comes back as
     * {"message":"Server Error"} with no `errors` key. Every caller checks
     * `! empty( $response->errors )`, so an outage read as an empty zone
     * (the DNS tab showed "no records") or fatalled further down (the zone
     * export built an SOA from nulls). A failure now always carries
     * `errors` (Constellix's own when it sent them, kept in its shape),
     * `http_status` (0 when the API could not be reached) and `unavailable`
     * (the fault is on Constellix's side or ours, not in the request).
     *
     * @param array|\WP_Error $remote
     * @param string          $method
     * @param string          $endpoint
     * @return mixed Decoded body (null for an empty 2xx body) or failure object.
     */
    private static function result( $remote, $method, $endpoint ) {
        if ( is_wp_error( $remote ) ) {
            error_log( "CaptainCore: Constellix $method $endpoint failed: " . $remote->get_error_message() );
            return self::failure( 0, [ 'Could not connect to Constellix: ' . $remote->get_error_message() ] );
        }
        $status = (int) wp_remote_retrieve_response_code( $remote );
        $body   = json_decode( wp_remote_retrieve_body( $remote ) );
        if ( $status >= 200 && $status < 300 ) {
            return $body;
        }
        if ( is_object( $body ) && ! empty( $body->errors ) ) {
            $errors = $body->errors;
        } elseif ( is_object( $body ) && ! empty( $body->message ) && is_string( $body->message ) ) {
            $errors = [ $body->message ];
        } else {
            $errors = [ "HTTP $status" ];
        }
        if ( $status >= 500 || $status === 429 ) {
            error_log( "CaptainCore: Constellix $method $endpoint returned HTTP $status: " . wp_json_encode( $errors ) . ( $status === 500 ? ' ' . self::KEY_HINT : '' ) );
        }
        return self::failure( $status, $errors );
    }

    private static function failure( $status, $errors ) {
        return (object) [
            'errors'      => $errors,
            'http_status' => $status,
            // Unreachable, rate limited, our credentials refused, or a server
            // error: nothing the person editing records did or can fix.
            'unavailable' => in_array( $status, [ 0, 401, 403, 429 ], true ) || $status >= 500,
        ];
    }

    /**
     * Tells the Route 53 replica a zone changed (DnsReplica::constellix_changed),
     * after any successful write under domains/{id}.
     */
    private static function changed( $method, $endpoint, $ok ) {
        if ( $ok && preg_match( '~^domains/(\d+)(/|$)~', $endpoint, $m ) ) {
            do_action( 'captaincore_constellix_zone_changed', $m[1], $method, $endpoint );
        }
    }

    /**
     * True when a get/post/put/delete result is a failure.
     */
    public static function is_error( $response ) {
        return ! is_object( $response ) || ! empty( $response->errors );
    }

    /**
     * Flattens Constellix's errors (a list of strings, or field => messages)
     * into one line.
     */
    public static function error_text( $response ) {
        if ( ! is_object( $response ) || empty( $response->errors ) ) {
            return '';
        }
        $parts = [];
        foreach ( (array) $response->errors as $key => $value ) {
            $value   = is_array( $value ) || is_object( $value ) ? implode( ' and ', array_map( 'strval', (array) $value ) ) : (string) $value;
            $parts[] = is_string( $key ) ? "$key: $value" : $value;
        }
        return implode( '; ', $parts );
    }

    /**
     * A message fit for the panel. An outage says so plainly and reassures
     * that the live zone is unaffected (the nameservers keep answering when
     * the API is down); a rejected request passes Constellix's reason on.
     *
     * @param mixed  $response A failure from get/post/put/delete.
     * @param string $action   What was being attempted, e.g. "load DNS records".
     */
    public static function user_message( $response, $action ) {
        if ( ! is_object( $response ) || ! empty( $response->unavailable ) ) {
            return "We could not reach our DNS provider (Constellix), so we could not $action. "
                . "Your existing DNS records are unaffected and still resolving. Please try again in a few minutes.";
        }
        $detail = self::error_text( $response );
        return "Could not $action." . ( $detail ? " Constellix said: $detail" : '' );
    }

    /**
     * The REST status a failure should surface as.
     */
    public static function rest_status( $response ) {
        return ( ! is_object( $response ) || ! empty( $response->unavailable ) ) ? 503 : 400;
    }

    public static function get( $endpoint, $parameters = [] ) {

        if ( ! self::endpoint_is_safe( $endpoint ) ) {
            return null;
        }
        if ( ! self::configured() ) {
            return self::failure( 0, [ self::MISSING_KEYS ] );
        }
        $args      = [
            'timeout' => 120,
            'headers' => self::headers(),
        ];
        $url    = "https://api.dns.constellix.com/v4/$endpoint";
        if ( ! empty( $parameters ) ) {
            $url .= "?" . http_build_query( $parameters );
        }
        return self::result( wp_remote_get( $url, $args ), 'GET', $endpoint );
    }

    /**
     * Performs a GET request and returns the raw response with headers and body.
     *
     * @param string $endpoint The API endpoint (e.g., 'domains').
     * @param array $parameters Optional query parameters.
     * @return object|WP_Error An object with 'headers' and 'body' properties, or WP_Error on failure.
     */
    public static function get_raw( $endpoint, $parameters = [] ) {

        if ( ! self::endpoint_is_safe( $endpoint ) ) {
            return null;
        }
        if ( ! self::configured() ) {
            return new \WP_Error( 'constellix_missing_keys', self::MISSING_KEYS );
        }
        $args      = [
            'timeout' => 120,
            'headers' => self::headers(),
        ];
        $url    = "https://api.dns.constellix.com/v4/$endpoint";
        if ( ! empty( $parameters ) ) {
            $url .= "?" . http_build_query( $parameters );
        }
        
        $remote = wp_remote_get( $url, $args );
    
        if ( is_wp_error( $remote ) ) {
            return $remote; // Return the full WP_Error object for better debugging
        } else {
            // Success: return an object with headers and the decoded body
            return (object) [
                'headers' => wp_remote_retrieve_headers( $remote ),
                'body'    => json_decode( wp_remote_retrieve_body( $remote ) )
            ];
        }
    }

    public static function post( $endpoint, $parameters = [] ) {

        if ( ! self::endpoint_is_safe( $endpoint ) ) {
            return null;
        }
        if ( ! self::configured() ) {
            return self::failure( 0, [ self::MISSING_KEYS ] );
        }

        $args      = [
            'timeout' => 120,
            'headers' => self::headers(),
            'body'    => json_encode( $parameters ),
            'method'  => 'POST',
        ];
        $result = self::result( wp_remote_post( "https://api.dns.constellix.com/v4/$endpoint", $args ), 'POST', $endpoint );
        self::changed( 'POST', $endpoint, ! self::is_error( $result ) );
        return $result;
    }

    /**
     * Performs a POST request and returns the raw response with headers and body.
     */
    public static function post_raw( $endpoint, $parameters = [] ) {

        if ( ! self::endpoint_is_safe( $endpoint ) ) {
            return null;
        }
        if ( ! self::configured() ) {
            return new \WP_Error( 'constellix_missing_keys', self::MISSING_KEYS );
        }
        $args      = [
            'timeout' => 120,
            'headers' => self::headers(),
            'body'    => json_encode( $parameters ),
            'method'  => 'POST',
        ];
        
        $remote = wp_remote_post( "https://api.dns.constellix.com/v4/$endpoint", $args );
        if ( ! is_wp_error( $remote ) ) {
            $code = (int) wp_remote_retrieve_response_code( $remote );
            self::changed( $args['method'], $endpoint, $code >= 200 && $code < 300 );
        }
    
        if ( is_wp_error( $remote ) ) {
            return $remote;
        } else {
            return (object) [
                'headers' => wp_remote_retrieve_headers( $remote ),
                'body'    => json_decode( wp_remote_retrieve_body( $remote ) )
            ];
        }
    }
    
    public static function put( $endpoint, $parameters ) {

        if ( ! self::endpoint_is_safe( $endpoint ) ) {
            return null;
        }
        if ( ! self::configured() ) {
            return self::failure( 0, [ self::MISSING_KEYS ] );
        }
    
        $args      = [
            'timeout' => 120,
            'headers' => self::headers(),
            'body'    => json_encode( $parameters ),
            'method'  => 'PUT',
        ];
        $result = self::result( wp_remote_post( "https://api.dns.constellix.com/v4/$endpoint", $args ), 'PUT', $endpoint );
        self::changed( 'PUT', $endpoint, ! self::is_error( $result ) );
        return $result;
    }

    /**
     * Performs a PUT request and returns the raw response with headers and body.
     */
    public static function put_raw( $endpoint, $parameters ) {

        if ( ! self::endpoint_is_safe( $endpoint ) ) {
            return null;
        }
        if ( ! self::configured() ) {
            return new \WP_Error( 'constellix_missing_keys', self::MISSING_KEYS );
        }
        $args      = [
            'timeout' => 120,
            'headers' => self::headers(),
            'body'    => json_encode( $parameters ),
            'method'  => 'PUT',
        ];

        $remote = wp_remote_post( "https://api.dns.constellix.com/v4/$endpoint", $args );
        if ( ! is_wp_error( $remote ) ) {
            $code = (int) wp_remote_retrieve_response_code( $remote );
            self::changed( $args['method'], $endpoint, $code >= 200 && $code < 300 );
        }
    
        if ( is_wp_error( $remote ) ) {
            return $remote;
        } else {
            return (object) [
                'headers' => wp_remote_retrieve_headers( $remote ),
                'body'    => json_decode( wp_remote_retrieve_body( $remote ) )
            ];
        }
    }
    
    public static function delete( $endpoint ) {

        if ( ! self::endpoint_is_safe( $endpoint ) ) {
            return null;
        }
        if ( ! self::configured() ) {
            return self::failure( 0, [ self::MISSING_KEYS ] );
        }
    
        $args      = [
            'timeout' => 120,
            'headers' => self::headers(),
            'method'  => 'DELETE',
        ];
        $result = self::result( wp_remote_post( "https://api.dns.constellix.com/v4/$endpoint", $args ), 'DELETE', $endpoint );
        self::changed( 'DELETE', $endpoint, $result === null || ! self::is_error( $result ) );
        if ( $result === null ) {
            // 204 No Content.
            return (object) [ "message" => "Record deleted" ];
        }
        return $result;
    }

    /**
     * Performs a DELETE request and returns the raw response with headers and body.
     */
    public static function delete_raw( $endpoint ) {

        if ( ! self::endpoint_is_safe( $endpoint ) ) {
            return null;
        }
        if ( ! self::configured() ) {
            return new \WP_Error( 'constellix_missing_keys', self::MISSING_KEYS );
        }
        $args      = [
            'timeout' => 120,
            'headers' => self::headers(),
            'method'  => 'DELETE',
        ];

        $remote = wp_remote_post( "https://api.dns.constellix.com/v4/$endpoint", $args );
        if ( ! is_wp_error( $remote ) ) {
            $code = (int) wp_remote_retrieve_response_code( $remote );
            self::changed( $args['method'], $endpoint, $code >= 200 && $code < 300 );
        }
    
        if ( is_wp_error( $remote ) ) {
            return $remote;
        } else {
            return (object) [
                'headers' => wp_remote_retrieve_headers( $remote ),
                'body'    => json_decode( wp_remote_retrieve_body( $remote ) )
            ];
        }
    }

    public static function all( $endpoint ) {

        if ( ! self::endpoint_is_safe( $endpoint ) ) {
            return null;
        }
        if ( ! self::configured() ) {
            return [];
        }
         // Load Constellix domains from transient
         $constellix_domains = get_transient( 'constellix_all_domains' );

         // If empty then update transient with large remote call
         if ( empty( $constellix_domains ) ) {

            $domains  = [];
            $response = self::get( $endpoint, [ "perPage" => 100 ] );
            // Check for rate limit error on first call
            if ( is_object( $response ) && isset( $response->http_status ) && $response->http_status === 429 ) {
                error_log("CaptainCore: Constellix::all rate-limited on initial pull.");
                return []; // Return empty array to avoid errors
            }
            if ( !is_object($response) || !isset($response->data) ) {
                error_log("CaptainCore: Constellix::all received invalid response on initial pull: " . json_encode($response));
                return []; // Return empty array
            }

            $domains  = array_merge( $domains, $response->data );
            $page     = $response->meta->pagination->currentPage;
            $total    = $response->meta->pagination->total;

            if ( ! empty( $response->meta->pagination ) ) {
                do {
                    $page++;
                    $response = self::get( $endpoint, [ "page" => $page, "perPage" => 100 ] );
                    if ( self::is_error( $response ) ) {
                        // Hand back what arrived, but do not cache a partial list.
                        return $domains;
                    }
                    if ( ! empty( $response->data ) ) {
                        $domains  = array_merge( $domains, $response->data );
                    }
                } while ( $total > ( $page * 100 ) );
            }
            set_transient( 'constellix_all_domains', $domains, HOUR_IN_SECONDS );
        }
        return get_transient( 'constellix_all_domains' );
    }

}