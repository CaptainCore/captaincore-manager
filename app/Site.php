<?php 

namespace CaptainCore;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Site {

    /**
     * Minimum time a non-Production environment must be confirmed absent from
     * its hosting provider (with Production still live) before auto-pruning.
     * 20 hours spans two consecutive nightly backup/sync runs while safely
     * outlasting transient provider operations (staging resets/recreates).
     */
    const MISSING_ENV_PRUNE_GRACE_SECONDS = 72000;

    protected $site_id = "";
    protected $environment = "";

    public function __construct( $site_id = "", $environment = "production" ) {
        $this->site_id     = $site_id;
        $this->environment = $environment;
    }

    public function get() {

        if ( is_object( $this->site_id ) ) {
            $site = $this->site_id;
        }

        if ( ! isset( $site ) ) {
            $site = ( new Sites )->get( $this->site_id );
        }

        $upload_dir   = wp_upload_dir();

        // Fetch relating environments
        $environments = self::environments();
        $upload_uri   = rtrim( (string) get_option( 'options_remote_upload_uri' ), '/' );
        $details      = json_decode ( $site->details );
        $domain       = $site->name;
        $customer     = $site->account_id;
        $mailgun      = $details->mailgun;
        $production_details  = $environments[0]->details;
        $visits              = $environments[0]->visits;
        $subsite_count       = $environments[0]->subsite_count;
        $production_address  = $environments[0]->address;
        $production_username = $environments[0]->username;
        $production_port     = $environments[0]->port;
        $database_username   = $environments[0]->database_username;
        $staging_address     = ( isset( $environments[1] ) ? $environments[1]->address : '' );
        $staging_username    = ( isset( $environments[1] ) ? $environments[1]->username : '' );
        $staging_port        = ( isset( $environments[1] ) ? $environments[1]->port : '' );
        $home_url            = $environments[0]->home_url;

        // Prepare site details to be returned
        $site_details                       = (object) [];
        $site_details->site_id              = $site->site_id;
        $site_details->account_id           = $site->account_id;
        $site_details->account              = self::account();
        $site_details->created_at           = $site->created_at;
        $site_details->updated_at           = $site->updated_at;
        $site_details->name                 = $site->name;
        $site_details->key                  = $details->key;
        $site_details->environment_vars     = empty( $details->environment_vars ) ? "" : $details->environment_vars;
        $site_details->site                 = $site->site;
        $site_details->provider             = $site->provider;
        $site_details->usage_breakdown      = [];
        $site_details->timeline             = [];
        $site_details->loading_plugins      = false;
        $site_details->loading_themes       = false;
        $site_details->environment_selected = 'Production';
        $site_details->mailgun              = $mailgun;
        $site_details->status               = $site->status;
        $site_details->subsite_count        = empty( $subsite_count ) ? 0 : $subsite_count;
        $site_details->tabs                 = 'tab-Site-Management';
        $site_details->tabs_management      = 'tab-Info';
        $site_details->core                 = empty( $environments[0]->core ) ? "" : $environments[0]->core;
        $site_details->storage              = $details->storage;
        $site_details->outdated				= false;
        if ( ! empty( $visits ) && is_string( $visits ) ) {
            $site_details->visits = intval( $visits );
        }
        $site_details->update_logs            = [];
        $site_details->update_logs_pagination = [
            'descending' => true,
            'sortBy'     => 'date',
        ];
        $site_details->pagination             = [ 'sortBy' => 'roles' ];

        // Mark site as outdated if sync older then 48 hours
        if ( ! empty( $environments[0]->updated_at ) && strtotime( $environments[0]->updated_at ) <= strtotime( "-48 hours" ) ) {
            $site_details->outdated           = true;
        }

        $site_details->errors                 = [];
        if ( ! empty( $production_details->console_errors ) ) {
            $site_details->errors = $production_details->console_errors;
        }

        if ( ! isset( $site_details->visits ) ) {
            $site_details->visits = '';
        }

        if ( $site_details->visits == 0 ) {
            $site_details->visits = '';
        }

        $site_details->users        = [];
        $site_details->update_logs  = [];
        $site_details->environments = $environments;
        $site_details->screenshot   = false;
        $site_details->screenshots  = [];
        if ( $site->screenshot == true ) {
            $screenshot_base           = $details->screenshot_base; 
            $screenshot_url_base       = "{$upload_uri}/{$site->site}_{$site->site_id}/production/screenshots/{$screenshot_base}";
            $site_details->screenshot  = true;
            $site_details->screenshots  = [
                'small' => "{$screenshot_url_base}_thumb-100.jpg",
                'large' => "{$screenshot_url_base}_thumb-800.jpg"
            ];
        }

        return $site_details;

    }

    public function get_raw() {
        // Fetch site from database
        $site = ( new Sites )->get( $this->site_id );
        
        // Fetch relating environments from database
        $site->environments = ( new Environments )->where( [ "site_id" => $this->site_id ] );
        $site->shared_with  = ( new AccountSite )->where( [ "site_id" => $this->site_id ] );

        return $site;
    }

    /**
     * The customer account a new site gets when none was named: the first
     * hosting plan, named after the site. Provider new-site requests call this
     * as soon as the host accepts them, so the account can be used for DNS
     * zones and invites while the site is still provisioning.
     *
     * @return int The new account id.
     */
    public static function create_customer_account( $name ) {
        $time_now      = date( 'Y-m-d H:i:s' );
        $plan          = null;
        $hosting_plans = json_decode( get_option('captaincore_hosting_plans') );
        if ( is_array( $hosting_plans ) ) {
            $plan        = $hosting_plans[0];
            $plan->usage = (object) [ "storage" => "0", "visits" => "", "sites" => "" ];
        }
        return ( new Accounts )->insert( [
            "name"       => $name,
            'created_at' => $time_now,
            'updated_at' => $time_now,
            'defaults'   => json_encode( [ "email" => "", "timezone" => "", "recipes" => [], "users" => [] ] ),
            'plan'       => json_encode( $plan ),
            'metrics'    => json_encode( [ "sites" => "1", "users" => "0", "domains" => "0" ] ),
            'status'     => 'active',
        ] );
    }

    /**
     * @param int $created_customer_id An account the provisioning chain made
     *        itself for this site (Kinsta::new_site). It is PHP-only, so
     *        the non-admin customer_id check never sees it; the site is
     *        placed in it instead of a fresh account.
     */
    public function create( $site, $created_customer_id = 0 ) {

        // Work with array as PHP object
        $site = (object) $site;
        foreach( $site->environments as $key => $environment ) {
            $site->environments[ $key ] = (object) $environment;
        }

        // Prep for response to return
        $response = [ "errors" => [] ];

        // Pull in current user
        $current_user = wp_get_current_user();

        // Validate
        if ( $site->name == '' ) {
            $response['errors'][] = "Error: Domain can't be empty.";
        }
        if ( $site->site == '' ) {
            $response['errors'][] = "Error: Site can't be empty.";
        }
        if ( ! ctype_alnum ( $site->site ) ) {
            $response['errors'][] = "Error: Site does not consist of all letters or digits.";
        }
        if ( strlen($site->site) < 3 ) {
            $response['errors'][] = "Error: Site length less then 3 characters.";
        }
        if ( $site->environments[0]->address == "" ) {
            $response['errors'][] = "Error: Production environment address can't be empty.";
        }
        if ( $site->environments[0]->username == "" ) {
            $response['errors'][] = "Error: Production environment username can't be empty.";
        }
        if ( $site->environments[0]->protocol == "" ) {
            $response['errors'][] = "Error: Production environment protocol can't be empty.";
        }
        if ( $site->environments[0]->port == "" ) {
            $response['errors'][] = "Error: Production environment port can't be empty.";
        }
        if ( $site->environments[0]->port != "" and ! ctype_digit( $site->environments[0]->port ) ) {
            $response['errors'][] = "Error: Production environment port can only be numbers.";
        }
        if ( ! empty ( $site->environments[1] ) and $site->environments[1]->port and ! ctype_digit( $site->environments[1]->port ) ) {
            $response['errors'][] = "Error: Staging environment port can only be numbers.";
        }

        // Identity fields decide which account owns the row and which provider
        // credential the fleet automation will spend, so they are validated as
        // authorization input rather than stored as submitted. Administrators
        // keep the unrestricted path used by the provisioning flows.
        $user     = new User;
        $is_admin = $user->is_admin();

        if ( ! $is_admin ) {
            $account_id = empty( $site->account_id ) ? 0 : (int) $site->account_id;
            if ( $account_id < 1 || ! $user->verify_accounts( [ $account_id ] ) ) {
                $response['errors'][] = "Error: Invalid account.";
            }
            // customer_id widens domain visibility in Domains::__construct, so a
            // caller may only nominate an account they already belong to.
            if ( ! empty( $site->customer_id ) && ! $user->verify_accounts( [ (int) $site->customer_id ] ) ) {
                $response['errors'][] = "Error: Invalid customer account.";
            }
            // provider_id selects which stored API credential is used. The
            // house connection (user_id 0) is the shared default every
            // customer's provisioning runs on — the same policy the
            // new-site route applies — so only OTHER connections require
            // ownership. Requiring ownership of the house row silently
            // orphaned every customer-initiated Kinsta create (the site
            // existed at Kinsta but Site::create refused the record).
            if ( ! empty( $site->provider_id ) ) {
                $provider_row = Providers::get( (int) $site->provider_id );
                $is_house     = $provider_row && (int) $provider_row->user_id === 0;
                if ( ! $is_house && ! ( new Provider( (int) $site->provider_id ) )->verify_ownership() ) {
                    $response['errors'][] = "Error: Invalid provider.";
                }
            }
        }

        // provider and provider_site_id are interpolated into provider API paths.
        if ( ! empty( $site->provider ) && ! preg_match( '/^[a-z0-9_-]{1,32}$/i', (string) $site->provider ) ) {
            $response['errors'][] = "Error: Invalid provider name.";
        }
        if ( ! empty( $site->provider_site_id ) && ! preg_match( '/^[A-Za-z0-9._:-]{1,64}$/', (string) $site->provider_site_id ) ) {
            $response['errors'][] = "Error: Invalid provider site id.";
        }

        // Hunt for conflicting site names
        $site_check = Sites::where( [ "site" => $site->site ] );

        if ( count( $site_check ) > 0 ) {
            $response['errors'][] = "Error: Site name needs to be unique.";
        }

        if ( count($response['errors']) > 0 ) {
            return $response;
        }

        // Remove staging if empty
        if ( empty( $site->environments[1]->address ) ) {
            unset( $site->environments[1] );
        }

        if ( count($response['errors']) > 0 ) {
            return $response;
        }

        $time_now = date("Y-m-d H:i:s");
        $details  = (object) [
            "key"              => $site->key,
            "environment_vars" => $site->environment_vars,
            "subsites"         => "",
            "storage"          => "",
            "visits"           => "",
            "mailgun"          => "",
            "core"             => "",
            "remote_key"       => empty( $site->remote_key ) ? "" : $site->remote_key,
            "backup_settings"  => (object) [
                "mode"     => "direct",
                "interval" => "daily",
                "active"   => true
            ],
        ];
        $new_site = [
            'account_id'       => $site->account_id,
            'customer_id'      => empty( $site->customer_id ) ? "" : $site->customer_id,
            'name'             => $site->name,
            'site'             => $site->site,
            'provider'         => $site->provider,
            'provider_id'      => empty( $site->provider_id ) ? null : $site->provider_id,
            'provider_site_id' => empty( $site->provider_site_id ) ? null : $site->provider_site_id,
            'created_at'       => $time_now,
            'updated_at'       => $time_now,
            'details'          => json_encode( $details ),
            'screenshot'       => '0',
            'status'           => 'active',
        ];

        $site_id = Sites::insert( $new_site );

        if ( ! is_int( $site_id ) || $site_id == 0 ) {
            $response['response'] = json_encode( $new_site );
            $response['errors'][] = 'Failed to add new site';
            return $response;
        }

        $response['response'] = 'Successfully added new site';
        $response['site_id']  = $site_id;
        $this->site_id        = $site_id;
        $shared_with_ids      = [];
        foreach( $site->shared_with as $account_id ) {
            if ( $site->customer_id == $account_id or $site->account_id == $account_id ) {
                continue;
            }
            // Sharing a site writes an AccountSite row under the named account,
            // so a non-admin may only nominate accounts they belong to.
            if ( ! $is_admin && ! ( new User )->verify_accounts( [ (int) $account_id ] ) ) {
                continue;
            }
            $shared_with_ids[] = $account_id;
        }

        self::assign_accounts( $shared_with_ids );

        // Update environments
        foreach ( $site->environments as $environment ) {
            $new_environment = [
                'site_id'                 => $site_id,
                'created_at'              => $time_now,
                'updated_at'              => $time_now,
                'environment'             => $environment->environment,
                'address'                 => $environment->address,
                'username'                => $environment->username,
                'password'                => $environment->password,
                'protocol'                => $environment->protocol,
                'port'                    => $environment->port,
                'home_directory'          => $environment->home_directory,
                'database_username'       => $environment->database_username,
                'database_password'       => $environment->database_password,
                'offload_enabled'         => $environment->offload_enabled ?? '',
                'offload_access_key'      => $environment->offload_access_key ?? '',
                'offload_secret_key'      => $environment->offload_secret_key ?? '',
                'offload_bucket'          => $environment->offload_bucket ?? '',
                'offload_path'            => $environment->offload_path ?? '',
                'monitor_enabled'         => $environment->monitor_enabled ?? '',
                'updates_enabled'         => $environment->updates_enabled ?? '',
                'updates_exclude_plugins' => $environment->updates_exclude_plugins ?? '',
                'updates_exclude_themes'  => $environment->updates_exclude_themes ?? '',
            ];
            ( new Environments )->insert( $new_environment );
        }

        // Generate new customer if needed
        if ( empty( $site->customer_id ) ) {
            $site->customer_id = $created_customer_id > 0 ? (int) $created_customer_id : self::create_customer_account( $site->name );
            ( new Sites )->update( [ "customer_id" => $site->customer_id ], [ "site_id" => $site_id ] );
        }

        ActivityLog::log( 'created', 'site', $site_id, $site->name, "Created site {$site->name}", [], $site->customer_id ?? null );

        ( new Account( $site->account_id, true ) )->calculate_totals();
        return $response;
    }

