<?php

namespace CaptainCore;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DB {

    /** Schema level this build expects. Bump when a migration is added. */
    const REQUIRED_VERSION = 88;

    private static function _table() {
        global $wpdb;
        $tablename = explode( '\\', get_called_class(), 2 );
        $tablename[0] = strtolower ( $tablename[0] );
        // Add '_' before each capitalized letter and trim the first
        $tablename[1] = strtolower ( trim ( preg_replace( '/([A-Z])/', '_$1', $tablename[1] ), "_" ) );
        $tablename = implode ( '_', $tablename);
        return $wpdb->prefix . $tablename;
    }

    private static function _fetch_sql( $value ) {
        global $wpdb;
        $sql = sprintf( 'SELECT * FROM %s WHERE %s = %%s', self::_table(), static::$primary_key );
        return $wpdb->prepare( $sql, $value );
    }

    static function get( $value ) {
        global $wpdb;
        return $wpdb->get_row( self::_fetch_sql( $value ) );
    }

    static function insert( $data ) {
        global $wpdb;
        $wpdb->insert( self::_table(), $data );
        return $wpdb->insert_id;
    }

    static function update( $data, $where ) {
        global $wpdb;
        return $wpdb->update( self::_table(), $data, $where );
    }

    static function delete( $value ) {
        global $wpdb;
        $sql = sprintf( 'DELETE FROM %s WHERE %s = %%s', self::_table(), static::$primary_key );
        return $wpdb->query( $wpdb->prepare( $sql, $value ) );
    }

    static function where( $conditions ) {
        global $wpdb;
        $where_clauses = [];
        $values = [];

        foreach ( $conditions as $column => $value ) {
            $column = preg_replace('/[^a-zA-Z0-9_]/', '', $column);
            
            if ( is_array( $value ) ) {
                $placeholders = implode( ',', array_fill( 0, count( $value ), '%s' ) );
                $where_clauses[] = "`$column` IN ($placeholders)";
                $values = array_merge( $values, $value );
            } else {
                $where_clauses[] = "`$column` = %s";
                $values[] = $value;
            }
        }

        if ( empty( $where_clauses ) ) {
            return [];
        }

        $sql = "SELECT * FROM " . self::_table() . " WHERE " . implode( " AND ", $where_clauses ) . " ORDER BY `created_at` DESC";

        return $wpdb->get_results( $wpdb->prepare( $sql, $values ) );
    }

    // COUNT(*) with the same condition semantics as where(), without hydrating rows.
    static function count_where( $conditions ) {
        global $wpdb;
        $where_clauses = [];
        $values = [];

        foreach ( $conditions as $column => $value ) {
            $column = preg_replace('/[^a-zA-Z0-9_]/', '', $column);

            if ( is_array( $value ) ) {
                $placeholders = implode( ',', array_fill( 0, count( $value ), '%s' ) );
                $where_clauses[] = "`$column` IN ($placeholders)";
                $values = array_merge( $values, $value );
            } else {
                $where_clauses[] = "`$column` = %s";
                $values[] = $value;
            }
        }

        if ( empty( $where_clauses ) ) {
            return 0;
        }

        $sql = "SELECT COUNT(*) FROM " . self::_table() . " WHERE " . implode( " AND ", $where_clauses );

        return (int) $wpdb->get_var( $wpdb->prepare( $sql, $values ) );
    }

    static function fetch( $value ) {
        global $wpdb;
        $value = intval( $value );
        $sql   = 'SELECT * FROM ' . self::_table() . " WHERE `site_id` = '$value' order by `created_at` DESC";
        return $wpdb->get_results( $sql );
    }

    static function fetch_environment( $value, $environment_id ) {
        global $wpdb;
        $value          = intval( $value );
        $environment_id = intval( $environment_id );
        $sql            = 'SELECT * FROM ' . self::_table() . " WHERE `site_id` = '$value' and `environment_id` = '$environment_id' order by `created_at` DESC";
        return $wpdb->get_results( $sql );
    }

    /**
     * Constrain an ORDER BY / column identifier and its direction.
     *
     * Neither can be bound by prepare(), so they are scrubbed the same way
     * where() and prepared_where() already scrub condition keys. No caller
     * passes request input today - this is here so that the day one does, the
     * base class every model inherits does not become an injection primitive.
     *
     * @param string $identifier
     * @param string $fallback Used when the identifier scrubs down to nothing.
     * @return string
     */
    private static function safe_identifier( $identifier, $fallback = 'created_at' ) {
        $identifier = preg_replace( '/[^a-zA-Z0-9_]/', '', (string) $identifier );
        return $identifier === '' ? $fallback : $identifier;
    }

    private static function safe_sort_order( $sort_order ) {
        return strtoupper( (string) $sort_order ) === 'ASC' ? 'ASC' : 'DESC';
    }

    static function all( $sort = "created_at", $sort_order = "DESC" ) {
        global $wpdb;
        $sort       = self::safe_identifier( $sort );
        $sort_order = self::safe_sort_order( $sort_order );
        $sql = 'SELECT * FROM ' . self::_table() . ' order by `' . $sort . '` '. $sort_order;
        return $wpdb->get_results( $sql );
    }

    static function mine( $sort = "created_at", $sort_order = "DESC" ) {
        global $wpdb;
        $user_id    = (int) get_current_user_id();
        $sort       = self::safe_identifier( $sort );
        $sort_order = self::safe_sort_order( $sort_order );
        $sql = 'SELECT * FROM ' . self::_table() . " WHERE user_id = '{$user_id}' order by `{$sort}` {$sort_order}";
        return $wpdb->get_results( $sql );
    }

    static function select( $field = "site_id", $where = "status", $value = "active", $sort = "created_at", $sort_order = "DESC" ) {
        global $wpdb;
        $value      = esc_sql( $value );
        $field      = self::safe_identifier( $field, 'site_id' );
        $where      = self::safe_identifier( $where, 'status' );
        $sort       = self::safe_identifier( $sort );
        $sort_order = self::safe_sort_order( $sort_order );
        $sql = "SELECT $field FROM " . self::_table() . " WHERE $where = '{$value}' order by `{$sort}` {$sort_order}";
        $results = array_column( $wpdb->get_results( $sql ), $field );
        return $results;
    }

    static function select_domains( $field = "domain_id", $sort = "name", $sort_order = "ASC" ) {
        global $wpdb;
        $field      = self::safe_identifier( $field, 'domain_id' );
        $sort       = self::safe_identifier( $sort, 'name' );
        $sort_order = self::safe_sort_order( $sort_order );
        $sql = "SELECT $field FROM " . self::_table() . " order by `{$sort}` {$sort_order}";
        $results = array_column( $wpdb->get_results( $sql ), $field );
        return $results;
    }
    
    static function select_all( $field = "site_id" ) {
        global $wpdb;
        $field = self::safe_identifier( $field, 'site_id' );
        $sql = "SELECT $field FROM " . self::_table() . " order by `created_at` DESC";
        $results = array_column( $wpdb->get_results( $sql ), $field );
        return $results;
    }

    static function select_active_sites( $field = "site_id", $conditions = [] ) {
        global $wpdb;
        $table = self::_table();
        $field = preg_replace( '/[^a-zA-Z0-9_]/', '', $field );
        $where = self::prepared_where( $conditions, $table );
        if ( $where === null ) {
            return [];
        }
        $sites = "{$wpdb->prefix}captaincore_sites";
        $sql = "SELECT {$table}.{$field} FROM {$table} INNER JOIN {$sites} ON {$table}.site_id = {$sites}.site_id WHERE {$where[0]} AND {$sites}.status = 'active'";
        $results = array_column( $wpdb->get_results( $wpdb->prepare( $sql, $where[1] ) ), $field );
        return $results;
    }

    static function renewals( $user_id ) {
        global $wpdb;
        $table = self::_table();
        $sql   = "SELECT *
                FROM {$table}
                WHERE {$table}.plan like '%,\"billing_user_id\":\"$user_id\"%'
                order by {$table}.`name` ASC";
        $results = $wpdb->get_results( $sql );
        return $results;
    }

    static function with_renewals() {
        global $wpdb;
        $table = self::_table();
        $sql   = "SELECT *
                FROM {$table}
                WHERE {$table}.plan like '%\"next_renewal\":\"%'
                order by {$table}.`name` ASC";
        $results = $wpdb->get_results( $sql );
        return $results;
    }

    static function fetch_domains( $conditions = [] ) {
        global $wpdb;
        $table = self::_table();
        $where = self::prepared_where( $conditions, $table );
        if ( $where === null ) {
            return [];
        }
        $where_statements = $where[0];
        $sql = "SELECT {$table}.domain_id, {$wpdb->prefix}captaincore_domains.name
                FROM {$table}
                INNER JOIN {$wpdb->prefix}captaincore_domains ON {$table}.domain_id = {$wpdb->prefix}captaincore_domains.domain_id
                WHERE $where_statements 
                order by {$wpdb->prefix}captaincore_domains.`name` ASC";
        $results = $wpdb->get_results( $wpdb->prepare( $sql, $where[1] ) );
        return $results;
    }

    static function fetch_filters_for_admins( $environment = "all" ) {
        global $wpdb;
        $table = self::_table();
        $environment_conditions = "";
        if ( $environment != "all" ) {
            $environment_conditions = "AND {$table}.`environment` = '$environment'";
        }
        $sql = "SELECT {$table}.themes, {$table}.plugins, {$table}.core, JSON_UNQUOTE(JSON_EXTRACT({$table}.details, '$.php_version')) AS php_version, {$table}.details
                FROM {$table}
                INNER JOIN {$wpdb->prefix}captaincore_sites ON {$table}.site_id = {$wpdb->prefix}captaincore_sites.site_id
                WHERE {$wpdb->prefix}captaincore_sites.`status` = 'active' $environment_conditions";
        $results = $wpdb->get_results( $sql );
        return $results;
    }

