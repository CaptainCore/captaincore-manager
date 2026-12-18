<?php 

namespace CaptainCore\Providers;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Kinsta {

    /**
     * Whether this context may spend the key held on a provider row.
     *
     * Provider ids reach this class from site rows and request bodies, and each
     * row holds an API key for someone's Kinsta account, so a row that is
     * neither the caller's nor the shared house row must not be used on their
     * behalf. WP-CLI and cron have no current user and legitimately walk every
     * row.
     *
     * A call about one site may also use that site's own row when the caller
     * can reach the site: a customer's teammate deploying a site that lives on
     * the customer's Kinsta connection (pass the site record as $site). The
     * same goes for a provider action the caller started (pass the action
     * row), whose provider was taken from a site record when it was queued.
     * Calls where the caller names the row (a new site, listing a company's
     * sites) pass no context and keep the owner-only rule.
     *
     * @param object|null $provider
     * @param object|null $context A site record or a provider action row.
     * @return bool
     */
    private static function provider_is_usable( $provider, $context = null ) {
        if ( empty( $provider ) || $provider->provider !== 'kinsta' ) {
            return false;
        }
        if ( ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() ) {
            return true;
        }
        if ( (int) $provider->user_id === 0 ) {
            return true;
        }
        if ( ( new \CaptainCore\User )->is_admin() ) {
            return true;
        }
        if ( (int) $provider->user_id === get_current_user_id() ) {
            return true;
        }
        if ( is_object( $context ) && (int) ( $context->provider_id ?? 0 ) === (int) $provider->provider_id ) {
            if ( ! empty( $context->provider_action_id ) ) {
                return (int) ( $context->user_id ?? 0 ) === get_current_user_id();
            }
            if ( ! empty( $context->site_id ) ) {
                return (bool) captaincore_verify_permissions( $context->site_id );
            }
        }
        return false;
    }

    public static function credentials( $record = "", $provider_id = "", $context = null ) {
        $credentials = ( new \CaptainCore\Provider( "kinsta" ) )->credentials();
        if ( ! empty( $provider_id ) ) {
            $provider = \CaptainCore\Providers::get( $provider_id );
            if ( ! self::provider_is_usable( $provider, $context ) ) {
                return $record === "" ? [] : null;
            }
            $credentials = ! empty( $provider->credentials ) ? json_decode( $provider->credentials ) : [];
        }
        if ( $record == "" ) {
            return $credentials;
        }
        foreach( $credentials as $credential ) {
            if ( $credential->name == $record ) {
                return $credential->value;
            }
        }
    }

    /**
     * Point Remote\Kinsta at the API key of one provider row (empty = the house
     * connection). Remote\Kinsta keeps the key in a static, so a call that did
     * not set it went out with whatever key an earlier call left there, or the
     * house key, and sites on a customer-owned Kinsta connection failed with
     * permission errors. Every site-scoped call sets it from the site's row.
     */
    public static function use_provider( $provider_id = "", $context = null ) {
        \CaptainCore\Remote\Kinsta::setApiKey( self::credentials( "api", $provider_id, $context ) );
    }

    // The key of a site's own Kinsta connection, for a caller who can reach
    // the site (see provider_is_usable).
    public static function use_site_provider( $site ) {
        self::use_provider( $site->provider_id ?? "", $site );
    }

    public static function list() {
        $providers = [];
        $user      = (object) ( new \CaptainCore\User )->fetch();
        if ( ( new \CaptainCore\User )->is_admin() ) {
            $providers = \CaptainCore\Providers::where( ["provider" => "kinsta" ] );
        }
        if ( empty( $providers ) ) {
            $providers_admin = \CaptainCore\Providers::where( [ "provider" => "kinsta", "user_id" => "0" ] );
            $providers_user  = \CaptainCore\Providers::where( [ "provider" => "kinsta", "user_id" => $user->user_id ] );
            $providers       = array_merge($providers_admin, $providers_user);
        }
        $filteredProviders = array_map(function($provider) {
            $name = $provider->name . " " . $provider->provider;
            return [
                'provider_id' => $provider->provider_id,
                'provider'    => $provider->provider,
                'name'        => $provider->name
            ];
        }, $providers);

        return $filteredProviders;
    }

    public static function list_sites( $record = "", $provider_id = "" ) {
        $providers = self::list();
        $providers_with_sites = [];
        $is_admin  = ( new \CaptainCore\User )->is_admin();
        foreach( $providers as $provider ) {
            if ( $provider['provider_id'] == 1 ) {
                continue;
            }
            // The house rows point at the account every customer's site lives
            // in, so its inventory is not a customer's to receive. list() still
            // offers those providers for provisioning, which does not need the
            // site list.
            $row = \CaptainCore\Providers::get( $provider['provider_id'] );
            if ( ! $is_admin && ( empty( $row ) || (int) $row->user_id === 0 ) ) {
                continue;
            }
            $api_key = self::credentials("api", $provider['provider_id']);
            \CaptainCore\Remote\Kinsta::setApiKey( $api_key );
            $response = \CaptainCore\Remote\Kinsta::get( "sites?company=". self::credentials("company_id", $provider['provider_id']) );
            $sites = ! empty( $response->company->sites ) ? $response->company->sites : [];
            $providers_with_sites[$provider['provider_id']] = $sites;
        }
        return $providers_with_sites;
    }

    public static function fetch_remote_sites( $provider_id = "" ) {
        $api_key    = self::credentials( "api", $provider_id );
        $company_id = self::credentials( "company_id", $provider_id );

        if ( empty( $api_key ) || empty( $company_id ) ) {
            return [];
        }

        \CaptainCore\Remote\Kinsta::setApiKey( $api_key );
        $response = \CaptainCore\Remote\Kinsta::get( "sites?company={$company_id}" );

        if ( empty( $response->company->sites ) ) {
            return [];
        }

        $sites = [];
        foreach ( $response->company->sites as $kinsta_site ) {
            $sites[] = [
                'remote_id' => $kinsta_site->id,
                'name'      => $kinsta_site->display_name,
                'label'     => $kinsta_site->display_name,
                'slug'      => $kinsta_site->name ?? '',
                'status'    => $kinsta_site->status ?? 'active',
            ];
        }
        return $sites;
    }

    /**
     * Fetch all environments for a remote Kinsta site, normalized for local use.
     *
     * Returns one entry per environment with the same field names used in
     * wp_captaincore_environments (Production/Staging label, address, port,
     * username, password, home_directory) so callers can diff against local rows
     * directly.
     *
     * @param string $remote_site_id Kinsta site UUID
     * @param string $provider_id    CaptainCore provider id (defaults to primary Kinsta)
     * @return array|\WP_Error
     */
    public static function fetch_remote_environments( $remote_site_id = "", $provider_id = "", $site_id = 0 ) {
        if ( empty( $remote_site_id ) ) {
            return new \WP_Error( 'kinsta_missing_remote_id', 'Remote Kinsta site id is required' );
        }

        $api_key = self::credentials( "api", $provider_id );
        if ( empty( $api_key ) ) {
            return new \WP_Error( 'kinsta_missing_api_key', 'Kinsta API key not configured for this provider' );
        }

        \CaptainCore\Remote\Kinsta::setApiKey( $api_key );

        $site_response = \CaptainCore\Remote\Kinsta::get( "sites/{$remote_site_id}" );
        if ( empty( $site_response->site ) ) {
            $message = $site_response->message ?? 'Kinsta site not found';
            return new \WP_Error( 'kinsta_site_not_found', "Kinsta site lookup failed: {$message}" );
        }
        $username = $site_response->site->name ?? '';

        $environments_response = \CaptainCore\Remote\Kinsta::get( "sites/{$remote_site_id}/environments" );
        if ( empty( $environments_response->site->environments ) ) {
            return new \WP_Error( 'kinsta_no_environments', 'No environments returned from Kinsta' );
        }

        $environments = [];
        $names        = self::link_map( (int) $site_id, $environments_response->site->environments );
        foreach ( $environments_response->site->environments as $env ) {
            // A premium environment used to be labelled Staging too, and the
            // last one won: Staging's record took its address and port.
            $label  = $names[ (string) $env->id ] ?? 'Production';
            $remote = [
                'remote_id'      => $env->id,
                'environment'    => $label,
                'address'        => $env->ssh_connection->ssh_ip->external_ip ?? '',
                'port'           => (string) ( $env->ssh_connection->ssh_port ?? '' ),
                'username'       => $username,
                'password'       => '',
                'home_directory' => $env->web_root ?? '',
            ];

            $password_response = \CaptainCore\Remote\Kinsta::get( "sites/environments/{$env->id}/ssh/password" );
            $remote['password'] = $password_response->environment->sftp_password ?? '';

            $environments[] = $remote;
        }
        return $environments;
    }

    public static function enrich_imported_site( $site_id, $remote_site, $provider_id = "" ) {
        $remote_site = (object) $remote_site;

        $api_key = self::credentials( "api", $provider_id );

        \CaptainCore\Remote\Kinsta::setApiKey( $api_key );

        $site_response = \CaptainCore\Remote\Kinsta::get( "sites/{$remote_site->remote_id}" );
        $username      = $site_response->site->name ?? '';

        $response = \CaptainCore\Remote\Kinsta::get( "sites/{$remote_site->remote_id}/environments" );

        if ( empty( $response->site->environments ) ) {
            return;
        }

        $company_id = self::credentials( "company_id", $provider_id );

        foreach ( $response->site->environments as $kinsta_environment ) {
            if ( $kinsta_environment->name == "live" ) {
                $address        = $kinsta_environment->ssh_connection->ssh_ip->external_ip ?? '';
                $port           = $kinsta_environment->ssh_connection->ssh_port ?? '';
                $home_url       = $kinsta_environment->primaryDomain->name ?? '';
                $home_directory = $kinsta_environment->web_root ?? '';
                $core           = $kinsta_environment->wordpress_version ?? '';

                $password_response = \CaptainCore\Remote\Kinsta::get( "sites/environments/{$kinsta_environment->id}/ssh/password" );
                $password          = $password_response->environment->sftp_password ?? '';

                $visits         = '';
                $timeframe_end   = gmdate( 'Y-m-d' ) . 'T23:59:59.999Z';
                $timeframe_start = gmdate( 'Y-m-d', strtotime( '-30 days' ) ) . 'T00:00:00.000Z';
                $visits_response = \CaptainCore\Remote\Kinsta::get( "sites/environments/{$kinsta_environment->id}/analytics/visits?company_id={$company_id}&timeframe_start={$timeframe_start}&timeframe_end={$timeframe_end}" );
                if ( ! empty( $visits_response->analytics->analytics_response->data[0]->total ) ) {
                    $visits = $visits_response->analytics->analytics_response->data[0]->total;
                }

                $environments = ( new \CaptainCore\Environments )->where( [ "site_id" => $site_id ] );
                foreach ( $environments as $env ) {
                    if ( $env->environment === 'Production' ) {
                        ( new \CaptainCore\Environments )->update( [
                            'address'        => $address,
                            'username'       => $username,
                            'password'       => $password,
                            'port'           => $port,
                            'home_url'       => $home_url,
                            'home_directory' => $home_directory,
                            'core'           => $core,
                            'visits'         => $visits,
                        ], [ 'environment_id' => $env->environment_id ] );
                    }
                }
                break;
            }
        }
    }

