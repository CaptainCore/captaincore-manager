<?php

namespace CaptainCore;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * AI Relay maintenance.
 */
class AiRelayCLI {

	/**
	 * Move AI Relay projects onto Chat: each project's thread (messages,
	 * internal notes and files) becomes a relay conversation, linked from
	 * the project. Safe to run again: a linked project is skipped.
	 *
	 * Open work is pinned so it stays in the customer's Active list; a
	 * launched or cancelled build we answered last is closed. A customer's
	 * unanswered message leaves the request open and waiting on us.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Show what would move without writing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp captaincore ai-relay migrate-to-chat --dry-run
	 *     wp captaincore ai-relay migrate-to-chat
	 *
	 * @subcommand migrate-to-chat
	 * @when after_wp_load
	 */
	public function migrate_to_chat( $args, $assoc ) {
		$dry  = ! empty( $assoc['dry-run'] );
		$rows = AiRelayChat::migrate( $dry );
		\WP_CLI\Utils\format_items( 'table', $rows, [ 'project', 'status', 'conversation', 'messages', 'files', 'state' ] );
		\WP_CLI::success( ( $dry ? 'Dry run: ' : '' ) . count( $rows ) . ' project(s).' );
	}
}