    static function fetch_filters_for_account( $account_id = "", $environment = "all" ) {
        global $wpdb;
        $table = self::_table();
        $environment_conditions = "";
        if ( $environment != "all" ) {
            $environment_conditions = "AND {$table}.`environment` = '$environment'";
        }
        $sql = "SELECT {$table}.themes, {$table}.plugins, {$table}.core, JSON_UNQUOTE(JSON_EXTRACT({$table}.details, '$.php_version')) AS php_version
                FROM {$table}
                INNER JOIN {$wpdb->prefix}captaincore_sites ON {$table}.site_id = {$wpdb->prefix}captaincore_sites.site_id
                WHERE {$wpdb->prefix}captaincore_sites.account_id = $account_id AND {$wpdb->prefix}captaincore_sites.`status` = 'active' $environment_conditions";
        $results = $wpdb->get_results( $sql );
        return $results;
    }

    static function fetch_filters_for_shared_accounts( $account_id = "", $environment = "all" ) {
        global $wpdb;
        $table = self::_table();
        $environment_conditions = "";
        if ( $environment != "all" ) {
            $environment_conditions = "AND {$table}.`environment` = '$environment'";
        }
        $sql = "SELECT {$table}.themes, {$table}.plugins
                FROM {$table}
                INNER JOIN {$wpdb->prefix}captaincore_sites ON {$table}.site_id = {$wpdb->prefix}captaincore_sites.site_id
                INNER JOIN {$wpdb->prefix}captaincore_account_site ON {$table}.site_id = {$wpdb->prefix}captaincore_account_site.site_id
                INNER JOIN {$wpdb->prefix}captaincore_accounts ON {$wpdb->prefix}captaincore_account_site.account_id = {$wpdb->prefix}captaincore_accounts.account_id
                WHERE {$wpdb->prefix}captaincore_accounts.account_id = $account_id AND {$wpdb->prefix}captaincore_sites.`status` = 'active' $environment_conditions";
        $results = $wpdb->get_results( $sql );
        return $results;
    }

    static function fetch_process_logs( $conditions = [] ) {
        global $wpdb;
        $table = self::_table();
        // An empty array yields `IN ()`, which is invalid SQL. With no possible
        // matches, return nothing rather than emit a broken query.
        $where = self::prepared_where( $conditions, $table );
        if ( $where === null ) {
            return [];
        }
        $where_statements = $where[0];
        $sql = "SELECT {$table}.process_log_id, {$wpdb->prefix}captaincore_processes.name
                FROM {$table}
                INNER JOIN {$wpdb->prefix}captaincore_process_logs ON {$table}.process_log_id = {$wpdb->prefix}captaincore_process_logs.process_log_id
                LEFT JOIN {$wpdb->prefix}captaincore_processes ON {$wpdb->prefix}captaincore_process_logs.process_id = {$wpdb->prefix}captaincore_processes.process_id
                WHERE $where_statements 
                order by {$wpdb->prefix}captaincore_process_logs.`created_at` DESC";
        $results = $wpdb->get_results( $wpdb->prepare( $sql, $where[1] ) );
        return $results;
    }

    /**
     * Whitelist a component-type value before it is interpolated into SQL as a
     * column identifier. Filter "type" values arrive from request input and are
     * used directly as column names (e.g. environments.themes), which cannot be
     * bound via $wpdb->prepare(). Returning an empty string signals the caller to
     * skip the clause rather than emit attacker-controlled SQL.
     *
     * @param string $type
     * @return string A safe column name, or "" if not allowed.
     */
    static function sanitize_component_column( $type ) {
        $allowed = [ 'themes', 'plugins', 'core' ];
        return in_array( $type, $allowed, true ) ? $type : '';
    }

    /**
     * Is this value usable as a record id in an ownership check?
     *
     * Ownership lists are built from $wpdb results, so they hold numeric
     * STRINGS. A loose in_array() therefore matches a boolean needle against
     * every non-empty element - `in_array( true, [ "12" ] )` is true - which
     * lets a JSON `true` in a request body satisfy an ownership check for a
     * record the caller does not own. WP_REST_Request ranks JSON body params
     * above URL params, so a route regex of [\d]+ does not prevent it.
     *
     * Rejecting booleans, non-scalars and non-numeric strings BEFORE the
     * comparison is what closes that door; callers then compare ints strictly.
     *
     * @param mixed $id
     * @return bool
     */
    /**
     * Build a prepared WHERE fragment for the join helpers below: identifiers
     * scrubbed, every value bound.
     *
     * Returns [ $sql, $values ], or null when a condition cannot match anything
     * (an empty IN list, which would otherwise emit invalid SQL).
     *
     * @param array  $conditions
     * @param string $prefix Table name to qualify columns with, or "".
     * @return array|null
     */
    private static function prepared_where( $conditions, $prefix = '' ) {
        $clauses = [];
        $values  = [];
        foreach ( $conditions as $row => $value ) {
            $row = preg_replace( '/[^a-zA-Z0-9_]/', '', $row );
            $col = $prefix === '' ? "`{$row}`" : "{$prefix}.`{$row}`";
            if ( is_array( $value ) ) {
                if ( empty( $value ) ) {
                    return null;
                }
                $clauses[] = $col . ' IN (' . implode( ',', array_fill( 0, count( $value ), '%s' ) ) . ')';
                $values    = array_merge( $values, array_values( $value ) );
                continue;
            }
            $clauses[] = "{$col} = %s";
            $values[]  = $value;
        }
        if ( empty( $clauses ) ) {
            return null;
        }
        return [ implode( ' AND ', $clauses ), $values ];
    }

    static function is_valid_id( $id ) {
        if ( is_bool( $id ) || ! is_scalar( $id ) ) {
            return false;
        }
        if ( ! preg_match( '/^[0-9]+$/', (string) $id ) ) {
            return false;
        }
        return (int) $id > 0;
    }