    // Checks that the connection's API key can read its Kinsta company.
    public static function verify( $provider_id = "" ) {
        return ! empty( self::company_users( $provider_id ) );
    }

    // Builds and sends the Kinsta create request (WordPress, empty or clone). Shared
    // by the initial create, the rate-limit re-post, and the one-shot retry
    // after an operation "failed in the background" — keep the payloads here
    // so the three callers cannot drift apart.
    public static function create_site_request( $site ) {
        $site        = (object) $site;
        $company_id  = self::credentials("company_id");
        $username    = self::credentials("username");

        self::use_provider( $site->provider_id ?? "" );
        if ( ! empty( $site->provider_id ) ) {
            $company_id  = self::credentials("company_id", $site->provider_id);
            $username    = self::credentials("username", $site->provider_id);
        }

        if ( ! empty( $site->clone_site_id ) ) {
            $environments   = \CaptainCore\Remote\Kinsta::get( "sites/{$site->clone_site_id}/environments" );
            $environment_id = $environments->site->environments[0]->id ?? "";
            foreach( $environments->site->environments ?? [] as $environment ) {
                if ( $environment->name == "live" ) {
                    $environment_id = $environment->id;
                }
            }
            return \CaptainCore\Remote\Kinsta::post( "sites/clone", [
                "company"       => $company_id,
                "display_name"  => $site->name,
                "source_env_id" => $environment_id,
            ] );
        }

        // An empty site (no WordPress, for a migration or a site built
        // elsewhere): Kinsta's dedicated endpoint, which answers with an
        // operation_id like the WordPress create.
        if ( ( $site->start ?? '' ) === 'empty' ) {
            return \CaptainCore\Remote\Kinsta::post( "sites/plain", [
                "company"      => $company_id,
                "display_name" => $site->name,
                "region"       => $site->datacenter,
            ] );
        }

        return \CaptainCore\Remote\Kinsta::post( "sites", [
            "company"                => $company_id,
            "display_name"           => $site->name,
            "region"                 => $site->datacenter,
            "is_subdomain_multisite" => false,
            "install_mode"           => "new",
            "admin_email"            => get_option( 'admin_email' ),
            // Letters and digits only. Kinsta's background install rejects a
            // password with quotes or backslashes, and json_encode() sends any
            // "/" as "\/", so a symbol set fails about one create in four.
            "admin_password"         => wp_generate_password( 32, false ),
            "admin_user"             => $username,
            "is_multisite"           => false,
            "site_title"             => $site->name,
            "woocommerce"            => false,
            "wordpressseo"           => false,
            "wp_language"            => "en_US"
        ] );
    }

    public static function new_site( $site ) {
        $site          = (object) $site;
        $response      = self::create_site_request( $site );
        $site->command = "new-site";
        $site->intial_response = $response;
        // Refused outright (not rate-limited, which check() retries): no job to
        // track, so hand Kinsta's own words back to the dialog instead of an
        // operation id of null and a job that never moves.
        $rate_limited = ( $response->message ?? '' ) == "Too many requests, please try again later.";
        if ( empty( $response->operation_id ) && ! $rate_limited ) {
            $why = self::error_message( $response, 'Kinsta did not accept the request.' );
            error_log( "CaptainCore new-site: Kinsta refused {$site->name}: $why" );
            \CaptainCore\ActivityLog::log( 'failed', 'site', null, $site->domain ?? $site->name, "Kinsta refused the new site {$site->name}: $why", [], $site->account_id ?? null );
            return new \WP_Error( 'kinsta_refused', "Kinsta could not create the site: $why", [ 'status' => 502 ] );
        }
        $site->message = ! empty( $site->clone_site_id )
            ? "Creating site $site->name at Kinsta via site clone"
            : ( ( $site->start ?? '' ) === 'empty'
                ? "Creating empty site $site->name (no WordPress) at Kinsta datacenter $site->datacenter"
                : "Creating site $site->name at Kinsta datacenter $site->datacenter" );

        // No customer named: create the site's account now rather than when
        // the chain links the site minutes later, so DNS zones and invites can
        // go to it straight away. run() passes customer_id on to Site::create,
        // which then skips making its own. A refused request gets no account;
        // a rate-limited one is retried by check(), so it does.
        // customer_created marks the id as server-made so run() can hand it to
        // Site::create as trusted; never take it from the request.
        unset( $site->customer_created );
        $customer_name = "";
        $accepted      = ! empty( $response->operation_id ) || ( $response->message ?? '' ) == "Too many requests, please try again later.";
        if ( $accepted && empty( $site->customer_id ) ) {
            $customer_name     = empty( $site->domain ) ? "{$site->name}.kinsta.cloud" : $site->domain;
            $site->customer_id      = \CaptainCore\Site::create_customer_account( $customer_name );
            $site->customer_created = true;
        }

        self::add_action( $response->operation_id ?? "", $site );
        return [
            "operation_id"  => $response->operation_id ?? null,
            "customer_id"   => empty( $customer_name ) ? null : $site->customer_id,
            "customer_name" => $customer_name,
        ];
    }

    /**
     * Kick off a downloadable backup on every environment of a Kinsta site.
     *
     * Runs from the hard-delete path (captaincore_site_delete_func) so a last
     * full snapshot is generated at Kinsta before an operator removes the site
     * in MyKinsta. Nothing here deletes anything: the delete path only drops
     * CaptainCore rows, and Kinsta emails the download link when the backup
     * is ready. A failed request never blocks the delete; the per-environment
     * outcome is returned so the caller can report it.
     *
     * @param int $site_id
     * @return array One row per environment: environment, env_id, ok, operation_id, message.
     */
    public static function request_final_backups( $site_id ) {
        $site = ( new \CaptainCore\Sites )->get( $site_id );
        if ( empty( $site ) || $site->provider !== 'kinsta' || empty( $site->provider_site_id ) ) {
            return [];
        }

        $api_key = self::credentials( "api", $site->provider_id, $site );
        if ( empty( $api_key ) ) {
            return [ [ 'environment' => '', 'env_id' => '', 'ok' => false, 'operation_id' => '', 'message' => 'No usable Kinsta API key for this site\'s provider connection' ] ];
        }
        \CaptainCore\Remote\Kinsta::setApiKey( $api_key );

        $response = \CaptainCore\Remote\Kinsta::get( "sites/{$site->provider_site_id}/environments" );
        if ( empty( $response->site->environments ) ) {
            $message = ! empty( $response->message ) ? $response->message : 'Could not list environments at Kinsta';
            return [ [ 'environment' => '', 'env_id' => '', 'ok' => false, 'operation_id' => '', 'message' => $message ] ];
        }

        $results = [];
        foreach ( $response->site->environments as $environment ) {
            if ( empty( $environment->id ) ) {
                continue;
            }
            $name   = ( $environment->name === 'live' ) ? 'production' : $environment->name;
            $result = \CaptainCore\Remote\Kinsta::post( "sites/environments/{$environment->id}/downloadable-backups" );
            $ok     = ! empty( $result->operation_id ) || ( isset( $result->status ) && (int) $result->status === 202 );
            $results[] = [
                'environment'  => $name,
                'env_id'       => $environment->id,
                'ok'           => $ok,
                'operation_id' => $result->operation_id ?? '',
                'message'      => ! empty( $result->message ) ? $result->message : ( $result === false ? 'Request to Kinsta failed' : '' ),
            ];
        }
        return $results;
    }

    // Kinsta's reason for a refused call, from the shapes its API answers with
    // ({message}, {data: {message}}, {errors: [...]}, validation details).
    public static function error_message( $response, $fallback = 'Kinsta did not answer.' ) {
        if ( $response === false || $response === null ) {
            return 'Could not reach Kinsta.';
        }
        $r     = json_decode( wp_json_encode( $response ), true );
        $parts = [];
        foreach ( [ $r['data']['message'] ?? '', $r['message'] ?? '', $r['error'] ?? '' ] as $m ) {
            if ( is_string( $m ) && $m !== '' && ! in_array( $m, $parts, true ) ) {
                $parts[] = $m;
            }
        }
        foreach ( (array) ( $r['errors'] ?? $r['data']['errors'] ?? [] ) as $k => $e ) {
            $e = is_array( $e ) ? ( $e['message'] ?? implode( ' ', array_filter( $e, 'is_string' ) ) ) : $e;
            if ( is_string( $e ) && $e !== '' ) {
                $parts[] = ( is_string( $k ) ? "$k: " : '' ) . $e;
            }
        }
        $text = trim( implode( ' ', $parts ) );
        return $text !== '' ? wp_strip_all_tags( $text ) : $fallback;
    }

    // One Kinsta environment's own SFTP password. A site's environments share
    // live's SFTP username but each has its own password, so a new staging or
    // premium row must not take Production's. Empty when Kinsta does not
    // answer, and callers then fall back to Production's.
    public static function sftp_password( $kinsta_env_id ) {
        if ( empty( $kinsta_env_id ) ) {
            return '';
        }
        $response = \CaptainCore\Remote\Kinsta::get( "sites/environments/{$kinsta_env_id}/ssh/password" );
        return (string) ( $response->environment->sftp_password ?? '' );
    }

    public static function environments( $kinsta_id ) {
        $response = \CaptainCore\Remote\Kinsta::get( "sites/$kinsta_id/environments" );
        return $response->site->environments ?? false;
    }

