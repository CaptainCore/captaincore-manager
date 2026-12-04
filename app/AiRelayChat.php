<?php

namespace CaptainCore;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * AI Relay projects on Chat. Every AI Relay thread is a relay conversation
 * (chat_conversations.kind = 'relay'); a project row stays only for what a
 * conversation does not hold: a new-site build's preview, launch and billing.
 * ai_relay_projects.chat_conversation_id links the two.
 *
 *   bridge()   a project's thread (messages, notes, files) copied into a new
 *              relay conversation, once. The public page's submit() and the
 *              migration both use it.
 *   migrate()  bridge every project that has no conversation yet.
 *   build()    a project's summary for its conversation (present_conversation).
 */
class AiRelayChat {

	private static $by_conversation = null;

	/**
	 * Copy a project's thread into a relay conversation and link it. Returns
	 * the conversation id (the existing one when already bridged) or a
	 * WP_Error. $dry_run counts what would be copied and writes nothing.
	 */
	public static function bridge( $project, $dry_run = false ) {
		global $wpdb;
		if ( ! $project ) {
			return new \WP_Error( 'not_found', 'Project not found.' );
		}
		if ( ! empty( $project->chat_conversation_id ) && ChatConversations::get( (int) $project->chat_conversation_id ) ) {
			return (int) $project->chat_conversation_id;
		}
		$thread = AiRelayMessages::thread( (int) $project->ai_relay_project_id );
		$user   = get_userdata( (int) $project->user_id );
		$gmt    = fn( $local ) => $local ? get_gmt_from_date( (string) $local ) : gmdate( 'Y-m-d H:i:s' );

		// State: whoever spoke last decides. A customer's word waits on us;
		// ours waits on them. A launched build we answered last is done.
		$last_customer = null;
		$last_staff    = null;
		$last_comment  = null;
		foreach ( $thread as $m ) {
			if ( $m->author === 'customer' ) {
				$last_customer = $m;
				$last_comment  = $m;
			} elseif ( $m->author === 'staff' ) {
				$last_staff   = $m;
				$last_comment = $m;
			}
		}
		$waiting = $last_comment && $last_comment->author === 'customer';
		$done    = in_array( $project->status, [ 'launched', 'cancelled' ], true ) && ! $waiting;
		if ( $dry_run ) {
			return [ 'messages' => count( $thread ), 'files' => array_sum( array_map( fn( $m ) => count( (array) json_decode( (string) $m->files, true ) ), $thread ) ), 'status' => $done ? 'closed' : 'open', 'waiting' => $waiting ];
		}

		$last_at = $gmt( $last_comment ? $last_comment->created_at : $project->created_at );
		$id      = ChatConversations::insert( [
			'kind'             => 'relay',
			'user_id'          => (int) $project->user_id,
			'account_id'       => (int) $project->account_id,
			'site_id'          => (int) $project->site_id,
			'contact_name'     => $user ? $user->display_name : '',
			'contact_email'    => $user ? $user->user_email : '',
			'subject'          => mb_substr( (string) $project->name, 0, 255 ),
			'status'           => $done ? 'closed' : 'open',
			// Ongoing work: the old "active project" stays in the customer's
			// Active list until they unpin it.
			'pinned'           => $done ? 0 : 1,
			'waiting_since'    => $waiting ? $gmt( $last_customer->created_at ) : null,
			'last_customer_at' => $last_customer ? $gmt( $last_customer->created_at ) : null,
			'last_operator_at' => $last_staff ? $gmt( $last_staff->created_at ) : null,
			'last_message_at'  => $last_at,
			'source'           => 'ai-relay',
			'source_url'       => (string) $project->source_url,
			'created_at'       => $gmt( $project->created_at ),
			'updated_at'       => gmdate( 'Y-m-d H:i:s' ),
		] );
		if ( ! $id ) {
			return new \WP_Error( 'storage', 'Could not save the conversation.' );
		}
		$names   = [];
		$last_id = 0;
		foreach ( $thread as $m ) {
			$uid = (int) $m->user_id;
			if ( ! isset( $names[ $uid ] ) ) {
				$u             = $uid ? get_userdata( $uid ) : null;
				$names[ $uid ] = $u ? $u->display_name : '';
			}
			$note    = $m->author === 'internal';
			$last_id = ChatMessages::insert( [
				'chat_conversation_id' => $id,
				'kind'                 => $note ? 'note' : 'comment',
				'internal'             => $note ? 1 : 0,
				'author_kind'          => $m->author === 'customer' ? 'customer' : 'operator',
				'author_user_id'       => $uid,
				'author_name'          => mb_substr( $names[ $uid ], 0, 255 ),
				'body'                 => (string) $m->body,
				'external_id'          => 'ai-relay:' . (int) $m->ai_relay_message_id,
				'created_at'           => $gmt( $m->created_at ),
			] );
			foreach ( (array) json_decode( (string) $m->files, true ) as $f ) {
				$path = AiRelay::file_path( $project, $f );
				if ( $path && is_file( $path ) ) {
					ChatNotify::store_file( $id, $last_id, [ 'tmp_name' => $path, 'name' => (string) ( $f['name'] ?? 'file' ) ] );
				}
			}
		}
		// History the customer has had (it was on their project page) is read.
		if ( $last_id && (int) $project->user_id > 0 ) {
			$wpdb->query( $wpdb->prepare(
				"INSERT INTO {$wpdb->base_prefix}captaincore_chat_reads (user_id, chat_conversation_id, last_read_message_id, updated_at) VALUES (%d, %d, %d, %s)
				ON DUPLICATE KEY UPDATE last_read_message_id = GREATEST(last_read_message_id, VALUES(last_read_message_id))",
				(int) $project->user_id, $id, $last_id, gmdate( 'Y-m-d H:i:s' )
			) );
		}
		AiRelayProjects::update( [ 'chat_conversation_id' => $id ], [ 'ai_relay_project_id' => (int) $project->ai_relay_project_id ] );
		self::$by_conversation = null;
		return (int) $id;
	}