    static function fetch_sites_filtered( $filters = [], $allowed_site_ids = [] ) {
        global $wpdb;
        $table              = self::_table();
        $environments_table = "{$wpdb->prefix}captaincore_environments";
        
        // Base conditions
        $base_conditions = [
            "{$table}.status = 'active'",
        ];

        // Add permission check
        if ( ! empty( $allowed_site_ids ) ) {
            $allowed_ids_str = implode( ',', array_map( 'intval', $allowed_site_ids ) );
            $base_conditions[] = "{$table}.site_id IN ($allowed_ids_str)";
        }
        
        $filters = (object) $filters;

        if ( ! empty( $filters->backup_mode ) ) {
            $mode = esc_sql( $filters->backup_mode );
            // Search the JSON details column for the specific mode
            $base_conditions[] = "{$table}.details LIKE '%\"mode\":\"{$mode}\"%'";
        }

        // Retrieve logic operators
        $primary_logic   = ( ! empty( $filters->logic ) && strtolower( $filters->logic ) === 'or' ) ? 'OR' : 'AND';
        $version_logic   = ( ! empty( $filters->version_logic ) && strtolower( $filters->version_logic ) === 'or' ) ? 'OR' : 'AND';
        $status_logic    = ( ! empty( $filters->status_logic ) && strtolower( $filters->status_logic ) === 'or' ) ? 'OR' : 'AND';
        $version_mode    = ( ! empty( $filters->version_mode ) && $filters->version_mode === 'exclude' ) ? 'exclude' : 'include';
        $status_mode     = ( ! empty( $filters->status_mode ) && $filters->status_mode === 'exclude' ) ? 'exclude' : 'include';

        // Filters
        $theme_filters   = $filters->themes ?? [];
        $plugin_filters  = $filters->plugins ?? [];
        $version_filters = $filters->versions ?? [];
        $status_filters  = $filters->statuses ?? [];
        $core_filters    = $filters->core ?? [];
        $php_filters     = $filters->php ?? [];
        
        $all_filter_clauses = [];

        // Helper: build a REGEXP that matches a single JSON object containing the given key-value pairs.
        $create_pattern = function( $name, $version = null, $status = null, $hash = null ) {
            // esc_sql() keeps a request-supplied value inside the REGEXP string
            // literal; quoting the regex metacharacters keeps it inside the
            // literal part of the PATTERN. Without the second step a filter
            // value is still a regex - ".*" widens the match, and a nested
            // quantifier makes MySQL backtrack over every environments row.
            $quote = function( $value ) {
                return esc_sql( preg_replace( '/[.*+?()\[\]{}|^$\\\\]/', '\\\\$0', (string) $value ) );
            };
            $conditions = [ '"name":"' . $quote( $name ) . '"' ];
            if ( $version !== null ) {
                $conditions[] = '"version":"' . $quote( $version ) . '"';
            }
            if ( $status !== null ) {
                $conditions[] = '"status":"' . $quote( $status ) . '"';
            }
            if ( $hash !== null ) {
                $conditions[] = '"hash":"' . $quote( $hash ) . '"';
            }

            $permutations = function( $items ) use ( &$permutations ) {
                if ( count( $items ) <= 1 ) {
                    return [ $items ];
                }
                $result = [];
                foreach ( $items as $index => $item ) {
                    $remaining = $items;
                    array_splice( $remaining, $index, 1 );
                    foreach ( $permutations( $remaining ) as $tail ) {
                        array_unshift( $tail, $item );
                        $result[] = $tail;
                    }
                }
                return $result;
            };

            $patterns = [];
            foreach ( $permutations( $conditions ) as $ordered_conditions ) {
                $patterns[] = '[{][^}]*' . implode( '[^}]*', $ordered_conditions ) . '[^}]*[}]';
            }
            return '(' . implode( '|', array_unique( $patterns ) ) . ')';
        };

        // Themes/Plugins
        $primary_clauses = [];
        foreach ( $theme_filters as $theme ) {
            $pattern = $create_pattern( $theme['name'] );
            $primary_clauses[] = "{$environments_table}.themes REGEXP '{$pattern}'";
        }
        foreach ( $plugin_filters as $plugin ) {
            $pattern = $create_pattern( $plugin['name'] );
            $primary_clauses[] = "{$environments_table}.plugins REGEXP '{$pattern}'";
        }

        // Versions/Statuses
        $secondary_clauses = [];
        if ( ! empty( $version_filters ) ) {
            $version_sub_clauses = [];
            foreach ( $version_filters as $version ) {
                if ( empty( $version['slug'] ) ) { continue; }
                $type_column = self::sanitize_component_column( $version['type'] ?? '' );
                if ( empty( $type_column ) ) { continue; }
                // A version entry may name an exact build instead: {slug, hash}
                // matches the content hash the sync stored beside the version,
                // so the Security coverage map can open "the 7 sites on this
                // build" rather than every site on that version string.
                $hash    = ( ! empty( $version['hash'] ) && preg_match( '/^[a-fA-F0-9]{64}$/', (string) $version['hash'] ) ) ? strtolower( (string) $version['hash'] ) : null;
                $ver     = ( isset( $version['name'] ) && $version['name'] !== '' && $version['name'] !== 'Any' ) ? $version['name'] : null;
                if ( $hash === null && $ver === null ) { continue; }
                $pattern  = $create_pattern( $version['slug'], $ver, null, $hash );
                // A per-entry mode wins over the request-wide one, so a theme
                // version can be included while a plugin version is excluded.
                $entry_mode = ( ! empty( $version['mode'] ) && $version['mode'] === 'exclude' ) ? 'exclude' : ( empty( $version['mode'] ) ? $version_mode : 'include' );
                $operator   = $entry_mode === 'exclude' ? 'NOT REGEXP' : 'REGEXP';
                $version_sub_clauses[] = "{$environments_table}.{$type_column} {$operator} '{$pattern}'";
            }
            if ( ! empty( $version_sub_clauses ) ) {
                $secondary_clauses[] = "( " . implode( " {$version_logic} ", $version_sub_clauses ) . " )";
            }
        }
        if ( ! empty( $status_filters ) ) {
            $status_sub_clauses = [];
            foreach ( $status_filters as $status ) {
                if ( empty( $status['slug'] ) ) { continue; }
                $type_column = self::sanitize_component_column( $status['type'] ?? '' );
                if ( empty( $type_column ) ) { continue; }
                $pattern  = $create_pattern( $status['slug'], null, $status['name'] );
                $entry_mode = ( ! empty( $status['mode'] ) && $status['mode'] === 'exclude' ) ? 'exclude' : ( empty( $status['mode'] ) ? $status_mode : 'include' );
                $operator   = $entry_mode === 'exclude' ? 'NOT REGEXP' : 'REGEXP';
                $status_sub_clauses[] = "{$environments_table}.{$type_column} {$operator} '{$pattern}'";
            }
            if ( ! empty( $status_sub_clauses ) ) {
                $secondary_clauses[] = "( " . implode( " {$status_logic} ", $status_sub_clauses ) . " )";
            }
        }
        
        $all_filter_clauses = array_merge( $primary_clauses, $secondary_clauses );

        $where_clause = implode( " AND ", $base_conditions );
        if ( ! empty( $all_filter_clauses ) ) {
            $where_clause .= " AND ( " . implode( " {$primary_logic} ", $all_filter_clauses ) . " )";
        }

        // Core Filter Logic
        if ( ! empty( $core_filters ) ) {
            $core_clauses = [];
            foreach ( $core_filters as $version ) {
                $safe_version = esc_sql( $version );
                $core_clauses[] = "{$environments_table}.core = '{$safe_version}'";
            }
            $where_clause .= " AND ( " . implode( " OR ", $core_clauses ) . " )";
        }

        // PHP Filter Logic — php_version lives inside the environments details JSON.
        if ( ! empty( $php_filters ) ) {
            $php_clauses = [];
            foreach ( $php_filters as $version ) {
                $safe_version = esc_sql( $version );
                $php_clauses[] = "JSON_UNQUOTE(JSON_EXTRACT({$environments_table}.details, '$.php_version')) = '{$safe_version}'";
            }
            $where_clause .= " AND ( " . implode( " OR ", $php_clauses ) . " )";
        }

        // Return site_id and environment_id
        $sql = "SELECT {$table}.site_id, {$environments_table}.environment_id
                FROM {$table}
                INNER JOIN {$environments_table} ON {$table}.site_id = {$environments_table}.site_id
                WHERE {$where_clause}
                ORDER BY {$table}.name ASC";
        
        return $wpdb->get_results( $sql );
    }

    /**
     * Quote a caller-supplied value for use inside a REGEXP string literal.
     *
     * esc_sql() keeps the value inside the SQL literal; this keeps it inside
     * the LITERAL part of the pattern. Without it a filter value is still a
     * regex, so ".*" widens the match and a nested quantifier makes MySQL
     * backtrack across the environments table's longtext columns. Same helper
     * fetch_sites_filtered() already uses.
     *
     * @param mixed $value Raw value.
     * @return string
     */
    private static function quote_regex_literal( $value ) {
        return esc_sql( preg_replace( '/[.*+?()\[\]{}|^$\\\\]/', '\\\\$0', (string) $value ) );
    }

    static function query_sites_matching_versions_statuses( $arguments = [], $allowed_site_ids = [] ) {
        global $wpdb;
        $arguments  = (object) $arguments;
        $table      = self::_table();
        $patterns   = [];
        $conditions = "{$wpdb->prefix}captaincore_environments.environment = 'production'";

        // Scope results to the sites the caller is permitted to see.
        if ( ! empty( $allowed_site_ids ) ) {
            $allowed_ids_str = implode( ',', array_map( 'intval', $allowed_site_ids ) );
            $conditions      = "$conditions AND {$table}.site_id IN ($allowed_ids_str)";
        }

        if ( $arguments->filter ) {
            $arguments->filter = explode( "+", $arguments->filter );
            $filter_column = self::sanitize_component_column( $arguments->filter[1] ?? '' );
            if ( ! empty( $filter_column ) ) {
                // WordPress thinks {} in SQL is a syntax error. To workaround we can wrap them in brackets likes so [{] and [}].
                $pattern = '{"name":"'.self::quote_regex_literal( $arguments->filter[0] ).'","title":"[^"]*","status":"[^"]*","version":"[^"]*"}';
                $pattern = str_replace ( "{", "[{]", $pattern );
                $pattern = str_replace ( "}", "[}]", $pattern );
                $conditions = "$conditions AND {$wpdb->prefix}captaincore_environments.{$filter_column} REGEXP '{$pattern}'";
            }
        }

        foreach( $arguments->versions as $version ) {
            $version = (object) $version;
            if ( empty( $version->slug ) ) {
                continue;
            }
            $type_column = self::sanitize_component_column( $version->type ?? '' );
            if ( empty( $type_column ) ) {
                continue;
            }
            // WordPress thinks {} in SQL is a syntax error. To workaround we can wrap them in brackets likes so [{] and [}].
            $pattern = '{"name":"'.self::quote_regex_literal( $version->slug ).'","title":"[^"]*","status":"[^"]*","version":"'.self::quote_regex_literal( $version->name ).'"}';
            $pattern = str_replace ( "{", "[{]", $pattern );
            $pattern = str_replace ( "}", "[}]", $pattern );
            if ( empty( $version_conditions ) ) {
                $version_conditions = "{$wpdb->prefix}captaincore_environments.{$type_column} REGEXP '{$pattern}'";
            } else {
                $version_conditions = "$version_conditions OR {$wpdb->prefix}captaincore_environments.{$type_column} REGEXP '{$pattern}'";
            }
        }
        if ( ! empty( $version_conditions ) ) {
            $conditions = "$conditions AND ( $version_conditions )";
        }

        foreach( $arguments->statuses as $status ) {
            $status = (object) $status;
            if ( empty( $status->slug ) ) {
                continue;
            }
            $type_column = self::sanitize_component_column( $status->type ?? '' );
            if ( empty( $type_column ) ) {
                continue;
            }
            // WordPress thinks {} in SQL is a syntax error. To workaround we can wrap them in brackets likes so [{] and [}].
            $pattern = '{"name":"'.self::quote_regex_literal( $status->slug ).'","title":"[^"]*","status":"'.self::quote_regex_literal( $status->name ).'","version":"[^"]*"}';
            $pattern = str_replace ( "{", "[{]", $pattern );
            $pattern = str_replace ( "}", "[}]", $pattern );
            $conditions = "$conditions AND {$wpdb->prefix}captaincore_environments.{$type_column} REGEXP '{$pattern}'";
        }

        $sql = "SELECT {$table}.site
                FROM {$table}
                INNER JOIN {$wpdb->prefix}captaincore_environments ON {$table}.site_id = {$wpdb->prefix}captaincore_environments.site_id
                WHERE $conditions
                AND {$table}.status = 'active'
                order by {$wpdb->prefix}captaincore_sites.`name` ASC";

        $results = array_column( $wpdb->get_results( $sql ), 'site' );
        return $results;
    }

    static function fetch_sites_for_process_log( $conditions = [] ) {
        global $wpdb;
        $table = self::_table();
        $where = self::prepared_where( $conditions, $table );
        if ( $where === null ) {
            return [];
        }
        $where_statements = $where[0];
        $sql = "SELECT {$table}.site_id, {$wpdb->prefix}captaincore_sites.name
                FROM {$table}
                INNER JOIN {$wpdb->prefix}captaincore_sites ON {$table}.site_id = {$wpdb->prefix}captaincore_sites.site_id
                WHERE $where_statements 
                order by {$wpdb->prefix}captaincore_sites.`name` ASC";
        $results = $wpdb->get_results( $wpdb->prepare( $sql, $where[1] ) );
        return $results;
    }

