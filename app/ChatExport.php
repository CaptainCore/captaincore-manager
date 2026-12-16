<?php

namespace CaptainCore;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A copy of one conversation as a file to keep or pass on.
 *
 *   html  one self-contained web page: pictures embedded, no scripts and
 *         nothing loaded from elsewhere, so it opens without a login.
 *   md    Markdown, for pasting into another system.
 *
 * Both hold what everyone on the conversation can read and nothing more,
 * whoever exports it: messages, public linked logs and file names. Internal
 * notes, events, earlier versions and email addresses stay out, so a copy
 * staff save is safe to send to the customer.
 */
class ChatExport {

	const FORMATS = [ 'html' => 'text/html', 'md' => 'text/markdown' ];

	// Pictures embedded per page, in bytes as stored. Past this they are
	// listed by name like any other file.
	const MAX_IMAGES = 41943040; // 40 MB

	/** Stream the file, or a WP_Error when the user can't see the conversation. */
	public static function send( $user_id, $conversation_id, $format = 'html', $timezone = '' ) {
		$format = (string) ( $format ?: 'html' );
		if ( ! isset( self::FORMATS[ $format ] ) ) {
			return new \WP_Error( 'bad_format', 'Format must be html or md.', [ 'status' => 400 ] );
		}
		$data = self::data( $user_id, $conversation_id, $timezone );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		header( 'Content-Type: ' . self::FORMATS[ $format ] . '; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . self::filename( $data, $format ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: default-src 'none'; img-src data:; style-src 'unsafe-inline'; sandbox" );
		header( 'Cache-Control: private, no-store' );
		foreach ( $format === 'md' ? self::markdown( $data ) : self::html( $data ) as $part ) {
			echo $part; // phpcs:ignore -- escaped where it is built
		}
		exit;
	}

	/** Everything the two formats print, every message included. */
	public static function data( $user_id, $conversation_id, $timezone = '' ) {
		$row = Chat::viewable( $user_id, $conversation_id );
		if ( ! $row ) {
			return new \WP_Error( 'not_found', 'Conversation not found.', [ 'status' => 404 ] );
		}
		global $wpdb;
		$m    = $wpdb->base_prefix . 'captaincore_chat_messages';
		$a    = $wpdb->base_prefix . 'captaincore_chat_attachments';
		$id   = (int) $row->chat_conversation_id;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM $m WHERE chat_conversation_id = %d AND internal = 0 AND kind = 'comment' ORDER BY chat_message_id ASC", $id
		) ) ?: [];
		$files = [];
		foreach ( $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM $a WHERE chat_conversation_id = %d AND chat_message_id > 0 ORDER BY chat_attachment_id ASC", $id
		) ) ?: [] as $file ) {
			$files[ (int) $file->chat_message_id ][] = $file;
		}
		$logs     = Chat::logs_for( $rows );
		$brand    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ?: 'Support';
		$messages = [];
		$people   = [];
		foreach ( $rows as $r ) {
			$mid   = (int) $r->chat_message_id;
			$staff = $r->author_kind !== 'customer';
			$name  = trim( (string) $r->author_name ) ?: ( $staff ? $brand : ( trim( (string) $row->contact_name ) ?: 'Customer' ) );
			$people[ $name ] = $staff ? "$name (staff)" : $name;
			$messages[] = [
				'name'   => $name,
				'staff'  => $staff,
				'at'     => (int) strtotime( $r->created_at . ' UTC' ),
				'edited' => ! empty( $r->edited_at ),
				'body'   => (string) $r->body,
				'logs'   => array_filter( $logs[ $mid ] ?? [], fn( $l ) => ! empty( $l['public'] ) ),
				'files'  => $files[ $mid ] ?? [],
			];
		}
		$relay = ( $row->kind ?? 'chat' ) === 'relay';
		return [
			'id'       => $id,
			'subject'  => trim( (string) $row->subject ) ?: 'Conversation #' . $id,
			'brand'    => $brand,
			'url'      => home_url( '/account/' . ( $relay ? 'ai-relay/' : 'chat/' ) . $id ),
			'people'   => array_values( $people ),
			'messages' => $messages,
			'zone'     => self::zone( $timezone ),
		];
	}

	/** The reader's timezone as their browser names it, else the site's. */
	private static function zone( $name ) {
		return in_array( (string) $name, timezone_identifiers_list( \DateTimeZone::ALL_WITH_BC ), true ) ? new \DateTimeZone( (string) $name ) : wp_timezone();
	}

	private static function filename( $data, $format ) {
		$slug = trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( remove_accents( $data['subject'] ) ) ), '-' );
		if ( strlen( $slug ) > 60 ) { // cut at a word
			$slug = preg_replace( '/-[^-]*$/', '', substr( $slug, 0, 61 ) );
		}
		return 'chat-' . $data['id'] . ( $slug !== '' ? "-$slug" : '' ) . '.' . $format;
	}

	/** A file's details line: its name and size. */
	private static function file_label( $file ) {
		return $file->name . ' (' . size_format( (int) $file->size ) . ')';
	}

	private static function log_meta( $log, $zone ) {
		return implode( ' · ', array_filter( [ $log['site_name'], wp_date( 'M j, Y', $log['created_at'], $zone ), $log['author'] ] ) );
	}

	// ── Markdown ────────────────────────────────────────────────────────

	public static function markdown( $data ) {
		$zone = $data['zone'];
		yield '# ' . $data['subject'] . "\n\n"
			. '- Conversation: ' . $data['url'] . "\n"
			. '- People: ' . implode( ', ', $data['people'] ) . "\n"
			. '- Saved: ' . wp_date( 'F j, Y, g:i A T', null, $zone ) . "\n";
		$day = '';
		foreach ( $data['messages'] as $m ) {
			$d = wp_date( 'l, F j, Y', $m['at'], $zone );
			if ( $d !== $day ) {
				$day = $d;
				yield "\n## $d\n";
			}
			$out = "\n**" . $m['name'] . '**' . ( $m['staff'] ? ' (staff)' : '' ) . ' · ' . wp_date( 'g:i A', $m['at'], $zone ) . ( $m['edited'] ? ' · edited' : '' ) . "\n";
			if ( trim( $m['body'] ) !== '' ) {
				$out .= "\n" . trim( str_replace( "\r\n", "\n", $m['body'] ) ) . "\n";
			}
			foreach ( $m['logs'] as $log ) {
				$text = trim( $log['title'] . "\n" . self::log_meta( $log, $zone ) . "\n\n" . $log['body'] );
				$out .= "\n> " . str_replace( "\n", "\n> ", $text ) . "\n";
			}
			if ( $m['files'] ) {
				$out .= "\nAttached: " . implode( ', ', array_map( [ __CLASS__, 'file_label' ], $m['files'] ) ) . "\n";
			}
			yield $out;
		}
	}

	// ── web page ────────────────────────────────────────────────────────

	const CSS = 'body{margin:0;background:#fff;color:#1b1f27;font:16px/1.55 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif}'
		. 'main{max-width:760px;margin:0 auto;padding:40px 24px 56px}'
		. 'h1{margin:0 0 8px;font-size:26px;line-height:1.25;overflow-wrap:anywhere}'
		. '.meta{color:#5c6472;font-size:14px;margin:0}'
		. 'h2{margin:36px 0 4px;padding-bottom:6px;border-bottom:1px solid #dfe3ea;font-size:14px;font-weight:600;color:#5c6472}'
		. 'article{padding:14px 0 2px;overflow-wrap:anywhere}'
		. '.by{margin:0 0 4px;break-after:avoid}.by span{color:#5c6472;font-size:14px}'
		. 'img{display:block;max-width:100%;height:auto;margin:10px 0;border:1px solid #dfe3ea;border-radius:8px;break-inside:avoid}'
		. '.file{margin:8px 0;color:#5c6472;font-size:14px}'
		. '.log{margin:10px 0;padding:12px 14px;border:1px solid #dfe3ea;border-radius:8px;font-size:15px}'
		. 'footer{margin-top:40px;padding-top:12px;border-top:1px solid #dfe3ea;color:#5c6472;font-size:13px}'
		. '@media print{main{max-width:none;padding:0}}';

	public static function html( $data ) {
		$zone = $data['zone'];
		$n    = count( $data['messages'] );
		yield '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
			. '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; img-src data:; style-src \'unsafe-inline\'">'
			. '<title>' . esc_html( $data['subject'] ) . '</title><style>' . self::CSS . '</style></head><body><main>'
			. '<header><h1>' . esc_html( $data['subject'] ) . '</h1><p class="meta">' . esc_html( implode( ', ', $data['people'] ) ) . '</p></header>';
		$day  = '';
		$left = self::MAX_IMAGES;
		foreach ( $data['messages'] as $m ) {
			$d = wp_date( 'l, F j, Y', $m['at'], $zone );
			if ( $d !== $day ) {
				$day = $d;
				yield '<h2>' . esc_html( $d ) . '</h2>';
			}
			yield '<article><p class="by"><strong>' . esc_html( $m['name'] ) . '</strong> <span>' . ( $m['staff'] ? 'Staff · ' : '' )
				. esc_html( wp_date( 'g:i A', $m['at'], $zone ) ) . ( $m['edited'] ? ' · edited' : '' ) . '</span></p>'
				. ( trim( $m['body'] ) !== '' ? Chat::markdown_html( $m['body'] ) : '' );
			foreach ( $m['logs'] as $log ) {
				yield '<div class="log"><strong>' . esc_html( $log['title'] ) . '</strong><p class="meta">' . esc_html( self::log_meta( $log, $zone ) ) . '</p>'
					. Chat::markdown_html( $log['body'] ) . '</div>';
			}
			foreach ( $m['files'] as $file ) {
				$image = self::image( $file, $left );
				if ( $image ) {
					$left -= (int) $file->size;
					yield '<img alt="' . esc_attr( $file->name ) . '" src="data:' . $image[0] . ';base64,';
					yield base64_encode( $image[1] );
					yield '">';
				} else {
					yield '<p class="file">Attached: ' . esc_html( self::file_label( $file ) ) . '</p>';
				}
			}
			yield '</article>';
		}
		yield '<footer>' . esc_html( number_format( $n ) . ( $n === 1 ? ' message' : ' messages' ) . ', saved from ' . $data['brand'] . ' on ' . wp_date( 'F j, Y, g:i A T', null, $zone ) )
			. '. <a href="' . esc_url( $data['url'] ) . '">Open the conversation</a> (sign in needed).</footer></main></body></html>';
	}

	/** [type, bytes] of a picture that fits in what is left, else null. Type comes from the bytes. */
	private static function image( $file, $left ) {
		$path = Chat::base_dir() . '/' . ltrim( (string) $file->storage_path, '/' );
		if ( ! in_array( $file->mime, Chat::INLINE_TYPES, true ) || strpos( (string) $file->storage_path, '..' ) !== false || ! is_file( $path ) || filesize( $path ) > $left ) {
			return null;
		}
		$type = function_exists( 'finfo_open' ) ? (string) finfo_file( finfo_open( FILEINFO_MIME_TYPE ), $path ) : '';
		return in_array( $type, Chat::INLINE_TYPES, true ) ? [ $type, (string) file_get_contents( $path ) ] : null;
	}
}