    public function update( $site ) {

        // Work with array as PHP object
        $site     = (object) $site;

        // Prep for response to return
        $response = [];
        $is_admin = ( new User )->is_admin();

        // Validate site exists
        $current_site = ( new Sites )->get( $this->site_id );
        if ( $current_site == "" ) {
            $response['response'] = 'Error: Site ID not found.';
            return $response;
        }

        $account_id_previous       = $current_site->account_id;
        $time_now                  = date("Y-m-d H:i:s");
        $details                   = json_decode( $current_site->details );
        $details->key              = $site->key;
        $details->environment_vars = $site->environment_vars;

        // Updates post
        $update_site = [
            'site_id'     => $this->site_id,
            'account_id'  => $site->account_id,
            'customer_id' => $site->customer_id,
            'name'        => $site->name,
            'site'        => $site->site,
            'provider'    => $site->provider,
            'updated_at'  => $time_now,
            'details'     => json_encode( $details ),
        ];

        $update_response = ( new Sites )->update( $update_site, [ "site_id" => $this->site_id ] );

        if ( ! is_int( $update_response ) ) {
            $response['response'] = 'Failed updating site';
            return $response;
        }

        ActivityLog::log( 'updated', 'site', $this->site_id, $site->name, "Updated site {$site->name}", [], $site->customer_id ?? null );

        $response['response'] = 'Successfully updated site';
        $response['site_id']  = $this->site_id;
        $environment_ids      = self::environment_ids();
        $shared_with_ids      = [];
        foreach( $site->shared_with as $account_id ) {
            if ( $site->customer_id == $account_id or $site->account_id == $account_id ) {
                continue;
            }
            // Sharing a site writes an AccountSite row under the named account,
            // so a non-admin may only nominate accounts they belong to.
            if ( ! $is_admin && ! ( new User )->verify_accounts( [ (int) $account_id ] ) ) {
                continue;
            }
            $shared_with_ids[] = $account_id;
        }

        self::assign_accounts( $shared_with_ids );

        $new_environment_ids = array_column( $site->environments, "environment_id" );
        foreach( $environment_ids as $environment_id ) {
            if ( ! in_array( $environment_id, $new_environment_ids ) ) {
                ( new Environments )->delete( $environment_id );
            }
        }

        // Update environments
        $db_environments = new Environments();
        foreach ( $site->environments as $environment ) {
            // Add as new environment
            if ( empty( $environment['environment_id'] ) ) {
                // A new row keeps the name it was given when it is a valid
                // one (the old form only ever added Staging).
                $new_name = Environments::valid_name( $environment['environment'] ?? '' ) ? Environments::display_name( $environment['environment'] ) : 'Staging';
                if ( Environments::for_site( $this->site_id, $new_name ) ) {
                    continue;
                }
                $new_environment = [
                    'site_id'                 => $this->site_id,
                    'environment'             => $new_name,
                    'address'                 => $environment['address'],
                    'username'                => $environment['username'],
                    'password'                => $environment['password'],
                    'protocol'                => $environment['protocol'],
                    'port'                    => $environment['port'],
                    'home_directory'          => $environment['home_directory'],
                    'database_username'       => $environment['database_username'],
                    'database_password'       => $environment['database_password'],
                    'offload_enabled'         => $environment['offload_enabled'],
                    'offload_access_key'      => $environment['offload_access_key'],
                    'offload_secret_key'      => $environment['offload_secret_key'],
                    'offload_bucket'          => $environment['offload_bucket'],
                    'offload_path'            => $environment['offload_path'],
                    'monitor_enabled'         => $environment['monitor_enabled'],
                    'updates_enabled'         => $environment['updates_enabled'],
                    'updates_exclude_plugins' => $environment['updates_exclude_plugins'],
                    'updates_exclude_themes'  => $environment['updates_exclude_themes'],
                ];
                $environment_id = ( new Environments )->insert( $new_environment );
                continue;

            }
            // Verify this environment ID belongs to this site.
            if ( ! in_array( $environment['environment_id'], $environment_ids )) {
                continue;
            }
            $update_environment = [
                'address'                 => $environment['address'],
                'username'                => $environment['username'],
                'password'                => $environment['password'],
                'protocol'                => $environment['protocol'],
                'port'                    => $environment['port'],
                'home_directory'          => $environment['home_directory'],
                'database_username'       => $environment['database_username'],
                'database_password'       => $environment['database_password'],
                'offload_enabled'         => $environment['offload_enabled'],
                'offload_access_key'      => $environment['offload_access_key'],
                'offload_secret_key'      => $environment['offload_secret_key'],
                'offload_bucket'          => $environment['offload_bucket'],
                'offload_path'            => $environment['offload_path'],
                'monitor_enabled'         => $environment['monitor_enabled'],
                'updates_enabled'         => $environment['updates_enabled'],
                'updates_exclude_plugins' => $environment['updates_exclude_plugins'],
                'updates_exclude_themes'  => $environment['updates_exclude_themes'],
            ];
            $db_environments->update( $update_environment, [ 'environment_id' => $environment['environment_id'] ] );
        }
        ( new Account( $account_id_previous, true ) )->calculate_totals();
        ( new Account( $site->account_id, true ) )->calculate_totals();
        return $response;
    }

    public function update_mailgun( $domain ) {
        $site = ( new Sites )->get( $this->site_id );
        if ( $site == "" ) {
            $response['response'] = 'Error: Site ID not found.';
            return $response;
        }
        $details          = json_decode( $site->details );
        $details->mailgun = $domain;
        ( new Sites )->update( [ "details" => json_encode( $details ) ], [ "site_id" => $site->site_id ] );
        self::sync();
    }

    public function sync() {

        $command = "site sync {$this->site_id}";

        // Disable https when debug enabled
        if ( defined( 'CAPTAINCORE_DEBUG' ) && CAPTAINCORE_DEBUG ) {
            add_filter( 'https_ssl_verify', '__return_false' );
        }

        $data = [
            'timeout' => 45,
            'headers' => [
                'Content-Type' => 'application/json; charset=utf-8',
                'token'        => captaincore_get_cli_token()
            ],
            'body'        => json_encode( [ "command" => $command ]),
            'method'      => 'POST',
            'data_format' => 'body'
        ];

        // Add command to dispatch server
        $response = wp_remote_post( captaincore_cli_address() . "/run", $data );
        if ( is_wp_error( $response ) ) {
            $error_message = $response->get_error_message();
            return "Something went wrong: $error_message";
        }
        
        return $response["body"];
    }