    static function latest_capture( $conditions ) {
        global $wpdb;
        // Built the same way as where() - identifier scrubbed, every value
        // bound. One caller passes values straight from the CLI ingest body,
        // which json_decode()s php://input and so never sees wp_magic_quotes.
        $where_clauses = [];
        $values        = [];
        foreach ( $conditions as $row => $value ) {
            $row = preg_replace( '/[^a-zA-Z0-9_]/', '', $row );
            if ( is_array( $value ) ) {
                $placeholders    = implode( ',', array_fill( 0, count( $value ), '%s' ) );
                $where_clauses[] = "`{$row}` IN ($placeholders)";
                $values          = array_merge( $values, array_values( $value ) );
                continue;
            }
            $where_clauses[] = "`{$row}` = %s";
            $values[]        = $value;
        }
        if ( empty( $where_clauses ) ) {
            return [];
        }
        $sql     = 'SELECT * FROM ' . self::_table() . ' WHERE ' . implode( ' AND ', $where_clauses ) . ' ORDER BY `created_at` DESC LIMIT 1';
        $results = $wpdb->get_results( $wpdb->prepare( $sql, $values ) );
        if ( is_array( $results ) && ! empty( $results ) ) {
            $results = $results[0];
        }
        return $results;
    }

    static function fetch_recipes( $sort = "created_at", $sort_order = "DESC" ) {
        global $wpdb;
        $user_id    = (int) get_current_user_id();
        $sort       = self::safe_identifier( $sort );
        $sort_order = self::safe_sort_order( $sort_order );
        $sql = 'SELECT * FROM ' . self::_table() . " WHERE user_id = '{$user_id}' or `public` = '1' order by `{$sort}` {$sort_order}";
        return $wpdb->get_results( $sql );
    }

    static function fetch_environments( $value ) {
        global $wpdb;
        $value = intval( $value );
        // Production first, then Staging, then any others in the order they
        // were added: callers read [0] as production and [1] as staging.
        $sql   = 'SELECT * FROM ' . self::_table() . " WHERE `site_id` = '$value' order by CASE LOWER(`environment`) WHEN 'production' THEN 0 WHEN 'staging' THEN 1 ELSE 2 END, `environment_id` ASC";
        return $wpdb->get_results( $sql );
    }