	/**
	 * Bridge every project without a conversation. Returns one row per
	 * project: [project, name, conversation|would, messages, files, status].
	 */
	public static function migrate( $dry_run = false ) {
		global $wpdb;
		$rows = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}captaincore_ai_relay_projects ORDER BY ai_relay_project_id" );
		$out  = [];
		foreach ( $rows ?: [] as $p ) {
			$linked = ! empty( $p->chat_conversation_id ) && ChatConversations::get( (int) $p->chat_conversation_id );
			$plan   = self::bridge( $p, true );
			$r      = $linked ? (int) $p->chat_conversation_id : ( $dry_run ? 'would create' : self::bridge( $p ) );
			$out[]  = [
				'project'      => (int) $p->ai_relay_project_id,
				'status'       => $p->status,
				'conversation' => is_wp_error( $r ) ? 'error: ' . $r->get_error_message() : ( $linked ? $r . ' (already)' : $r ),
				'messages'     => is_array( $plan ) ? $plan['messages'] : '',
				'files'        => is_array( $plan ) ? $plan['files'] : '',
				'state'        => is_array( $plan ) ? $plan['status'] . ( $plan['waiting'] ? ', waiting on us' : '' ) : '',
			];
		}
		return $out;
	}

	/** The project linked to a conversation, or null. */
	public static function project_for( $conversation_id ) {
		global $wpdb;
		if ( self::$by_conversation === null ) {
			self::$by_conversation = [];
			foreach ( $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}captaincore_ai_relay_projects WHERE chat_conversation_id > 0" ) ?: [] as $p ) {
				self::$by_conversation[ (int) $p->chat_conversation_id ] = $p;
			}
		}
		return self::$by_conversation[ (int) $conversation_id ] ?? null;
	}

	/**
	 * A new-site build's summary for its conversation, for $user_id. Null
	 * when the conversation has no project, or the project is an existing
	 * site's (nothing to preview or launch).
	 */
	public static function build( $conversation_id, $user_id ) {
		$p = self::project_for( $conversation_id );
		if ( ! $p || AiRelay::is_existing_site( $p ) ) {
			return null;
		}
		$labels   = [ 'building' => 'Building', 'preview' => 'Preview ready', 'launched' => 'Launched', 'cancelled' => 'Cancelled' ];
		$operator = Chat::is_operator( $user_id );
		return [
			'project_id'   => (int) $p->ai_relay_project_id,
			'status'       => (string) $p->status,
			'status_label' => $labels[ $p->status ] ?? (string) $p->status,
			'preview_url'  => (string) $p->preview_url,
			'can_launch'   => $p->status === 'preview' && (int) $p->user_id === (int) $user_id,
			'price'        => AiRelay::price_for( $p ),
			// Hosting details only once it launched (as on the project page).
			'site_id'      => $operator || $p->status === 'launched' ? (int) $p->site_id : 0,
			'operator'     => $operator,
		];
	}
}