    /**
     * Pull live SFTP/SSH connection details from the site's hosting provider
     * and reconcile them with the locally stored environment rows.
     *
     * Dispatches to the provider class named after $site->provider (e.g.
     * CaptainCore\Providers\Kinsta). A provider is considered to support
     * remote sync when its class exposes a static fetch_remote_environments()
     * method; sites whose provider doesn't yet implement it return a
     * "skipped" status rather than an error so fleet-wide sweeps can
     * progress past them cleanly.
     *
     * Returns:
     *   [
     *     'status'   => 'in-sync' | 'updated' | 'skipped' | 'error',
     *     'message'  => string,
     *     'changes'  => [ [ 'environment', 'field', 'before', 'after' ], ... ],
     *     'warnings' => string[],
     *   ]
     *
     * @param bool $dry_run       When true, diffs are computed but no writes occur.
     * @param bool $prune_missing When true, remove non-Production provider-hosted
     *                            environments confirmed absent for at least
     *                            MISSING_ENV_PRUNE_GRACE_SECONDS while Production
     *                            is still present at the provider.
     */
    public function remote_sync( $dry_run = false, $prune_missing = false ) {
        $result = [
            'status'         => 'in-sync',
            'message'        => '',
            'changes'        => [],
            'warnings'       => [],
            'removed'        => [],
            'marked_missing' => [],
        ];

        $site = ( new Sites )->get( $this->site_id );
        if ( empty( $site ) || empty( $site->site_id ) ) {
            $result['status']  = 'error';
            $result['message'] = "Site #{$this->site_id} not found";
            return $result;
        }

        // Resolve the provider class and verify it implements the fetch convention.
        if ( empty( $site->provider ) ) {
            $result['status']  = 'skipped';
            $result['message'] = 'Site has no provider configured';
            return $result;
        }
        $provider_class = 'CaptainCore\\Providers\\' . ucfirst( $site->provider );
        if ( ! class_exists( $provider_class ) || ! method_exists( $provider_class, 'fetch_remote_environments' ) ) {
            $result['status']  = 'skipped';
            $result['message'] = "Provider '{$site->provider}' does not implement remote sync yet";
            return $result;
        }

        // Skip multi-tenant "stacked" sites. They share a Kinsta environment
        // with a host site and are distinguished by custom environment vars
        // (e.g. STACKED_SITE_ID); the provider API can't see them, so pulling
        // credentials would overwrite the tenant's values with the host's.
        $details = $this->decode_details( $site );
        $env_vars = $details['environment_vars'] ?? null;
        if ( is_array( $env_vars ) && ! empty( $env_vars ) ) {
            $result['status']  = 'skipped';
            $result['message'] = 'Site has custom environment vars (multi-tenant setup)';
            if ( ! $dry_run ) {
                $this->record_remote_sync_timestamp( $site, $result['status'] );
            }
            return $result;
        }

        // Resolve provider_site_id, auto-discovering if missing.
        $provider_site_id = $site->provider_site_id;
        if ( empty( $provider_site_id ) ) {
            $resolved = $this->resolve_provider_site_id( $site, $provider_class );
            if ( is_wp_error( $resolved ) ) {
                $result['status']  = 'error';
                $result['message'] = $resolved->get_error_message();
                $candidates = $resolved->get_error_data( 'candidates' );
                if ( ! empty( $candidates ) ) {
                    $result['warnings'][] = 'Multiple matches: ' . wp_json_encode( $candidates );
                }
                return $result;
            }
            $provider_site_id = $resolved;
            if ( ! $dry_run ) {
                ( new Sites )->update(
                    [ 'provider_site_id' => $provider_site_id, 'updated_at' => date( 'Y-m-d H:i:s' ) ],
                    [ 'site_id' => $this->site_id ]
                );
                ActivityLog::log( 'updated', 'site', $this->site_id, $site->name, "Auto-resolved {$site->provider} provider_site_id to {$provider_site_id}" );
            }
            $result['warnings'][] = "Auto-resolved missing provider_site_id to {$provider_site_id}";
            $site->provider_site_id = $provider_site_id;
        }

        // Fetch normalized envs from the provider.
        $remote_envs = $provider_class::fetch_remote_environments( $provider_site_id, $site->provider_id, $this->site_id );
        if ( is_wp_error( $remote_envs ) ) {
            $result['status']  = 'error';
            $result['message'] = $remote_envs->get_error_message();
            return $result;
        }

        $remote_by_label = [];
        foreach ( $remote_envs as $remote_env ) {
            $remote_by_label[ $remote_env['environment'] ] = $remote_env;
        }

        $local_envs            = ( new Environments )->where( [ 'site_id' => $this->site_id ] );
        $fields                = [ 'address', 'port', 'username', 'password', 'home_directory' ];
        $local_labels          = [];
        $has_remote_production = isset( $remote_by_label['Production'] );

        foreach ( $local_envs as $local_env ) {
            $local_labels[] = $local_env->environment;
            $env_details    = $this->decode_details( $local_env );

            if ( ! isset( $remote_by_label[ $local_env->environment ] ) ) {
                // Only non-Production environments hosted at the site's provider
                // (never self-hosted server_id > 0, never external SSH environments
                // with a per-environment provider override, never Production, never
                // when the provider response didn't positively include Production)
                // are eligible for missing-environment tracking and pruning.
                $eligible_for_prune = $has_remote_production
                    && strcasecmp( (string) $local_env->environment, 'Production' ) !== 0
                    && Environments::host( $local_env, $site ) === (string) $site->provider;

                if ( ! $eligible_for_prune ) {
                    $result['warnings'][] = "Local '{$local_env->environment}' environment has no match on {$site->provider}";
                    continue;
                }

                $missing_since = isset( $env_details['provider_missing_since'] ) ? (string) $env_details['provider_missing_since'] : '';
                $missing_ts    = $missing_since !== '' ? strtotime( $missing_since . ' UTC' ) : false;
                $elapsed       = $missing_ts !== false ? ( time() - $missing_ts ) : 0;

                if ( $prune_missing && $missing_ts !== false && $elapsed >= self::MISSING_ENV_PRUNE_GRACE_SECONDS ) {
                    if ( ! $dry_run ) {
                        ( new Environments )->delete( (int) $local_env->environment_id );
                        Sites::update_environments_cache( $this->site_id );
                        ActivityLog::log(
                            'deleted',
                            'site',
                            $this->site_id,
                            $site->name,
                            "Auto-removed {$local_env->environment} environment for {$site->name} (absent on {$site->provider} since {$missing_since} UTC)",
                            [],
                            $site->customer_id ? $site->customer_id : null
                        );
                        ProcessLog::insert(
                            "Auto-removed {$local_env->environment} environment (no longer exists on {$site->provider})",
                            $this->site_id
                        );
                    }
                    $result['removed'][] = $local_env->environment;
                    $result['changes'][] = [
                        'environment' => $local_env->environment,
                        'field'       => 'removed',
                        'before'      => "missing since {$missing_since} UTC",
                        'after'       => $dry_run ? 'would remove' : 'removed',
                    ];
                    continue;
                }

                // Strike 1 (or still within the grace window): mark missing without deleting.
                if ( $missing_since === '' ) {
                    $missing_since = gmdate( 'Y-m-d H:i:s' );
                    if ( ! $dry_run ) {
                        $env_details['provider_missing_since'] = $missing_since;
                        ( new Environments )->update(
                            [ 'details' => wp_json_encode( $env_details ) ],
                            [ 'environment_id' => $local_env->environment_id ]
                        );
                    }
                    $result['marked_missing'][] = $local_env->environment;
                    $result['warnings'][]       = "Local '{$local_env->environment}' environment has no match on {$site->provider}; marked missing (grace period 20h before auto-prune)";
                } else {
                    $age_hours                  = round( max( 0, $elapsed ) / 3600, 1 );
                    $result['marked_missing'][] = $local_env->environment;
                    $result['warnings'][]       = "Local '{$local_env->environment}' environment has no match on {$site->provider} (missing {$age_hours}h; waiting for 20h grace period)";
                }
                continue;
            }

            $remote_env = $remote_by_label[ $local_env->environment ];
            $update     = [];
            foreach ( $fields as $field ) {
                $local_value  = (string) ( $local_env->$field ?? '' );
                $remote_value = (string) ( $remote_env[ $field ] ?? '' );
                if ( $remote_value === '' ) {
                    // Don't blow away local values with an empty remote response.
                    continue;
                }
                if ( $local_value !== $remote_value ) {
                    $update[ $field ]    = $remote_value;
                    $result['changes'][] = [
                        'environment' => $local_env->environment,
                        'field'       => $field,
                        'before'      => self::mask_value( $field, $local_value ),
                        'after'       => self::mask_value( $field, $remote_value ),
                    ];
                }
            }
            // Environment is present at the provider — clear any prior missing mark.
            if ( isset( $env_details['provider_missing_since'] ) ) {
                unset( $env_details['provider_missing_since'] );
                $update['details'] = wp_json_encode( $env_details );
            }
            if ( ! empty( $update ) && ! $dry_run ) {
                $update['updated_at'] = date( 'Y-m-d H:i:s' );
                ( new Environments )->update( $update, [ 'environment_id' => $local_env->environment_id ] );
            }
        }

        // Premium environments at the host become environments of the site
        // (Kinsta: anything but live and staging; Staging stays an explicit Link).
        $linked = [];
        if ( ! $dry_run && method_exists( $provider_class, 'connect_premium_environments' ) ) {
            $linked = (array) $provider_class::connect_premium_environments( $this->site_id );
            foreach ( $linked as $label ) {
                $result['changes'][] = [ 'environment' => $label, 'field' => 'linked', 'before' => '', 'after' => 'linked' ];
            }
        }

        // Surface remote envs the local DB doesn't track.
        foreach ( $remote_by_label as $label => $remote_env ) {
            if ( ! in_array( $label, $local_labels, true ) && ! in_array( $label, $linked, true ) ) {
                $result['warnings'][] = "{$site->provider} has '{$label}' environment but it isn't tracked locally";
            }
        }

        if ( ! empty( $result['changes'] ) ) {
            $result['status']  = 'updated';
            $result['message'] = count( $result['changes'] ) . " field(s) updated from {$site->provider}";

            if ( ! $dry_run ) {
                $summary = [];
                foreach ( $result['changes'] as $change ) {
                    $summary[] = "{$change['environment']}.{$change['field']}";
                }
                ActivityLog::log( 'updated', 'site', $this->site_id, $site->name, 'Remote sync updated: ' . implode( ', ', $summary ) );

                // Push corrected credentials down to the CLI worker synchronously
                // via /run. This mirrors the API path used by the site dialog's
                // "update" action and makes sure the rclone configs are actually
                // regenerated before we move on to the next site. Queued /tasks
                // dispatch was unreliable in the WP-CLI context.
                $sync_response = Run::execute( "site sync {$this->site_id}" );
                if ( is_wp_error( $sync_response ) ) {
                    $result['warnings'][] = 'Site sync dispatch failed: ' . $sync_response->get_error_message();
                }
            }
        } else {
            $result['message'] = "All environments already in sync with {$site->provider}";
        }

        // Stamp the sync attempt in details.last_remote_sync_at so fleet-wide
        // sweeps can order by staleness. Write for updated / in-sync outcomes;
        // errors are left alone so they're retried on the next pass.
        if ( ! $dry_run ) {
            $this->record_remote_sync_timestamp( $site, $result['status'] );
        }

        return $result;
    }

    /**
     * Persist a last_remote_sync_at stamp into wp_captaincore_sites.details.
     * Writes for successful and skipped outcomes so fleet-wide --stale
     * filters work uniformly. Errors are left alone so they're retried on
     * the next pass.
     */
    protected function record_remote_sync_timestamp( $site, $status ) {
        if ( ! in_array( $status, [ 'in-sync', 'updated', 'skipped' ], true ) ) {
            return;
        }
        $details = $this->decode_details( $site );
        $details['last_remote_sync_at'] = gmdate( 'Y-m-d H:i:s' );
        ( new Sites )->update(
            [ 'details' => wp_json_encode( $details ) ],
            [ 'site_id' => $this->site_id ]
        );
    }

    /**
     * Decode the site's details JSON blob into an associative array.
     * Returns an empty array for empty / invalid values.
     */
    protected function decode_details( $site ) {
        if ( empty( $site->details ) ) {
            return [];
        }
        $decoded = json_decode( $site->details, true );
        return is_array( $decoded ) ? $decoded : [];
    }

    /**
     * Find the matching remote site id for a local site when the
     * provider_site_id is missing. Uses the provider class's fetch_remote_sites()
     * method and matches its slug/name against the local site name and tracked
     * domains. Returns the remote id, or a WP_Error with 'candidates' data when
     * 0 or >1 sites match.
     */
    protected function resolve_provider_site_id( $site, $provider_class ) {
        if ( ! method_exists( $provider_class, 'fetch_remote_sites' ) ) {
            return new \WP_Error( 'provider_no_site_list', "Provider '{$site->provider}' does not expose a site list for auto-resolution" );
        }
        $remote_sites = $provider_class::fetch_remote_sites( $site->provider_id );
        if ( empty( $remote_sites ) ) {
            return new \WP_Error( 'provider_no_remote_sites', "Could not fetch site list from {$site->provider}" );
        }

        // Build the set of local strings to match against:
        //   - the site's `name` (often a domain like example.com)
        //   - the bare hostname label of that name (e.g. austinginder from austinginder.kinsta.cloud)
        //   - all tracked domains for this site, plus their bare hostnames
        $needles = [];
        $add_needle = function ( $value ) use ( &$needles ) {
            $value = strtolower( trim( (string) $value ) );
            if ( $value === '' ) {
                return;
            }
            $needles[ $value ] = true;
            // Strip leading "www."
            if ( strpos( $value, 'www.' ) === 0 ) {
                $needles[ substr( $value, 4 ) ] = true;
            }
            // First DNS label (e.g. "austinginder" from "austinginder.kinsta.cloud")
            $first_label = strtok( $value, '.' );
            if ( $first_label && $first_label !== $value ) {
                $needles[ $first_label ] = true;
            }
        };

        $add_needle( $site->name );
        foreach ( $this->domains() as $domain ) {
            $add_needle( $domain->name );
        }

        $matches = [];
        foreach ( $remote_sites as $remote ) {
            $candidates = [
                strtolower( (string) ( $remote['slug'] ?? '' ) ),
                strtolower( (string) ( $remote['name'] ?? '' ) ),
            ];
            foreach ( $candidates as $candidate ) {
                if ( $candidate !== '' && isset( $needles[ $candidate ] ) ) {
                    $matches[ $remote['remote_id'] ] = $remote;
                    break;
                }
            }
        }
        $matches = array_values( $matches );

        if ( count( $matches ) === 1 ) {
            return $matches[0]['remote_id'];
        }
        if ( count( $matches ) > 1 ) {
            return new \WP_Error(
                'provider_multiple_matches',
                "Multiple {$site->provider} sites match '{$site->name}'. Set provider_site_id manually.",
                [ 'candidates' => $matches ]
            );
        }
        return new \WP_Error(
            'provider_no_match',
            "No {$site->provider} site matches '{$site->name}'. Set provider_site_id manually."
        );
    }