    /**
     * Which CaptainCore environment each of a site's Kinsta environments is,
     * by Kinsta environment id. Kinsta's `name` says little (live, or staging
     * for the standard environment and every premium one alike); the id is
     * the link, kept in the environment's details as `kinsta_env_id`.
     *   1. A local environment that recorded its Kinsta id keeps it.
     *   2. Older rows: Production is live, Staging is the standard
     *      (non-premium) staging environment, whatever it is called now.
     *   3. The standard staging environment is Staging; a premium one is
     *      named after what MyKinsta shows, as one word ("Dev site" is
     *      "Devsite"), numbered when taken (a premium "Staging" is Staging2);
     *      a local row of that name not yet linked is the same environment.
     * With no site id, only rule 3 applies (live is Production).
     */
    public static function link_map( $site_id, $kinsta_envs ) {
        $envs  = is_array( $kinsta_envs ) ? array_values( $kinsta_envs ) : [];
        $by_id = [];
        foreach ( $envs as $e ) {
            $by_id[ (string) ( $e->id ?? '' ) ] = $e;
        }
        $all    = $site_id ? \CaptainCore\Environments::fetch_environments( $site_id ) : [];
        $map    = [];
        $used   = [];
        // Environments hosted outside Kinsta (our own servers or external SSH
        // boxes with a per-environment provider) are never Kinsta's, but their
        // names are taken: a premium "Development" beside ours is Development2.
        $locals = [];
        $site   = $site_id ? \CaptainCore\Sites::get( (int) $site_id ) : null;
        foreach ( $all as $l ) {
            if ( \CaptainCore\Environments::host( $l, $site ) !== 'kinsta' ) {
                $used[ strtolower( $l->environment ) ] = true;
            } else {
                $locals[] = $l;
            }
        }
        $claim  = function ( $kid, $name ) use ( &$map, &$used ) {
            $map[ $kid ] = $name;
            $used[ strtolower( $name ) ] = true;
        };
        foreach ( $locals as $l ) {
            $kid = (string) ( ( json_decode( (string) $l->details ) ?: new \stdClass() )->kinsta_env_id ?? '' );
            if ( $kid !== '' && isset( $by_id[ $kid ] ) && ! isset( $map[ $kid ] ) ) {
                $claim( $kid, $l->environment );
            }
        }
        $kind = function ( $e ) {
            $n = strtolower( (string) ( $e->name ?? '' ) );
            return $n === 'live' ? 'live' : ( empty( $e->is_premium ) && $n === 'staging' ? 'standard' : 'premium' );
        };
        foreach ( $locals as $l ) {
            if ( isset( $used[ strtolower( $l->environment ) ] ) ) {
                continue;
            }
            $want = [ 'production' => 'live', 'staging' => 'standard' ][ strtolower( $l->environment ) ] ?? '';
            foreach ( $want ? $envs : [] as $e ) {
                if ( ! isset( $map[ (string) $e->id ] ) && $kind( $e ) === $want ) {
                    $claim( (string) $e->id, $l->environment );
                    break;
                }
            }
        }
        $local_by_name = [];
        foreach ( $locals as $l ) {
            $local_by_name[ strtolower( $l->environment ) ] = $l->environment;
        }
        // Live, then the standard staging, then premium ones in Kinsta's order.
        $order = [ 'live' => 0, 'standard' => 1, 'premium' => 2 ];
        usort( $envs, function ( $a, $b ) use ( $kind, $order ) { return $order[ $kind( $a ) ] <=> $order[ $kind( $b ) ]; } );
        foreach ( $envs as $e ) {
            $kid = (string) ( $e->id ?? '' );
            if ( isset( $map[ $kid ] ) ) {
                continue;
            }
            if ( $kind( $e ) === 'live' ) {
                $label = 'Production';
            } elseif ( $kind( $e ) === 'standard' ) {
                // Staging is always Kinsta's standard staging environment,
                // whatever MyKinsta calls it: Link staging, deploy to staging
                // and swap all act on that one.
                $label = 'Staging';
            } else {
                $label = preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $e->display_name ?? '' ) );
                if ( $label === '' ) {
                    $label = $kind( $e ) === 'standard' ? 'Staging' : 'Env';
                }
                if ( ! ctype_alpha( $label[0] ) ) {
                    $label = 'Env' . $label;
                }
                $label = \CaptainCore\Environments::display_name( substr( $label, 0, 18 ) );
                if ( ! \CaptainCore\Environments::valid_name( $label ) || in_array( strtolower( $label ), [ 'production', 'live' ], true ) ) {
                    $label = 'Env';
                }
            }
            // A local row of this name not yet linked is this environment.
            if ( isset( $local_by_name[ strtolower( $label ) ] ) && ! isset( $used[ strtolower( $label ) ] ) ) {
                $claim( $kid, $local_by_name[ strtolower( $label ) ] );
                continue;
            }
            $base = $label;
            for ( $i = 2; isset( $used[ strtolower( $label ) ] ); $i++ ) {
                $label = substr( $base, 0, 18 ) . $i;
            }
            $claim( $kid, $label );
        }
        return $map;
    }

    /** CaptainCore names by Kinsta environment id, with no site to consult. */
    public static function environment_names( $kinsta_envs ) {
        return self::link_map( 0, $kinsta_envs );
    }

    /** The Kinsta environment a CaptainCore environment name stands for, or null. */
    public static function match_environment( $kinsta_envs, $cc_name, $site_id = 0 ) {
        $map = self::link_map( $site_id, $kinsta_envs );
        foreach ( (array) $kinsta_envs as $env ) {
            if ( strcasecmp( $map[ (string) ( $env->id ?? '' ) ] ?? '', trim( (string) $cc_name ) ) === 0 ) {
                return $env;
            }
        }
        return null;
    }

    /** Record which Kinsta environment a CaptainCore environment is. */
    public static function remember_link( $environment, $kinsta_env_id ) {
        $d = json_decode( (string) $environment->details ) ?: new \stdClass();
        if ( ( $d->kinsta_env_id ?? '' ) === (string) $kinsta_env_id ) {
            return;
        }
        $d->kinsta_env_id = (string) $kinsta_env_id;
        ( new \CaptainCore\Environments )->update( [ 'details' => wp_json_encode( $d ) ], [ 'environment_id' => $environment->environment_id ] );
    }

    /**
     * Track a site's premium Kinsta environments as environments of the site,
     * under the names link_map gives them, with Kinsta's address and port for
     * each and the site's shared SFTP login. The standard staging environment
     * stays an explicit Link (connect_staging). Every environment matched to
     * Kinsta has its Kinsta id recorded. Returns the names added.
     */
    public static function connect_premium_environments( $site_id ) {
        $site = ( new \CaptainCore\Sites )->get( $site_id );
        if ( empty( $site->provider_site_id ) ) {
            return [];
        }
        $production = \CaptainCore\Environments::for_site( $site_id, 'Production' );
        if ( ! $production ) {
            return [];
        }
        self::use_site_provider( $site );
        $response = \CaptainCore\Remote\Kinsta::get( "sites/{$site->provider_site_id}/environments" );
        $kinsta   = $response->site->environments ?? null;
        if ( ! is_array( $kinsta ) ) {
            return [];
        }
        $map   = self::link_map( $site_id, $kinsta );
        $added = [];
        $now   = date( 'Y-m-d H:i:s' );
        foreach ( $kinsta as $env ) {
            $label = $map[ (string) $env->id ] ?? '';
            if ( $label === '' ) {
                continue;
            }
            $local = \CaptainCore\Environments::for_site( $site_id, $label );
            if ( $local ) {
                self::remember_link( $local, $env->id );
                continue;
            }
            if ( strtolower( (string) $env->name ) === 'live' || empty( $env->is_premium ) ) {
                continue;
            }
            ( new \CaptainCore\Environments )->insert( [
                'site_id'                 => $site_id,
                'created_at'              => $now,
                'updated_at'              => $now,
                'environment'             => $label,
                'address'                 => $env->ssh_connection->ssh_ip->external_ip ?? '',
                'username'                => $production->username,
                'password'                => self::sftp_password( $env->id ) ?: $production->password,
                'protocol'                => $production->protocol,
                'port'                    => (string) ( $env->ssh_connection->ssh_port ?? '' ),
                'home_directory'          => $production->home_directory,
                'database_username'       => $production->database_username,
                'database_password'       => '',
                'offload_enabled'         => '',
                'offload_access_key'      => '',
                'offload_secret_key'      => '',
                'offload_bucket'          => '',
                'offload_path'            => '',
                'monitor_enabled'         => 0,
                'updates_enabled'         => 0,
                'updates_exclude_plugins' => '',
                'updates_exclude_themes'  => '',
                'details'                 => wp_json_encode( [ 'kinsta_env_id' => (string) $env->id ] ),
            ] );
            $added[] = $label;
        }
        if ( $added ) {
            \CaptainCore\Sites::update_environments_cache( $site_id );
            \CaptainCore\ActivityLog::log( 'updated', 'site', $site_id, $site->name, 'Linked Kinsta environments: ' . implode( ', ', $added ) );
            self::push_site_to_cli( $site_id );
        }
        return $added;
    }

    public static function connect_staging( $site_id ) {
        $site         = ( new \CaptainCore\Sites )->get( $site_id );
        $environments = ( new \CaptainCore\Environments )->where( [ "site_id" => $site_id ] );
        if ( empty( $site->provider_site_id ) ) {
            return;
        }
        $production_environment = null;
        foreach( $environments as $environment ) {
            if ( $environment->environment == "Production" ) {
                $production_environment = $environment;
            }
        }
        // The staging row takes its SFTP username and home from Production
        // (Kinsta shares them across a site's environments) and its own
        // password from Kinsta, so there is nothing to copy without it.
        if ( empty( $production_environment ) ) {
            return;
        }
        $time_now        = date("Y-m-d H:i:s");
        self::use_site_provider( $site );
        $response = \CaptainCore\Remote\Kinsta::get( "sites/{$site->provider_site_id}/environments" );

        // A stale provider_site_id (site deleted or moved between Kinsta
        // companies) answers without a `site` key — bail rather than warn and
        // foreach over null.
        if ( empty( $response->site->environments ) ) {
            return;
        }

        // Idempotent: a retry (chain re-run, second Link click) must never
        // insert a second Staging row — but it still re-pushes to the CLI.
        $has_staging = in_array( 'Staging', array_column( $environments, 'environment' ), true );

        foreach( $response->site->environments as $kinsta_environment ) {
            // The standard staging environment: premium ones are named
            // "staging" by Kinsta too (connect_premium_environments links those).
            if ( $kinsta_environment->name == "staging" && empty( $kinsta_environment->is_premium ) ) {
                if ( $has_staging ) {
                    return self::push_site_to_cli( $site_id );
                }
                $new_environment = [
                    'site_id'                 => $site_id,
                    'created_at'              => $time_now,
                    'updated_at'              => $time_now,
                    'environment'             => "Staging",
                    'address'                 => $kinsta_environment->ssh_connection->ssh_ip->external_ip,
                    'username'                => $production_environment->username,
                    'password'                => self::sftp_password( $kinsta_environment->id ) ?: $production_environment->password,
                    'protocol'                => $production_environment->protocol,
                    'port'                    => $kinsta_environment->ssh_connection->ssh_port,
                    'home_directory'          => $production_environment->home_directory,
                    'database_username'       => $production_environment->database_username,
                    'database_password'       => "",
                    'offload_enabled'         => "",
                    'offload_access_key'      => "",
                    'offload_secret_key'      => "",
                    'offload_bucket'          => "",
                    'offload_path'            => "",
                    'monitor_enabled'         => 0,
                    'updates_enabled'         => 1,
                    'updates_exclude_plugins' => "",
                    'updates_exclude_themes'  => "",
                    'details'                 => wp_json_encode( [ 'kinsta_env_id' => (string) $kinsta_environment->id ] ),
                ];
                ( new \CaptainCore\Environments )->insert( $new_environment );
                \CaptainCore\Sites::update_environments_cache( $site_id );
                return self::push_site_to_cli( $site_id );
            }
        }
        return null;
    }

    /**
     * Hand a site's current record (incl. every environment) to the CLI so its
     * SQLite mirror + ssh/rclone configs exist. The Manager row is the truth;
     * the CLI only learns about a new environment through this call, so a
     * dropped request (core server wedged/restarting) leaves the CLI blind to
     * the environment until something re-syncs it. Callers decide whether to
     * retry — this just reports whether the request was accepted.
     *
     * @return bool true when the CLI answered, false when it was unreachable.
     */
    public static function push_site_to_cli( $site_id ) {
        $body = \CaptainCore\Run::CLI( "site sync $site_id" );
        if ( is_array( $body ) ) {
            error_log( "CaptainCore: CLI unreachable while pushing site #$site_id after linking staging — will retry." );
            return false;
        }
        return true;
    }

    public static function sync_environments( $site_id ) {
        $site         = ( new \CaptainCore\Sites )->get( $site_id );
        $environments = ( new \CaptainCore\Environments )->where( [ "site_id" => $site_id ] );
        if ( empty( $site->provider_site_id ) ) {
            return;
        }
        $production_environment = \CaptainCore\Environments::for_site( $site_id, 'Production' );
        self::use_site_provider( $site );
        $response = \CaptainCore\Remote\Kinsta::get( "sites/{$site->provider_site_id}/environments" );
        $kinsta   = $response->site->environments ?? null;
        if ( ! is_array( $kinsta ) ) {
            return;
        }
        // Each CaptainCore environment takes the address and port of the
        // Kinsta environment of the same name (environment_names); every
        // non-live one shares production's SFTP username and takes its own
        // password from Kinsta.
        foreach ( $environments as $environment ) {
            $kinsta_environment = self::match_environment( $kinsta, $environment->environment, $site_id );
            if ( ! $kinsta_environment ) {
                continue;
            }
            self::remember_link( $environment, $kinsta_environment->id );
            $update = [
                "address" => $kinsta_environment->ssh_connection->ssh_ip->external_ip,
                "port"    => $kinsta_environment->ssh_connection->ssh_port,
            ];
            if ( strtolower( (string) $kinsta_environment->name ) !== 'live' && $production_environment ) {
                $update += [
                    "username"       => $production_environment->username,
                    "password"       => self::sftp_password( $kinsta_environment->id ) ?: $production_environment->password,
                    "protocol"       => $production_environment->protocol,
                    "home_directory" => $production_environment->home_directory,
                ];
            }
            ( new \CaptainCore\Environments )->update( $update, [ "environment_id" => $environment->environment_id ] );
        }
    }

    public static function create_staging_and_deploy( $site_id ) {
        $site         = ( new \CaptainCore\Sites )->get( $site_id );
        if ( empty( $site->provider_site_id ) ) {
            return;
        }
        self::use_site_provider( $site );
        $environments              = self::environments( $site->provider_site_id );
        if ( ! is_array( $environments ) ) {
            return new \WP_Error( 'kinsta_unreachable', "Could not read this site's environments from Kinsta, so no staging copy was started.", [ 'status' => 502 ] );
        }
        $environment_production_id = "";
        foreach( $environments as $environment ) {
            if ( $environment->name == "live" ) {
                $environment_production_id = $environment->id;
            }
        }
        $data = [ 
            "display_name"  => "Staging",
            "is_premium"    => false,
            "source_env_id" => $environment_production_id
        ];
        $response = \CaptainCore\Remote\Kinsta::post( "sites/{$site->provider_site_id}/environments/clone", $data );

        // A refused clone has no operation to track; recording one anyway
        // left a keyless action polling forever and the caller saw nothing.
        if ( empty( $response->operation_id ) ) {
            $message = $response->data->message ?? $response->message ?? 'Kinsta did not accept the staging clone.';
            error_log( "CaptainCore deploy-to-staging: Kinsta refused the staging clone for site #$site_id: $message" );
            return new \WP_Error( 'kinsta_clone_failed', "Kinsta could not create the staging environment: $message", [ 'status' => 502 ] );
        }

        $action = (object) [
            "command"                   => "deploy-to-staging",
            "step"                      => 2,
            "message"                   => "Deploying $site->name to staging environment",
            "name"                      => $site->name,
            "site_id"                   => $site_id,
            "kinsta_site_id"            => $site->provider_site_id,
            "environment_production_id" => $environment_production_id,
            "provider_id"               => $site->provider_id,
        ];

        self::add_action( $response->operation_id, $action );
        return $response->operation_id;
    }

    public static function deploy_to_staging( $site_id ) {
        $site         = ( new \CaptainCore\Sites )->get( $site_id );
        if ( empty( $site->provider_site_id ) ) {
            return new \WP_Error( 'not_linked', 'This site is not linked to a Kinsta site.', [ 'status' => 400 ] );
        }
        self::use_site_provider( $site );
        $environments = self::environments( $site->provider_site_id );
        if ( ! is_array( $environments ) ) {
            return new \WP_Error( 'kinsta_unreachable', "Could not read this site's environments from Kinsta, so nothing was deployed.", [ 'status' => 502 ] );
        }
        $data         = [
            "tag" => "Deploy to staging from API"
        ];
        $environment_production_id = "";
        $environment_staging_id    = "";
        foreach( $environments as $environment ) {
            if ( $environment->name == "live" ) {
                $environment_production_id = $environment->id;
            }
            if ( $environment->name == "staging" ) {
                $environment_staging_id = $environment->id;
            }
        }
        // If no staging then create that
        if ( empty( $environment_staging_id ) ) {
            return self::create_staging_and_deploy( $site_id );
        }
        $response = \CaptainCore\Remote\Kinsta::post( "sites/environments/$environment_production_id/manual-backups", $data );

        if ( empty ( $response->operation_id ) ) {
            $message = $response->data->message ?? $response->message ?? 'Kinsta did not accept the production backup.';
            return new \WP_Error( 'kinsta_backup_failed', "Kinsta could not back up production for the deploy: $message", [ 'status' => 502 ] );
        }

        $connect_staging = false;
        $environments    = ( new \CaptainCore\Site( $site_id, true ) )->environments();
        if ( count( $environments ) == 1 ) {
            $connect_staging = true;
        }

        $action = (object) [
            "command"                   => "deploy-to-staging",
            "step"                      => 1,
            "message"                   => "Deploying $site->name to staging environment",
            "name"                      => $site->name,
            "site_id"                   => $site_id,
            "connect_staging"           => $connect_staging,
            "kinsta_site_id"            => $site->provider_site_id,
            "environment_production_id" => $environment_production_id,
            "environment_staging_id"    => $environment_staging_id,
            "provider_id"               => $site->provider_id,
        ];

        self::add_action( $response->operation_id, $action );
        return $response->operation_id;
    }

    public static function deploy_to_production( $site_id ) {
        $site         = ( new \CaptainCore\Sites )->get( $site_id );
        if ( empty( $site->provider_site_id ) ) {
            return;
        }
        self::use_site_provider( $site );
        $environments = self::environments( $site->provider_site_id );
        if ( ! is_array( $environments ) ) {
            return new \WP_Error( 'kinsta_unreachable', "Could not read this site's environments from Kinsta, so nothing was changed.", [ 'status' => 502 ] );
        }

        $environment_production_id = "";
        $environment_staging_id    = "";
        foreach( $environments as $environment ) {
            if ( $environment->name == "live" ) {
                $environment_production_id = $environment->id;
            }
            if ( $environment->name == "staging" ) {
                $environment_staging_id = $environment->id;
            }
        }
        $data = [
            "source_env_id"          => $environment_staging_id,
            "target_env_id"          => $environment_production_id,
            "push_db"                => true,
            "push_files"             => true,
            "run_search_and_replace" => true
        ];
        $response = \CaptainCore\Remote\Kinsta::put( "sites/{$site->provider_site_id}/environments", $data );

        if ( empty ( $response->operation_id ) ) {
            return false;
        }

        $name          = "";
        $environments  = ( new \CaptainCore\Site( $site_id, true ) )->environments();
        foreach( $environments as $environment ) {
            if ( $environment->environment == "Staging") {
                $name = $environment->home_url;
            }
        }

        $action = (object) [
            "command"                   => "deploy-to-production",
            "message"                   => "Deploying $name to production environment",
            "name"                      => $name,
            "site_id"                   => $site_id,
            "kinsta_site_id"            => $site->provider_site_id,
            "provider_id"               => $site->provider_id,
        ];

        self::add_action( $response->operation_id, $action );
        return $response->operation_id;

    }

    // Swap staging and production: push staging over production, then restore
    // into staging the backup Kinsta takes of production before every push
    // (type systemgen, note pushToEnvTarget). ProviderAction::run() starts the
    // restore once the push lands.
    public static function swap_environments( $site_id ) {
        $site = ( new \CaptainCore\Sites )->get( $site_id );
        if ( empty( $site->provider_site_id ) ) {
            return new \WP_Error( 'not_linked', 'This site is not linked to a Kinsta site.', [ 'status' => 400 ] );
        }
        self::use_site_provider( $site );
        $environments = self::environments( $site->provider_site_id );
        if ( ! is_array( $environments ) ) {
            return new \WP_Error( 'kinsta_unreachable', "Could not read this site's environments from Kinsta, so nothing was changed.", [ 'status' => 502 ] );
        }

        $environment_production_id = "";
        $environment_staging_id    = "";
        foreach( $environments as $environment ) {
            if ( $environment->name == "live" ) {
                $environment_production_id = $environment->id;
            }
            if ( $environment->name == "staging" ) {
                $environment_staging_id = $environment->id;
            }
        }
        if ( empty( $environment_production_id ) || empty( $environment_staging_id ) ) {
            return new \WP_Error( 'no_staging', 'A swap needs both a production and a staging environment at Kinsta.', [ 'status' => 400 ] );
        }

        $started_at = time();
        $data       = [
            "source_env_id"          => $environment_staging_id,
            "target_env_id"          => $environment_production_id,
            "push_db"                => true,
            "push_files"             => true,
            "run_search_and_replace" => true
        ];
        $response = \CaptainCore\Remote\Kinsta::put( "sites/{$site->provider_site_id}/environments", $data );

        if ( empty( $response->operation_id ) ) {
            $message = $response->data->message ?? $response->message ?? 'Kinsta did not accept the push.';
            return new \WP_Error( 'kinsta_push_failed', "Kinsta could not push staging to production: $message", [ 'status' => 502 ] );
        }

        $action = (object) [
            "command"                   => "swap-environments",
            "step"                      => 1,
            "message"                   => "Swapping staging and production for $site->name",
            "name"                      => $site->name,
            "site_id"                   => $site_id,
            "kinsta_site_id"            => $site->provider_site_id,
            "environment_production_id" => $environment_production_id,
            "environment_staging_id"    => $environment_staging_id,
            "started_at"                => $started_at,
            "provider_id"               => $site->provider_id,
        ];

        self::add_action( $response->operation_id, $action );
        return $response->operation_id;
    }

    public static function actions() {
        $provider = ( new \CaptainCore\Provider( "kinsta" ) )->get();
        $details  = $provider->details;
        $details  = empty( $details ) ? (object) [ "actions" => [] ] : json_decode( $details );
       return $details->actions;
    }

    public static function add_action( $action_id = 0, $action = "" ) {

        $provider = ( new \CaptainCore\Provider( "kinsta" ) )->get();
        if ( ! empty( $action->provider_id ) ) {
            $provider = \CaptainCore\Providers::get( $action->provider_id );
        }
        $user_id  = ( new \CaptainCore\User )->user_id();
        $time_now = date("Y-m-d H:i:s");

        $provider_action = [
            "user_id"      => $user_id,
            "provider_id"  => $provider->provider_id,
            "provider_key" => $action_id,
            "status"       => "started",
            "action"       => json_encode( $action ),
            'created_at'   => $time_now,
            'updated_at'   => $time_now,
        ];

        $provider_action_id = ( new \CaptainCore\ProviderActions )->insert( $provider_action );
        return;
    }

    // Members of the Kinsta company behind one provider connection, each with
    // their company and site capabilities.
    public static function company_users( $provider_id = "" ) {
        self::use_provider( $provider_id );
        $company_id = self::credentials( "company_id", $provider_id );
        if ( empty( $company_id ) ) {
            return false;
        }
        $response = \CaptainCore\Remote\Kinsta::get( "company/{$company_id}/users" );
        if ( empty( $response->company->users ) ) {
            return false;
        }
        return $response->company->users;
    }

    /**
     * Get list of Kinsta sites/environments eligible to be pushed to.
     */
    public static function get_push_targets( $source_site_id, $source_environment_id ) {
        global $wpdb; // Access the WordPress database object

        // --- Get Source Site Info ---
        $source_site = \CaptainCore\Sites::get( $source_site_id );
        // Need provider_id for filtering targets to the same Kinsta account
        $provider_id = $source_site->provider_id;

        // --- Get Allowed Sites for Current User ---
        $user_sites = new \CaptainCore\Sites(); // Instantiate to get user-specific permissions
        $allowed_site_ids = $user_sites->site_ids(); // Get the array of site IDs the user can access

        // If the user has no allowed sites, return early
        if ( empty( $allowed_site_ids ) ) {
            return [];
        }

        // --- Prepare Database Query ---
        $sites_table        = $wpdb->prefix . 'captaincore_sites';
        $environments_table = $wpdb->prefix . 'captaincore_environments';

        // Prepare base WHERE clauses safely
        $where_clauses = [
            $wpdb->prepare( "s.provider = %s", "kinsta" ),
            $wpdb->prepare( "s.status = %s", "active" ),
            $wpdb->prepare( "e.environment_id != %d", $source_environment_id ),
        ];

        // Add provider_id filtering logic (ensures push targets are within the same Kinsta account)
        if ( empty( $provider_id ) || $provider_id == '1' ) { // Treat provider_id 1 (often default/unmanaged) or empty as needing matching targets
             $where_clauses[] = "( s.provider_id = '1' OR s.provider_id IS NULL )";
        } else {
             // If source has a specific Kinsta provider_id, target must match
             $where_clauses[] = $wpdb->prepare( "s.provider_id = %s", $provider_id );
        }

        // --- Add User Permission Filter ---
        // Safely create the IN clause for allowed site IDs
        $allowed_ids_sql = implode( ',', array_map( 'intval', $allowed_site_ids ) ); // Ensure integers
        $where_clauses[] = "s.site_id IN ( $allowed_ids_sql )"; // Add the IN clause

        $where_sql = implode( ' AND ', $where_clauses );

        // Construct the final optimized query string
        // Note: $allowed_ids_sql is already sanitized by array_map('intval', ...)
        $sql = "SELECT s.site_id, s.name, e.environment, e.environment_id, e.home_url
                FROM $environments_table e
                INNER JOIN $sites_table s ON e.site_id = s.site_id
                WHERE $where_sql
                ORDER BY s.name ASC";

        $results = $wpdb->get_results( $sql ); // Execute the query

        // Map results directly to the target format
        $targets = [];
        if ( $results ) {
            foreach ( $results as $row ) {
                $targets[] = [
                    'site_id'        => (int) $row->site_id,
                    'name'           => $row->name,
                    'environment'    => $row->environment,
                    'environment_id' => (int) $row->environment_id,
                    'home_url'       => $row->home_url ?? $row->name,
                ];
            }
        }

        return $targets;
    }

    /**
     * Pushes one Kinsta environment to another.
     *
     * @param int $source_environment_id The CaptainCore ID of the source environment.
     * @param int $target_environment_id The CaptainCore ID of the target environment.
     * @return object|WP_Error Kinsta API response object or WP_Error on failure.
     */
    public static function push_environment( $source_environment_id, $target_environment_id ) {
		// Get source env and site
		$source_env  = \CaptainCore\Environments::get( $source_environment_id );
		$source_site = \CaptainCore\Sites::get( $source_env->site_id );
		
		// Get target env and site
		$target_env  = \CaptainCore\Environments::get( $target_environment_id );
		$target_site = \CaptainCore\Sites::get( $target_env->site_id );

		if ( ! $source_site || ! $target_site || $source_site->provider_id != $target_site->provider_id ) {
			return new \WP_Error('provider_mismatch', 'Source and target sites are not managed by the same provider account.', ['status' => 400]);
		}

        $api_key = self::credentials( "api", $source_site->provider_id, $source_site );
        if ( ! $api_key ) {
             return new \WP_Error('kinsta_api_key_missing', 'Kinsta API key not configured or set for the request.', ['status' => 500]);
        }
		\CaptainCore\Remote\Kinsta::setApiKey( $api_key );

		// --- Fetch Source Kinsta Env ID ---
		$source_kinsta_env_id = self::get_kinsta_env_id_from_cc_env( $source_site, $source_env );
		if ( is_wp_error( $source_kinsta_env_id ) ) {
			return $source_kinsta_env_id;
		}

		// --- Fetch Target Kinsta Env ID ---
		$target_kinsta_env_id = self::get_kinsta_env_id_from_cc_env( $target_site, $target_env );
		if ( is_wp_error( $target_kinsta_env_id ) ) {
			return $target_kinsta_env_id;
		}
		
        $data = [
            "source_env_id"          => $source_kinsta_env_id,
            "target_env_id"          => $target_kinsta_env_id,
            "push_db"                => true,
            "push_files"             => true,
        ];

        // Call Kinsta API
        $response = \CaptainCore\Remote\Kinsta::put( "sites/{$source_site->provider_site_id}/environments", $data );

        if ( ! $response || isset( $response->error ) || (isset($response->status) && $response->status >= 400) ) {
            $error_message = $response->message ?? 'Unknown Kinsta API error during push.';
            return new \WP_Error( 'kinsta_push_failed', $error_message, [ 'status' => $response->status ?? 500 ] );
        }

        return $response;
    }

	/**
	 * Helper to get Kinsta Environment ID from a CaptainCore Environment object
	 */
	private static function get_kinsta_env_id_from_cc_env( $cc_site, $cc_env ) {
		if ( ! $cc_site || ! $cc_env || empty( $cc_site->provider_site_id ) ) {
			return new \WP_Error( 'invalid_input', 'Invalid CaptainCore site or environment object.' );
		}

		$kinsta_environments_response = \CaptainCore\Remote\Kinsta::get( "sites/{$cc_site->provider_site_id}/environments" );

		if ( ! $kinsta_environments_response || isset( $kinsta_environments_response->error ) || ! isset( $kinsta_environments_response->site->environments ) ) {
			return new \WP_Error( 'kinsta_api_error', "Could not fetch environments from Kinsta for site {$cc_site->name}.", [ 'status' => 500 ] );
		}

		$kinsta_env = self::match_environment( $kinsta_environments_response->site->environments, $cc_env->environment, (int) $cc_site->site_id );
		if ( $kinsta_env ) {
			return $kinsta_env->id;
		}

		return new \WP_Error( 'kinsta_env_not_found', "Could not find matching Kinsta environment for {$cc_site->name} ({$cc_env->environment}).", [ 'status' => 404 ] );
	}

    // Gives existing company members site-admin on one site. Kinsta adds the
    // capability to what each user already has (verified 2026-10-30), so only
    // the new site is sent. Emails that are not company members are skipped
    // here; inviting someone new is KinstaAccess.
    public static function invite_emails( $emails = [], $site_id = "", $provider_id = "" ) {
        $emails = array_filter( array_map( 'strtolower', array_map( 'trim', (array) $emails ) ) );
        if ( empty( $emails ) || empty( $site_id ) ) {
            return false;
        }
        $users = self::company_users( $provider_id );
        if ( empty( $users ) ) {
            return false;
        }
        $user_ids = [];
        foreach ( $users as $user ) {
            if ( in_array( strtolower( $user->user->email ?? "" ), $emails, true ) ) {
                $user_ids[] = (string) $user->user->id;
            }
        }
        if ( empty( $user_ids ) ) {
            return false;
        }
        $company_id = self::credentials( "company_id", $provider_id );
        $response   = \CaptainCore\Remote\Kinsta::post( "company/{$company_id}/users/site-capabilities", [
            "user_ids"          => $user_ids,
            "site_capabilities" => [ [ "site_id" => (string) $site_id, "role" => "site-admin" ] ],
        ] );
        return $response->operation_id ?? false;
    }

    // Shares MyKinsta access on one CaptainCore site with the kinsta_emails of
    // every account it is shared with. Runs from the new-site chain and from
    // deploy-defaults, so a site added and linked by hand gets the same access.
    // Safe to repeat: Kinsta only adds the capability.
    public static function share_site_access( $site_id ) {
        $site = ( new \CaptainCore\Sites )->get( $site_id );
        if ( empty( $site ) || $site->provider !== 'kinsta' || empty( $site->provider_site_id ) ) {
            return false;
        }
        $kinsta_emails = [];
        foreach ( ( new \CaptainCore\Site( $site_id ) )->shared_with_ids() as $account_id ) {
            $defaults = ( new \CaptainCore\Account( $account_id, true ) )->get()->defaults ?? null;
            if ( ! empty( $defaults->kinsta_emails ) ) {
                $kinsta_emails = array_merge( $kinsta_emails, explode( ",", $defaults->kinsta_emails ) );
            }
        }
        if ( empty( $kinsta_emails ) ) {
            return false;
        }
        return self::invite_emails( $kinsta_emails, $site->provider_site_id, $site->provider_id );
    }

    /**
     * Private helper to get the Kinsta Environment ID.
     */
    private static function get_kinsta_env_id( $site_id, $environment_name ) {
        $site = ( new \CaptainCore\Sites )->get( $site_id );
        if ( ! $site || $site->provider != 'kinsta' || empty( $site->provider_site_id ) ) {
            return new \WP_Error( 'not_kinsta_site', 'This is not a Kinsta-managed site.', [ 'status' => 400 ] );
        }
        
        // Use the site's provider_id if available, otherwise default
        $api_key = self::credentials( "api", $site->provider_id, $site );
        \CaptainCore\Remote\Kinsta::setApiKey( $api_key );

        $response = \CaptainCore\Remote\Kinsta::get( "sites/{$site->provider_site_id}/environments" );

        if ( ! $response || isset( $response->error ) || ! isset( $response->site->environments ) ) {
            return new \WP_Error( 'kinsta_api_error', 'Could not fetch environments from Kinsta.', [ 'status' => 500 ] );
        }

        foreach ( $response->site->environments as $env ) {
            if ( strtolower( $env->name ) == strtolower( $environment_name ) ) {
                return $env->id;
            }
        }

        return new \WP_Error( 'env_not_found', 'The specified environment was not found on Kinsta.', [ 'status' => 404 ] );
    }

    /**
     * Get phpMyAdmin login URL for a Kinsta environment.
     */
    public static function get_phpmyadmin_url( $site_id, $env_name ) {
        if ( strtolower( $env_name ) == "production" ) {
            $env_name = "live";
        }
        $kinsta_env_id = self::get_kinsta_env_id( $site_id, $env_name );
        if ( is_wp_error( $kinsta_env_id ) ) {
            return $kinsta_env_id;
        }

        $site = ( new \CaptainCore\Sites )->get( $site_id );
        $api_key = self::credentials( "api", $site->provider_id, $site );
        \CaptainCore\Remote\Kinsta::setApiKey( $api_key );

        $response = \CaptainCore\Remote\Kinsta::post( "sites/environments/{$kinsta_env_id}/pma-login-token" );
        
        if ( ! $response || isset( $response->error ) || ! isset($response->url) ) {
             return new \WP_Error( 'kinsta_api_error', 'Error generating phpMyAdmin URL.', [ 'status' => 500 ] );
        }
        
        return $response->url;
    }

    /**
     * Restart an environment's PHP engine (POST sites/tools/restart-php).
     * Kinsta answers 202 with an operation id; poll it with operation_status().
     *
     * @return object|\WP_Error { operation_id, message, status }
     */
    public static function restart_php( $site_id, $environment = 'production' ) {
        $env_id = self::resolve_env_id( $site_id, strtolower( $environment ) );
        if ( is_wp_error( $env_id ) ) {
            return $env_id;
        }
        // resolve_env_id() already pointed Remote\Kinsta at the site's own key.
        $response = \CaptainCore\Remote\Kinsta::post( "sites/tools/restart-php", [ "environment_id" => $env_id ] );
        if ( ! $response || empty( $response->operation_id ) ) {
            $message = $response->message ?? 'No operation id returned.';
            return new \WP_Error( 'kinsta_restart_php_failed', "Kinsta did not accept the PHP restart: {$message}" );
        }
        return $response;
    }

    /**
     * The environment's PHP version at Kinsta ("8.3"), read live from the
     * environment's container_info, or a WP_Error.
     */
    public static function php_version( $site_id, $environment = 'production' ) {
        $env = self::resolve_env( $site_id, strtolower( $environment ) );
        if ( is_wp_error( $env ) ) {
            return $env;
        }
        $engine = (string) ( $env->container_info->php_engine_version ?? '' );
        return preg_match( '/(\d+\.\d+)/', $engine, $m ) ? $m[1] : '';
    }

    /** Switch the environment's PHP version. Kinsta answers 202 with an operation id. */
    public static function set_php_version( $site_id, $environment, $version ) {
        $env_id = self::resolve_env_id( $site_id, strtolower( $environment ) );
        if ( is_wp_error( $env_id ) ) {
            return $env_id;
        }
        $response = \CaptainCore\Remote\Kinsta::put( "sites/tools/modify-php-version", [ "environment_id" => $env_id, "php_version" => (string) $version ] );
        if ( ! $response || empty( $response->operation_id ) ) {
            $message = $response->message ?? 'No operation id returned.';
            return new \WP_Error( 'kinsta_php_version_failed', "Kinsta did not accept the PHP change: {$message}", [ 'status' => 502 ] );
        }
        return $response;
    }

    /** Clear the environment's site cache at Kinsta. */
    public static function clear_cache( $site_id, $environment = 'production' ) {
        $env_id = self::resolve_env_id( $site_id, strtolower( $environment ) );
        if ( is_wp_error( $env_id ) ) {
            return $env_id;
        }
        $response = \CaptainCore\Remote\Kinsta::post( "sites/tools/clear-cache", [ "environment_id" => $env_id ] );
        if ( ! $response || empty( $response->operation_id ) ) {
            $message = $response->message ?? 'No operation id returned.';
            return new \WP_Error( 'kinsta_clear_cache_failed', "Kinsta did not clear the cache: {$message}", [ 'status' => 502 ] );
        }
        return $response;
    }

    /**
     * Current status of a Kinsta operation, with the site's own key.
     * Kinsta reports 202 while running, 200 when done and 500 on failure.
     *
     * @return string "200", "202", "500", or "" when the poll itself failed
     */
    public static function operation_status( $site_id, $operation_id ) {
        return (string) ( self::operation( $site_id, $operation_id )->status ?? "" );
    }

    /** The whole operation response ({status, message, data}), or null when the poll failed. */
    public static function operation( $site_id, $operation_id ) {
        $site = \CaptainCore\Sites::get( $site_id );
        self::use_site_provider( $site );
        $response = \CaptainCore\Remote\Kinsta::get( "operations/{$operation_id}" );
        return is_object( $response ) ? $response : null;
    }

    /**
     * Resolve a CaptainCore site + environment to Kinsta's environment id.
     */
    private static function resolve_env_id( $site_id, $environment = 'production' ) {
        $env = self::resolve_env( $site_id, $environment );
        return is_wp_error( $env ) ? $env : $env->id;
    }

    /** Kinsta's id of one environment, with Remote\Kinsta set to the site's own key. */
    public static function environment_id( $site_id, $environment ) {
        return self::resolve_env_id( $site_id, strtolower( $environment ) );
    }

    /** The Kinsta environment object for a CaptainCore site + environment. */
    private static function resolve_env( $site_id, $environment = 'production' ) {
        $kinsta_env_name = ( $environment == 'production' ) ? 'live' : $environment;
        $site            = \CaptainCore\Sites::get( $site_id );
        $kinsta_site_id  = $site->provider_site_id;

        if ( empty( $kinsta_site_id ) ) {
            return new \WP_Error( 'kinsta_missing_id', 'Kinsta Remote ID not set for this site.' );
        }

        self::use_site_provider( $site );
        $env_response = \CaptainCore\Remote\Kinsta::get( "sites/{$kinsta_site_id}/environments" );
        if ( is_wp_error( $env_response ) ) {
            return $env_response;
        }

        $env = self::match_environment( $env_response->site->environments ?? [], $environment, (int) $site_id );
        if ( $env ) {
            return $env;
        }
        return new \WP_Error( 'kinsta_env_not_found', "Kinsta environment '{$kinsta_env_name}' not found." );
    }

    /**
     * Re-check a pending domain and force-provision its verification records
     * into the hosted DNS zone (when we host it). The regular listing path
     * also provisions, but caches per record-set for a day — this is the
     * "verify now" button, so it bypasses that cache.
     */
    public static function verify_domain( $site_id, $environment, $domain_id, $allowed_domain_ids = null ) {
        $env_id = self::resolve_env_id( $site_id, $environment );
        if ( is_wp_error( $env_id ) ) {
            return $env_id;
        }
        $verify_response = \CaptainCore\Remote\Kinsta::get( "sites/environments/domains/{$domain_id}/verification-records" );
        if ( is_wp_error( $verify_response ) ) {
            return $verify_response;
        }
        $records = array_values( $verify_response->site_domain->verification_records ?? [] );
        if ( empty( $records ) ) {
            return [ 'active' => true ];
        }
        // The verification-records payload has no domain name — pull it from
        // the environment's domain list.
        $domain_name = '';
        $list = \CaptainCore\Remote\Kinsta::get( "sites/environments/{$env_id}/domains" );
        foreach ( ( $list->environment->site_domains ?? [] ) as $d ) {
            if ( $d->id === $domain_id ) {
                $domain_name = $d->name;
                break;
            }
        }
        if ( $domain_name === '' ) {
            return new \WP_Error( 'kinsta_domain_not_found', 'Domain not found on this environment.' );
        }
        $provision = self::auto_provision_dns( $domain_name, $records, true, $allowed_domain_ids );
        return [ 'active' => false, 'provision' => $provision, 'records' => $records ];
    }

    /**
     * Find the Kinsta domain behind a hostname and provision its verification
     * records, for the "renew your SSL certificate" email. Runs from the Missive
     * webhook, which has no user, so the hosted zone must belong to one of the
     * accounts on the site that holds the hostname. Returns a markdown note.
     */
    public static function provision_hostname_records( $hostname ) {
        global $wpdb;
        $hostname = strtolower( trim( (string) $hostname, " .\t\n\r" ) );
        if ( $hostname === '' ) {
            return "No domain found in the email.";
        }
        $bare     = preg_replace( '/^www\./', '', $hostname );
        $apex     = ( new \CaptainCore\Domains )->get_domain( $bare );
        $names    = array_unique( [ $hostname, $bare, "www.{$bare}", $apex ] );
        $in       = implode( ',', array_fill( 0, count( $names ), '%s' ) );
        $site_ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT s.site_id FROM {$wpdb->prefix}captaincore_sites s
             LEFT JOIN {$wpdb->prefix}captaincore_environments e ON e.site_id = s.site_id
             WHERE s.provider = 'kinsta' AND s.status = 'active' AND s.provider_site_id <> ''
             AND ( s.name IN ($in) OR e.home_url IN ( %s, %s ) )",
            array_merge( $names, [ "https://{$hostname}", "http://{$hostname}" ] )
        ) );
        foreach ( $site_ids as $site_id ) {
            $env_id = self::resolve_env_id( $site_id, 'production' );
            if ( is_wp_error( $env_id ) ) {
                continue;
            }
            $list = \CaptainCore\Remote\Kinsta::get( "sites/environments/{$env_id}/domains" );
            foreach ( ( $list->environment->site_domains ?? [] ) as $domain ) {
                if ( strtolower( $domain->name ) !== $hostname ) {
                    continue;
                }
                $account_ids = ( new \CaptainCore\Site( $site_id ) )->shared_with_ids();
                $allowed     = empty( $account_ids ) ? [] : array_column( ( new \CaptainCore\AccountDomain )->fetch_domains( [ "account_id" => $account_ids ] ), 'domain_id' );
                $result      = self::verify_domain( $site_id, 'production', $domain->id, $allowed );
                if ( is_wp_error( $result ) ) {
                    return "Kinsta lookup for `{$hostname}` failed: " . $result->get_error_message();
                }
                if ( ! empty( $result['active'] ) ) {
                    return "`{$hostname}` has no pending verification records on Kinsta.";
                }
                if ( in_array( $result['provision'], [ 'provisioned', 'exists', 'cached' ], true ) ) {
                    return "Verification records for `{$hostname}` are in its DNS zone ({$result['provision']}).";
                }
                $lines = array_map( function( $r ) { return "- " . strtoupper( $r->type ?? '' ) . " `" . ( $r->name ?? '' ) . "` → `" . ( $r->value ?? '' ) . "`"; }, $result['records'] );
                return "DNS for `{$hostname}` is not hosted with us ({$result['provision']}). Add these records manually:\n" . implode( "\n", $lines );
            }
        }
        return "No Kinsta site found for `{$hostname}`.";
    }

    /**
     * Get list of domains for a Kinsta environment.
     */
    public static function get_domains( $site_id, $environment = 'production' ) {

        $env_id = self::resolve_env_id( $site_id, $environment );
        if ( is_wp_error( $env_id ) ) {
            return $env_id;
        }

        // 2. Fetch Domains for the specific environment
        $response = \CaptainCore\Remote\Kinsta::get( "sites/environments/{$env_id}/domains" );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $domains = $response->environment->site_domains ?? [];

        // 3. Check verification status for each domain
        foreach ( $domains as $key => $domain ) {
            
            $is_active = true;
            $verification_records = [];

            if ( strpos( $domain->name, '*.' ) !== false ) {
                unset( $domains[$key] );
                continue;
            }

            if ( strpos( $domain->name, 'kinsta.cloud' ) !== false ) {
                $is_active = true;
            } else {
                $verify_response = \CaptainCore\Remote\Kinsta::get( "sites/environments/domains/{$domain->id}/verification-records" );
                
                if ( ! is_wp_error( $verify_response ) && ! empty( $verify_response->site_domain->verification_records ) ) {
                    $is_active = false;
                    // FIX: array_values() forces this to be a strictly indexed JSON array [{},{}]
                    // preventing Vue from seeing "empty" slots or object keys.
                    $verification_records = array_values( $verify_response->site_domain->verification_records );
                }
            }

            $domains[$key]->is_active = $is_active;
            $domains[$key]->verification_records = $verification_records;

            // Auto-provision DNS records if zone exists in Constellix
            if ( ! empty( $verification_records ) ) {
                self::auto_provision_dns( $domain->name, $verification_records );
            }
        }

        return array_values( $domains );
    }

    /**
     * Auto-provision verification DNS records to Constellix zone if managed.
     */
    // $allowed_domain_ids replaces the current user's domain scope for callers
    // with no user (the Missive webhook); null keeps the user scope.
    private static function auto_provision_dns( $domain_name, $verification_records, $force = false, $allowed_domain_ids = null ) {
        if ( ! \CaptainCore\Remote\Constellix::configured() ) {
            return 'no_creds';
        }

        // Skip if already provisioned (cached for 1 day, keyed by domain +
        // records hash). $force (the Verify button) bypasses the cache so a
        // record deleted or a zone created after the first pass can be
        // re-injected immediately.
        $transient_key = 'captaincore_dns_prov_' . md5( $domain_name . json_encode( $verification_records ) );
        if ( ! $force && get_transient( $transient_key ) ) {
            return 'cached';
        }

        // Get the apex domain
        $apex_domain = ( new \CaptainCore\Domains )->get_domain( $domain_name );

        // The zone below is chosen by matching that apex against every zone the
        // fleet hosts, which says nothing about who owns it. Writing the
        // verification records into a zone the caller does not hold would
        // publish them in another tenant's authoritative DNS and let their
        // hostname verify against this environment. The hostname itself is not
        // checked when it is added, so the check belongs here.
        $domain_rows = ( new \CaptainCore\Domains )->where( [ "name" => $apex_domain ] );
        $domain_row  = ! empty( $domain_rows ) ? $domain_rows[0] : null;
        $owns_zone   = is_array( $allowed_domain_ids )
            ? in_array( (int) ( $domain_row->domain_id ?? 0 ), array_map( 'intval', $allowed_domain_ids ), true )
            : ! empty( $domain_row->domain_id ) && ( new \CaptainCore\Domains )->verify( $domain_row->domain_id );
        if ( empty( $domain_row->domain_id ) || ! $owns_zone ) {
            return 'not_ours';
        }

        // Look up Constellix zone
        $constellix_domains = \CaptainCore\Remote\Constellix::all( 'domains' );
        if ( empty( $constellix_domains ) ) {
            return 'no_zone';
        }

        $zone_id = null;
        foreach ( $constellix_domains as $item ) {
            if ( $item->name === $apex_domain ) {
                $zone_id = $item->id;
                break;
            }
        }

        if ( ! $zone_id ) {
            return 'no_zone';
        }

        // Fetch existing records for duplicate checking
        $existing_records = \CaptainCore\Remote\Constellix::get( "domains/{$zone_id}/records", [ 'perPage' => 100 ] );
        $existing_data    = $existing_records->data ?? [];

        $created = 0;
        foreach ( $verification_records as $record ) {
            if ( empty( $record->type ) || empty( $record->name ) || empty( $record->value ) ) {
                continue;
            }

            $record_type = strtolower( $record->type );
            $record_name = str_replace( '.' . $apex_domain, '', $record->name );
            $record_value = (string) $record->value;

            // Host-target values (CNAME/ANAME) must be stored as FQDNs —
            // Kinsta returns them without the trailing dot, and Constellix
            // treats a dotless target as relative to the zone, appending the
            // origin ("…kinstavalidation.app" became
            // "…kinstavalidation.app.<zone>."). TXT values stay verbatim.
            if ( in_array( $record_type, [ 'cname', 'aname' ], true )
                && $record_value !== '' && substr( $record_value, -1 ) !== '.' ) {
                $record_value .= '.';
            }

            // Check for duplicates
            $exists = false;
            foreach ( $existing_data as $existing ) {
                if ( strtolower( $existing->type ) === $record_type && $existing->name === $record_name ) {
                    if ( $record_type === 'txt' && ! empty( $existing->value ) ) {
                        // Check if this specific value already exists
                        foreach ( $existing->value as $val ) {
                            $clean_val = trim( str_replace( '"', '', $val->value ?? '' ) );
                            if ( $clean_val === $record->value ) {
                                $exists = true;
                                break;
                            }
                        }
                        // TXT record with same name exists but missing this value — append it
                        if ( ! $exists ) {
                            $updated_values   = $existing->value;
                            $updated_values[] = (object) [ 'value' => $record->value, 'enabled' => true ];
                            $post = [
                                'type'  => $record_type,
                                'name'  => $record_name,
                                'ttl'   => $existing->ttl ?? 3600,
                                'value' => $updated_values,
                            ];
                            \CaptainCore\Remote\Constellix::put( "domains/{$zone_id}/records/{$existing->id}", $post );
                            $exists = true;
                        }
                    } else {
                        // CNAME or other type with same name already exists
                        $exists = true;
                    }
                    break;
                }
            }

            if ( $exists ) {
                continue;
            }

            // Create new record
            $post = [
                'type'  => $record_type,
                'name'  => $record_name,
                'ttl'   => 3600,
                'value' => [[ 'value' => $record_value, 'enabled' => true ]],
            ];
            \CaptainCore\Remote\Constellix::post( "domains/{$zone_id}/records", $post );
            $created++;
        }

        // Mark as provisioned
        set_transient( $transient_key, true, DAY_IN_SECONDS );
        return $created > 0 ? 'provisioned' : 'exists';
    }

    /**
     * Add a domain to a Kinsta environment.
     */
    public static function add_domain( $site_id, $env_name, $params ) {
        if ( strtolower( $env_name ) == "production" ) {
            $env_name = "live";
        }
        $kinsta_env_id = self::get_kinsta_env_id( $site_id, $env_name );
        if ( is_wp_error( $kinsta_env_id ) ) {
            return $kinsta_env_id;
        }

        $site = ( new \CaptainCore\Sites )->get( $site_id );
        $api_key = self::credentials( "api", $site->provider_id, $site );
        \CaptainCore\Remote\Kinsta::setApiKey( $api_key );

        $body = [
            'domain_name' => $params['domain_name'],
            'is_wildcardless' => $params['is_wildcardless'] ?? false,
        ];

        return \CaptainCore\Remote\Kinsta::post( "sites/environments/{$kinsta_env_id}/domains", $body );
    }

    /**
     * Delete a domain from a Kinsta environment.
     */
    public static function delete_domain( $site_id, $env_name, $params ) {
        if ( strtolower( $env_name ) == "production" ) {
            $env_name = "live";
        }
        $kinsta_env_id = self::get_kinsta_env_id( $site_id, $env_name );
        if ( is_wp_error( $kinsta_env_id ) ) {
            return $kinsta_env_id;
        }

        $site = \CaptainCore\Sites::get( $site_id );
        $api_key = self::credentials( "api", $site->provider_id, $site );
        \CaptainCore\Remote\Kinsta::setApiKey( $api_key );
        
        $body = [
            'domain_ids' => $params['domain_ids'], // Expecting an array
        ];

        return \CaptainCore\Remote\Kinsta::delete( "sites/environments/{$kinsta_env_id}/domains", $body );
    }

    /**
     * Set the primary domain for a Kinsta environment.
     */
    public static function set_primary_domain( $site_id, $env_name, $params ) {
        if ( strtolower( $env_name ) == "production" ) {
            $env_name = "live";
        }
        $kinsta_env_id = self::get_kinsta_env_id( $site_id, $env_name );
        if ( is_wp_error( $kinsta_env_id ) ) {
            return $kinsta_env_id;
        }

        $site = ( new \CaptainCore\Sites )->get( $site_id );
        $api_key = self::credentials( "api", $site->provider_id, $site );
        \CaptainCore\Remote\Kinsta::setApiKey( $api_key );

        $body = [
            'domain_id' => $params['domain_id'],
            'run_search_and_replace' => $params['run_search_and_replace'] ?? true,
        ];

        return \CaptainCore\Remote\Kinsta::put( "sites/environments/{$kinsta_env_id}/change-primary-domain", $body );
    }

    /**
     * Fetch verification records for a specific domain.
     */
    public function get_verification_records( $domain_id ) {
        $response = \CaptainCore\Remote\Kinsta::get( "sites/environments/domains/{$domain_id}/verification-records" );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        // Access as object: $response->site_domain->verification_records
        return $response->site_domain->verification_records ?? [];
    }

    /**
     * "Check" verification by re-fetching the domain details.
     * Kinsta checks in the background, so we just need to pull the latest status.
     */
    public function check_verification( $site_id, $domain_id ) {
        $site           = \CaptainCore\Sites::get( $site_id );
        $kinsta_site_id = $site->provider_site_id;
        
        // 1. Get Environment ID (assuming 'live')
        self::use_site_provider( $site );
        $env_response = \CaptainCore\Remote\Kinsta::get( "sites/{$kinsta_site_id}/environments" );
        if ( is_wp_error( $env_response ) ) return $env_response;

        $env_id = null;
        $environments = $env_response->site->environments ?? [];

        foreach ( $environments as $env ) {
            if ( $env->name === 'live' ) {
                $env_id = $env->id; 
                break;
            }
        }

        if ( ! $env_id ) return new \WP_Error( 'env_not_found', 'Kinsta environment not found.' );

        // 2. Re-fetch domains to get latest status
        $response = \CaptainCore\Remote\Kinsta::get( "sites/environments/{$env_id}/domains" );
        
        if ( is_wp_error( $response ) ) return $response;

        $domains = $response->site->domains ?? [];
        
        // Find our specific domain object
        foreach ( $domains as $domain ) {
            if ( $domain->id === $domain_id ) {
                // Map is_active status on this single object before returning
                $status = $domain->status ?? '';
                $domain->is_active = ( $status === 'live' );
                return $domain; 
            }
        }

        return new \WP_Error( 'domain_not_found', 'Domain not found in Kinsta response.' );
    }


    // ── Backups in MyKinsta, for anyone who can reach the site ──────────
    // Kinsta keeps daily, hourly, system and up to 5 manual backups per
    // environment. These list them, make a manual one, delete a manual one
    // and restore one, the same as the Backups page in MyKinsta. Callers
    // check site access (captaincore_verify_permissions) first.

    const MANUAL_BACKUP_LIMIT = 5;

    /**
     * The site, its environment row and that environment's Kinsta id, with
     * the site's own connection key set. WP_Error when it isn't a Kinsta site.
     */
    private static function backup_context( $site_id, $environment ) {
        $site = ( new \CaptainCore\Sites )->get( (int) $site_id );
        if ( ! $site || $site->provider !== 'kinsta' || empty( $site->provider_site_id ) ) {
            return new \WP_Error( 'not_kinsta', 'Kinsta backups are only for sites hosted at Kinsta.', [ 'status' => 400 ] );
        }
        $env = \CaptainCore\Environments::for_site( (int) $site_id, (string) $environment );
        if ( ! $env ) {
            return new \WP_Error( 'invalid_environment', 'Invalid environment.', [ 'status' => 400 ] );
        }
        self::use_site_provider( $site );
        $kinsta_env_id = self::get_kinsta_env_id_from_cc_env( $site, $env );
        if ( is_wp_error( $kinsta_env_id ) ) {
            return $kinsta_env_id;
        }
        return (object) [ 'site' => $site, 'env' => $env, 'kinsta_env_id' => $kinsta_env_id ];
    }

    /** Kinsta's backup types, in words. */
    private static function backup_type_label( $type ) {
        $labels = [ 'manual' => 'Manual', 'autodaily' => 'Daily', 'scheduled' => 'Daily', 'daily' => 'Daily', 'hourly' => 'Hourly', 'autohourly' => 'Hourly', 'systemgen' => 'System', 'system' => 'System', 'external' => 'External', 'downloadable' => 'Download' ];
        return $labels[ strtolower( (string) $type ) ] ?? ucfirst( (string) $type );
    }

    private static function fetch_backups( $kinsta_env_id ) {
        $response = \CaptainCore\Remote\Kinsta::get( "sites/environments/{$kinsta_env_id}/backups" );
        if ( ! isset( $response->environment->backups ) || ! is_array( $response->environment->backups ) ) {
            $message = $response->data->message ?? $response->message ?? 'Kinsta did not answer.';
            return new \WP_Error( 'kinsta_backups', "Could not load the Kinsta backups: $message", [ 'status' => 502 ] );
        }
        return $response->environment->backups;
    }

    /** The environment's Kinsta backups, newest first. */
    public static function backups( $site_id, $environment ) {
        $ctx = self::backup_context( $site_id, $environment );
        if ( is_wp_error( $ctx ) ) {
            return $ctx;
        }
        $rows = self::fetch_backups( $ctx->kinsta_env_id );
        if ( is_wp_error( $rows ) ) {
            return $rows;
        }
        $out = [];
        foreach ( $rows as $b ) {
            $type  = strtolower( (string) ( $b->type ?? '' ) );
            $out[] = [
                'id'         => (int) $b->id,
                'name'       => (string) ( $b->name ?? '' ),
                'note'       => [ 'pushToEnvTarget' => 'Before a push', 'Before Restore' => 'Before a restore', 'Daily Auto Backup' => 'Daily backup' ][ (string) ( $b->note ?? '' ) ] ?? (string) ( $b->note ?? '' ),
                'type'       => $type,
                'type_label' => self::backup_type_label( $type ),
                // Kinsta gives milliseconds.
                'created_at' => (int) floor( ( (float) ( $b->created_at ?? 0 ) ) / 1000 ),
                'manual'     => $type === 'manual',
            ];
        }
        usort( $out, fn( $a, $b ) => $b['created_at'] <=> $a['created_at'] );
        $manual = count( array_filter( $out, fn( $b ) => $b['manual'] ) );
        $targets = [];
        foreach ( ( new \CaptainCore\Environments )->where( [ 'site_id' => (int) $site_id ] ) as $e ) {
            $targets[] = (string) $e->environment;
        }
        return [
            'environment'  => (string) $ctx->env->environment,
            'backups'      => $out,
            'manual_count' => $manual,
            'manual_limit' => self::MANUAL_BACKUP_LIMIT,
            // Where this environment's backups can be restored: a production
            // backup to any environment of the site, any other only to itself
            // (Kinsta's rule for standard staging).
            'restore_to'   => strcasecmp( (string) $ctx->env->environment, 'Production' ) === 0 ? $targets : [ (string) $ctx->env->environment ],
        ];
    }

    /** One backup of this environment, or a WP_Error. */
    private static function find_backup( $ctx, $backup_id ) {
        $rows = self::fetch_backups( $ctx->kinsta_env_id );
        if ( is_wp_error( $rows ) ) {
            return $rows;
        }
        foreach ( $rows as $b ) {
            if ( (int) $b->id === (int) $backup_id ) {
                return $b;
            }
        }
        return new \WP_Error( 'backup_not_found', 'That backup is not one of this environment\'s.', [ 'status' => 404 ] );
    }

    private static function backup_action( $operation_id, $command, $ctx, $extra = [] ) {
        self::add_action( $operation_id, (object) array_merge( [
            'command'     => $command,
            'site_id'     => (int) $ctx->site->site_id,
            'name'        => (string) $ctx->site->name,
            'environment' => (string) $ctx->env->environment,
            'provider_id' => $ctx->site->provider_id,
        ], $extra ) );
    }

    /** Ask Kinsta for a manual backup now. $note becomes its tag. */
    public static function create_backup( $site_id, $environment, $note = '' ) {
        $ctx = self::backup_context( $site_id, $environment );
        if ( is_wp_error( $ctx ) ) {
            return $ctx;
        }
        $rows = self::fetch_backups( $ctx->kinsta_env_id );
        if ( is_wp_error( $rows ) ) {
            return $rows;
        }
        $manual = count( array_filter( $rows, fn( $b ) => strtolower( (string) ( $b->type ?? '' ) ) === 'manual' ) );
        if ( $manual >= self::MANUAL_BACKUP_LIMIT ) {
            return new \WP_Error( 'manual_limit', 'Kinsta keeps up to ' . self::MANUAL_BACKUP_LIMIT . ' manual backups per environment, and this one has ' . $manual . '. Delete one to make room.', [ 'status' => 409 ] );
        }
        $note = trim( preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', (string) $note ) );
        $note = mb_substr( $note !== '' ? $note : 'Made in Anchor Hosting', 0, 100 );
        $response = \CaptainCore\Remote\Kinsta::post( "sites/environments/{$ctx->kinsta_env_id}/manual-backups", [ 'tag' => $note ] );
        if ( empty( $response->operation_id ) ) {
            $message = $response->data->message ?? $response->message ?? 'Kinsta did not accept the backup.';
            return new \WP_Error( 'kinsta_backup_failed', "Kinsta could not start the backup: $message", [ 'status' => 502 ] );
        }
        self::backup_action( $response->operation_id, 'kinsta-backup', $ctx, [ 'note' => $note, 'message' => "Backing up {$ctx->env->environment} of {$ctx->site->name} at Kinsta" ] );
        \CaptainCore\ProcessLog::insert( "Kinsta backup of {$ctx->env->environment}", (int) $site_id );
        return [ 'operation_id' => $response->operation_id ];
    }

    /** Delete one of this environment's manual backups. */
    public static function delete_backup( $site_id, $environment, $backup_id ) {
        $ctx = self::backup_context( $site_id, $environment );
        if ( is_wp_error( $ctx ) ) {
            return $ctx;
        }
        $backup = self::find_backup( $ctx, $backup_id );
        if ( is_wp_error( $backup ) ) {
            return $backup;
        }
        if ( strtolower( (string) ( $backup->type ?? '' ) ) !== 'manual' ) {
            return new \WP_Error( 'not_manual', 'Only manual backups can be deleted. Kinsta removes the others on its own schedule.', [ 'status' => 400 ] );
        }
        $response = \CaptainCore\Remote\Kinsta::delete( "sites/environments/backups/" . (int) $backup_id );
        if ( empty( $response->operation_id ) ) {
            $message = $response->data->message ?? $response->message ?? 'Kinsta did not accept the delete.';
            return new \WP_Error( 'kinsta_delete_failed', "Kinsta could not delete the backup: $message", [ 'status' => 502 ] );
        }
        self::backup_action( $response->operation_id, 'kinsta-backup-delete', $ctx, [ 'backup_id' => (int) $backup_id, 'message' => "Deleting a manual backup of {$ctx->env->environment} of {$ctx->site->name}" ] );
        return [ 'operation_id' => $response->operation_id ];
    }

    /**
     * Restore one of this environment's backups onto $target (an environment
     * of the same site). A production backup may go to any of them; any
     * other only back onto itself.
     */
    public static function restore_backup( $site_id, $environment, $backup_id, $target ) {
        $ctx = self::backup_context( $site_id, $environment );
        if ( is_wp_error( $ctx ) ) {
            return $ctx;
        }
        $target_env = \CaptainCore\Environments::for_site( (int) $site_id, (string) $target );
        if ( ! $target_env ) {
            return new \WP_Error( 'invalid_target', 'Choose an environment of this site to restore to.', [ 'status' => 400 ] );
        }
        $from_live = strcasecmp( (string) $ctx->env->environment, 'Production' ) === 0;
        if ( ! $from_live && (int) $target_env->environment_id !== (int) $ctx->env->environment_id ) {
            return new \WP_Error( 'invalid_target', 'A ' . $ctx->env->environment . ' backup can only be restored to ' . $ctx->env->environment . '.', [ 'status' => 400 ] );
        }
        $backup = self::find_backup( $ctx, $backup_id );
        if ( is_wp_error( $backup ) ) {
            return $backup;
        }
        $target_kinsta_id = (int) $target_env->environment_id === (int) $ctx->env->environment_id ? $ctx->kinsta_env_id : self::get_kinsta_env_id_from_cc_env( $ctx->site, $target_env );
        if ( is_wp_error( $target_kinsta_id ) ) {
            return $target_kinsta_id;
        }
        $response = \CaptainCore\Remote\Kinsta::post( "sites/environments/{$target_kinsta_id}/backups/restore", [
            'backup_id'        => (int) $backup_id,
            'notified_user_id' => self::credentials( 'user_id', $ctx->site->provider_id, $ctx->site ),
        ] );
        if ( empty( $response->operation_id ) ) {
            $message = $response->data->message ?? $response->message ?? 'Kinsta did not accept the restore.';
            return new \WP_Error( 'kinsta_restore_failed', "Kinsta could not start the restore: $message", [ 'status' => 502 ] );
        }
        $when = ! empty( $backup->created_at ) ? gmdate( 'Y-m-d H:i', (int) floor( $backup->created_at / 1000 ) ) . ' UTC' : '';
        self::backup_action( $response->operation_id, 'kinsta-restore', $ctx, [
            'backup_id' => (int) $backup_id, 'target_environment' => (string) $target_env->environment,
            'message'   => "Restoring a {$ctx->env->environment} backup" . ( $when ? " from $when" : '' ) . " to {$target_env->environment} of {$ctx->site->name}",
        ] );
        \CaptainCore\ProcessLog::insert( "Restore Kinsta backup to {$target_env->environment}", (int) $site_id );
        return [ 'operation_id' => $response->operation_id, 'target' => (string) $target_env->environment ];
    }

}
