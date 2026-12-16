<?php

namespace CaptainCore;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reconciles a site's live `captaincore_fathom` DB option (reported by
 * fetch-site-data as `fathom_live`) against the Manager's authoritative
 * `details.fathom` list.
 *
 * - Production missing/empty option or missing MU-plugin: returns a `repair`
 *   payload so sync-data can immediately re-deploy the authoritative IDs.
 * - Production different non-empty code: never overwrites; opens a `fathom`
 *   signal for review instead.
 * - Staging non-empty option when staging has no expected IDs: returns an empty
 *   `repair` payload (`[]`) to clear leaked production tracking on staging.
 * - Persistent repair failure across two syncs: opens a `fathom` signal that
 *   auto-resolves once the site matches again.
 */
class FathomSync {

	/**
	 * Canonicalize a list of `{code, domain}` Fathom entries into a sorted,
	 * deduplicated array of associative arrays. Entries with no code are dropped.
	 *
	 * @param mixed $entries
	 * @return array<int, array{code: string, domain: string}>
	 */
	public static function normalize( $entries ): array {
		if ( ! is_array( $entries ) ) {
			return [];
		}
		$seen = [];
		$out  = [];
		foreach ( $entries as $entry ) {
			if ( is_object( $entry ) ) {
				$entry = (array) $entry;
			}
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$code = strtoupper( trim( (string) ( $entry['code'] ?? '' ) ) );
			if ( $code === '' ) {
				continue;
			}
			$domain = strtolower( trim( (string) ( $entry['domain'] ?? '' ) ) );
			$domain = preg_replace( '#^https?://#i', '', $domain );
			$domain = rtrim( $domain, '/' );
			$key    = $code . '|' . $domain;
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$out[]        = [
				'code'   => $code,
				'domain' => $domain,
			];
		}
		usort( $out, static function ( $a, $b ) {
			$d = strcmp( $a['domain'], $b['domain'] );
			return $d !== 0 ? $d : strcmp( $a['code'], $b['code'] );
		} );
		return $out;
	}