    /**
     * Mask sensitive values for response payloads. Only the password field is
     * masked; everything else is returned verbatim so admins can see what
     * changed without exposing the actual secret in logs / browser history.
     */
    protected static function mask_value( $field, $value ) {
        if ( $field !== 'password' ) {
            return (string) $value;
        }
        $value = (string) $value;
        if ( $value === '' ) {
            return '';
        }
        if ( strlen( $value ) <= 4 ) {
            return '****';
        }
        return '****' . substr( $value, -4 );
    }

    public function insert_accounts( $account_ids = [] ) {
        $accountsite = new AccountSite();
        foreach( $account_ids as $account_id ) {

            // Fetch current records
            $lookup = $accountsite->where( [ "site_id" => $this->site_id, "account_id" => $account_id ] );

            // Add new record
            if ( count($lookup) == 0 ) {
                $accountsite->insert( [ "site_id" => $this->site_id, "account_id" => $account_id ] );
            }
        }
    }

    public function assign_accounts( $account_ids = [] ) {

        $site_name   = ( new Sites )->get( $this->site_id )->name ?? '';
        $accountsite = new AccountSite();

        // Fetch current records
        $current_account_ids = array_column ( $accountsite->where( [ "site_id" => $this->site_id ] ), "account_id" );

        // Removed current records not found new records.
        foreach ( array_diff( $current_account_ids, $account_ids ) as $account_id ) {
            $records = $accountsite->where( [ "site_id" => $this->site_id, "account_id" => $account_id ] );
            foreach ( $records as $record ) {
                $accountsite->delete( $record->account_site_id );
            }
            ActivityLog::log( 'unshared', 'site', $this->site_id, $site_name, "Unshared site {$site_name} with account", [], $account_id );
        }

        // Add new records
        foreach ( array_diff( $account_ids, $current_account_ids ) as $account_id ) {
            $accountsite->insert( [ "site_id" => $this->site_id, "account_id" => $account_id ] );
            ActivityLog::log( 'shared', 'site', $this->site_id, $site_name, "Shared site {$site_name} with account", [], $account_id );
        }

        // Calculate new totals
        $all_account_ids = array_unique( array_merge ( $account_ids, $current_account_ids ) );
        foreach ( $all_account_ids as $account_id ) {
            ( new Account( $account_id, true ) )->calculate_totals();
        }

    }

    public function mark_inactive() {
        $site     = self::get();
        ActivityLog::log( 'deleted', 'site', $this->site_id, $site->name, "Deleted site {$site->name}", [], $site->customer_id ?? null );
        $time_now = date("Y-m-d H:i:s");
        ( new Sites )->update( [ "status" => "inactive", "updated_at" => $time_now ], [ "site_id" => $this->site_id ] );
        ( new Account( $site->account_id ) )->calculate_usage();
    }

    /**
     * Hard delete: the site row and every row that only exists because of
     * it. `Sites::delete` alone used to leave environments, account links,
     * captures and session snapshots behind. Snapshots, audits and process
     * logs are kept on purpose: they are history a customer or operator may
     * still open (a final snapshot's download link resolves through its row).
     *
     * Returns the rows removed per table.
     */
    public function delete() {
        global $wpdb;
        $site_id = intval( $this->site_id );
        if ( $site_id <= 0 ) {
            return [];
        }
        return self::delete_rows_for_site( $site_id );
    }