     // Perform CaptainCore database upgrades by running `CaptainCore\DB::upgrade();`
     public static function upgrade( $force = false ) {
        $required_version = self::REQUIRED_VERSION;
        $version          = (int) get_site_option( 'captaincore_db_version' );
    
        if ( $version >= $required_version and $force != true ) {
            return "CaptainCore database already at v{$required_version}.";
        }
    
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_captures` (
            capture_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            site_id bigint(20) UNSIGNED NOT NULL,
            environment_id bigint(20) UNSIGNED NOT NULL,
            created_at datetime NOT NULL,
            git_commit varchar(100),
            pages longtext,
        PRIMARY KEY  (capture_id),
        KEY site_env (site_id,environment_id)
        ) $charset_collate;";
        
        dbDelta($sql);
    
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_snapshots` (
            snapshot_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id bigint(20) UNSIGNED NOT NULL,
            site_id bigint(20) UNSIGNED NOT NULL,
            environment_id bigint(20) UNSIGNED NOT NULL,
            created_at datetime NOT NULL,
            snapshot_name varchar(255),
            storage varchar(20),
            email varchar(100),
            notes longtext,
            expires_at datetime NOT NULL,
            token varchar(32),
        PRIMARY KEY  (snapshot_id)
        ) $charset_collate;";
        
        dbDelta($sql);
    
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_environments` (
            environment_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            site_id bigint(20) UNSIGNED NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            environment varchar(255),
            address varchar(255),
            username varchar(255),
            password varchar(255),
            protocol varchar(255),
            port varchar(255),
            fathom varchar(255),
            home_directory varchar(255),
            database_name varchar(255),
            database_username varchar(255),
            database_password varchar(255),
            offload_enabled boolean,
            offload_provider varchar(255),
            offload_access_key varchar(255),
            offload_secret_key varchar(255),
            offload_bucket varchar(255),
            offload_path varchar(255),
            token varchar(255),
            php_memory varchar(255),
            storage varchar(20),
            visits varchar(20),
            core varchar(10),
            core_verify_checksums boolean default 1,
            subsite_count varchar(10),
            home_url varchar(255),
            capture_pages longtext,
            themes longtext,
            plugins longtext,
            users longtext,
            details longtext,
            screenshot boolean,
            monitor_enabled boolean,
            updates_enabled boolean,
            updates_exclude_themes longtext,
            updates_exclude_plugins longtext,
            server_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY  (environment_id),
        KEY server_id (server_id)
        ) $charset_collate;";
        
        dbDelta($sql);

        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_processes` (
            process_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id bigint(20) UNSIGNED NOT NULL,
            name varchar(255),
            description longtext,
            time_estimate varchar(100),
            repeat_interval varchar(100),
            repeat_quantity varchar(100),
            roles longtext,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (process_id)
        ) $charset_collate;";
        
        dbDelta($sql);

        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_process_logs` (
            process_log_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            process_id bigint(20) UNSIGNED NOT NULL,
            user_id bigint(20) UNSIGNED NOT NULL,
            description longtext,
            public boolean,
            status varchar(50),
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            completed_at datetime NOT NULL,
        PRIMARY KEY  (process_log_id)
        ) $charset_collate;";

        dbDelta($sql);

        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_process_log_site` (
            process_log_site_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            process_log_id bigint(20) UNSIGNED NOT NULL,
            site_id bigint(20) UNSIGNED NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (process_log_site_id),
        KEY site_id (site_id)
        ) $charset_collate;";

        dbDelta($sql);

        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_process_log_file` (
            process_log_file_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            process_log_id bigint(20) UNSIGNED NOT NULL,
            site_id bigint(20) UNSIGNED,
            file_path varchar(512) NOT NULL,
            change_type varchar(20) NOT NULL,
            hunks longtext,
            lines_added int UNSIGNED NOT NULL DEFAULT 0,
            lines_removed int UNSIGNED NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
        PRIMARY KEY  (process_log_file_id),
        KEY process_log_id (process_log_id)
        ) $charset_collate;";

        dbDelta($sql);

        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_recipes` (
            recipe_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id bigint(20) UNSIGNED NOT NULL,
            title varchar(255),
            content longtext,
            public boolean,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (recipe_id)
        ) $charset_collate;";
        
        dbDelta($sql);

        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_scripts` (
            script_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id bigint(20) UNSIGNED NOT NULL,
            environment_id bigint(20) UNSIGNED NOT NULL,
            code longtext,
            details longtext,
            status varchar(255),
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (script_id)
        ) $charset_collate;";
        
        dbDelta($sql);
    
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_keys` (
            key_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id bigint(20) UNSIGNED NOT NULL,
            title varchar(255),
            fingerprint varchar(47),
            main boolean,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (key_id)
        ) $charset_collate;";
        
        dbDelta($sql);
    
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_invites` (
            invite_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            account_id bigint(20) UNSIGNED NOT NULL,
            email varchar(255),
            token varchar(255),
            level varchar(255),
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            accepted_at datetime NOT NULL,
        PRIMARY KEY  (invite_id)
        ) $charset_collate;";
        
        dbDelta($sql);
    
        // Permission/relationships data structure for CaptainCore: https://dbdiagram.io/d/5d7d409283427516dc0ba8b3
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_accounts` (
            account_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            billing_user_id bigint(20) UNSIGNED NOT NULL,
            name varchar(255),
            defaults longtext,
            plan longtext,
            metrics varchar(255),
            status varchar(255),
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (account_id)
        ) $charset_collate;";
        
        dbDelta($sql);

        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_account_portals` (
            account_portal_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            account_id bigint(20) UNSIGNED NOT NULL,
            domain varchar(255),
            configurations longtext,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (account_portal_id)
        ) $charset_collate;";
        
        dbDelta($sql);
        
        // account_id determines which account is responsible for billing, customer_id determines customer ownership
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_sites` (
            site_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            account_id bigint(20) UNSIGNED NOT NULL,
            customer_id bigint(20) UNSIGNED NOT NULL,
            name varchar(255),
            site varchar(255),
            provider_id varchar(255),
            provider_site_id varchar(255),
            provider varchar(255),
            token varchar(255),
            status varchar(255),
            details longtext,
            screenshot boolean,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (site_id)
        ) $charset_collate;";
        
        dbDelta($sql);

        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_providers` (
            provider_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id bigint(20) UNSIGNED NOT NULL,
            name varchar(255),
            provider varchar(255),
            status varchar(255),
            details longtext,
            credentials longtext,
            configurations longtext,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (provider_id)
        ) $charset_collate;";
        
        dbDelta($sql);

        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_provider_actions` (
            provider_action_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            provider_id bigint(20) UNSIGNED NOT NULL,
            provider_key varchar(255),
            user_id bigint(20) UNSIGNED NOT NULL,
            status varchar(255),
            action longtext,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (provider_action_id)
        ) $charset_collate;";
        
        dbDelta($sql);

    
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_domains` (
            domain_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            remote_id varchar(255),
            provider_id varchar(255),
            provider_domain_id varchar(255),
            status varchar(255),
            price varchar(255),
            name varchar(255),
            details longtext,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (domain_id)
        ) $charset_collate;";
        
        dbDelta($sql);
    
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_account_user` (
            account_user_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            account_id bigint(20) UNSIGNED NOT NULL,
            user_id bigint(20) UNSIGNED NOT NULL,
            level varchar(255),
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (account_user_id)
        ) $charset_collate;";
        
        dbDelta($sql);
    
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_account_domain` (
            account_domain_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            account_id bigint(20) UNSIGNED NOT NULL,
            domain_id bigint(20) UNSIGNED NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (account_domain_id)
        ) $charset_collate;";
        
        dbDelta($sql);
    
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_account_site` (
            account_site_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            account_id bigint(20) UNSIGNED NOT NULL,
            site_id bigint(20) UNSIGNED NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (account_site_id)
        ) $charset_collate;";

        dbDelta($sql);

        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_scheduled_reports` (
            scheduled_report_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            site_ids longtext NOT NULL,
            account_id bigint(20) UNSIGNED DEFAULT NULL,
            `interval` varchar(20) NOT NULL,
            recipient varchar(255) NOT NULL,
            user_id bigint(20) UNSIGNED NOT NULL,
            next_run datetime NOT NULL,
            last_run datetime DEFAULT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (scheduled_report_id)
        ) $charset_collate;";

        dbDelta($sql);

        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_web_risk_logs` (
            web_risk_log_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            total_sites int(11) UNSIGNED NOT NULL,
            threats_found int(11) UNSIGNED NOT NULL,
            errors_count int(11) UNSIGNED NOT NULL,
            details longtext,
            created_at datetime NOT NULL,
        PRIMARY KEY  (web_risk_log_id)
        ) $charset_collate;";

        dbDelta($sql);

        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_job_tokens` (
            job_token_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            token varchar(64) NOT NULL,
            task_id bigint(20) UNSIGNED NOT NULL,
            user_id bigint(20) UNSIGNED NOT NULL,
            site_id bigint(20) UNSIGNED DEFAULT NULL,
            command varchar(255) DEFAULT NULL,
            created_at datetime NOT NULL,
        PRIMARY KEY  (job_token_id),
        UNIQUE KEY token (token),
        KEY user_id (user_id)
        ) $charset_collate;";

        dbDelta($sql);

        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_security_threat_tracking` (
            security_threat_tracking_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            slug varchar(255) NOT NULL,
            version varchar(50) NOT NULL,
            type varchar(20) NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'new',
            notes longtext,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            resolved_at datetime DEFAULT NULL,
        PRIMARY KEY  (security_threat_tracking_id),
        UNIQUE KEY slug_version_type (slug, version, type),
        KEY status (status)
        ) $charset_collate;";

        dbDelta($sql);

        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_activity_logs` (
            activity_log_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id bigint(20) UNSIGNED NOT NULL,
            account_id bigint(20) UNSIGNED DEFAULT NULL,
            action varchar(100) NOT NULL,
            entity_type varchar(50) NOT NULL,
            entity_id bigint(20) UNSIGNED DEFAULT NULL,
            entity_name varchar(255) DEFAULT NULL,
            description text,
            context longtext,
            ip_address varchar(45) DEFAULT NULL,
            created_at datetime NOT NULL,
        PRIMARY KEY  (activity_log_id),
        KEY account_id (account_id),
        KEY entity_type (entity_type),
        KEY created_at (created_at)
        ) $charset_collate;";

        dbDelta($sql);

        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_security_patch` (
            security_patch_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            slug varchar(255) NOT NULL,
            version varchar(50) NOT NULL,
            type varchar(20) NOT NULL DEFAULT 'plugin',
            title varchar(255) NOT NULL DEFAULT '',
            patched_version varchar(50) NOT NULL,
            download_url varchar(500) NOT NULL,
            description longtext,
            severity varchar(20) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (security_patch_id),
        UNIQUE KEY slug_version_type (slug, version, type),
        KEY type (type)
        ) $charset_collate;";

        dbDelta($sql);

        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_site_audits` (
            site_audit_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            site_id bigint(20) UNSIGNED NOT NULL,
            environment_id bigint(20) UNSIGNED NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'in_progress',
            filesystem_status varchar(20) DEFAULT NULL,
            wp_version varchar(20) DEFAULT NULL,
            php_version varchar(20) DEFAULT NULL,
            issues_count int(11) DEFAULT 0,
            plugins_count int(11) DEFAULT 0,
            scan_checks longtext,
            site_config longtext,
            admin_accounts longtext,
            timeline_events longtext,
            user_id bigint(20) UNSIGNED DEFAULT NULL,
            notes longtext,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            completed_at datetime DEFAULT NULL,
            report_path varchar(255) DEFAULT NULL,
            report_type varchar(50) NOT NULL DEFAULT 'security_audit',
            dashboard_metrics longtext,
            summary longtext,
            sections longtext,
            report_title varchar(255) DEFAULT NULL,
            section_order longtext,
        PRIMARY KEY  (site_audit_id),
        KEY site_id (site_id),
        KEY environment_id (environment_id),
        KEY status (status),
        KEY created_at (created_at)
        ) $charset_collate;";

        dbDelta($sql);

        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_site_audit_findings` (
            site_audit_finding_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            site_audit_id bigint(20) UNSIGNED NOT NULL,
            severity varchar(20) NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'open',
            title varchar(255) NOT NULL,
            description longtext,
            evidence longtext,
            recommendation longtext,
            resolution longtext,
            resolved_at datetime DEFAULT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (site_audit_finding_id),
        KEY site_audit_id (site_audit_id),
        KEY severity (severity),
        KEY status (status)
        ) $charset_collate;";

        dbDelta($sql);

        // Append-only time-series of per-environment user-session / privilege snapshots.
        // One row per environment per day-sync. Summary columns are graph/query-friendly;
        // `payload` holds the full collector JSON (admin accounts, sessions, injected_users,
        // redefined_role_audit). Phase 1 is store-only — change detection reads this history.
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_session_snapshots` (
            session_snapshot_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            site_id bigint(20) UNSIGNED NOT NULL,
            environment_id bigint(20) UNSIGNED NOT NULL,
            collected_at datetime DEFAULT NULL,
            total_users int(11) DEFAULT 0,
            session_token_rows int(11) DEFAULT 0,
            admin_users int(11) DEFAULT 0,
            admin_sessions int(11) DEFAULT 0,
            admin_unique_ips int(11) DEFAULT 0,
            admin_capable_users int(11) DEFAULT 0,
            injected_caps_count int(11) DEFAULT 0,
            super_admin_count int(11) DEFAULT 0,
            anomaly_count int(11) DEFAULT 0,
            max_severity varchar(20) DEFAULT 'none',
            anomalies longtext,
            alerted_at datetime DEFAULT NULL,
            payload longtext,
            created_at datetime NOT NULL,
        PRIMARY KEY  (session_snapshot_id),
        KEY site_id (site_id),
        KEY environment_id (environment_id),
        KEY created_at (created_at),
        KEY injected_caps_count (injected_caps_count),
        KEY max_severity (max_severity),
        KEY alerted_at (alerted_at)
        ) $charset_collate;";

        dbDelta($sql);

        // AI Relay (app/AiRelay.php). A project is one customer build from the
        // public intake page; messages are its thread, both sides, with files.
        // Staff-only fields: reviewed_message_id marks the last message staff
        // have reviewed (anything newer from the customer needs a look), and
        // provider_action_id tracks a site being provisioned for the build.
        // author 'internal' messages are staff notes the customer never sees.
        // site_id stays 0 (or points at a site held on a staff account) until
        // launch, so no hosting details reach the customer before they pay.
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_ai_relay_projects` (
            ai_relay_project_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            account_id bigint(20) UNSIGNED NOT NULL,
            user_id bigint(20) UNSIGNED NOT NULL,
            name varchar(255) DEFAULT '',
            mode varchar(10) DEFAULT 'new',
            source_url varchar(500) DEFAULT '',
            status varchar(20) DEFAULT 'building',
            preview_url varchar(500) DEFAULT '',
            site_id bigint(20) UNSIGNED DEFAULT 0,
            storage_key varchar(80) DEFAULT '',
            order_id bigint(20) UNSIGNED DEFAULT 0,
            provider_action_id bigint(20) UNSIGNED DEFAULT 0,
            reviewed_message_id bigint(20) UNSIGNED DEFAULT 0,
            reviewed_at datetime DEFAULT NULL,
            hidden_message_id bigint(20) UNSIGNED DEFAULT 0,
            chat_conversation_id bigint(20) UNSIGNED DEFAULT 0,
            launched_at datetime DEFAULT NULL,
            last_message_at datetime DEFAULT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (ai_relay_project_id),
        KEY account_id (account_id),
        KEY user_id (user_id),
        KEY status (status),
        KEY chat_conversation_id (chat_conversation_id)
        ) $charset_collate;";

        dbDelta($sql);

        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_ai_relay_messages` (
            ai_relay_message_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            ai_relay_project_id bigint(20) UNSIGNED NOT NULL,
            user_id bigint(20) UNSIGNED NOT NULL,
            author varchar(10) DEFAULT 'customer',
            body longtext,
            files longtext,
            created_at datetime NOT NULL,
        PRIMARY KEY  (ai_relay_message_id),
        KEY ai_relay_project_id (ai_relay_project_id)
        ) $charset_collate;";

        dbDelta($sql);

        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_malware_findings` (
            malware_finding_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            site_id bigint(20) UNSIGNED NOT NULL,
            environment_id bigint(20) UNSIGNED DEFAULT 0,
            environment varchar(40) DEFAULT '',
            path varchar(500) NOT NULL,
            signature_id varchar(100) DEFAULT '',
            signature_name varchar(200) DEFAULT '',
            description text,
            matched_text text,
            content_hash varchar(64) DEFAULT '',
            source varchar(40) DEFAULT '',
            severity varchar(20) DEFAULT '',
            family varchar(40) DEFAULT '',
            status varchar(20) DEFAULT 'open',
            verdict varchar(20) DEFAULT '',
            verdict_reason text,
            reviewed_at datetime DEFAULT NULL,
            reviewed_by varchar(60) DEFAULT '',
            emailed_at datetime DEFAULT NULL,
            seen_count int(11) DEFAULT 1,
            reopened_count int(11) DEFAULT 0,
            first_seen datetime DEFAULT NULL,
            last_seen datetime DEFAULT NULL,
            resolved_at datetime DEFAULT NULL,
            resolved_by varchar(60) DEFAULT '',
            resolution text,
            priority tinyint(1) DEFAULT 0,
            acknowledged_at datetime DEFAULT NULL,
            acknowledged_by varchar(60) DEFAULT '',
            created_at datetime NOT NULL,
        PRIMARY KEY  (malware_finding_id),
        KEY site_id (site_id),
        KEY environment_id (environment_id),
        KEY status (status),
        KEY verdict (verdict),
        KEY last_seen (last_seen)
        ) $charset_collate;";

        dbDelta($sql);

        // Uptime outages as the CLI's monitor sees them (app/MonitorIncidents.php): one row per
        // outage of a monitored URL, opened when `monitor run` reports it down, resolved when a
        // later run checks it and it answers. Agents read and acknowledge the open ones.
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_monitor_incidents` (
            monitor_incident_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            site_id bigint(20) UNSIGNED DEFAULT 0,
            environment_id bigint(20) UNSIGNED DEFAULT 0,
            environment varchar(40) DEFAULT '',
            name varchar(190) NOT NULL,
            url varchar(255) DEFAULT '',
            http_code varchar(10) DEFAULT '',
            html_valid varchar(10) DEFAULT '',
            error text,
            status varchar(20) DEFAULT 'open',
            check_count int(11) DEFAULT 0,
            notify_count int(11) DEFAULT 0,
            started_at datetime DEFAULT NULL,
            last_failed_at datetime DEFAULT NULL,
            resolved_at datetime DEFAULT NULL,
            acknowledged_at datetime DEFAULT NULL,
            acknowledged_by varchar(60) DEFAULT '',
            note text,
            created_at datetime NOT NULL,
        PRIMARY KEY  (monitor_incident_id),
        KEY name_status (name,status),
        KEY site_id (site_id),
        KEY status (status)
        ) $charset_collate;";

        dbDelta($sql);

        // Accounts on watch after an account-takeover signal (app/AdminWatches.php): one row per
        // watch, open seven days from the signal, reviewed daily against the session snapshots.
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_admin_watches` (
            admin_watch_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            site_id bigint(20) UNSIGNED DEFAULT 0,
            environment_id bigint(20) UNSIGNED DEFAULT 0,
            environment varchar(40) DEFAULT '',
            login varchar(190) DEFAULT '',
            user_id bigint(20) UNSIGNED DEFAULT 0,
            trigger_type varchar(60) DEFAULT '',
            trigger_detail text,
            malware_finding_id bigint(20) UNSIGNED DEFAULT 0,
            flag_finding_id bigint(20) UNSIGNED DEFAULT 0,
            status varchar(20) DEFAULT 'watching',
            opened_at datetime DEFAULT NULL,
            expires_at datetime DEFAULT NULL,
            ended_at datetime DEFAULT NULL,
            last_reviewed_at datetime DEFAULT NULL,
            last_reviewed_by varchar(60) DEFAULT '',
            review_count int(11) DEFAULT 0,
            note text,
            created_at datetime NOT NULL,
        PRIMARY KEY  (admin_watch_id),
        KEY environment_status (environment_id,status),
        KEY status (status),
        KEY expires_at (expires_at)
        ) $charset_collate;";

        dbDelta($sql);

        // The follow-up trail on a finding (app/MalwareFindingNotes.php): verdicts, acknowledgements,
        // resolutions, reopenings and free-form notes from reviewers, agents and people.
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_malware_finding_notes` (
            malware_finding_note_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            malware_finding_id bigint(20) UNSIGNED NOT NULL,
            kind varchar(20) DEFAULT 'note',
            author varchar(60) DEFAULT '',
            body text,
            created_at datetime NOT NULL,
        PRIMARY KEY  (malware_finding_note_id),
        KEY malware_finding_id (malware_finding_id)
        ) $charset_collate;";

        dbDelta($sql);

        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_core_update_runs` (
            core_update_run_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            target varchar(255) NOT NULL DEFAULT '',
            flags text,
            version_requested varchar(50) NOT NULL DEFAULT '',
            version_resolved varchar(50) NOT NULL DEFAULT '',
            parallel int(11) NOT NULL DEFAULT 0,
            duration_seconds int(11) NOT NULL DEFAULT 0,
            total int(11) NOT NULL DEFAULT 0,
            updated_count int(11) NOT NULL DEFAULT 0,
            skipped_count int(11) NOT NULL DEFAULT 0,
            failed_count int(11) NOT NULL DEFAULT 0,
            probed_count int(11) NOT NULL DEFAULT 0,
            status varchar(20) NOT NULL DEFAULT 'completed',
            created_at datetime NOT NULL,
        PRIMARY KEY  (core_update_run_id),
        KEY created_at (created_at)
        ) $charset_collate;";

        dbDelta($sql);

        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_core_update_results` (
            core_update_result_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            core_update_run_id bigint(20) UNSIGNED NOT NULL,
            site varchar(191) NOT NULL DEFAULT '',
            site_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            environment_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            home_url varchar(500) NOT NULL DEFAULT '',
            result varchar(20) NOT NULL DEFAULT '',
            action varchar(20) NOT NULL DEFAULT '',
            stage varchar(40) NOT NULL DEFAULT '',
            core_before varchar(50) NOT NULL DEFAULT '',
            core_after varchar(50) NOT NULL DEFAULT '',
            reason text,
            excerpt text,
            exit_code int(11) NOT NULL DEFAULT 0,
            error_class varchar(100) NOT NULL DEFAULT '',
            status varchar(20) NOT NULL DEFAULT 'open',
            notes text,
            created_at datetime NOT NULL,
            updated_at datetime DEFAULT NULL,
        PRIMARY KEY  (core_update_result_id),
        KEY core_update_run_id (core_update_run_id),
        KEY result (result),
        KEY stage (stage),
        KEY error_class (error_class),
        KEY status (status),
        KEY site_id (site_id)
        ) $charset_collate;";

        dbDelta($sql);

        // Uptime monitor auto-recovery (app/MonitorRecoveries.php). One row per
        // attempt: the CLI probes a site that failed two monitor runs in a row,
        // the Manager restarts PHP through the provider when the probe shows a
        // saturated pool, and the CLI reports whether the site came back.
        // `probe` holds the raw key:value probe as JSON.
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_monitor_recoveries` (
            monitor_recovery_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            site_id bigint(20) UNSIGNED NOT NULL,
            environment_id bigint(20) UNSIGNED DEFAULT NULL,
            environment varchar(20) DEFAULT NULL,
            url varchar(255) DEFAULT NULL,
            http_code varchar(10) DEFAULT NULL,
            error text,
            failed_checks int(11) DEFAULT 0,
            attempt int(11) DEFAULT 1,
            ssh_ok tinyint(1) DEFAULT 0,
            saturated tinyint(1) DEFAULT 0,
            busy_workers int(11) DEFAULT NULL,
            max_workers int(11) DEFAULT NULL,
            probe longtext,
            action varchar(20) DEFAULT NULL,
            reason varchar(255) DEFAULT NULL,
            operation_id varchar(255) DEFAULT NULL,
            operation_status varchar(20) DEFAULT NULL,
            outcome varchar(20) DEFAULT NULL,
            after_http_code varchar(10) DEFAULT NULL,
            after_error text,
            notified_at datetime DEFAULT NULL,
            created_at datetime NOT NULL,
            updated_at datetime DEFAULT NULL,
            completed_at datetime DEFAULT NULL,
        PRIMARY KEY  (monitor_recovery_id),
        KEY site_id (site_id),
        KEY environment_id (environment_id),
        KEY action (action),
        KEY outcome (outcome),
        KEY created_at (created_at)
        ) $charset_collate;";

        dbDelta($sql);

        // Fleet spam reputation for Anchor Hosting Protect (app/SpamSignals.php). One row per
        // environment per hashed signal: a spam sender's IP or email, or a message fingerprint
        // with the verdict the site reached. Only hashes arrive; reputation is the number of
        // distinct sites a hash appears on. events is approximate (daily windows overlap ~2h).
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_spam_signals` (
            spam_signal_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            kind varchar(10) NOT NULL,
            hash char(64) NOT NULL,
            verdict varchar(10) NOT NULL,
            site_id bigint(20) UNSIGNED NOT NULL,
            environment_id bigint(20) UNSIGNED NOT NULL,
            source varchar(20) DEFAULT NULL,
            labeller varchar(40) DEFAULT NULL,
            events int(11) DEFAULT 0,
            reports int(11) DEFAULT 0,
            first_seen datetime DEFAULT NULL,
            last_seen datetime DEFAULT NULL,
            created_at datetime NOT NULL,
            updated_at datetime DEFAULT NULL,
        PRIMARY KEY  (spam_signal_id),
        UNIQUE KEY signal_env (kind,hash,verdict,environment_id),
        KEY hash (hash),
        KEY site_id (site_id),
        KEY last_seen (last_seen)
        ) $charset_collate;";

        dbDelta($sql);

        // v65: CaptainCore Chat. The Manager is the system of record; the
        // chat server only relays live events. user_id 0 = a guest thread
        // (imported contact with no Manager user), shown to operators only.
        // waiting_since is set by the first unanswered customer comment and
        // cleared by an operator comment or a close. last_message_at moves
        // only for customer-visible comments. external_id holds the Intercom
        // conversation or part id for imported rows (idempotent re-runs).
        // v66: notify_after is when an unread operator reply gets emailed
        // (ChatNotify); notified_message_id is the last reply already sent.
        // v79: source_url is the page the conversation started on (Intercom
        // records it; http/https only), shown to operators.
        // v87: kind 'relay' is an AI Relay conversation (a request to build or
        // change something, answered within a day) and stays out of the Chat
        // inbox. pinned (relay) keeps it in the customer's Active list after a
        // close. working_at (relay) is when staff marked it in progress.
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_chat_conversations` (
            chat_conversation_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            account_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            site_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            contact_name varchar(255) NOT NULL DEFAULT '',
            contact_email varchar(255) NOT NULL DEFAULT '',
            subject varchar(255) NOT NULL DEFAULT '',
            status varchar(10) NOT NULL DEFAULT 'open',
            snoozed_until datetime DEFAULT NULL,
            assignee_user_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            waiting_since datetime DEFAULT NULL,
            last_customer_at datetime DEFAULT NULL,
            last_operator_at datetime DEFAULT NULL,
            last_message_at datetime NOT NULL,
            source varchar(20) NOT NULL DEFAULT 'chat',
            external_id varchar(64) NOT NULL DEFAULT '',
            notify_after datetime DEFAULT NULL,
            notified_message_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            source_url varchar(500) NOT NULL DEFAULT '',
            kind varchar(10) NOT NULL DEFAULT 'chat',
            pinned tinyint(1) UNSIGNED NOT NULL DEFAULT 0,
            working_at datetime DEFAULT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (chat_conversation_id),
        KEY kind (kind,status,last_message_at),
        KEY notify_after (notify_after),
        KEY user_id (user_id,last_message_at),
        KEY account_id (account_id),
        KEY site_id (site_id),
        KEY status (status,last_message_at),
        KEY contact_email (contact_email(100)),
        KEY external_id (external_id)
        ) $charset_collate;";

        dbDelta($sql);

        // Bodies are plain text, never HTML: the UI escapes on render.
        // internal = 1 rows (every note, some events) never reach customers.
        // v66: via = 'email' for a reply that came in by email; original
        // keeps that email's full text in case the cleanup cut too much.
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_chat_messages` (
            chat_message_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            chat_conversation_id bigint(20) UNSIGNED NOT NULL,
            kind varchar(10) NOT NULL DEFAULT 'comment',
            internal tinyint(1) NOT NULL DEFAULT 0,
            author_kind varchar(10) NOT NULL DEFAULT 'customer',
            author_user_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            author_name varchar(255) NOT NULL DEFAULT '',
            body longtext NOT NULL,
            external_id varchar(64) NOT NULL DEFAULT '',
            via varchar(10) NOT NULL DEFAULT '',
            original longtext DEFAULT NULL,
            email_from varchar(255) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            edited_at datetime DEFAULT NULL,
            edited_by bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            log_refs varchar(255) NOT NULL DEFAULT '',
        PRIMARY KEY  (chat_message_id),
        KEY chat_conversation_id (chat_conversation_id,chat_message_id),
        KEY external_id (external_id)
        ) $charset_collate;";

        dbDelta($sql);

        // Files live in Chat::base_dir() as <conversation>/<sha256> (no
        // extension), so the same screenshot sent twice is stored once.
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_chat_attachments` (
            chat_attachment_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            chat_message_id bigint(20) UNSIGNED NOT NULL,
            chat_conversation_id bigint(20) UNSIGNED NOT NULL,
            name varchar(255) NOT NULL DEFAULT '',
            mime varchar(100) NOT NULL DEFAULT '',
            size bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            sha256 char(64) NOT NULL DEFAULT '',
            storage_path varchar(255) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
        PRIMARY KEY  (chat_attachment_id),
        KEY chat_message_id (chat_message_id),
        KEY chat_conversation_id (chat_conversation_id)
        ) $charset_collate;";

        dbDelta($sql);

        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_chat_reads` (
            user_id bigint(20) UNSIGNED NOT NULL,
            chat_conversation_id bigint(20) UNSIGNED NOT NULL,
            last_read_message_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (user_id,chat_conversation_id)
        ) $charset_collate;";

        dbDelta($sql);

        // v67: operators' phones and browsers for chat notifications
        // (ChatPush, WebPush). One row per push endpoint; endpoint_hash
        // keeps it unique. failures counts sends in a row that did not
        // land; the push service's 404/410 deletes the row.
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_push_subscriptions` (
            push_subscription_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id bigint(20) UNSIGNED NOT NULL,
            endpoint text NOT NULL,
            endpoint_hash char(64) NOT NULL,
            p256dh varchar(255) NOT NULL,
            auth varchar(64) NOT NULL,
            user_agent varchar(255) NOT NULL DEFAULT '',
            failures int(11) NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            last_success_at datetime DEFAULT NULL,
        PRIMARY KEY  (push_subscription_id),
        UNIQUE KEY endpoint_hash (endpoint_hash),
        KEY user_id (user_id)
        ) $charset_collate;";

        dbDelta($sql);

        // v68: emoji reactions on chat messages (Chat::react). One row per
        // person, message and reaction key (Chat::REACTIONS).
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_chat_reactions` (
            chat_reaction_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            chat_message_id bigint(20) UNSIGNED NOT NULL,
            chat_conversation_id bigint(20) UNSIGNED NOT NULL,
            user_id bigint(20) UNSIGNED NOT NULL,
            reaction varchar(20) NOT NULL,
            created_at datetime NOT NULL,
        PRIMARY KEY  (chat_reaction_id),
        UNIQUE KEY message_user_reaction (chat_message_id,user_id,reaction),
        KEY chat_conversation_id (chat_conversation_id)
        ) $charset_collate;";

        dbDelta($sql);

        // v72 (above): chat_messages.log_refs and chat_drafts.log_refs,
        // CaptainCore logs linked as "<process_log_id>:<site_id>,…" (Chat::logs_for).

        // v70: earlier versions of edited chat messages (Chat::edit_message).
        // One row per version that was replaced: its text, who wrote that
        // version (user_name kept as it was, so bot and email authors read
        // right later), when it was written and when it was replaced.
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_chat_revisions` (
            chat_revision_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            chat_message_id bigint(20) UNSIGNED NOT NULL,
            chat_conversation_id bigint(20) UNSIGNED NOT NULL,
            body longtext NOT NULL,
            user_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            user_name varchar(255) NOT NULL DEFAULT '',
            written_at datetime NOT NULL,
            replaced_at datetime NOT NULL,
        PRIMARY KEY  (chat_revision_id),
        KEY chat_message_id (chat_message_id),
        KEY chat_conversation_id (chat_conversation_id)
        ) $charset_collate;";

        dbDelta($sql);

        // v71: a reply waiting to be sent (Chat::save_draft), one per
        // conversation, operators only. Usually written by an AI model
        // (agent) for a person to check and send. based_on_message_id is
        // the newest message when it was written, so the UI can say the
        // customer has written since.
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_chat_drafts` (
            chat_conversation_id bigint(20) UNSIGNED NOT NULL,
            kind varchar(10) NOT NULL DEFAULT 'comment',
            body longtext NOT NULL,
            user_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            agent varchar(20) NOT NULL DEFAULT '',
            based_on_message_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            log_refs varchar(255) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (chat_conversation_id)
        ) $charset_collate;";

        dbDelta($sql);

        // v77: people besides the customer on a conversation's emails
        // (ChatNotify participants). 'suggested' when they were on the To
        // or Cc of an email the customer sent in, 'active' once an operator
        // adds them (they are then Cc'd on reply emails and their replies
        // post as messages), 'removed' after that, which also stops them
        // being suggested again. notified_message_id: the last reply
        // emailed to them.
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_chat_participants` (
            chat_participant_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            chat_conversation_id bigint(20) UNSIGNED NOT NULL,
            email varchar(190) NOT NULL,
            name varchar(255) NOT NULL DEFAULT '',
            status varchar(12) NOT NULL DEFAULT 'suggested',
            added_by bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            notified_message_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            user_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (chat_participant_id),
        UNIQUE KEY conversation_email (chat_conversation_id,email),
        KEY user_status (user_id,status)
        ) $charset_collate;";

        dbDelta($sql);

        // v78: what operators deleted from chat (Chat::delete_*). A row per
        // conversation, message, file or earlier version removed: who, when
        // and a summary with no content (counts, dates, file type). For
        // imported rows source + conversation_external_id + external_id
        // keep `import-intercom` from bringing them back (--restore clears).
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_chat_deletions` (
            chat_deletion_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            kind varchar(12) NOT NULL,
            chat_conversation_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            chat_message_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            source varchar(20) NOT NULL DEFAULT '',
            conversation_external_id varchar(64) NOT NULL DEFAULT '',
            external_id varchar(64) NOT NULL DEFAULT '',
            customer_user_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            summary varchar(255) NOT NULL DEFAULT '',
            deleted_by bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            deleted_at datetime NOT NULL,
        PRIMARY KEY  (chat_deletion_id),
        KEY source_conversation (source,conversation_external_id),
        KEY chat_conversation_id (chat_conversation_id)
        ) $charset_collate;";

        dbDelta($sql);

        // v80: a first pass over open conversations (Chat::set_triage), one
        // row per conversation, usually by an AI agent: which group it
        // belongs in (close | reply | attention) and why, for the Triage
        // view. based_on_message_id is the newest comment it saw; a newer
        // comment makes the row stale and the conversation untriaged again.
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_chat_triage` (
            chat_conversation_id bigint(20) UNSIGNED NOT NULL,
            category varchar(12) NOT NULL,
            reason varchar(500) NOT NULL DEFAULT '',
            agent varchar(20) NOT NULL DEFAULT '',
            user_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            based_on_message_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (chat_conversation_id),
        KEY category (category)
        ) $charset_collate;";

        dbDelta($sql);

        // v76: hosting configuration revisions for environments on our own
        // servers (HostConfigs). Append-only; the latest revision is in force,
        // status pending → applied | failed | superseded, result = the CLI's
        // apply report (changes, health, certificates).
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_host_configs` (
            host_config_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            environment_id bigint(20) UNSIGNED NOT NULL,
            revision int(10) UNSIGNED NOT NULL DEFAULT 1,
            config longtext NOT NULL,
            user_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            agent varchar(20) NOT NULL DEFAULT '',
            note varchar(255) NOT NULL DEFAULT '',
            status varchar(20) NOT NULL DEFAULT 'pending',
            result longtext,
            created_at datetime NOT NULL,
            applied_at datetime DEFAULT NULL,
        PRIMARY KEY  (host_config_id),
        UNIQUE KEY environment_revision (environment_id,revision)
        ) $charset_collate;";

        dbDelta($sql);

        // v75: operator SSH public keys, replicated into a managed block of
        // authorized_keys on every site on our own servers (PublicKeys).
        // v81: kind = team (every site on our servers) or personal (a user's
        // own key: the sites on our servers that user can access).
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_public_keys` (
            public_key_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            kind varchar(20) NOT NULL DEFAULT 'team',
            title varchar(100) NOT NULL DEFAULT '',
            key_type varchar(40) NOT NULL DEFAULT '',
            public_key text NOT NULL,
            fingerprint varchar(64) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (public_key_id),
        UNIQUE KEY fingerprint (fingerprint),
        KEY user_kind (user_id,kind)
        ) $charset_collate;";

        dbDelta($sql);

        // v74: environments.server_id (in the environments table above) links
        // an environment to the server it runs on (0 = at a provider).
        // v73: servers CaptainCore runs itself (hosting nodes), as opposed to
        // sites at a host. provider_id is the connection the box is rented
        // through (0 = none, e.g. our own hardware) and provider_server_id
        // that provider's name for it. specs (cpu, ram_gb, disk) are typed
        // in; details is written by health checks (os, kernel, last_seen).
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_servers` (
            server_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            name varchar(255) NOT NULL DEFAULT '',
            provider_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            provider_server_id varchar(255) NOT NULL DEFAULT '',
            role varchar(20) NOT NULL DEFAULT 'node',
            status varchar(20) NOT NULL DEFAULT 'provisioning',
            address varchar(64) NOT NULL DEFAULT '',
            address_v6 varchar(64) NOT NULL DEFAULT '',
            ssh_port int(10) UNSIGNED NOT NULL DEFAULT 22,
            ssh_user varchar(64) NOT NULL DEFAULT 'root',
            location varchar(255) NOT NULL DEFAULT '',
            latitude decimal(9,6) DEFAULT NULL,
            longitude decimal(9,6) DEFAULT NULL,
            country varchar(2) NOT NULL DEFAULT '',
            specs longtext,
            max_sites int(10) UNSIGNED NOT NULL DEFAULT 0,
            monthly_cost decimal(10,2) NOT NULL DEFAULT 0,
            details longtext,
            notes text,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (server_id),
        KEY provider_id (provider_id)
        ) $charset_collate;";

        dbDelta($sql);

        if ( ! empty( $wpdb->last_error ) ) {
            return $wpdb->last_error;
        }

        // v83: the public status page (CaptainCore\StatusPage). An incident or
        // maintenance window, the updates posted to it, and the people emailed
        // when it changes. source_id is the Statuspage.io id of an imported row,
        // so a second import updates instead of duplicating.
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_status_incidents` (
            status_incident_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            source_id varchar(32) NOT NULL DEFAULT '',
            kind varchar(20) NOT NULL DEFAULT 'incident',
            title varchar(255) NOT NULL DEFAULT '',
            status varchar(20) NOT NULL DEFAULT 'investigating',
            impact varchar(20) NOT NULL DEFAULT 'minor',
            started_at datetime NOT NULL,
            resolved_at datetime DEFAULT NULL,
            scheduled_for datetime DEFAULT NULL,
            scheduled_until datetime DEFAULT NULL,
            postmortem longtext,
            postmortem_published_at datetime DEFAULT NULL,
            postmortem_notify varchar(20) NOT NULL DEFAULT '',
            postmortem_notify_cursor bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            postmortem_notified int(10) UNSIGNED NOT NULL DEFAULT 0,
            created_by bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (status_incident_id),
        KEY source_id (source_id),
        KEY started_at (started_at)
        ) $charset_collate;";

        dbDelta($sql);

        // notify: '' (no email), pending, sending, sent. notify_cursor is the
        // last subscriber_id emailed, so a send cut short resumes after it.
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_status_updates` (
            status_update_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            status_incident_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            source_id varchar(32) NOT NULL DEFAULT '',
            status varchar(20) NOT NULL DEFAULT '',
            body longtext,
            notify varchar(20) NOT NULL DEFAULT '',
            notify_cursor bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            notified int(10) UNSIGNED NOT NULL DEFAULT 0,
            created_by bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (status_update_id),
        KEY status_incident_id (status_incident_id),
        KEY source_id (source_id),
        KEY notify (notify)
        ) $charset_collate;";

        dbDelta($sql);

        // One row per address. user_id links a Manager login (its toggle in
        // Profile); 0 is an address with no login (imported from Statuspage).
        // token signs the one-click unsubscribe link.
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_status_subscribers` (
            status_subscriber_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            email varchar(191) NOT NULL DEFAULT '',
            user_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            status varchar(20) NOT NULL DEFAULT 'active',
            source varchar(20) NOT NULL DEFAULT '',
            token varchar(64) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (status_subscriber_id),
        UNIQUE KEY email (email),
        KEY user_id (user_id),
        KEY status (status)
        ) $charset_collate;";

        dbDelta($sql);

        // v86: DNS zones copied to a second provider (app/DnsReplica.php), one row
        // per provider + zone name. domain_id is 0 for zones the domains table lacks.
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_dns_replicas` (
            dns_replica_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            provider varchar(40) NOT NULL DEFAULT 'route53',
            name varchar(191) NOT NULL DEFAULT '',
            domain_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            source_remote_id varchar(64) NOT NULL DEFAULT '',
            remote_zone_id varchar(64) NOT NULL DEFAULT '',
            status varchar(20) NOT NULL DEFAULT 'pending',
            record_sets int(10) UNSIGNED NOT NULL DEFAULT 0,
            desired_hash varchar(64) NOT NULL DEFAULT '',
            anames text,
            skipped text,
            last_error text,
            last_synced_at datetime DEFAULT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (dns_replica_id),
        UNIQUE KEY provider_name (provider,name),
        KEY domain_id (domain_id),
        KEY status (status)
        ) $charset_collate;";

        dbDelta($sql);

        if ( ! empty( $wpdb->last_error ) ) {
            return $wpdb->last_error;
        }

        // v88: hostnames CaptainCore keeps flattened to A/AAAA on the DNS replica
        // (ANAME at an apex: Route 53 aliases only reach AWS). One row per name.
        $sql = "CREATE TABLE `{$wpdb->base_prefix}captaincore_dns_aliases` (
            dns_alias_id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            provider varchar(40) NOT NULL DEFAULT 'route53',
            zone varchar(191) NOT NULL DEFAULT '',
            name varchar(255) NOT NULL DEFAULT '',
            targets text,
            ttl int(10) UNSIGNED NOT NULL DEFAULT 300,
            a_values text,
            aaaa_values text,
            status varchar(20) NOT NULL DEFAULT 'ok',
            failures int(10) UNSIGNED NOT NULL DEFAULT 0,
            last_error text,
            checked_at datetime DEFAULT NULL,
            changed_at datetime DEFAULT NULL,
            verified_at datetime DEFAULT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
        PRIMARY KEY  (dns_alias_id),
        UNIQUE KEY provider_name (provider,name(191)),
        KEY zone (zone)
        ) $charset_collate;";

        dbDelta($sql);

        if ( ! empty( $wpdb->last_error ) ) {
            return $wpdb->last_error;
        }

        // v88: carry the ANAMEs the replica already flattened into the aliases table.
        if ( $version < 88 ) {
            $replicas = $wpdb->get_results( "SELECT name, anames FROM {$wpdb->base_prefix}captaincore_dns_replicas WHERE provider = 'route53' AND anames LIKE '[{%'" );
            foreach ( $replicas as $replica ) {
                DnsAliases::reconcile( $replica->name, json_decode( (string) $replica->anames, true ) );
            }
        }

        // Backfill account_user levels for v39
        if ( $version < 39 ) {
            $accounts = $wpdb->get_results( "SELECT account_id, plan FROM {$wpdb->base_prefix}captaincore_accounts" );
            foreach ( $accounts as $account ) {
                $plan = json_decode( $account->plan );
                if ( ! empty( $plan->billing_user_id ) ) {
                    $wpdb->query( $wpdb->prepare(
                        "UPDATE {$wpdb->base_prefix}captaincore_account_user SET level = 'full-billing' WHERE account_id = %d AND user_id = %d",
                        $account->account_id, $plan->billing_user_id
                    ) );
                }
            }
            $wpdb->query( "UPDATE {$wpdb->base_prefix}captaincore_account_user SET level = 'full' WHERE level IS NULL OR level = ''" );
        }

        // v62: findings that used to email on sight become priority rows for the attention list.
        if ( $version < 62 ) {
            $wpdb->query( "UPDATE {$wpdb->base_prefix}captaincore_malware_findings SET priority = 1 WHERE emailed_at IS NOT NULL" );
        }

        update_site_option( 'captaincore_db_version', $required_version );

        // RETURN, never echo. This runs from the activation hook (where stray
        // output makes WP report "the plugin generated N characters of
        // unexpected output"), from the automatic migration on init, and from
        // `wp eval 'echo CaptainCore\DB::upgrade();'` — only the last of those
        // wants the text on stdout, and it echoes the return value itself.
        return "Updated `captaincore_db_version` to v{$required_version}";
    }

}