	/**
	 * Check whether the captaincore-analytics MU-plugin was reported.
	 * Returns null when mu_plugins was not provided (older CLI).
	 *
	 * @param mixed $mu_plugins
	 * @return bool|null
	 */
	public static function has_mu_plugin( $mu_plugins ): ?bool {
		if ( ! is_array( $mu_plugins ) ) {
			return null;
		}
		foreach ( $mu_plugins as $item ) {
			$item = is_object( $item ) ? (array) $item : $item;
			if ( is_array( $item ) && ( $item['name'] ?? '' ) === 'captaincore-analytics' ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Format normalized Fathom entries for human-readable signal text.
	 *
	 * @param array<int, array{code: string, domain: string}> $entries
	 */
	public static function format_list( array $entries ): string {
		if ( empty( $entries ) ) {
			return 'none';
		}
		$parts = [];
		foreach ( $entries as $e ) {
			$parts[] = $e['domain'] !== '' ? "{$e['code']} ({$e['domain']})" : $e['code'];
		}
		return implode( ', ', $parts );
	}

	/**
	 * Evaluate drift between Manager's expected Fathom config and the site's live DB.
	 *
	 * @param string $environment_name Production | Staging
	 * @param mixed  $expected_raw     Authoritative Manager `details.fathom`
	 * @param mixed  $actual_raw       Live site `fathom_live` (`null` if option absent, `[]` if empty)
	 * @param mixed  $mu_plugins       Reported `mu_plugins` list (or null if omitted)
	 * @param string $prev_state       Previous `details.fathom_state` value
	 * @return array{state: string, repair: ?array, findings: array}
	 */
	public static function evaluate( string $environment_name, $expected_raw, $actual_raw, $mu_plugins = null, string $prev_state = '' ): array {
		$env      = strtolower( trim( $environment_name ) );
		$expected = self::normalize( $expected_raw );
		$actual   = self::normalize( $actual_raw );
		$has_mu   = self::has_mu_plugin( $mu_plugins );

		// Staging with no expected Fathom codes: auto-clear any leaked production IDs.
		if ( $env === 'staging' && empty( $expected ) ) {
			if ( empty( $actual ) ) {
				return [
					'state'    => 'unconfigured',
					'repair'   => null,
					'findings' => [],
				];
			}
			$findings = [];
			if ( $prev_state === 'staging_leak' ) {
				$live_str   = self::format_list( $actual );
				$findings[] = (object) [
					'filename'              => 'db:option/captaincore_fathom',
					'signature_id'          => 'fathom-staging-leak',
					'signature_name'        => 'Fathom tracking code still set on Staging',
					'signature_description' => "Staging reported Fathom code(s) {$live_str} even after an automatic clear was attempted. Clear captaincore_fathom on staging so staging traffic does not pollute production analytics.",
					'matched_text'          => "live={$live_str}",
					'severity'              => 'low',
					'content_hash'          => hash( 'sha256', 'staging_leak|' . $live_str ),
				];
			}
			return [
				'state'    => 'staging_leak',
				'repair'   => [],
				'findings' => $findings,
			];
		}

		// No Fathom code expected by Manager.
		if ( empty( $expected ) ) {
			if ( empty( $actual ) ) {
				return [
					'state'    => 'unconfigured',
					'repair'   => null,
					'findings' => [],
				];
			}
			$live_str = self::format_list( $actual );
			return [
				'state'    => 'untracked',
				'repair'   => null,
				'findings' => [
					(object) [
						'filename'              => 'db:option/captaincore_fathom',
						'signature_id'          => 'fathom-untracked',
						'signature_name'        => 'Fathom tracking code on site not recorded in CaptainCore',
						'signature_description' => "The site's captaincore_fathom option contains {$live_str}, while CaptainCore has no Fathom ID configured for this environment. Review and either add it in CaptainCore or clear the option on the site.",
						'matched_text'          => "live={$live_str}",
						'severity'              => 'low',
						'content_hash'          => hash( 'sha256', 'untracked|' . $live_str ),
					],
				],
			];
		}

		$exp_str = self::format_list( $expected );

		// Expected codes match live DB.
		if ( $actual === $expected ) {
			if ( $has_mu === false ) {
				$findings = [];
				if ( $prev_state === 'missing_plugin' ) {
					$findings[] = (object) [
						'filename'              => 'wp-content/mu-plugins/captaincore-analytics.php',
						'signature_id'          => 'fathom-repair-failed',
						'signature_name'        => 'CaptainCore Analytics MU-plugin missing after repair',
						'signature_description' => "Expected Fathom tracking ({$exp_str}) is in the database, but captaincore-analytics.php is still missing after an automatic deploy attempt.",
						'matched_text'          => "expected={$exp_str}, mu_plugin=missing",
						'severity'              => 'medium',
						'content_hash'          => hash( 'sha256', 'missing_plugin|' . $exp_str ),
					];
				}
				return [
					'state'    => 'missing_plugin',
					'repair'   => $expected,
					'findings' => $findings,
				];
			}
			return [
				'state'    => 'ok',
				'repair'   => null,
				'findings' => [],
			];
		}

		// Live DB option is empty or absent (e.g. overwritten by a staging-to-production push).
		if ( empty( $actual ) ) {
			$findings = [];
			if ( $prev_state === 'missing' ) {
				$findings[] = (object) [
					'filename'              => 'db:option/captaincore_fathom',
					'signature_id'          => 'fathom-repair-failed',
					'signature_name'        => 'Fathom tracking code still missing after auto-repair',
					'signature_description' => "CaptainCore expects Fathom code(s) {$exp_str}, but captaincore_fathom is still empty on the site after an automatic repair attempt.",
					'matched_text'          => "expected={$exp_str}, live=none",
					'severity'              => 'medium',
					'content_hash'          => hash( 'sha256', 'missing|' . $exp_str ),
				];
			}
			return [
				'state'    => 'missing',
				'repair'   => $expected,
				'findings' => $findings,
			];
		}

		// Live DB has a DIFFERENT non-empty Fathom code — do not auto-overwrite; raise a signal.
		$live_str = self::format_list( $actual );
		return [
			'state'    => 'mismatch',
			'repair'   => null,
			'findings' => [
				(object) [
					'filename'              => 'db:option/captaincore_fathom',
					'signature_id'          => 'fathom-mismatch',
					'signature_name'        => 'Fathom tracking code differs from CaptainCore',
					'signature_description' => "CaptainCore expects {$exp_str}, but the site's captaincore_fathom option has {$live_str}. Left untouched so a manual change is not overwritten; confirm which ID is authoritative.",
					'matched_text'          => "expected={$exp_str}, live={$live_str}",
					'severity'              => 'medium',
					'content_hash'          => hash( 'sha256', 'mismatch|' . $exp_str . '|' . $live_str ),
				],
			],
		];
	}
}