    /**
     * Removes the site row (if any) and its dependent rows for one site_id.
     * Shared by delete() and the orphan-rows sweeper, which calls it for
     * site_ids whose site row is already gone.
     */
    public static function delete_rows_for_site( $site_id ) {
        global $wpdb;
        $site_id = intval( $site_id );
        $p       = $wpdb->prefix;
        $removed = [];

        $environment_ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            "SELECT environment_id FROM {$p}captaincore_environments WHERE site_id = %d", $site_id
        ) ) );
        if ( ! empty( $environment_ids ) ) {
            $in                 = implode( ',', $environment_ids );
            $removed['scripts'] = (int) $wpdb->query( "DELETE FROM {$p}captaincore_scripts WHERE environment_id IN ($in)" );
        }
        foreach ( [ 'captures', 'session_snapshots', 'environments', 'account_site' ] as $table ) {
            $removed[ $table ] = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$p}captaincore_{$table} WHERE site_id = %d", $site_id ) );
        }
        $removed['sites'] = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$p}captaincore_sites WHERE site_id = %d", $site_id ) );
        return $removed;
    }

    public function captures( $environment = "production" ) {

        $environment_id = self::fetch_environment_id( $environment );
        $captures       = new Captures();
        $results        = $captures->where( [ "site_id" => $this->site_id, "environment_id" => $environment_id ] );
        $upload_uri     = get_option( 'options_remote_upload_uri' );
        $site           = ( new Sites )->get( $this->site_id );
        $image_base_url = $upload_uri . $site->site . '_' . $this->site_id . '/' . strtolower( $environment ) . '/captures/';
        $no_screenshot  = self::capture_pages_without_screenshots( $environment_id );

        foreach ( $results as $result ) {
            $created_at_friendly = new \DateTime( $result->created_at );
            $created_at_friendly->setTimezone( new \DateTimeZone( get_option( 'gmt_offset' ) ) );
            $created_at_friendly = date_format( $created_at_friendly, 'D, M jS Y g:i a');
            $result->created_at_friendly =  $created_at_friendly;
            $result->pages = json_decode( $result->pages );
            // Older captures recorded an image for these pages although none was ever taken.
            $result->pages = array_values( array_filter( (array) $result->pages, function( $page ) use ( $no_screenshot ) {
                return ! empty( $page->image ) && ! in_array( $page->name, $no_screenshot, true );
            } ) );
            $result->image_base_url = $image_base_url;
            foreach ( $result->pages as $page ) {
                $page->image_url = $image_base_url . str_replace( '#', '%23', $page->image );
            }
        }

        return $results;

    }

    public function quicksave_get( $hash, $environment = "production" ) {

        // argv form: the dispatch server execs these verbatim instead of
        // re-tokenizing a command string on whitespace, so neither the
        // environment nor the hash can add arguments to the invocation.
        $environment = Run::safe_environment( $environment );
        $args        = [ 'quicksave', 'get', "{$this->site_id}-{$environment}", (string) $hash ];

        // Disable https when debug enabled
        if ( defined( 'CAPTAINCORE_DEBUG' ) && CAPTAINCORE_DEBUG ) {
            add_filter( 'https_ssl_verify', '__return_false' );
        }

        $data = [
            'timeout' => 45,
            'headers' => [
                'Content-Type' => 'application/json; charset=utf-8',
                'token'        => captaincore_get_cli_token()
            ],
            'body'        => json_encode( [ "args" => $args ]),
            'method'      => 'POST',
            'data_format' => 'body'
        ];

        // Add command to dispatch server
        $response = wp_remote_post( captaincore_cli_address() . "/run", $data );
        if ( is_wp_error( $response ) ) {
            $error_message = $response->get_error_message();
            return [];
        }

        $json    = json_decode( $response["body"] );

        if ( json_last_error() != JSON_ERROR_NONE ) {
            return [];
        }

        return $json;

    }

    public function backup_show_file( $backup_id, $file_id, $environment = "production" ) {

        $environment = Run::safe_environment( $environment );
        $file    = base64_encode( $file_id );
        $args    = [ 'backup', 'show', "{$this->site_id}-{$environment}", (string) $backup_id, $file ];

        // Disable https when debug enabled
        if ( defined( 'CAPTAINCORE_DEBUG' ) && CAPTAINCORE_DEBUG ) {
            add_filter( 'https_ssl_verify', '__return_false' );
        }

        return Run::CLI_Stream( $args );
    }

    public function backup_get( $backup_id, $environment = "production" ) {

        $environment = Run::safe_environment( $environment );
        $args        = [ 'backup', 'get', "{$this->site_id}-{$environment}", (string) $backup_id ];

        // Disable https when debug enabled
        if ( defined( 'CAPTAINCORE_DEBUG' ) && CAPTAINCORE_DEBUG ) {
            add_filter( 'https_ssl_verify', '__return_false' );
        }

        $data = [
            'timeout' => 45,
            'headers' => [
                'Content-Type' => 'application/json; charset=utf-8',
                'token'        => captaincore_get_cli_token()
            ],
            'body'        => json_encode( [ "args" => $args ]),
            'method'      => 'POST',
            'data_format' => 'body'
        ];

        // Add command to dispatch server
        $response = wp_remote_post( captaincore_cli_address() . "/run", $data );
        if ( is_wp_error( $response ) ) {
            $error_message = $response->get_error_message();
            return [];
        }
        return $response["body"];

    }

    public function resolve_backup_id( $backup_id, $environment = "production" ) {
        $backup_id = trim( (string) $backup_id );
        if ( preg_match( '/^[0-9a-f]{64}$/i', $backup_id ) ) {
            return $backup_id;
        }

        $list = $this->backups( $environment, [ 'fields' => [ 'id', 'short_id' ] ] );
        if ( ! is_array( $list ) ) {
            return new \WP_Error( 'backup_list_failed', 'Could not list backups to resolve short ID.', [ 'status' => 502 ] );
        }

        $matches = [];
        foreach ( $list as $item ) {
            $full_id  = isset( $item->id ) ? (string) $item->id : '';
            $short_id = isset( $item->short_id ) ? (string) $item->short_id : substr( $full_id, 0, 8 );
            if ( $full_id === '' ) {
                continue;
            }
            if ( strcasecmp( $full_id, $backup_id ) === 0 || strcasecmp( $short_id, $backup_id ) === 0 || stripos( $full_id, $backup_id ) === 0 ) {
                $matches[] = $full_id;
            }
        }

        if ( count( $matches ) === 1 ) {
            return $matches[0];
        }
        if ( count( $matches ) > 1 ) {
            return new \WP_Error( 'ambiguous_backup_id', 'Backup ID prefix matches multiple snapshots; pass more characters.', [ 'status' => 409 ] );
        }
        return new \WP_Error( 'backup_not_found', 'Backup not found.', [ 'status' => 404 ] );
    }

    public static function filter_backups( $result, $options = [], &$total = null ) {
        if ( ! is_array( $result ) ) {
            $total = 0;
            return [];
        }

        usort( $result, function ( $a, $b ) {
            $ta = isset( $a->time ) ? strtotime( (string) $a->time ) : 0;
            $tb = isset( $b->time ) ? strtotime( (string) $b->time ) : 0;
            if ( $ta === false ) {
                $ta = 0;
            }
            if ( $tb === false ) {
                $tb = 0;
            }
            return $tb <=> $ta;
        } );

        $since_ts = isset( $options['since_ts'] ) ? (int) $options['since_ts'] : null;
        $until_ts = isset( $options['until_ts'] ) ? (int) $options['until_ts'] : null;

        if ( $since_ts !== null || $until_ts !== null ) {
            $result = array_values( array_filter( $result, function ( $item ) use ( $since_ts, $until_ts ) {
                $ts = isset( $item->time ) ? strtotime( (string) $item->time ) : false;
                if ( $ts === false ) {
                    return false;
                }
                if ( $since_ts !== null && $ts < $since_ts ) {
                    return false;
                }
                if ( $until_ts !== null && $ts > $until_ts ) {
                    return false;
                }
                return true;
            } ) );
        }

        $total = count( $result );

        $offset = isset( $options['offset'] ) ? max( 0, (int) $options['offset'] ) : 0;
        $limit  = isset( $options['limit'] ) ? max( 0, (int) $options['limit'] ) : 0;

        if ( $offset > 0 || $limit > 0 ) {
            $result = array_slice( $result, $offset, $limit > 0 ? $limit : null );
        }

        $fields = ! empty( $options['fields'] ) && is_array( $options['fields'] ) ? $options['fields'] : [];

        if ( ! empty( $fields ) ) {
            $projected = [];
            foreach ( $result as $item ) {
                $row = new \stdClass();
                foreach ( $fields as $field ) {
                    if ( property_exists( $item, $field ) ) {
                        $row->$field = $item->$field;
                    } elseif ( $field === 'short_id' && isset( $item->id ) ) {
                        $row->short_id = substr( (string) $item->id, 0, 8 );
                    }
                }
                $projected[] = $row;
            }
            return $projected;
        }

        foreach ( $result as $item ) {
            $item->loading = true;
            $item->omitted = false;
            $item->files   = [];
            $item->tree    = [];
            $item->active  = [];
            $item->preview = "";
        }

        return $result;
    }

    public function backups( $environment = "production", $options = [], &$total = null ) {

        $environment = Run::safe_environment( $environment );
        $args        = [ 'backup', 'list', "{$this->site_id}-{$environment}", '--format=json' ];

        // Disable https when debug enabled
        if ( defined( 'CAPTAINCORE_DEBUG' ) && CAPTAINCORE_DEBUG ) {
            add_filter( 'https_ssl_verify', '__return_false' );
        }

        $data = [
            'timeout' => 45,
            'headers' => [
                'Content-Type' => 'application/json; charset=utf-8',
                'token'        => captaincore_get_cli_token()
            ],
            'body'        => json_encode( [ "args" => $args ]),
            'method'      => 'POST',
            'data_format' => 'body'
        ];

        // Add command to dispatch server
        $response = wp_remote_post( captaincore_cli_address() . "/run", $data );
        if ( is_wp_error( $response ) ) {
            $error_message = $response->get_error_message();
            return "Something went wrong: $error_message";
        }

        $result = json_decode( $response["body"] );

        if ( json_last_error() != JSON_ERROR_NONE ) {
            $total = 0;
            return [];
        }

        return self::filter_backups( $result, $options, $total );

    }

    public function logs_archive_list( $environment = "production" ) {

        $environment = Run::safe_environment( $environment );
        $args        = [ 'logs', 'archive-list', "{$this->site_id}-{$environment}" ];

        if ( defined( 'CAPTAINCORE_DEBUG' ) && CAPTAINCORE_DEBUG ) {
            add_filter( 'https_ssl_verify', '__return_false' );
        }

        $data = [
            'timeout' => 45,
            'headers' => [
                'Content-Type' => 'application/json; charset=utf-8',
                'token'        => captaincore_get_cli_token()
            ],
            'body'        => json_encode( [ "args" => $args ]),
            'method'      => 'POST',
            'data_format' => 'body'
        ];

        $response = wp_remote_post( captaincore_cli_address() . "/run", $data );
        if ( is_wp_error( $response ) ) {
            return [];
        }

        $result = json_decode( $response["body"] );
        if ( json_last_error() != JSON_ERROR_NONE ) {
            return [];
        }
        return $result;
    }

    public function logs_archive_get( $file, $environment = "production" ) {

        $environment = Run::safe_environment( $environment );
        $args        = [ 'logs', 'archive-get', "{$this->site_id}-{$environment}", $file ];

        if ( defined( 'CAPTAINCORE_DEBUG' ) && CAPTAINCORE_DEBUG ) {
            add_filter( 'https_ssl_verify', '__return_false' );
        }

        $data = [
            'timeout' => 45,
            'headers' => [
                'Content-Type' => 'application/json; charset=utf-8',
                'token'        => captaincore_get_cli_token()
            ],
            'body'        => json_encode( [ "args" => $args ]),
            'method'      => 'POST',
            'data_format' => 'body'
        ];

        $response = wp_remote_post( captaincore_cli_address() . "/run", $data );
        if ( is_wp_error( $response ) ) {
            return new \WP_Error( 'cli_error', $response->get_error_message(), [ 'status' => 500 ] );
        }

        $result = json_decode( $response["body"] );
        if ( json_last_error() != JSON_ERROR_NONE ) {
            return new \WP_Error( 'cli_parse_error', 'Invalid response from CLI', [ 'status' => 500 ] );
        }
        return $result;
    }

    public function generate_screenshot() {
        $site         = Sites::get( $this->site_id );
        $environments = self::environments();
        
        foreach( $environments as $environment ) {
            $capture = Captures::latest_capture( [ "site_id" => $this->site_id, "environment_id" => $environment->environment_id ] );
            if ( empty( $capture ) ) {
                continue;
            }
            $created_at               = strtotime( $capture->created_at );
            $git_commit_short         = substr( $capture->git_commit, 0, 7 );
            $details                  = isset( $environment->details ) ? $environment->details : (object) [];
            $details->screenshot_base = "{$created_at}_{$git_commit_short}";
            Environments::update( [ "screenshot" => true, "details" => json_encode( $details ) ], [ "environment_id" => $environment->environment_id ] );

            // Update sites if needed
            if ( $environment->environment == "Production" ) {
                $details                  = json_decode( $site->details );
                $details->screenshot_base = "{$created_at}_{$git_commit_short}";
                Sites::update( [ "screenshot" => true, "details" => json_encode( $details ) ], [ "site_id" => $site->site_id ] );
            }
        }
        self::sync();
    }

    public function customer() {
        $customer = (object) [];
        if ( $customer ) {
            foreach ( $customer as $customer_id ) {
                $customer_name = get_post_field( 'post_title', $customer_id, 'raw' );
                $addons        = get_field( 'addons', $customer_id );
                if ( $addons == '' ) {
                    $addons = [];
                }
                $site_details->customer = array(
                    'customer_id'    => $customer_id,
                    'name'           => $customer_name,
                    'hosting_addons' => $addons,
                    'hosting_plan'   => array(
                        'name'          => get_field( 'hosting_plan', $customer_id ),
                        'visits_limit'  => get_field( 'visits_limit', $customer_id ),
                        'storage_limit' => get_field( 'storage_limit', $customer_id ),
                        'sites_limit'   => get_field( 'sites_limit', $customer_id ),
                        'price'         => get_field( 'price', $customer_id ),
                    ),
                    'usage'          => array(
                        'storage' => get_field( 'storage', $customer_id ),
                        'visits'  => get_field( 'visits', $customer_id ),
                        'sites'   => get_field( 'sites', $customer_id ),
                    ),
                );
            }
        }

        if ( count( $site_details->customer ) == 0 ) {
            $site_details->customer = array(
                'customer_id'   => '',
                'name'          => '',
                'hosting_plan'  => '',
                'visits_limit'  => '',
                'storage_limit' => '',
                'sites_limit'   => '',
            );
        }

    }

    public function account() {
        $site    = ( new Sites )->get( $this->site_id );
        $account = ( new Accounts )->get( $site->account_id );
        $plan    =  empty( $account->plan ) ? "" : json_decode( $account->plan );
        $results = [
            'account_id' => $site->account_id,
            'name'       => empty( $account->name ) ? "" : $account->name,
        ];

        // A site reaches this method through the owning account, the customer
        // account or a share, so this account is often not the caller's. The
        // commercial record - price, addons, credits, billing owner - follows
        // account membership and the tier's own plan permission, which is what
        // tier_permissions() already expresses for the billing screens.
        $user  = new User;
        $level = $user->account_level( $site->account_id );
        if ( $level !== false ) {
            $perms = User::tier_permissions( $level );
            $results['defaults'] = empty( $account->defaults ) ? "" : json_decode( $account->defaults );
            if ( ! empty( $perms['plan'] ) ) {
                $results['plan'] = $plan;
            }
        }
        return $results;
    }

    public function domains() {
        $site          = ( new Sites )->get( $this->site_id );
        $domains       = [];
        $domain_ids   = ( new AccountDomain )->where( [ "account_id" => $site->customer_id ] );
        $domain_ids   = array_column( $domain_ids, "domain_id" );
        $domain_ids   = array_filter( array_unique( $domain_ids ) );
        foreach ( $domain_ids as $domain_id ) {
            $domain    = ( new Domains )->get( $domain_id );
            if ( empty( $domain->name ) || empty( $domain->domain_id ) ) {
                continue;
            }
            $domains[] = (object) [ 
                "domain_id" => $domain->domain_id,
                "name"      => $domain->name,
            ];
        }
        return $domains;
    }

    public function shared_with() {
        $site          = ( new Sites )->get( $this->site_id );
        $accounts      = [];
        $account_ids   = ( new AccountSite )->where( [ "site_id" => $this->site_id ] );
        $account_ids   = array_column( $account_ids, "account_id" );
        $account_ids[] = $site->account_id;
        $account_ids[] = $site->customer_id;
        $account_ids   = array_filter( array_unique( $account_ids ) );
        foreach ( $account_ids as $account_id ) {
            $account    = ( new Accounts )->get( $account_id );
            $accounts[] = (object) [ 
                "account_id" => $account->account_id,
                "name"       => $account->name,
            ];
        }
        return $accounts;
    }

    public function shared_with_ids() {
        return array_column( self::shared_with(), 'account_id' );
    }

    public function fetch() {
        $site                   = ( new Sites )->get( $this->site_id );
        $details                = json_decode( $site->details );
        $site->filtered         = true;
        $site->removed          = isset( $details->removed ) ? $details->removed : false;
        $site->loading          = false;
        $site->key              = empty( $details->key ) ? null : $details->key;
        $site->core             = $details->core;
        $site->mailgun          = $details->mailgun;
        $site->console_errors   = isset( $details->console_errors ) ? $details->console_errors : "";
        $site->environment_vars = isset( $details->environment_vars ) ? $details->environment_vars : [];
        $site->backup_settings  = isset( $details->backup_settings ) ? $details->backup_settings : (object) [ "mode" => "direct", "interval" => "daily", "active" => true ];
        $site->subsites         = $details->subsites;
        $site->storage          = $details->storage;
        $site->visits           = $details->visits;
        $site->outdated         = false;
        $site->screenshot_base  = isset( $details->screenshot_base ) ? $details->screenshot_base : "";
        
        // Mark site as outdated if sync older then 48 hours
        if ( strtotime( $site->updated_at ) <= strtotime( "-48 hours" ) ) {
            $site->outdated = true;
        }

        unset( $site->token );
        unset( $site->created_at );
        unset( $site->details );
        unset( $site->status );
        unset( $site->site_usage );
        return $site;
    }

    public function environment_ids() {
        $environment_ids = ( new Environments )->where( [ "site_id" => $this->site_id ] );
        return array_column( $environment_ids, "environment_id" );
    }

    /**
     * Pages the CLI tracks for HTML drift but never screenshots: the checkout,
     * cart and account pages it discovers on ecommerce plugins, unless the site
     * also lists them in its own capture pages.
     */
    public static function capture_pages_without_screenshots( $environment_id ) {
        $environment = Environments::get( $environment_id );
        if ( empty( $environment ) ) {
            return [];
        }
        $details      = json_decode( (string) $environment->details );
        $plugin_pages = ( ! empty( $details->capture_plugin_pages ) && is_array( $details->capture_plugin_pages ) ) ? $details->capture_plugin_pages : [];
        if ( empty( $plugin_pages ) ) {
            return [];
        }
        $configured = json_decode( (string) $environment->capture_pages );
        $configured = is_array( $configured ) ? array_column( $configured, 'page' ) : [];
        $configured[] = '/';
        return array_values( array_diff( $plugin_pages, $configured ) );
    }

    public function fetch_environment_id( $environment ) {
        $environment_id = ( new Environments )->where( [ "site_id" => $this->site_id, "environment" => $environment ] );
        if ( empty( $environment_id ) ) {
            return;
        }
        return array_column( $environment_id, "environment_id" )[0];
    }

    /**
     * Insert a new environment record for this site (Staging, Development, …).
     *
     * Connection-only: this records how CaptainCore reaches an environment
     * that already exists at the host. It never provisions anything — see
     * Provider::deploy_to_staging() for the "make me a staging at Kinsta" path.
     *
     * Every column in wp_captaincore_environments is written explicitly so a
     * partial payload can't leave the row with NULLs that break the CLI's
     * rclone/ssh config generation.
     *
     * @param array $fields Connection fields, keyed as the DB columns.
     * @return array|\WP_Error
     */
    public function create_environment( $fields = [] ) {
        $site = ( new Sites )->get( $this->site_id );
        if ( empty( $site ) ) {
            return new \WP_Error( 'not_found', 'Site not found', [ 'status' => 404 ] );
        }

        $name = trim( (string) ( $fields['environment'] ?? '' ) );
        if ( $name === '' ) {
            return new \WP_Error( 'missing_environment', 'Environment name is required', [ 'status' => 400 ] );
        }
        if ( ! Environments::valid_name( $name ) ) {
            return new \WP_Error( 'invalid_environment', 'An environment name is one word of letters and digits, starting with a letter (20 at most), such as Development or Dev2.', [ 'status' => 400 ] );
        }
        $name = Environments::display_name( $name );
        // Production is created with the site; a second one would give the CLI
        // two rows to choose from for the same site-environment pair.
        foreach ( ( new Environments )->where( [ "site_id" => $this->site_id ] ) as $existing ) {
            if ( strcasecmp( $existing->environment, $name ) === 0 ) {
                return new \WP_Error( 'duplicate_environment', "A {$existing->environment} environment already exists for this site", [ 'status' => 409 ] );
            }
        }

        $time_now    = date( "Y-m-d H:i:s" );
        $protocol    = in_array( $fields['protocol'] ?? '', [ 'sftp', 'ssh', 'ftp' ], true ) ? $fields['protocol'] : 'sftp';
        $env_details = [];
        $provider    = strtolower( trim( (string) ( $fields['provider'] ?? '' ) ) );
        if ( $provider !== '' && preg_match( '/^[a-z][a-z0-9_-]{0,29}$/', $provider ) ) {
            $env_details['provider'] = $provider;
        }
        $start = strtolower( trim( (string) ( $fields['start'] ?? '' ) ) );
        if ( $start === 'plain' ) {
            $env_details['start'] = 'plain';
        }
        $updates_enabled = array_key_exists( 'updates_enabled', $fields ) && $fields['updates_enabled'] !== '' && $fields['updates_enabled'] !== null
            ? ( intval( $fields['updates_enabled'] ) ? 1 : 0 )
            : ( $start === 'plain' ? 0 : 1 );
        $home_url = trim( (string) ( $fields['home_url'] ?? '' ) );
        $environment = [
            'site_id'                 => $this->site_id,
            'created_at'              => $time_now,
            'updated_at'              => $time_now,
            'environment'             => $name,
            'address'                 => (string) ( $fields['address'] ?? '' ),
            'username'                => (string) ( $fields['username'] ?? '' ),
            'password'                => (string) ( $fields['password'] ?? '' ),
            'protocol'                => $protocol,
            'port'                    => preg_replace( '/[^0-9]/', '', (string) ( $fields['port'] ?? '' ) ),
            'home_directory'          => (string) ( $fields['home_directory'] ?? '' ),
            'home_url'                => $home_url,
            'database_username'       => (string) ( $fields['database_username'] ?? '' ),
            'database_password'       => (string) ( $fields['database_password'] ?? '' ),
            'offload_enabled'         => '',
            'offload_access_key'      => '',
            'offload_secret_key'      => '',
            'offload_bucket'          => '',
            'offload_path'            => '',
            'monitor_enabled'         => 0,
            'updates_enabled'         => $updates_enabled,
            'updates_exclude_plugins' => '',
            'updates_exclude_themes'  => '',
        ];
        if ( ! empty( $env_details ) ) {
            $environment['details'] = wp_json_encode( $env_details );
        }
        $environment_id = ( new Environments )->insert( $environment );

        Sites::update_environments_cache( $this->site_id );
        ActivityLog::log( 'created', 'site', $this->site_id, $site->name, "Added {$name} environment for {$site->name}", [], $site->customer_id ? $site->customer_id : null );

        // Hand the new connection to the CLI so its ssh/rclone configs exist
        // before anyone tries to sync or deploy against it.
        Run::CLI( "site sync {$this->site_id}", true );

        return [
            'response'       => "Added {$name} environment",
            'environment_id' => $environment_id,
        ];
    }

    /**
     * Link an environment that already exists at the hosting provider but has
     * no record here — the "staging exists at Kinsta, CaptainCore never saw
     * it" case.
     *
     * Dispatches to the provider class's connect_staging(); providers that
     * don't implement it report 'skipped' rather than erroring so the UI can
     * fall back to the manual add.
     *
     * @param string $environment Environment label to link (only Staging today).
     * @return array|\WP_Error
     */
    public function connect_provider_environment( $environment = 'Staging' ) {
        $site = ( new Sites )->get( $this->site_id );
        if ( empty( $site ) ) {
            return new \WP_Error( 'not_found', 'Site not found', [ 'status' => 404 ] );
        }
        if ( $environment !== 'Staging' ) {
            return new \WP_Error( 'unsupported_environment', 'Only the Staging environment can be linked from a provider', [ 'status' => 400 ] );
        }
        if ( empty( $site->provider ) ) {
            return [ 'status' => 'skipped', 'message' => 'Site has no provider configured' ];
        }
        $provider_class = 'CaptainCore\\Providers\\' . ucfirst( $site->provider );
        if ( ! class_exists( $provider_class ) || ! method_exists( $provider_class, 'connect_staging' ) ) {
            return [ 'status' => 'skipped', 'message' => ucfirst( $site->provider ) . " can't link staging automatically — add it manually" ];
        }
        if ( empty( $site->provider_site_id ) ) {
            return [ 'status' => 'skipped', 'message' => "This site isn't linked to a {$site->provider} site yet" ];
        }
        if ( in_array( 'Staging', array_column( ( new Environments )->where( [ "site_id" => $this->site_id ] ), 'environment' ), true ) ) {
            return [ 'status' => 'exists', 'message' => 'A Staging environment is already connected' ];
        }

        $cli_synced = $provider_class::connect_staging( $this->site_id );
        // connect_staging() is a no-op when the provider has no staging to
        // link, so confirm against the table rather than trusting a return.
        $connected = in_array( 'Staging', array_column( ( new Environments )->where( [ "site_id" => $this->site_id ] ), 'environment' ), true );
        if ( ! $connected ) {
            return [ 'status' => 'none', 'message' => "No staging environment found at " . ucfirst( $site->provider ) ];
        }

        Sites::update_environments_cache( $this->site_id );
        ActivityLog::log( 'created', 'site', $this->site_id, $site->name, "Linked existing {$site->provider} staging environment for {$site->name}", [], $site->customer_id ? $site->customer_id : null );
        if ( $cli_synced === false ) {
            return [ 'status' => 'connected', 'message' => 'Staging environment connected, but the core server could not be reached — run Sync data on Staging once it is back' ];
        }
        return [ 'status' => 'connected', 'message' => 'Staging environment connected' ];
    }

    public function fetch_phpmyadmin() {

        $site = ( new Sites )->get( $this->site_id );
        if ( $site->provider == "rocketdotnet" ) {
            $api_request = "https://api.rocket.net/v1/sites/{$site->provider_id}/pma/login";
            $response    = wp_remote_get( $api_request  , [
                'headers'     => [
                    'Authorization' => 'Bearer ' . \CaptainCore\Providers\Rocketdotnet::credentials("token"),
                    'accept'        => 'application/json',
                ]
            ]);

            if ( is_wp_error( $response ) ) {
                return $response->get_error_message();
            }

            $response = json_decode( $response['body'] );
            if ( ! empty( $response->result ) ) {
                return $response->result->phpmyadmin_sign_on_url;
            }
        }

        if ( $site->provider == "kinsta" ) {
            return \CaptainCore\Providers\Kinsta::get_phpmyadmin_url( $this->site_id, $this->environment );
        }
        
    }

    public function environments() {
        // Fetch relating environments
        $site         = Sites::get( $this->site_id );
        $environments = Environments::fetch_environments( $this->site_id );
        $is_admin     = ( new User )->is_admin();
        $upload_uri   = rtrim( (string) get_option( 'options_remote_upload_uri' ), '/' );
        // Open uptime outages per environment (the CLI's monitor run keeps
        // captaincore_monitor_incidents), for the Uptime card on the site page.
        global $wpdb;
        $outages = [];
        foreach ( (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT environment_id, started_at, http_code, error FROM {$wpdb->base_prefix}captaincore_monitor_incidents
             WHERE site_id = %d AND status = 'open' ORDER BY started_at ASC", $this->site_id ) ) as $row ) {
            $outages[ (int) $row->environment_id ] = $outages[ (int) $row->environment_id ] ?? $row;
        }
       
        foreach ( $environments as $environment ) {
            $environment_name         = strtolower( $environment->environment );
            $details                  = ( isset( $environment->details ) ? json_decode( $environment->details ) : (object) [] );
            $environment->captures    = Captures::count_where( [ "site_id" => $this->site_id, "environment_id" => $environment->environment_id ] );
            $environment->screenshots = [];
            
            // Extract screenshot_base from the ENVIRONMENT details, not the site details
            $screenshot_base = empty( $details->screenshot_base ) ? "" : $details->screenshot_base;

            // Pass this back to the frontend so Vue knows a screenshot exists
            $environment->screenshot_base = $screenshot_base;

            // If we have a base, construct the full URLs
            if ( ! empty( $screenshot_base ) ) {
                $screenshot_url_base       = "{$upload_uri}/{$site->site}_{$site->site_id}/$environment_name/screenshots/{$screenshot_base}";
                $environment->screenshots  = [
                    'small' => "{$screenshot_url_base}_thumb-100.jpg",
                    'large' => "{$screenshot_url_base}_thumb-800.jpg"
                ];
            }

            $environment->fathom_analytics = ( ! empty( $details->fathom ) ? $details->fathom : [] );
            // Who hosts this environment: one of our servers (server_id set),
            // else the site's provider. A Kinsta site's Development can be ours.
            $host              = Environments::host( $environment, $site );
            $environment->host = $host;
            // Our own servers and external SSH environments take direct SSH commands.
            if ( in_array( $host, [ 'kinsta', 'rocketdotnet', 'captaincore', 'custom' ], true ) && ( $host !== 'captaincore' || (int) ( $environment->server_id ?? 0 ) > 0 ) ) {
                $port_part        = $environment->port !== '' ? " -p {$environment->port}" : '';
                $environment->ssh = "ssh {$environment->username}@{$environment->address}{$port_part}";
            }
            if ( $host == 'kinsta' and $environment->database_username ) {
                $address_array = explode( ".", $environment->address );
                $kinsta_ending = array_pop( $address_array );
                if ( $kinsta_ending != "com" && $kinsta_ending != "cloud" ) {
                    $kinsta_ending = "cloud";
                }
                $environment->database          = "https://mysqleditor-{$environment->database_username}.kinsta.{$kinsta_ending}";
                if ( $environment->environment == "Staging" ) {
                    $environment->database      = "https://mysqleditor-staging-{$environment->database_username}.kinsta.{$kinsta_ending}";
                }
                if ( preg_match('/.+\.temp.+?\.kinsta.cloud/', $environment->address, $matches ) ) {
                    $environment->database          = "https://mysqleditor-{$environment->address}";
                }
                if ( preg_match('/.+\.temp.+?\.kinsta.cloud/', $environment->address, $matches ) && $environment->environment == "Staging" ) {
                    $environment->database          = "https://mysqleditor-staging-{$environment->address}";
                }
            }
            $environment->environment_id   = $environment->environment_id;
            $environment->details          = json_decode( $environment->details );
            $environment->link             = $environment->home_url;
            $environment->fathom           = json_decode( $environment->fathom );
            $environment->plugins          = json_decode( $environment->plugins );
            $environment->themes           = json_decode( $environment->themes );
            $environment->stats            = 'Loading';
            $environment->stats_password   = '';
            $environment->users            = 'Loading';
            $environment->users_search     =  '';
            $environment->backups          = 'Loading';
            $environment->quicksaves       = 'Loading';
            $environment->snapshots        = 'Loading';
            $environment->update_logs      = 'Loading';
            $environment->server_logs      = [ "files" => [] ];
            $environment->view_server_logs = false;
            $environment->loading_server_logs = false;
            $environment->server_log_limit = "1000";
            $environment->server_log_selected = "";
            $environment->server_log_response = "";
            $environment->server_log_lines = [];
            $environment->server_log_search = "";
            $environment->quicksave_panel  = [];
            $environment->quicksave_search = '';
            $environment->capture_pages    = json_decode ( $environment->capture_pages );
            $environment->monitor_enabled  = intval( $environment->monitor_enabled );
            $outage                        = $outages[ (int) $environment->environment_id ] ?? null;
            $environment->uptime           = [
                'monitored' => (bool) $environment->monitor_enabled,
                'down'      => (bool) $outage,
                'since'     => $outage ? $outage->started_at : null,
                'code'      => $outage ? (int) $outage->http_code : null,
            ];
            $environment->updates_enabled  = intval( $environment->updates_enabled );
            $environment->updates_exclude_plugins = !empty($environment->updates_exclude_plugins) ? explode(",", $environment->updates_exclude_plugins) : [];
            $environment->updates_exclude_themes  = !empty($environment->updates_exclude_themes) ? explode(",", $environment->updates_exclude_themes) : [];
            $environment->themes_selected  = [];
            $environment->plugins_selected = [];
            $environment->users_selected   = [];
            $environment->expanded_backups = [];
            if ( $environment->details == "" ) {
                $environment->details = [];
            }
            if ( $environment->themes == "" ) {
                $environment->themes = [];
            }
            if ( $environment->plugins == "" ) {
                $environment->plugins = [];
            }
            if ( $environment->fathom == "" ) {
                $environment->fathom = [ [ "domain" => "", "code" => ""] ];
            }
            $scheduled_scripts = \CaptainCore\Scripts::where( [ "environment_id" => $environment->environment_id, "status" => "scheduled" ] );
            foreach ( $scheduled_scripts as $scheduled_script ) {
                $details                         = json_decode( $scheduled_script->details );
                $scheduled_script->author        = get_the_author_meta( 'display_name', $scheduled_script->user_id );
                $scheduled_script->author_avatar = "https://www.gravatar.com/avatar/" . md5( get_the_author_meta( 'email', $scheduled_script->user_id ) ) . "?s=80&d=mp";
                $scheduled_script->run_at        = $details->run_at;
                unset( $scheduled_script->user_id );
            }
            $environment->scheduled_scripts = $scheduled_scripts;

            // token is the shared secret the magic-login handshake signs with,
            // so it is server-only - nothing in the interface reads it from
            // here. The offload keys are object-storage credentials that only
            // the administrator environment editor needs.
            unset( $environment->token );
            if ( ! $is_admin ) {
                unset( $environment->offload_access_key, $environment->offload_secret_key );
            }
        }

        return $environments;
    }

    public function environments_bare() {
        // Fetch relating environments
        $db_environments = new Environments();
        $environments    = $db_environments->fetch_environments( $this->site_id );
        $results         = [];
        foreach ($environments as $environment) {
            $result = [
                "themes"  => json_decode( $environment->themes ),
                "plugins" => json_decode( $environment->plugins ),
                "details" => json_decode( $environment->details ),
            ];
            if ( $result["themes"] == "" ) {
                $result["themes"] = [];
            }
            if ( $result["plugins"] == "" ) {
                $result["plugins"] = [];
            }
            $results[] = $result;
        }

        if ( count( $results ) == 0 ) {
            return [[ "themes" => [], "plugins" => [] ]];
        }

        return $results;
    }

    public function stats_sharing(  $fathom_id = "", $sharing = "", $share_password = "" ) {
        $environments     = self::environments();
        $fathom_ids       = [];
        foreach( $environments as $environment ) {
            $environment_fathom_ids = array_column( $environment->fathom_analytics, "code" );
            foreach ( $environment_fathom_ids as $id ) {
                $fathom_ids[] = strtolower( $id );
            } 
        }
        if ( ! in_array( strtolower( $fathom_id ), $fathom_ids ) ) {
            return;
        }
       
        $url      = "https://api.usefathom.com/v1/sites/" . rawurlencode( $fathom_id );
        $response = wp_remote_post( $url, [ 
            "headers" => [ "Authorization" => "Bearer " . \CaptainCore\Providers\Fathom::credentials("api_key") ],
            'body'    => [ "sharing" => $sharing, "share_password" => $share_password ],
        ] );

        return json_decode( $response['body'] );

    }

    public function stats( $environment = "production", $before = "", $after = "", $grouping = "month", $fathom_id = "" ) {

        if ( empty( $environment ) ) {
            $environment = 'production';
        }

        if ( empty( $after ) ) {
            $after = date( 'Y-m-d H:i:s' );
        }

        if ( empty( $before ) ) {
            $date = strtotime("$after -1 year" );
            $before = date('Y-m-d H:i:s', $date);
        }

        if ( is_numeric( $before ) ) {
            $before = date( 'Y-m-d H:i:s', $before );
        }
        if ( is_numeric( $after ) ) {
            $after = date( 'Y-m-d H:i:s', $after );
        }

        $environments     = self::environments();
        foreach( $environments as $e ) {
            if ( strtolower( $e->environment ) == strtolower( $environment ) ) {
                $selected_environment = $e;
            }
        }
        if ( empty( $selected_environment ) ) {
            return new \WP_Error( 'environment_not_found', "Environment '{$environment}' not found.", [ 'status' => 404 ] );
        }
        $fathom_ids = array_column( $selected_environment->fathom_analytics, "code" );

        if ( empty( $fathom_ids ) ) {
            return [ "Error" => "There was a problem retrieving stats." ];
        }

        // The permitted codes are read above but were only used as a default, so
        // a supplied id was queried as-is against the shared Fathom key. Analytics
        // codes are public - they appear in the tracking snippet of every site
        // Fathom monitors - so this has to be checked, the way stats_sharing()
        // already does.
        if ( empty( $fathom_id ) ) {
            $fathom_id = $fathom_ids[0];
        } elseif ( ! in_array( strtolower( (string) $fathom_id ), array_map( 'strtolower', $fathom_ids ), true ) ) {
            return [ "Error" => "There was a problem retrieving stats." ];
        }

        // $grouping reaches the query string directly.
        if ( ! in_array( $grouping, [ 'hour', 'day', 'month', 'year' ], true ) ) {
            $grouping = 'month';
        }

        $url      = "https://api.usefathom.com/v1/aggregations?entity=pageview&entity_id=" . rawurlencode( $fathom_id ) . "&aggregates=visits,pageviews,avg_duration,bounce_rate&date_from=$before&date_to=$after&date_grouping=$grouping&sort_by=timestamp:asc";
        $response = wp_remote_get( $url, [ 
            "headers" => [ "Authorization" => "Bearer " . \CaptainCore\Providers\Fathom::credentials("api_key") ],
        ] );

        if ( is_wp_error( $response ) ) {
            return [ "Error" => "There was a problem retrieving stats." ];
        }

        $stats    = json_decode( $response['body'] );
        if ( ! is_array( $stats ) ) {
            return [ "Error" => "There was a problem retrieving stats." ];
        }
        if ( $grouping == "hour" ) {
            foreach ( $stats as $stat ) {
                $stat->date = date('M d Y ga', strtotime( $stat->date ) );
            }
        }
        if ( $grouping == "day" ) {
            foreach ( $stats as $stat ) {
                $stat->date = date('M d Y', strtotime( $stat->date ) );
            }
        }
        if ( $grouping == "month" ) {
            foreach ( $stats as $stat ) {
                $stat->date = date('M Y', strtotime( $stat->date ) );
            }
        }
        if ( $grouping == "year" ) {
            foreach ( $stats as $stat ) {
                $stat->date = date('Y', strtotime( $stat->date ) );
            }
        }

        $url      = "https://api.usefathom.com/v1/sites/" . rawurlencode( $fathom_id );
        $response = wp_remote_get( $url, [
            "headers" => [ "Authorization" => "Bearer " . \CaptainCore\Providers\Fathom::credentials("api_key") ],
        ] );

        $site        = is_wp_error( $response ) ? null : json_decode( $response['body'] );
        $stats_count = count( $stats );
        $response = [
            "fathom_id" => $fathom_id,
            "site"      => $site,
            "summary"   => [
                "pageviews"    => array_sum( array_column( $stats, "pageviews" ) ),
                "visits"       => array_sum( array_column( $stats, "visits" ) ),
                "bounce_rate"  => $stats_count > 0 ? array_sum( array_column( $stats, "bounce_rate" ) ) / $stats_count : 0,
                "avg_duration" => $stats_count > 0 ? array_sum( array_column( $stats, "avg_duration" ) ) / $stats_count : 0,
            ],
            "items"     => $stats
        ];
        return $response;
    }

    public function top_pages( $environment = "production", $before = "", $after = "", $limit = 10, $fathom_id = "" ) {

        if ( empty( $environment ) ) {
            $environment = 'production';
        }

        if ( empty( $after ) ) {
            $after = time();
        }

        if ( empty( $before ) ) {
            $before = strtotime( "-30 days" );
        }

        $before = date( 'Y-m-d H:i:s', $before );
        $after  = date( 'Y-m-d H:i:s', $after );
        $limit  = max( 1, (int) $limit );

        $environments = self::environments();
        foreach( $environments as $e ) {
            if ( strtolower( $e->environment ) == strtolower( $environment ) ) {
                $selected_environment = $e;
            }
        }
        if ( empty( $selected_environment ) ) {
            return [];
        }
        $fathom_ids = array_column( $selected_environment->fathom_analytics, "code" );

        if ( empty( $fathom_ids ) ) {
            return [];
        }

        if ( empty( $fathom_id ) ) {
            $fathom_id = $fathom_ids[0];
        } elseif ( ! in_array( strtolower( (string) $fathom_id ), array_map( 'strtolower', $fathom_ids ), true ) ) {
            return [];
        }

        $url      = "https://api.usefathom.com/v1/aggregations?entity=pageview&entity_id=" . rawurlencode( $fathom_id ) . "&aggregates=visits,uniques,pageviews&field_grouping=pathname&date_from={$before}&date_to={$after}&sort_by=pageviews:desc&limit={$limit}";
        $response = wp_remote_get( $url, [
            "headers" => [ "Authorization" => "Bearer " . \CaptainCore\Providers\Fathom::credentials("api_key") ],
        ] );

        if ( is_wp_error( $response ) ) {
            return [];
        }

        $pages = json_decode( $response['body'] );

        if ( ! is_array( $pages ) ) {
            return [];
        }

        return $pages;
    }

    public function top_referrers( $environment = "production", $before = "", $after = "", $limit = 10, $fathom_id = "" ) {

        if ( empty( $environment ) ) {
            $environment = 'production';
        }

        if ( empty( $after ) ) {
            $after = time();
        }

        if ( empty( $before ) ) {
            $before = strtotime( "-30 days" );
        }

        $before = date( 'Y-m-d H:i:s', $before );
        $after  = date( 'Y-m-d H:i:s', $after );
        $limit  = max( 1, (int) $limit );

        $environments = self::environments();
        foreach( $environments as $e ) {
            if ( strtolower( $e->environment ) == strtolower( $environment ) ) {
                $selected_environment = $e;
            }
        }
        if ( empty( $selected_environment ) ) {
            return [];
        }
        $fathom_ids = array_column( $selected_environment->fathom_analytics, "code" );

        if ( empty( $fathom_ids ) ) {
            return [];
        }

        if ( empty( $fathom_id ) ) {
            $fathom_id = $fathom_ids[0];
        } elseif ( ! in_array( strtolower( (string) $fathom_id ), array_map( 'strtolower', $fathom_ids ), true ) ) {
            return [];
        }

        $url      = "https://api.usefathom.com/v1/aggregations?entity=pageview&entity_id=" . rawurlencode( $fathom_id ) . "&aggregates=visits,uniques,pageviews&field_grouping=referrer_hostname&date_from={$before}&date_to={$after}&sort_by=visits:desc&limit={$limit}";
        $response = wp_remote_get( $url, [
            "headers" => [ "Authorization" => "Bearer " . \CaptainCore\Providers\Fathom::credentials("api_key") ],
        ] );

        if ( is_wp_error( $response ) ) {
            return [];
        }

        $referrers = json_decode( $response['body'] );

        if ( ! is_array( $referrers ) ) {
            return [];
        }

        return $referrers;
    }

    public function update_logs( $environment = "both" ) {

        $environment = Run::safe_environment( $environment, [ 'production', 'staging', 'both' ], 'both' );
        $command     = "update-log list {$this->site_id}-$environment";
        $response    = Run::CLI( $command );
        $update_logs = json_decode( $response );
        if ( json_last_error() != JSON_ERROR_NONE ) {
            return [];
        }

        foreach( $update_logs as $key => $update_log ) {
            $update_logs[ $key ]->plugins        = [];
            $update_logs[ $key ]->themes         = [];
            $update_logs[ $key ]->core           = $update_log->core;
            $update_logs[ $key ]->view_quicksave = false;
            $update_logs[ $key ]->view_changes   = false;
            $update_logs[ $key ]->view_files     = [];
            $update_logs[ $key ]->filtered_files = [];
            $update_logs[ $key ]->response       = [];
            $update_logs[ $key ]->loading        = true;
            $update_logs[ $key ]->search         = "";
        }

        return $update_logs;
    }

    /**
     * WordPress users per environment, administrators first.
     *
     * With no paging args this returns the full list (the legacy UI's shape).
     * With `per_page` each environment instead returns one page:
     * { users, total, page, per_page, pages }, filtered by `search` over login,
     * email and display name. Some sites store over 100,000 users (20+ MB);
     * sending all of them froze the dashboard.
     *
     * @param array $args { page, per_page, search }
     */
    public function users( $args = [] ) {
        $db_environments = new Environments();
        $environments    = $db_environments->fetch_environments( $this->site_id );
        $results         = (object) [];
        $per_page        = isset( $args['per_page'] ) ? max( 1, min( 200, (int) $args['per_page'] ) ) : 0;
        $search          = strtolower( trim( (string) ( $args['search'] ?? '' ) ) );
        foreach( $environments as $environment ) {
            $users = empty( $environment->users ) ? [] : json_decode( $environment->users );
            if ( ! is_array( $users ) ) {
                $users = [];
            }
            array_multisort(
                array_column($users, 'roles'), SORT_ASC,
                array_column($users, 'user_login'), SORT_ASC,
                $users
            );
            if ( ! $per_page ) {
                $results->{$environment->environment} = $users;
                continue;
            }
            if ( $search !== '' ) {
                $users = array_values( array_filter( $users, function ( $u ) use ( $search ) {
                    foreach ( [ 'user_login', 'user_email', 'display_name' ] as $field ) {
                        if ( isset( $u->$field ) && strpos( strtolower( (string) $u->$field ), $search ) !== false ) {
                            return true;
                        }
                    }
                    return false;
                } ) );
            }
            $total = count( $users );
            $pages = max( 1, (int) ceil( $total / $per_page ) );
            $page  = max( 1, min( $pages, (int) ( $args['page'] ?? 1 ) ) );
            $results->{$environment->environment} = (object) [
                'users'    => array_slice( $users, ( $page - 1 ) * $per_page, $per_page ),
                'total'    => $total,
                'page'     => $page,
                'per_page' => $per_page,
                'pages'    => $pages,
            ];
        }
        return $results;
    }

    public function snapshots() {

        $db_environments = new Environments();
        $environments    = $db_environments->fetch_environments( $this->site_id );
        $results         = (object) [];
        foreach ($environments as $environment) {
            $snapshots = ( new Snapshots )->fetch_environment( $this->site_id, $environment->environment_id );
            foreach( $snapshots as $snapshot ) {
                $snapshot->created_at = strtotime( $snapshot->created_at );
                if ( $snapshot->user_id == 0 ) {
                    $user_name = "System";
                } else {
                    $user_name = get_user_by( 'id', $snapshot->user_id )->display_name;
                }
                $snapshot->user = (object) [
                    "user_id" => $snapshot->user_id,
                    "name"    => $user_name
                ];
                unset( $snapshot->user_id );
            }
            $results->{$environment->environment} = $snapshots;
        }

        return $results;
    }

    public function quicksaves( $environment = "both" ) {

        $environment = Run::safe_environment( $environment, [ 'production', 'staging', 'both' ], 'both' );
        $command    = "quicksave list {$this->site_id}-$environment";
        $response   = Run::CLI( $command );
        $quicksaves = json_decode( $response );
        if ( json_last_error() != JSON_ERROR_NONE ) {
            return [];
        }

        foreach( $quicksaves as $key => $quicksave ) {
            $quicksaves[ $key ]->plugins        = [];
            $quicksaves[ $key ]->themes         = [];
            $quicksaves[ $key ]->core           = $quicksave->core ?? '';
            $quicksaves[ $key ]->status         = "";
            $quicksaves[ $key ]->view_changes   = false;
            $quicksaves[ $key ]->view_files     = [];
            $quicksaves[ $key ]->filtered_files = [];
            $quicksaves[ $key ]->loading          = true;
            $quicksaves[ $key ]->sandbox_loading  = false;
            $quicksaves[ $key ]->include_database = false;
            $quicksaves[ $key ]->search           = "";
        }

        return $quicksaves;

    }

    public function process_logs() {
        global $wpdb;
        $process_logs = [];
        $results      = ( new ProcessLogSite )->fetch_process_logs( [ "site_id" => $this->site_id ] );
        if ( empty( $results ) ) {
            return [];
        }

        // Batch the per-log lookups (log row + file rows were 2 queries per log).
        $log_ids = array_map( function( $result ) { return (int) $result->process_log_id; }, $results );
        $ids_in  = implode( ",", array_unique( $log_ids ) );

        $logs_by_id = [];
        foreach ( $wpdb->get_results( "SELECT * FROM {$wpdb->base_prefix}captaincore_process_logs WHERE process_log_id IN ($ids_in)" ) as $log ) {
            $logs_by_id[ (int) $log->process_log_id ] = $log;
        }

        $files_by_log = [];
        foreach ( $wpdb->get_results( "SELECT * FROM {$wpdb->base_prefix}captaincore_process_log_file WHERE process_log_id IN ($ids_in) ORDER BY created_at DESC" ) as $row ) {
            $hunks = ! empty( $row->hunks ) ? json_decode( $row->hunks ) : [];
            if ( ! is_array( $hunks ) ) {
                $hunks = [];
            }
            $files_by_log[ (int) $row->process_log_id ][] = (object) [
                'process_log_file_id' => (int) $row->process_log_file_id,
                'process_log_id'      => (int) $row->process_log_id,
                'site_id'             => $row->site_id !== null ? (int) $row->site_id : null,
                'file_path'           => $row->file_path,
                'change_type'         => $row->change_type,
                'hunks'               => $hunks,
                'lines_added'         => (int) $row->lines_added,
                'lines_removed'       => (int) $row->lines_removed,
                'created_at'          => $row->created_at,
            ];
        }

        // Prime the user cache so the author lookups below don't query per log.
        $user_ids = array_values( array_unique( array_map( function( $log ) { return (int) $log->user_id; }, $logs_by_id ) ) );
        if ( ! empty( $user_ids ) && function_exists( 'cache_users' ) ) {
            cache_users( $user_ids );
        }

        // Private entries (public = 0, e.g. monitor auto-recovery notes) are for admins only.
        $show_private = ( new User )->is_admin();

        foreach ( $results as $result ) {
            $item = isset( $logs_by_id[ (int) $result->process_log_id ] ) ? clone $logs_by_id[ (int) $result->process_log_id ] : null;
            if ( ! $item ) {
                continue;
            }
            if ( ! $show_private && isset( $item->public ) && (int) $item->public === 0 ) {
                continue;
            }
            $item->created_at      = strtotime( $item->created_at );
            $item->name            = $result->name;
            $item->description_raw = $item->description;
            $item->description     = captaincore_markdown( $item->description );
            $item->author          = get_the_author_meta( 'display_name', $item->user_id );
            $item->author_avatar   = "https://www.gravatar.com/avatar/" . md5( get_the_author_meta( 'email', $item->user_id ) ) . "?s=80&d=mp";
            $item->files           = $files_by_log[ (int) $item->process_log_id ] ?? [];
            $process_logs[]        = $item;
        }
        return $process_logs;
    }
    public function update_details() {
        $site = Sites::get( $this->site_id );
        if ( $site == "" ) {
            $response['response'] = 'Error: Site ID not found.';
            return $response;
        }
        $environments    = self::environments();
        $details         = json_decode( $site->details );
        
        // Initialize totals
        $total_visits  = 0;
        $total_storage = 0;

        // Loop through environments and sum up only production usage
        foreach ( $environments as $environment ) {
            if ( $environment->environment == "Production" ) {
                $total_visits  += (int) $environment->visits;
                $total_storage += (int) $environment->storage;
            }
        }

        $details->visits   = $total_visits;
        $details->storage  = $total_storage;
        $details->username = $environments[0]->username;

        Sites::update( [ "details" => json_encode( $details ) ], [ "site_id" => $site->site_id ] );
        Sites::update_environments_cache( $this->site_id );
    }

}
